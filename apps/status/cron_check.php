<?php
/**
 * cron.php's check of the monitors (bk_cron_check_all, bk_cron_check_monitor)
 * and the active checks it runs. A file of its own so the suites can run it on
 * a real database, and so functions.php does not grow.
 */

// Included only (cron.php and the suites); requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

/** An agent this quiet is not just between two reports (bk_agent_backup_says_up counts the same way). */
const BK_CHECK_AGENT_SILENT_SECS = 660;

/**
 * Every monitor's turn in one run. A failure stays that monitor's: an exception
 * from one check used to end the whole script, so no monitor after it was
 * checked, no later step ran and the run looked like a dead cron. The monitor
 * that failed keeps its old last_checked, and bk_get_collection_issues says so
 * as checks_stalled within 15 minutes.
 *
 * The alerts of the run go out together at its end, or after a minute when it
 * takes longer. What a process that died has left in the queue goes out at the
 * beginning and at the end, with alert_grouping off as well. At the end alone
 * was not enough: a hosting that ends a request after half a minute ends every
 * run of an outage there, for dead monitors take the most time.
 *
 * @param ?callable(array, int): ?array $check
 * @param ?callable(PDO, array, string, ?string): mixed $notify
 * @param ?callable(PDO, int=, bool=): void $flush sends what $notify has queued
 * @return list<int> ids of the monitors whose check failed
 */
function bk_cron_check_all(PDO $pdo, array $monitors, ?callable $check = null, ?callable $notify = null, ?callable $flush = null): array {
    $flush ??= 'bk_alert_flush';
    $failed = [];
    $flush($pdo, 0, true);
    foreach ($monitors as $monitor) {
        try {
            bk_cron_check_monitor($pdo, $monitor, $check, $notify);
        } catch (Throwable $e) {
            // The next monitor must not write into what this one left open.
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $failed[] = (int)$monitor['id'];
            error_log(sprintf('[cron] Kontrola monitoru %d selhala: %s: %s', $monitor['id'], get_class($e), $e->getMessage()));
            echo "CHYBA: kontrola monitoru #{$monitor['id']} selhala, pokračuji dalším.\n";
        }
        $flush($pdo, 60);
    }
    $flush($pdo, 0, true);
    return $failed;
}

/**
 * Does this run count as one that ran? `last_cron_run` tells the watchdog and
 * the pages that data is being collected, so a run in which not one monitor
 * got through must not write it: a bad deploy that fails every check would
 * otherwise look like a healthy cron. Part of the monitors failing is the
 * opposite case, the collector works and each of those says so on its own.
 */
function bk_cron_run_collected(int $monitors, int $failed): bool {
    return $monitors === 0 || $failed < $monitors;
}

/**
 * How many days back the daily figures are counted again when it was last done
 * at $last. Five, because late reports still change them, and after a longer
 * pause of cron all of it: agents went on reporting, their readings go after 30
 * days, and the long history would never get the days of the pause. Not more
 * than 29. The day before those has lost a part of its readings already, and
 * would keep only the rest.
 */
function bk_rollup_days(string $last, int $now): int {
    $at = $last !== '' ? strtotime($last) : false;
    return $at === false ? 29 : max(5, min(29, (int)ceil(($now - $at) / 86400)));
}

/**
 * Adds `source` to the two covering indexes of monitor_logs, once. The charts
 * and the averages of the response take only the checks from the hosting, and
 * with `source` outside the index each of them reads the row as well.
 *
 * Here and not among the migrations: those run in whichever request comes
 * first, and the others wait for them. LOCK=NONE makes sure that the site
 * reads and writes meanwhile, a server that cannot do it refuses. The names
 * stay, for the version before this one asks for them (FORCE INDEX), and what
 * it reads from them is the same.
 *
 * @return bool whether there was anything to do
 */
function bk_logs_index_source(PDO $pdo): bool {
    $shapes = $pdo->query("SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'monitor_logs' GROUP BY INDEX_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
    $changes = [];
    foreach ([
        'idx_logs_cover_latency' => 'monitor_id,status,checked_at,response_time',
        'idx_logs_regions' => 'checked_at,checked_from,status,response_time,monitor_id',
    ] as $name => $columns) {
        if (($shapes[$name] ?? '') === $columns) {
            $changes[] = "DROP INDEX {$name}, ADD INDEX {$name} ({$columns},source)";
        }
    }
    if ($changes === []) {
        return false;
    }
    $pdo->exec('ALTER TABLE monitor_logs ' . implode(', ', $changes) . ', LOCK=NONE');
    return true;
}

/** Seconds between two runs over HTTP while no key is set. */
const BK_CRON_OPEN_GAP = 45;

/**
 * How many seconds a call of cron.php over HTTP comes too early while no key
 * is set, 0 = it may run. An install older than the installer's keys can have
 * none and its scheduler has to keep working, so such a call is let in. But
 * then so is everyone who knows the address, and could run the checks over and
 * over. A scheduler calls once a minute at most, so less than 45 s after the
 * last run started it is somebody else. From the start, not from the end: a
 * run that takes 50 s is followed by the next one ten seconds later.
 */
function bk_cron_open_wait(string $last_run, string $duration_ms, int $now): int {
    $ended = $last_run !== '' ? strtotime($last_run) : false;
    if ($ended === false) {
        return 0;
    }
    $started = $ended - intdiv(max(0, (int)$duration_ms), 1000);
    // A start in the future is a clock that was set back, not a call too early.
    return $started > $now ? 0 : max(0, $started + BK_CRON_OPEN_GAP - $now);
}

/**
 * One monitor's turn in cron.php's check loop: the agent-silence alert, the
 * maintenance window, the agent-side and heartbeat types, and for the rest
 * the active check with its retry, the agent and cPanel fallbacks, the
 * details, the log row, the confirmation, the state and the latency alert.
 *
 * cron reads the monitor list once and checks one monitor after another, and a
 * run with dead monitors takes most of its minute. So the row is read again at
 * its turn: meanwhile somebody may have switched a maintenance on or made it
 * longer, and a job may have reported.
 *
 * last_details is shared with agent_api.php, which rewrites it on every agent
 * report. Without a fresh read a slow run merges and writes back a copy that is
 * minutes old - undoing what the agent wrote in between. It is read again after
 * the check and after the latency alert is sent too.
 *
 * $check runs the active check (bk_cron_active_check), $notify sends
 * (trigger_notifications); both are parameters so the suites can run this
 * on a real database without a network or a channel.
 *
 * @param ?callable(array, int): ?array $check
 * @param ?callable(PDO, array, string, ?string): mixed $notify
 */
function bk_cron_check_monitor(PDO $pdo, array $monitor, ?callable $check = null, ?callable $notify = null): void {
    $check ??= 'bk_cron_active_check';
    $notify ??= 'trigger_notifications';
    $stmt_fresh_details = $pdo->prepare("SELECT last_details FROM monitors WHERE id = ?");
    $stmt_fresh = $pdo->prepare("SELECT * FROM monitors WHERE id = ? AND archived_at IS NULL");
    $stmt_fresh->execute([$monitor['id']]);
    $monitor = $stmt_fresh->fetch(PDO::FETCH_ASSOC);
    if ($monitor === false) {
        // Deleted or archived since the run started.
        return;
    }

    $id = $monitor['id'];
    $name = $monitor['name'];
    $type = $monitor['type'];
    $target = $monitor['target'];
    $timeout = $monitor['timeout'] ?: 5;
    $old_status = $monitor['status'];

    // Kontrola neaktivity VPS agenta (pokud je propojen)
    // null = timeout 0, agent inactivity detection is fully disabled
    $offline_secs = bk_agent_offline_secs();
    $offline_timeout_mins = $offline_secs !== null ? intdiv($offline_secs, 60) : 0;
    // A silent agent in a maintenance window is the point of the window. The latch
    // stays off, so one still silent when the window ends is announced then.
    $agent_quiet_since = null;
    if (!empty($monitor['agent_key']) && $offline_secs !== null && !is_in_maintenance($monitor)) {
        $details_arr = bk_monitor_details($monitor);
        $agent_last_seen = $details_arr['agent_last_seen'] ?? 0;

        if ($agent_last_seen > 0) {
            $seconds_since_report = time() - $agent_last_seen;
            // 'held' (below) lasts until the service is back and the agent
            // has had the time to report after it.
            $agent_alert = $details_arr['agent_alert_sent'] ?? false;
            $agent_alert_sent = $agent_alert === 'held'
                ? in_array($old_status, ['down', 'maintenance'], true)
                    || time() - (int)strtotime((string)$monitor['last_status_change']) <= BK_CHECK_AGENT_SILENT_SECS
                : $agent_alert;

            // A router whose reports are refused but which sends a heartbeat
            // is up (bk_agent_is_gone). The text below still names the last
            // report the server could store.
            if (bk_agent_is_gone($details_arr) === true && !$agent_alert_sent) {
                // The service went down after the agent's last word: one outage
                // of the whole machine, and it has been told. That the agent is
                // silent as well is news only when the service comes back
                // without it.
                $is_agent = $type === 'vps' || $type === 'openwrt';
                $held = !$is_agent && $old_status === 'down'
                    && (int)strtotime((string)$monitor['last_status_change']) > bk_agent_alive_at($details_arr);
                $details_arr['agent_alert_sent'] = $held ? 'held' : true;
                $new_details = json_encode($details_arr, JSON_UNESCAPED_UNICODE);

                $stmt_up_agent = $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = ?");
                $stmt_up_agent->execute([$new_details, $id]);
                // Everything below builds on $monitor['last_details'] and writes
                // it back. Left stale, it wrote the latch away again and every
                // following run re-sent this alert to every channel, SMS included.
                $monitor['last_details'] = $new_details;

                $mins_since = round($seconds_since_report / 60);
                $last_seen_str = date('d.m.Y H:i', intval($agent_last_seen));
                $error_msg_agent = bk_agent_label((string)$type) . " monitoru '{$name}' nehlásí žádná data déle než {$offline_timeout_mins} minut. "
                    . "Poslední hlášení: {$last_seen_str} (před {$mins_since} min). "
                    . bk_agent_silence_hint((string)$type);
                // A router or server is its agent: unless its monitor is down
                // already, the same silence takes it down further below, and
                // that 'down' is the one notice and the one incident (R211).
                // For any other type the agent is an extra, and this is the
                // only word that it went quiet.
                if ($is_agent ? $old_status === 'down' : !$held) {
                    $notify($pdo, $monitor, 'agent_offline', $error_msg_agent);
                }
                if ($agent_alert !== 'held') {
                    log_monitor_event($pdo, $id, $name, $type, 'agent_disconnected', "Agent přestal hlásit data (poslední hlášení před {$mins_since} min)");
                }
            }
            // A silence that has had its own message is not said again.
            $alive_at = bk_agent_alive_at($details_arr);
            if (bk_listened_secs(bk_agent_silent_since($details_arr)) > BK_CHECK_AGENT_SILENT_SECS && ($details_arr['agent_alert_sent'] ?? false) !== true) {
                $agent_quiet_since = $alive_at;
            }
        }
    }
    
    echo "Kontroluji [$type] $name ($target)... ";

    // A window whose end has passed switches itself off. The flag used to
    // stay on forever: the list said "maintenance", the public page reasoned
    // about a window in the past, and the admin had to remember to untick it.
    if (bk_maintenance_window_expired($monitor, time())) {
        // The window goes with the flag (the same way admin.php clears it):
        // a leftover start/end would make the NEXT maintenance expire the
        // moment it is switched on, because the form prefills the old dates.
        $m_end_text = date('d.m.Y H:i', strtotime((string)$monitor['maintenance_end']));
        $stmt_mend = $pdo->prepare("UPDATE monitors SET maintenance = 0, maintenance_start = NULL, maintenance_end = NULL, maintenance_description = NULL
            WHERE id = ? AND maintenance_end = ?");
        $stmt_mend->execute([$id, $monitor['maintenance_end']]);
        $monitor['maintenance'] = 0;
        $monitor['maintenance_start'] = null;
        $monitor['maintenance_end'] = null;
        $monitor['maintenance_description'] = null;
        log_monitor_event($pdo, $id, $name, $type, 'maintenance_ended', 'Plánovaná údržba skončila (' . $m_end_text . ')');
        echo "údržba skončila, příznak zrušen... ";
    }

    if (is_in_maintenance($monitor)) {
        echo "Údržba (přeskakuji)\n";
        $loc = bk_check_location($pdo);
        // The window's row, and on entering it the switch and its one notice.
        // last_details stays: entering a window used to set it to NULL, which
        // dropped every alert latch, so wan_lost went out again (R212).
        $state = bk_apply_check_result($pdo, $monitor, 'maintenance', null, null, 'cron', ['checked_from' => $loc]);
        foreach ($state['notify'] as [$n_status, $n_message]) {
            $notify($pdo, $monitor, $n_status, $n_message);
        }
        return;
    }
    
    // Only a report of the agent ends the state 'maintenance'. With the detection
    // of silent agents off a window that was over long ago stayed on the page for
    // good. In a window every run counts as a check, so it starts with the last.
    $last_checked_ts = $monitor['last_checked'] ? (int)strtotime($monitor['last_checked']) : 0;
    $silent_since_window = $old_status === 'maintenance' && bk_listened_secs($last_checked_ts) > BK_CHECK_AGENT_SILENT_SECS;

    // Agent-side check (LAN services unreachable from the hosting): the state
    // is written by agent_api on the agent's report. Cron only watches
    // freshness here - when results stop arriving (the agent is silent), the
    // monitor must not keep its last colour forever. 'unknown' does not count into SLA.
    if ($type === 'agent_service') {
        if ($silent_since_window || ($offline_secs !== null && bk_listened_secs($last_checked_ts) > $offline_secs && $monitor['status'] !== 'unknown')) {
            // Nothing was measured: last_checked keeps the agent's last result.
            bk_apply_check_result($pdo, $monitor, 'unknown', null,
                'Zdrojový agent přestal posílat výsledky kontroly - stav služby není známý.', 'cron',
                ['checked_from' => 'Agent', 'measured' => false]);
            echo "UNKNOWN (agent-side kontrola bez čerstvých výsledků)\n";
        } else {
            echo "OK (kontrolu provádí agent)\n";
        }
        return;
    }

    // Heartbeat: the job reports itself to heartbeat.php, this only watches the
    // clock. Evaluation lives in bk_heartbeat_evaluate() so it can be tested
    // without a database and without waiting for a real delay.
    if ($type === 'heartbeat') {
        $hb = bk_heartbeat_evaluate($monitor + ['maintained' => bk_maintenance_of($pdo, (int)$id, (int)strtotime((string)$monitor['last_heartbeat']))]);
        $new_status = $hb['status'];

        $hb_details = bk_monitor_details($monitor);
        // Heartbeats measure no response time - at best one could measure signal
        // delay, which is something else. So response_time gets nothing (NULL),
        // definitely not a zero that would look like a lightning-fast server in charts.
        $hb_details['heartbeat'] = [
            'lastSignalAt' => $monitor['last_heartbeat'] ?? null,
            'ageSecs' => $hb['age_secs'],
            'deadlineSecs' => $hb['deadline_secs'],
            'overdueSecs' => $hb['overdue_secs'],
            'lastResult' => $monitor['heartbeat_last_result'] ?? null,
            'lastMessage' => $monitor['heartbeat_last_message'] ?? null,
        ];

        // The grace is the heartbeat's tolerance: no confirmation on top.
        $state = bk_apply_check_result($pdo, $monitor, $new_status, null, $hb['error'], 'heartbeat',
            ['checked_from' => 'Heartbeat', 'details' => json_encode($hb_details, JSON_UNESCAPED_UNICODE)]);
        foreach ($state['notify'] as [$n_status, $n_message]) {
            $notify($pdo, $monitor, $n_status, $n_message);
        }
        echo ($state['changed'] ? "ZMĚNA STAVU -> " : '') . strtoupper($new_status)
            . " (" . ($hb['error'] ?? 'signál dorazil včas') . ")\n";
        return;
    }

    // A failed check measured no response time either: the check_* functions
    // return null then, and the agent fallback below keeps that null when it
    // turns the result up.
    $check_result = [
        'status' => 'unknown',
        'response_time' => null,
        'error' => null
    ];
    
    // Passive VPS/OpenWrt load check (the agent) - both wait for the agent's
    // push, no active network check happens here.
    if ($type === 'vps' || $type === 'openwrt') {
        // Timeout 0 = inactivity detection is off - the monitor stays in its last reported state
        if ($offline_secs === null) {
            if ($silent_since_window) {
                bk_apply_check_result($pdo, $monitor, 'unknown', null, bk_agent_label((string)$type) . ' se po údržbě zatím neohlásil.', 'cron', ['measured' => false]);
            }
            echo "OK (Detekce neaktivity vypnuta)\n";
        } elseif ($old_status !== 'down' && bk_agent_alive_at(bk_monitor_details($monitor)) === 0) {
            // Nobody has installed the agent yet. Nothing went down, so the
            // monitor waits for its first data, as a heartbeat and a check by
            // an agent do. It used to fall ten minutes after it was added.
            // After a maintenance window it goes back to waiting.
            if (!in_array($old_status, ['unknown', 'paused'], true)) {
                bk_apply_check_result($pdo, $monitor, 'unknown', null, bk_agent_label((string)$type) . ' se zatím neohlásil.', 'cron', ['measured' => false]);
            }
            echo "ČEKÁ (agent se zatím neohlásil)\n";
        } elseif ($old_status !== 'down') {
            $details_arr = bk_monitor_details($monitor);
            $last_report = (int)($details_arr['agent_last_seen'] ?? 0);
            // A heartbeat after a refused report (bk_agent_alive_at) says the
            // router is up, so no DOWN for it; the message keeps the last report.
            if (bk_listened_secs(bk_agent_silent_since($details_arr)) > $offline_secs) {
                // The agent is not responding
                $new_status = 'down';
                $last_report_str = $last_report > 0 ? date('d.m.Y H:i', $last_report) : 'nikdy';
                $error_msg = bk_agent_label((string)$type) . " neodpovídá déle než {$offline_timeout_mins} minut (poslední hlášení: {$last_report_str}). "
                    . bk_agent_silence_hint((string)$type);
                
                // Its own timeout is the tolerance: no confirmation on top, and
                // nothing was measured, so last_checked keeps the last report.
                $state = bk_apply_check_result($pdo, $monitor, $new_status, null, $error_msg, 'cron', ['measured' => false]);
                foreach ($state['notify'] as [$n_status, $n_message]) {
                    $notify($pdo, $monitor, $n_status, $n_message);
                }
                echo "DOWN (Agent neodpovídá)\n";
            } else {
                echo "OK (Agent je aktivní)\n";
            }
        } else {
            echo "DOWN (Čeká na hlášení agenta)\n";
        }
        return;
    }
    
    // Active checks from the hosting, by type (bk_cron_active_check).
    $check_result = $check($monitor, 1);
    if ($check_result === null) {
        // A type with no active check (e.g. an older Service Discovery
        // import typed 'dns'). The default 'unknown' result used to fall
        // through here into monitor_logs every minute and the SLA report
        // then showed the monitor at 0 % uptime even though nobody ever
        // checked it. No measurement, no write.
        $stmt_skip = $pdo->prepare("UPDATE monitors SET last_checked = NOW() WHERE id = ?");
        $stmt_skip->execute([$id]);
        echo "SKIP (typ '{$type}' nemá aktivní kontrolu)\n";
        return;
    }

    // Immediate retry on failure - a single transient 5s timeout (network
    // hiccup, momentary shared-hosting overload) used to flip the state
    // to down instantly and fire the notifications (WhatsApp/SMS/e-mail),
    // only for everything to come back a minute later with a second wave. A real
    // outage fails the retry too; a blip disappears entirely and nothing is sent.
    if (($check_result['status'] ?? '') === 'down') {
        $retry_result = $check($monitor, 2);
        if ($retry_result !== null && ($retry_result['status'] ?? '') === 'up') {
            echo "RETRY OK (první pokus selhal: " . ($check_result['error'] ?? '?') . ")\n";
            $check_result = $retry_result;
        }
    }
    if (($check_result['status'] ?? '') === 'unknown') {
        // Nobody was allowed to look (bk_discord_widget_result). The state
        // stays with the time of the last check, and the page says why it is old.
        bk_cron_details_put($pdo, (int)$id, ['check_refused_at' => time()]);
        echo 'NEZMĚŘENO (' . ($check_result['error'] ?? 'bez důvodu') . ")\n";
        return;
    }
    if ($type === 'web') {
        // Only now: one question without an answer used to leave "DNS stopped
        // answering" and "DNS answers again" at a site that never went down.
        detect_config_changes($pdo, $monitor, $check_result);
    }

    // The cPanel exporter on the same hosting is asked in an outage as well, so
    // its figures go on. When the HTTP check failed twice and the exporter
    // responds normally, the server is alive - the problem is in the HTTP path
    // (Cloudflare, PHP-FPM, ...), not the whole machine. A down is written with
    // the extra context, but the agent-fallback logic below deliberately does
    // NOT apply - a web that serves no pages IS down for visitors, we just want
    // a more precise notification.
    // (bk_agent_backup_says_up() enforces that: it never vouches for a web.)
    $cp_details = [];
    // Whether the measured values were stored, null while there are none.
    $stored = null;
    if ($type === 'web') {
        $web_down = ($check_result['status'] ?? '') === 'down';
        $cp_res = empty($monitor['cpanel_stats_url']) ? null
            : check_cpanel($monitor['cpanel_stats_url'], $web_down ? min($timeout, 5) : $timeout);
        $cp_details = bk_cpanel_details($cp_res, bk_monitor_details($monitor), time());
        if ($cp_res !== null && $cp_res['status'] === 'up') {
            // Into vps_metrics for chart history.
            $stored = bk_cpanel_metrics_insert($pdo, (int)$id, $cp_res);
            if ($web_down) {
                $check_result['error'] = ($check_result['error'] ?? 'Web nedostupný')
                    . ' | Server samotný běží (cPanel exporter odpovídá) - problém je pravděpodobně v HTTP vrstvě/CDN, ne ve stroji.';
            }
        } elseif ($web_down) {
            // An exporter silent together with its website is the same outage.
            unset($cp_details['cpanel_stats_error']);
        }
    }

    $new_status = $check_result['status'];
    // The value monitor_logs gets: whole ms, at least 1 when something was
    // measured, NULL when not (bk_response_ms).
    $response_time = bk_response_ms($check_result['response_time']);
    $error_msg = $check_result['error'];
    $details = null;
    
    // BACKUP FALLBACK: a game server the hosting cannot reach directly (an
    // outbound firewall) still counts as up when fresh data from the agent on
    // the same machine shows it listening or running. The rules live in
    // bk_agent_backup_says_up(): never for web, only a report a few minutes
    // old, and only the service's own port or process.
    if ($new_status === 'down') {
        $details_decoded = bk_monitor_details($monitor);

        if (bk_agent_backup_says_up((string)$type, $details_decoded, $monitor, time())) {
            $new_status = 'up';
            // The check's own error, not a guessed cause: a TS3 that connected
            // and sent no ServerQuery greeting failed after the connection.
            $error_msg = 'Kontrola selhala (' . mb_strimwidth((string)($check_result['error'] ?? 'bez důvodu'), 0, 160, '…', 'UTF-8')
                . '), službu ale potvrdil agent na stejném stroji';
            // Only what the fallback adds - the rest of last_details is merged
            // in below from a fresh read, not from this copy.
            $fallback_details = [
                'api_fallback' => true,
                'last_error' => $check_result['error'],
            ];
            // Who is there now nobody knows, unless the agent asked. The counts
            // of the last good check stood on the page as the present ones for as
            // long as only the agent vouched for the game.
            $fallback_details += match ($type) {
                'minecraft' => ['players_online' => null, 'players_list' => [], 'tps_1m' => null, 'tps_5m' => null, 'tps_15m' => null, 'tps_error' => null],
                'teamspeak' => ['clients_online' => null],
                default => [],
            };
            if ($type === 'teamspeak' && isset($details_decoded['ts3_clients_online'])) {
                $fallback_details['clients_online'] = $details_decoded['ts3_clients_online'];
                $fallback_details['clients_max'] = $details_decoded['ts3_clients_max'] ?? null;
                $fallback_details['name'] = !empty($details_decoded['ts3_name']) ? $details_decoded['ts3_name'] : ($monitor['name'] ?: 'TeamSpeak Server');
            }
            $details = json_encode($fallback_details, JSON_UNESCAPED_UNICODE);
        } elseif ($agent_quiet_since !== null) {
            // The outage may be the whole machine's. The word about the agent
            // alone would come an hour later, or be held above. A tip about
            // the settings of the service (check_teamspeak) leads astray here.
            $error_msg = explode('. Tip: ', (string)$error_msg)[0]
                . ' | Mlčí i agent na stejném stroji, naposledy se ozval ' . date('d.m.Y H:i', $agent_quiet_since) . '.';
        }
    }
    
    // Build the type-specific detail info
    if ($details === null && $new_status === 'up') {
        if ($type === 'minecraft') {
            $details = json_encode([
                // Nezjisteny pocet hracu neni nula (stejne jako u Discordu).
                'players_online' => $check_result['players_online'] ?? null,
                'players_max' => $check_result['players_max'] ?? null,
                'version' => $check_result['version'] ?? '',
                'players_list' => $check_result['players_list'] ?? [],
                'motd' => $check_result['motd'] ?? '',
                'tps_1m' => $check_result['tps_1m'] ?? null,
                'tps_5m' => $check_result['tps_5m'] ?? null,
                'tps_15m' => $check_result['tps_15m'] ?? null,
                'tps_error' => $check_result['tps_error'] ?? null,
                'api_fallback' => false
            ], JSON_UNESCAPED_UNICODE);

            // Pocet hracu se dosud ukladal jen jako aktualni snimek, takze
            // Minecraft nemel graf navstevnosti - stejny problem jako mel
            // Discord. Uklada se do sloupce pro "lidi online".
            //
            // The load of the machine goes with it when an agent reports into
            // this monitor, as it does for TeamSpeak below: the lists read the
            // newest row, and the load came and went with who wrote it.
            if (isset($check_result['players_online'])) {
                [$mc_cpu, $mc_ram, $mc_hdd] = bk_ts3_host_metrics(bk_monitor_details($monitor), time());
                $stored = bk_cron_metrics_row($pdo, (int)$id, [
                    'cpu_usage' => $mc_cpu, 'ram_usage' => $mc_ram, 'hdd_usage' => $mc_hdd,
                    'ts_clients_online' => (int)$check_result['players_online'],
                    'ts_clients_max' => isset($check_result['players_max']) ? (int)$check_result['players_max'] : null,
                ]);
            }
        } elseif ($type === 'teamspeak') {
            $details = json_encode([
                // An undetermined player count is not zero - an empty server and
                // a failed query are two different things.
                'clients_online' => $check_result['clients_online'] ?? null,
                'clients_max' => $check_result['clients_max'] ?? null,
                // Nezjistene jmeno serveru zustava null - UI pak ukaze nazev monitoru,
                // misto aby tvrdilo genericke "TeamSpeak Server".
                'name' => $check_result['name'] ?? null,
                'version' => $check_result['version'] ?? '',
                'checked_ip' => $check_result['checked_ip'] ?? '',
                'ip_version' => $check_result['ip_version'] ?? 'IPv4',
                'api_fallback' => false
            ], JSON_UNESCAPED_UNICODE);

            $ts3_agent_details = bk_monitor_details($monitor);
            // Cron has no session and reads every monitor.
            bk_enrich_monitor_details($pdo, $monitor, $ts3_agent_details, true);
            [$ts3_host_cpu, $ts3_host_ram, $ts3_host_hdd, $ts3_process_cpu, $ts3_process_ram] =
                bk_ts3_host_metrics(is_array($ts3_agent_details) ? $ts3_agent_details : [], time());
            $stored = bk_cron_metrics_row($pdo, (int)$id, [
                'cpu_usage' => $ts3_host_cpu, 'ram_usage' => $ts3_host_ram, 'hdd_usage' => $ts3_host_hdd,
                'ts_clients_online' => $check_result['clients_online'] ?? null, 'ts_clients_max' => $check_result['clients_max'] ?? null,
                'ts_process_cpu' => $ts3_process_cpu, 'ts_process_ram' => $ts3_process_ram,
            ]);
        } elseif ($type === 'discord') {
            $details = json_encode([
                // An unknown online count is NOT zero - a failed query and an
                // empty server are two different things.
                'presence_count' => $check_result['presence_count'] ?? null,
                'name' => $check_result['name'] ?? null,
                'instant_invite' => $check_result['instant_invite'] ?? null,
                'voice_channels' => $check_result['voice_channels'] ?? [],
                'members' => $check_result['members'] ?? [],
                'members_by_status' => $check_result['members_by_status'] ?? null,
                'members_listed' => $check_result['members_listed'] ?? null,
                'api_fallback' => false
            ], JSON_UNESCAPED_UNICODE);

            // The online count used to be stored only as a snapshot in details,
            // so Discord had no chart except latency - data was collected every
            // minute and thrown away. It goes into the same column TeamSpeak
            // uses (how many people are online).
            if (isset($check_result['presence_count'])) {
                $stored = bk_cron_metrics_row($pdo, (int)$id, ['ts_clients_online' => (int)$check_result['presence_count']]);
            }
        } elseif ($type === 'web') {
            $details_arr = [
                'has_ipv4' => $check_result['has_ipv4'] ?? false,
                'has_ipv6' => $check_result['has_ipv6'] ?? false,
                'primary_ip' => $check_result['primary_ip'] ?? '',
                'scheme' => $check_result['scheme'] ?? 'HTTP',
                'http_version' => $check_result['http_version'] ?? 'HTTP/1.1',
                'api_fallback' => false
            ];

            // Read the previous warnings from the monitor's last stored
            // details, not from $details_arr (which is rebuilt fresh every run
            // and would otherwise always read 0, spamming this alert hourly).
            // $details_decoded is only populated on the down-path above, so
            // decode last_details fresh here rather than relying on it.
            $prev_details = bk_monitor_details($monitor);

            // The cert details live in check_stages.tls.cert (built by check_http()),
            // not at the top level of $check_result - reading ssl_days_remaining
            // directly here never matched anything, so this block never ran.
            $ssl_cert_info = $check_result['check_stages']['tls']['cert'] ?? null;
            // Without cURL the check has no stages and knows nothing of a certificate.
            if (isset($check_result['check_stages'])) {
                $tls = $check_result['check_stages']['tls'] ?? null;
                $cert = bk_cert_notice($tls, $prev_details, time());
                $details_arr = array_merge($details_arr, $cert['details']);
                if ($tls === null) {
                    // The page has gone over to plain http, and with it whatever its certificate said.
                    $details_arr += ['ssl_days_remaining' => null, 'ssl_issuer' => null, 'ssl_valid_to' => null];
                }
                if ($cert['tell']) {
                    $cert_words = sprintf(t('cert_' . $cert['details']['cert_state']), (string)$cert['details']['cert_host']);
                    $notify($pdo, $monitor, 'ssl_invalid', "{$name}: {$cert_words} " . t('cert_switch_hint'));
                    log_monitor_event($pdo, $id, $name, $type, 'ssl_warning', $cert_words);
                }
            }
            if (is_array($ssl_cert_info) && isset($ssl_cert_info['days_remaining'])) {
                $days = (int)$ssl_cert_info['days_remaining'];
                $details_arr['ssl_days_remaining'] = $days;
                $details_arr['ssl_issuer'] = $ssl_cert_info['issuer'] ?? null;
                $details_arr['ssl_valid_to'] = $ssl_cert_info['valid_to'] ?? null;
                $last_ssl_warn = (int)($prev_details['last_ssl_warn'] ?? 0);
                // The threshold is the ssl_alert_days setting (it used to be a
                // hardcoded 14 here, so a 30-day setting did nothing).
                $ssl_threshold = (int)get_setting('ssl_alert_days', '14');
                if (bk_ssl_alert_due($days, $ssl_threshold, $last_ssl_warn, time())) {
                    $details_arr['last_ssl_warn'] = time();
                    $ends = $days > 0 ? "brzy vyprší, zbývá dní: {$days}" : 'vyprší do 24 hodin';
                    $notify($pdo, $monitor, 'ssl_expiring', "SSL certifikát pro '{$name}' {$ends}.");
                    log_monitor_event($pdo, $id, $name, $type, 'ssl_warning', "SSL certifikát {$ends}");
                } elseif ($last_ssl_warn > 0) {
                    $details_arr['last_ssl_warn'] = $last_ssl_warn;
                }
            }

            $details = json_encode($details_arr + $cp_details, JSON_UNESCAPED_UNICODE);
        }
    } elseif ($details === null && $cp_details !== []) {
        // A website that is down keeps the rest from when it was last up.
        $details = json_encode($cp_details, JSON_UNESCAPED_UNICODE);
    }
    
    // The check above can take seconds (timeouts, the retry, the cPanel probe)
    // and an agent report may have landed meanwhile: merge into what is stored now.
    $stmt_fresh_details->execute([$id]);
    $fresh_details = $stmt_fresh_details->fetchColumn();
    if ($fresh_details !== false) {
        $monitor['last_details'] = $fresh_details;
    }

    // Merge old details (e.g. from the VPS agent) with the fresh active-check ones
    if ($details !== null) {
        $old_details = bk_monitor_details($monitor);
        $new_details_arr = json_decode($details, true);
        if (is_array($new_details_arr)) {
            $merged_details_arr = array_merge($old_details, $new_details_arr);
            // Deployment version stamp in details - diagnoses WHICH cron.php
            // file actually runs. The FTP deploy compares only against its own
            // state file, so a manually replaced file on the server (or a cron
            // job pointing at an old copy outside public_html/status/) is
            // invisible from git except through this trace in the data.
            @include_once __DIR__ . '/version.php';
            $merged_details_arr['cron_version'] = defined('APP_VERSION_HASH') ? APP_VERSION_HASH : 'dev';
            if ($stored !== null) {
                $merged_details_arr['metrics_lost_at'] = $stored ? null : time();
            }
            $details = json_encode($merged_details_arr, JSON_UNESCAPED_UNICODE);
        }
    } else {
        $details = $monitor['last_details'];
    }
    
    // Write the result into the log history
    $loc = bk_check_location($pdo);
    // check_stages (DNS/TCP/TLS/HTTP/body breakdown for 'web', ServerQuery/service/
    // ports/license for 'teamspeak') exists only for these two types - for the
    // rest it is always null, no behaviour change for them.
    $check_stages_json = (in_array($type, ['web', 'teamspeak'], true) && isset($check_result['check_stages']))
        ? json_encode($check_result['check_stages'], JSON_UNESCAPED_UNICODE)
        : null;
    $state = bk_apply_check_result($pdo, $monitor, $new_status, $response_time, $error_msg, 'cron',
        ['checked_from' => $loc, 'check_stages' => $check_stages_json, 'details' => $details, 'confirm' => true]);
    if ($state['unconfirmed'] !== null) {
        echo "výpadek nepotvrzen ({$state['unconfirmed'][0]}/{$state['unconfirmed'][1]})... ";
    }
    if ($state['unconfirmed_recovery'] !== null) {
        echo "obnovení nepotvrzeno ({$state['unconfirmed_recovery'][0]}/{$state['unconfirmed_recovery'][1]})... ";
    }
    $new_status = $state['status'];
    $rt_text = $response_time === null ? 'neměřeno' : "{$response_time}ms";
    foreach ($state['notify'] as [$n_status, $n_message]) {
        $notify($pdo, $monitor, $n_status, $n_message);
    }
    if ($state['notify'] !== []) {
        echo "ZMĚNA STAVU -> " . strtoupper($new_status) . " (Odezva: {$rt_text})\n";
    } elseif ($state['changed']) {
        // Up after a planned window or after 'unknown', with no incident open.
        echo "ZMĚNA STAVU -> " . strtoupper($new_status) . " (bez notifikace, Odezva: {$rt_text})\n";
    } else {
        echo strtoupper($new_status) . " (Odezva: {$rt_text})\n";
    }

    // --- Persistently degraded latency -----------------------------------
    //
    // Runs after the log write so the just-finished check falls into the window.
    // Evaluated only for running services - for those that are down, a
    // "slow response" is nonsense and the outage alert already went out.
    if ($new_status === 'up') {
        $lat_details = json_decode($details ?: '{}', true);
        if (!is_array($lat_details)) {
            $lat_details = [];
        }
        $lat = bk_latency_notice($pdo, $monitor, !empty($lat_details['latency_alert_sent']));

        if ($lat !== null) {
            if ($lat['status'] !== null) {
                $notify($pdo, $monitor, $lat['status'], $lat['message']);
            }

            bk_cron_details_put($pdo, (int)$id, ['latency_alert_sent' => $lat['sent']]);
            echo '  ODEZVA -> ' . ($lat['status'] === null ? "BEZ LIMITU\n" : ($lat['sent'] ? 'DEGRADED' : 'RECOVERED') . " ({$lat['avg_ms']} ms)\n");
        }
    }
}

/**
 * Puts keys of cron's own into last_details as they are now. Asking a server or
 * sending an alert (SMS and WhatsApp gateways) takes seconds, and a report of
 * the agent that lands meanwhile stores its own latches in the same column, so
 * the copy from before must not be written back.
 *
 * @param array<string, mixed> $keys
 */
function bk_cron_details_put(PDO $pdo, int $id, array $keys): void {
    $stmt = $pdo->prepare('SELECT last_details FROM monitors WHERE id = ?');
    $stmt->execute([$id]);
    $fresh = bk_monitor_details(['last_details' => $stmt->fetchColumn() ?: null]);
    $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = ?')->execute([json_encode($keys + $fresh, JSON_UNESCAPED_UNICODE), $id]);
}

/**
 * One row of measured values in vps_metrics. One that cannot be stored must not
 * take the check with it: a server that went down or came back would keep its
 * old state. Returns whether it was stored, the page says that the charts miss it.
 *
 * @param array<string, int|float|null> $values by the column
 */
function bk_cron_metrics_row(PDO $pdo, int $monitor_id, array $values): bool {
    try {
        $pdo->prepare('INSERT INTO vps_metrics (monitor_id, ' . implode(', ', array_keys($values)) . ') VALUES (?' . str_repeat(', ?', count($values)) . ')')
            ->execute([$monitor_id, ...array_values($values)]);
        return true;
    } catch (Throwable $e) {
        error_log("[cron] Naměřené hodnoty monitoru {$monitor_id} se neuložily: " . $e->getMessage());
        return false;
    }
}

/**
 * The active check of one monitor from the hosting, by its type; null for a
 * type that has none. $attempt 2 is the immediate retry after a failure, two
 * seconds after the first.
 */
function bk_cron_active_check(array $monitor, int $attempt = 1): ?array {
    $target = $monitor['target'];
    $port = $monitor['port'];
    $timeout = $monitor['timeout'] ?: 5;
    if ($attempt > 1) {
        sleep(2);
    }
    switch ($monitor['type']) {
        case 'web':
            return check_http($target, $timeout, $monitor['body_keyword'] ?? null, (int)($monitor['cert_check'] ?? 1) === 1, $monitor['body_forbidden'] ?? null);
        case 'port':
            return check_socket($target, $port ?: 80, $timeout);
        case 'minecraft':
            return check_minecraft(
                $target,
                $port ?: 25565,
                $timeout,
                $monitor['rcon_port'] ?? null,
                $monitor['rcon_password'] ?? null
            );
        case 'teamspeak':
            return check_teamspeak(
                $target,
                $port ?: 10011,
                $timeout,
                $monitor['sq_username'] ?? null,
                $monitor['sq_password'] ?? null,
                $monitor['ts3_filetransfer_port'] ?? null
            );
        case 'discord':
            return check_discord($target, $timeout);
    }
    return null;
}

/**
 * Why the hosting cannot reach a service, null when it can. One attempt: the
 * agent on the machine sees the service run, so a failed check means that the
 * way to it is closed, not that it is down.
 *
 * @param array<string, mixed> $monitor type, target, port and timeout
 * @param ?callable(array<string, mixed>): ?array<string, mixed> $check
 */
function bk_hosting_cannot_reach(array $monitor, ?callable $check = null): ?string {
    $result = ($check ?? 'bk_cron_active_check')($monitor);
    return $result !== null && $result['status'] === 'down' ? (string)($result['error'] ?? 'Bez odpovědi.') : null;
}

/**
 * The cPanel exporter's figures as a web monitor's details keep them under
 * cpanel_stats, read from its cpanel_stats_url.
 */
function bk_cpanel_stats_details(array $res): array {
    return [
        'disk' => $res['disk'] ?? null,
        'memory' => $res['memory'] ?? null,
        'processes' => $res['processes'] ?? null,
        'database' => $res['database'] ?? null,
        'bandwidth' => $res['bandwidth'] ?? null,
        'postgresql' => $res['postgresql'] ?? null,
        'cpu' => $res['cpu'] ?? null,
    ];
}

/**
 * What a website's details keep of its cPanel exporter after one question to
 * it. $res is what check_cpanel() said, null = the monitor has no address of one.
 *
 * Without an address nothing is kept: the app went on saying that the
 * collection fails, with nothing left to repair. A refusal used to skip the
 * write silently - data vanished without a trace (exactly how collection died
 * on 21 Jul, when a deploy overwrote the hand-edited STATS_KEY). It keeps its
 * reason, the start of the trouble across the runs and how to fix THIS
 * particular failure. The figures before it stay for as long as those of a
 * silent machine (bk_agent_figures_max_age), not for good as the present ones.
 *
 * @param ?array<string, mixed> $res
 * @param array<string, mixed> $old the stored last_details
 * @return array<string, mixed>
 */
function bk_cpanel_details(?array $res, array $old, int $now): array {
    if ($res === null) {
        return array_map(static fn (): mixed => null,
            array_intersect_key($old, ['cpanel_stats' => 0, 'cpanel_stats_at' => 0, 'cpanel_stats_error' => 0]));
    }
    if ($res['status'] === 'up') {
        return ['cpanel_stats' => bk_cpanel_stats_details($res), 'cpanel_stats_at' => $now, 'cpanel_stats_error' => null];
    }
    $out = ['cpanel_stats_error' => [
        'error' => $res['error'] ?? 'Neznámá chyba',
        'hint' => match ($res['http_code'] ?? null) {
            404 => t('cpanel_hint_404'),
            403 => t('cpanel_hint_403'),
            0 => t('cpanel_hint_conn'),
            200 => t('cpanel_hint_json'),
            default => null,
        },
        'since' => $old['cpanel_stats_error']['since'] ?? date('c', $now),
    ]];
    $at = $old['cpanel_stats_at'] ?? null;
    return $at !== null && $now - (int)$at <= bk_agent_figures_max_age() ? $out : $out + ['cpanel_stats' => null];
}

/**
 * One vps_metrics row from the cPanel exporter's answer. A missing metric is
 * stored as NULL, not 0.0 - zero is a real value and an invented zero would
 * read as "the server is slacking" in charts (StatsBar without CloudLinux
 * returns no cpuusage at all).
 *
 * Neither is a figure of the whole server: without CloudLinux or UAPI the
 * exporter falls back to the shared machine's load, RAM or filesystem, and
 * a "CPU 310 %" of everybody's sites read as this website's. Those stay in
 * the details, labelled "celý server", and stay out of the history.
 */
function bk_cpanel_metrics_insert(PDO $pdo, int $monitor_id, array $res): bool {
    $own = fn (string $key): ?float => isset($res[$key]['percent'])
        && !in_array($res[$key]['source'] ?? null, ['loadavg', 'meminfo', 'filesystem'], true)
        ? floatval($res[$key]['percent']) : null;
    return bk_cron_metrics_row($pdo, $monitor_id, ['cpu_usage' => $own('cpu'), 'ram_usage' => $own('memory'), 'hdd_usage' => $own('disk')]);
}
