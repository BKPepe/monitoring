<?php
/**
 * Cron script running the periodic checks of monitored services, once a minute.
 * Invocation: `php -q cron.php`, or a call of
 * https://YOUR-DOMAIN/status/cron.php?key=... for a hosting that calls an
 * address (the key is cron_key of the settings).
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/cron_check.php';
require_once __DIR__ . '/hosting_panel.php';
require_once __DIR__ . '/service_restart.php';
require_once __DIR__ . '/domains.php';
require_once __DIR__ . '/update_notice.php';

// Runs only from the CLI or with the correct security key in the URL. A
// hosting's cron may use the PHP of its web server (php-cgi), which has neither
// a host nor a caller then. A web request without a Host header is no command
// line: HTTP/1.0 may leave it out, but the caller always has an address.
$is_cli = php_sapi_name() === 'cli' || (!isset($_SERVER['HTTP_HOST']) && !isset($_SERVER['REMOTE_ADDR']));
$cron_key = get_setting('cron_key', '');

if (!$is_cli && !empty($cron_key)) {
    // hash_equals: a plain !== stops at the first differing byte, and the time
    // of the answer tells how much of the key matched.
    if (!is_string($_GET['key'] ?? null) || !hash_equals((string)$cron_key, $_GET['key'])) {
        http_response_code(403);
        exit("Neoprávněný přístup ke cronu. Zadejte správný klíč '?key=...'");
    }
} elseif (!$is_cli) {
    $bk_cron_wait = bk_cron_open_wait((string)get_setting('last_cron_run', ''), (string)get_setting('last_cron_duration_ms', ''), time());
    if ($bk_cron_wait > 0) {
        exit("Poslední běh začal před chvílí, tento se přeskakuje. Další je možný za {$bk_cron_wait} s.\n");
    }
}

// A caller over HTTP may hang up long before the checks are done, a scheduler
// waits a few seconds at most. PHP then ended the run at its next line of
// output: monitors stayed unchecked and nobody was told. Its time limit goes up
// too, neither exists on the command line. A hosting may have either function
// disabled, and calling one that is would end every run.
if (!$is_cli) {
    if (function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
    if (function_exists('set_time_limit')) {
        set_time_limit(300);
    }
}

// One run at a time. A run that outlived its minute (a few failing monitors
// each cost a retry and a fallback) overlapped the next one, and both wrote
// the same logs and sent the same alerts. GET_LOCK, not a file: it needs no
// writable directory on the hosting and is released when the connection
// ends, a crashed run included. Lock names are global to the MySQL server,
// so the database's name keeps two installs on a shared server apart.
try {
    $bk_cron_locked = $pdo->query("SELECT GET_LOCK(LEFT(CONCAT('bk_cron:', DATABASE()), 64), 0)")->fetchColumn();
} catch (Throwable $e) {
    // Without the lock the run still goes: a skipped collection is worse
    // than a rare overlap.
    $bk_cron_locked = null;
    error_log('[cron] GET_LOCK failed, running without the lock: ' . $e->getMessage());
}
if ((string)$bk_cron_locked === '0') {
    // Logged: a run that hangs now holds every later one back (the watchdog
    // reports the stopped collection), and the log tells why.
    error_log('[cron] the previous run still holds the lock, this run is skipped');
    echo "Předchozí běh cronu ještě neskončil, tento se přeskakuje.\n";
    exit(0);
}

// The lines of a run name every monitor with its address, also what the public
// page hides, and a copy without a key answers whoever comes. So over HTTP the
// answer says only how the run ended, and the rest is thrown away.
if (!$is_cli) {
    ob_start(static fn (): string => '');
}

echo "Spouštím kontrolu monitorů... \n";

// Remember the run start for the write at the end (see `last_cron_run`).
$bk_cron_started = microtime(true);

// Before anybody is judged by a silence: for how long could nobody be heard?
// The first run after an outage of this hosting used to take every server,
// router and job down.
try {
    $bk_stood_still = bk_rhythm_mark($pdo, (int)$bk_cron_started);
    if ($bk_stood_still > 0) {
        echo 'Monitoring nemohl ' . bk_format_duration_secs($bk_stood_still) . " nikoho slyšet, tohle ticho se nikomu nepočítá.\n";
    }
} catch (Throwable $e) {
    error_log('[cron] Rytmus běhů se nepodařilo zapsat: ' . $e->getMessage());
}

// --- Schema self-test (once a day) --- catches missing columns before an agent hits the error
// Every table and column of schema.sql (bk_schema_missing), the same check
// as health.php: a missing vps_metrics column fails every agent report's
// metrics INSERT (ingest_dropped), and the hand-picked list kept here only
// ever named the first and the last column of each block.
$last_schema_check = get_setting('last_schema_check', '');
$bk_schema_day = $last_schema_check === '' || strtotime($last_schema_check) < strtotime('-24 hours');
if ($bk_schema_day) {
    try {
        $schema_missing = bk_schema_missing($pdo);
        if ($schema_missing === null) {
            $warn = 'SCHEMA CHECK: schema.sql cannot be read or creates no table, the schema was not checked.';
            error_log('[cron] ' . $warn);
            echo "VAROVÁNÍ: $warn\n";
        } elseif ($schema_missing['tables'] !== [] || $schema_missing['columns'] !== []) {
            $warn = 'SCHEMA DRIFT: the database lacks what schema.sql defines - tables: '
                . (implode(', ', $schema_missing['tables']) ?: 'none') . '. Columns: '
                . (implode(', ', $schema_missing['columns']) ?: 'none') . '.';
            error_log('[cron] ' . $warn);
            echo "VAROVÁNÍ: $warn\n";
        }
        // Database clock versus PHP clock.
        //
        // Several places compare a database-written time (NOW()) against a
        // PHP time (time()) - e.g. for agents that stopped reporting.
        // As long as both sides share a zone it works; once they drift apart
        // monitoring starts reporting outages that never happened and nobody
        // can tell why. Here it is only reported: changing the zone at runtime
        // would put a jump into already-stored data.
        $db_now = $pdo->query("SELECT NOW()")->fetchColumn();
        $skew = abs(strtotime((string)$db_now) - time());
        if ($skew > 120) {
            $warn_tz = sprintf(
                'ČAS: hodiny databáze a PHP se liší o %d s (DB: %s, PHP: %s). Vyhodnocení stáří dat na tom stojí.',
                $skew, $db_now, date('Y-m-d H:i:s')
            );
            error_log('[cron] ' . $warn_tz);
            echo "VAROVÁNÍ: $warn_tz\n";
        }

        $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('last_schema_check', NOW()) ON DUPLICATE KEY UPDATE key_value = NOW()")->execute();
    } catch (PDOException $e) {
        error_log('[cron] Schema check failed: ' . $e->getMessage());
    }
}

// Load all monitors
// Archived monitors are never checked and never alert. The one checked longest
// ago goes first: a hosting may end a run early, and in a fixed order the same
// monitors would be left out every time.
$stmt = $pdo->query("SELECT * FROM monitors WHERE archived_at IS NULL ORDER BY last_checked, id");
$monitors = $stmt->fetchAll();

$bk_cron_failed = bk_cron_check_all($pdo, $monitors);

// How many of the last 24 h of minute reports really arrived (G42). Hourly,
// one indexed COUNT per OpenWrt router (a server agent's cron has no minute
// cadence to hold it to, bk_reports_24h_applies): the banner must say that
// 142 of 1440 minutes are missing, and until now a partial loss was invisible
// (the agent goes quiet for a minute, the old check waits 3000 s of silence).
try {
    $bk_reports_counted = bk_update_reports_24h($pdo);
    if ($bk_reports_counted > 0) {
        echo "Hlášení agentů za 24 h: přepočítáno u {$bk_reports_counted} monitorů.\n";
    }
} catch (Throwable $e) {
    error_log('[cron] Přepočet hlášení za 24 h selhal: ' . $e->getMessage());
}

// Daily rollups must be recomputed BEFORE pruning - otherwise data deleted
// a moment later would never make it into the long-term history.
//
// The first pass walks the whole retained range (31 days) so history already
// in the DB is not thrown away. Afterwards the last 5 days suffice, or all the
// days cron did not run (bk_rollup_days). The flag lives in settings, not in
// db.php - the function is not loaded there yet (functions.php comes after it).
$backfill_done = get_setting('uptime_daily_backfilled', '');
// A day's average response counts only the checks from the hosting since v0.1.6.
// The days whose checks are all still here are counted once more: the trend of
// two weeks would otherwise compare one way of counting with the other.
$response_own = get_setting('uptime_daily_response_hosting', '') === '1';
$rollup_days = match (true) {
    $backfill_done !== '1' => 31,
    !$response_own => 29,
    default => bk_rollup_days((string)get_setting('last_cron_run', ''), time()),
};
$rolled = bk_rollup_daily_uptime($pdo, $rollup_days);

// Daily aggregation of agent metrics. Not every minute: it is 26 queries
// (one per metric) over the same window, so a half-hour interval is
// plenty.
try {
    $last_metrics_rollup = get_setting('last_metrics_rollup', '');
    $metrics_due = $last_metrics_rollup === '' || strtotime($last_metrics_rollup) < time() - 1800;
    if ($metrics_due) {
        // Its own flag, not the availability one. The uptime backfill ran long
        // ago, so $rollup_days is 5 - and the metric aggregation, which only
        // starts now, would process just the last five of the existing 30 days.
        // Retention would silently delete the rest before anyone aggregated it.
        $metrics_backfilled = get_setting('metrics_daily_backfilled', '');
        $again_days = bk_rollup_days((string)$last_metrics_rollup, time());
        $metric_days = $metrics_backfilled === '1' ? $again_days : 31;

        $metric_rows = bk_rollup_daily_metrics($pdo, $metric_days);
        // The counters have their days since v0.1.6. The first pass goes back
        // as far as whole days of readings are left.
        $metric_rows += bk_rollup_counter_days($pdo, get_setting('counter_days_backfilled', '') === '1' ? $again_days : 29);
        bk_setting_set($pdo, 'counter_days_backfilled', '1');

        if ($metrics_backfilled !== '1') {
            bk_setting_set($pdo, 'metrics_daily_backfilled', '1');
        }
        bk_setting_set($pdo, 'last_metrics_rollup', date('Y-m-d H:i:s'));
        echo "Denní agregace metrik: {$metric_rows} řádků.\n";
    }
} catch (Throwable $e) {
    error_log('[cron] Agregace metrik selhala: ' . $e->getMessage());
}
if ($rolled >= 0 && ($backfill_done !== '1' || !$response_own)) {
    try {
        bk_setting_set($pdo, 'uptime_daily_backfilled', '1');
        bk_setting_set($pdo, 'uptime_daily_response_hosting', '1');
    } catch (Throwable $e) {
        // Without the flag it is done again next time, which changes nothing.
    }
}
echo $rolled >= 0 ? "Denní souhrny dostupnosti: {$rolled} zápisů (okno {$rollup_days} dní).\n"
    : "Denní souhrny dostupnosti se nepřepočítaly (viz error_log).\n";

// The same days in time (W1-B1): what the percentage is computed from, now
// that a silent agent's blackout counts. Every ten minutes, not every run -
// it reads each log row of the window in PHP. The first run after the deploy
// refills every day whose logs are still complete (29 days) with the new
// definition. The 30th day back is already half pruned: recomputed, it would
// trade its full-day check counts for a fragment, so it keeps the counts.
try {
    $time_backfilled = get_setting('uptime_daily_time_backfilled', '') === '1';
    $last_time_rollup = get_setting('last_uptime_time_rollup', '');
    if (!$time_backfilled || $last_time_rollup === '' || strtotime($last_time_rollup) < time() - 600) {
        $time_days = $time_backfilled ? bk_rollup_days((string)$last_time_rollup, time()) : 29;
        $time_rows = bk_rollup_daily_uptime_time($pdo, $time_days);
        if ($time_rows >= 0) {
            bk_setting_set($pdo, 'last_uptime_time_rollup', date('Y-m-d H:i:s'));
            if (!$time_backfilled) {
                bk_setting_set($pdo, 'uptime_daily_time_backfilled', '1');
            }
            echo "Denní dostupnost v čase: {$time_rows} zápisů (okno {$time_days} dní).\n";
        } else {
            echo "Denní dostupnost v čase se nepřepočítala (viz error_log).\n";
        }
    }
} catch (Throwable $e) {
    error_log('[cron] Denní dostupnost v čase selhala: ' . $e->getMessage());
}

// Prune old logs to save DB space, and to keep nothing about people for longer
// than the privacy page says: it prints the same bk_personal_data_limits().
//
// Every part is on its own: a table that an upgrade could not make used to end
// the whole clean-up there, and what was behind it stayed for good.
$limits = bk_personal_data_limits();
$bk_prune = static function (string $what, callable $part): void {
    try {
        $part();
    } catch (Throwable $e) {
        error_log("[cron] Úklid ({$what}) selhal: " . $e->getMessage());
        echo "Chyba při čištění ({$what}): " . $e->getMessage() . "\n";
    }
};
$bk_prune('měření', function () use ($pdo, $limits): void {
    $pdo->prepare("DELETE FROM monitor_logs WHERE checked_at < DATE_SUB(NOW(), INTERVAL ? DAY)")->execute([$limits['measurement_days']]);
    $pdo->prepare("DELETE FROM vps_metrics WHERE checked_at < DATE_SUB(NOW(), INTERVAL ? DAY)")->execute([$limits['measurement_days']]);
});
$bk_prune('bezpečnostní záznamy', function () use ($pdo): void {
    $audit_deleted = bk_prune_audit_log($pdo);
    echo "Bezpečnostní záznamy: smazáno {$audit_deleted}.\n";
});
// Event timeline: a year. It was never pruned at all - every threshold,
// agent reconnect and remote action since the install, forever.
$bk_prune('události', function () use ($pdo, $limits): void {
    $pdo->prepare("DELETE FROM monitor_events WHERE occurred_at < DATE_SUB(NOW(), INTERVAL ? DAY)")->execute([$limits['event_days']]);
});
$bk_prune('pokusy o zapnutí', function () use ($pdo, $limits): void {
    $pdo->prepare("DELETE FROM hosting_starts WHERE requested_at < DATE_SUB(NOW(), INTERVAL ? DAY)")->execute([$limits['event_days']]);
});
// Nothing shows an announcement that has ended.
$bk_prune('oznámení', function () use ($pdo, $limits): void {
    $pdo->prepare("DELETE FROM announcements WHERE ends_at < DATE_SUB(NOW(), INTERVAL ? DAY)")->execute([$limits['event_days']]);
});

// --- Process history ------------------------------------------------------
//
// Retention is configurable because this table grows fastest of all
// (ten rows per monitor per minute). The default 30 days comes to roughly
// 1.7 million rows and 250 MB with four agents - measured, not estimated.
//
// Optional thinning keeps only peak samples after the configured days.
// Those carry kept_reason='peak', so "nothing really happened here" can
// be told apart from "we deleted this".
$bk_prune('procesy', function () use ($pdo): void {
    $proc = bk_prune_process_samples(
        $pdo,
        max(0, (int)get_setting('process_history_days', '30')),
        max(0, (int)get_setting('process_history_peak_after_days', '0')),
        (float)max(0, (int)get_setting('process_history_peak_pct', '50'))
    );
    if ($proc['disabled']) {
        echo "Historie procesů: vypnutá, smazáno {$proc['deleted']} řádků.\n";
    } else {
        echo "Historie procesů: smazáno {$proc['deleted']} po retenci, prořezáno {$proc['pruned']}"
            . " (ponecháno {$proc['marked']} špiček).\n";
    }
});

// --- Router health --------------------------------------------------------
//
// Disk history two years, recommendation state 90 days after the item
// last fired (mutes never), speed tests 400 days with the per-test
// diagnostics nulled after 90. Both are functions so the API suite can
// call them with boundary rows.
$bk_prune('zdraví routeru', function () use ($pdo): void {
    $health = bk_prune_router_health($pdo);
    echo "Zdraví routeru: smazáno {$health['disk_daily']} denních řádků disků, {$health['disks']} disků,"
        . " {$health['rec_state']} stavů doporučení.\n";
});
$bk_prune('měření WAN', function () use ($pdo): void {
    $wan = bk_prune_wan_data($pdo);
    echo "Měření WAN: smazáno {$wan['speedtests']} testů rychlosti, vymazána diagnostika u {$wan['diagnostics']}.\n";
});

$bk_prune('souhrny smazaných monitorů', function () use ($pdo): void {
    $days = bk_prune_deleted_monitors($pdo);
    echo "Denní souhrny smazaných monitorů: smazáno {$days} řádků.\n";
});

// --- Outgoing messages -----------------------------------------------------
//
// Half a year, moved out of the inline DELETE above: the log stopped being
// an alert history when send_email() started writing every kind of message
// into it, and "did that invitation ever arrive?" gets asked months later.
$bk_prune('odchozí zprávy', function () use ($pdo): void {
    $notif = bk_prune_notification_log($pdo);
    echo "Protokol odchozích zpráv: smazáno {$notif['deleted']} starých řádků.\n";
});

// --- Public subscribers ----------------------------------------------------
$bk_prune('odběratelé', function () use ($pdo): void {
    $subs = bk_prune_public_subscribers($pdo);
    echo "Veřejní odběratelé: vymazáno {$subs['ips']} IP adres, smazáno {$subs['unconfirmed']} nepotvrzených, "
        . "v protokolu zpráv zamaskováno {$subs['masked']} adres.\n";
});
echo "Vyčištění starých dat dokončeno.\n";

// Check and send the scheduled digests: weekly on Monday, monthly on the 1st (bk_digest_due()).
try {
    foreach (bk_digest_cron($pdo) as $line) {
        echo $line . "\n";
    }
} catch (Throwable $e) {
    echo "Chyba při automatickém odesílání digestů: " . $e->getMessage() . "\n";
}

// --- Daily reminder of what is still broken -------------------------------
//
// An alert fires on a CHANGE of state, so a monitor that went down on a
// Wednesday said nothing for the rest of the week - which is how a four-day
// outage stayed invisible. This is the recurring half: once a day, from the
// configured hour, and ONLY while something really is wrong.
//
// The date stamp is written before the first message and whichever way it
// ends, including "there was nothing to send". This cron runs every minute:
// without the stamp the healthy case would write a skipped row every minute,
// a refused channel would be retried until midnight and bury its own failure
// under hundreds of rows, and a run that the hosting ends while it sends would
// send the same first mails again a minute later. One decision a day - and the
// outgoing message log says how that decision ended.
try {
    if (get_setting('daily_reminder_enabled', '1') === '1'
        && bk_daily_reminder_due((string)get_setting('last_daily_reminder_sent', ''),
            (int)get_setting('daily_reminder_hour', '8'))) {
        $reminder = bk_send_daily_reminder($pdo,
            before: static fn () => bk_setting_set($pdo, 'last_daily_reminder_sent', date('Y-m-d')));
        if ($reminder['problems'] === 0) {
            echo "Denní připomínka: nic rozbitého, neodesílá se.\n";
        } elseif ($reminder['sent']) {
            echo "Denní připomínka odeslána: {$reminder['problems']} problémů,"
                . " {$reminder['emails']} e-mailů, {$reminder['channels']} dalších kanálů.\n";
        } else {
            echo "VAROVÁNÍ: denní připomínka ({$reminder['problems']} problémů) neodešla nikam"
                . " - důvod je v protokolu odchozích zpráv.\n";
        }
    }
} catch (Throwable $e) {
    // Never takes the run down with it: the reminder is a report about
    // monitoring, and monitoring itself has to keep running.
    error_log('[cron] Denní připomínka selhala: ' . $e->getMessage());
    echo "Chyba při odesílání denní připomínky: " . $e->getMessage() . "\n";
}

// --- Escalation of unacknowledged incidents -------------------------------
//
// The outage notification used to go out once and that was it. If nobody saw
// it, the outage kept running and monitoring considered its job done. This is
// the safety net: whatever nobody acknowledged in time is announced again, elsewhere.
try {
    $esc = bk_process_escalations($pdo);
    if ($esc['escalated'] > 0) {
        echo "Eskalováno nepřevzatých incidentů: {$esc['escalated']}\n";
    }
    if ($esc['skipped_no_channel'] > 0) {
        echo "VAROVÁNÍ: {$esc['skipped_no_channel']} incidentů čeká na eskalaci, ale kanál není nastavený.\n";
    }
    if ($esc['failed'] > 0) {
        echo "VAROVÁNÍ: eskalační webhook zprávu nepřijal (" . ($esc['error'] ?? 'bez důvodu') . "), příští běh to zkusí znovu.\n";
    }
    if ($esc['unknown'] > 0) {
        echo "VAROVÁNÍ: eskalační webhook po odeslání zprávy neodpověděl. Možná odešla, znovu se posílat nebude a ostatní incidenty počkají na příští běh (důvod je v protokolu odchozích zpráv).\n";
    }
} catch (Throwable $e) {
    error_log('[cron] Eskalace selhala: ' . $e->getMessage());
}

// --- Servers switched off at their hosting ---------------------------------
//
// A rented server that went off used to wait for somebody to open the
// provider's panel. Where the owner linked the device to it and allowed the
// automatic start, this asks the panel and switches the server on. It comes
// after the checks, which say whether anything of the server still answers.
try {
    foreach (bk_hosting_run($pdo, time()) as $line) {
        echo "Panel hostingu: {$line}.\n";
    }
} catch (Throwable $e) {
    error_log('[cron] Kontrola panelů hostingu selhala: ' . $e->getMessage());
    echo "Chyba při kontrole panelů hostingu: " . $e->getMessage() . "\n";
}

// --- Restarts of a service that the agent has not answered ----------------
try {
    $unanswered = bk_restart_unanswered($pdo, time());
    if ($unanswered > 0) {
        echo "Restarty služeb, na které agent neodpověděl: {$unanswered}\n";
    }
} catch (Throwable $e) {
    error_log('[cron] Kontrola restartů služeb selhala: ' . $e->getMessage());
}

// --- Self-check of the site's own public API -------------------------------
//
// On 27 Sep 2026 every PHP answer began with two stray bytes for an hour: /app
// could not read anything, and this cron, watching everything else, did not
// notice its own site. It now reads the public API over HTTP the way /app
// does, and tells the administrators when that fails and when it recovers.
// Stray output of config.php fails it too: it no longer reaches the API.
try {
    $sc = bk_self_check_run($pdo, bk_self_check_url((string)get_setting('site_url', '')), time(), bk_config_output());
    if ($sc['state'] === 'unconfigured') {
        echo "VAROVÁNÍ: kontrola vlastního API neběží, v nastavení chybí adresa webu (site_url).\n";
    } elseif ($sc['ran'] && $sc['state'] === 'failed') {
        echo "VAROVÁNÍ: veřejné API webu neodpovídá správně ({$sc['failures']}× za sebou): {$sc['reason']}\n";
    }
} catch (Throwable $e) {
    // Never takes the run down; the error log says why the check did not happen.
    error_log('[cron] Kontrola vlastního API selhala: ' . $e->getMessage());
    echo "Chyba při kontrole vlastního API: " . $e->getMessage() . "\n";
}

// --- Domains whose registration ends --------------------------------------
//
// A domain nobody renewed takes the site and its mail with it. Every check is
// fine until that day, so the administrators hear about it ahead of time.
try {
    bk_domains_ask($pdo, time());
    foreach (bk_domains_run($pdo, time()) as $name) {
        echo "Doména {$name}: správci dostali upozornění na konec registrace.\n";
    }
} catch (Throwable $e) {
    // Never takes the run down: the findings in /app list the domain as well.
    error_log('[cron] Kontrola domén selhala: ' . $e->getMessage());
}

// --- A newer release of the monitoring -------------------------------------
//
// A copy installed from the ZIP stays as it is until somebody uploads another
// one, and nobody looks at GitHub every day. That GitHub does not answer is no
// fault of this installation, so it is only written in Settings.
try {
    $bk_release = bk_release_running();
    bk_release_ask($pdo, $bk_release, time());
    $bk_newer = bk_release_tell($pdo, $bk_release, time());
    if ($bk_newer !== null) {
        echo "Nová verze monitoringu {$bk_newer}: správci dostali e-mail.\n";
    }
} catch (Throwable $e) {
    error_log('[cron] Kontrola nové verze selhala: ' . $e->getMessage());
}

// --- People who link their chat in Telegram --------------------------------
//
// The open profile asks every few seconds whether Start was pressed. Somebody
// who has closed it meanwhile is linked here. Nobody waiting, nothing asked.
try {
    bk_telegram_collect($pdo, time());
} catch (Throwable $e) {
    error_log('[cron] Propojení s Telegramem selhalo: ' . $e->getMessage());
}

// --- Alert channels that stopped working ----------------------------------
//
// WhatsApp refused 91 messages in a row in November 2026 and only /app said so.
// The administrators now hear about a broken channel through one that works.
try {
    $cn = bk_channel_notice_run($pdo, time());
    if ($cn['told'] !== []) {
        echo 'VAROVÁNÍ: kanál opakovaně selhává (' . implode(', ', $cn['told']) . "), správci to dostali jinou cestou.\n";
    }
    if ($cn['untold'] !== []) {
        echo 'VAROVÁNÍ: kanál opakovaně selhává (' . implode(', ', $cn['untold']) . ") a žádný jiný zprávu nepřijal.\n";
    }
} catch (Throwable $e) {
    // Never takes the run down: /app still shows the failing channel.
    error_log('[cron] Kontrola kanálů selhala: ' . $e->getMessage());
}

// --- The end of this run ---------------------------------------------------
//
// From here on the time without a run is counted. A run of many minutes is not
// a standstill, the reports came in all that time (bk_rhythm_mark).
try {
    bk_setting_set($pdo, 'collection_rhythm', (string)json_encode(['at' => time()] + bk_rhythm()));
} catch (Throwable $e) {
    error_log('[cron] Konec běhu se nepodařilo zapsat: ' . $e->getMessage());
}

// --- Stamp of this run ----------------------------------------------------
//
// Without this record there is no way to tell that data collection stopped.
// The app would keep showing the last known states and pretend all is calm -
// the worst possible way for monitoring to fail: silently and reliably.
//
// Written at the very end, so `last_cron_run` means "the run finished whole",
// not "the run started". An external watchdog (apps/worker) tracks it and
// speaks up when the value grows stale. A run that checked nothing leaves it
// alone (bk_cron_run_collected), so the watchdog speaks up then too.
if (!$is_cli) {
    ob_end_clean();
}
if (bk_cron_run_collected(count($monitors), count($bk_cron_failed))) {
    try {
        $bk_cron_duration_ms = (int)round((microtime(true) - $bk_cron_started) * 1000);
        bk_setting_set($pdo, 'last_cron_run', date('Y-m-d H:i:s'));
        bk_setting_set($pdo, 'last_cron_duration_ms', (string)$bk_cron_duration_ms);
        bk_setting_set($pdo, 'last_cron_monitors', (string)count($monitors));
    } catch (PDOException $e) {
        error_log('[cron] Zápis otisku běhu selhal: ' . $e->getMessage());
    }
} else {
    error_log('[cron] Žádný z ' . count($monitors) . ' monitorů se nepodařilo zkontrolovat, otisk běhu se nezapíše.');
    echo "CHYBA: žádný monitor se nepodařilo zkontrolovat.\n";
    // Whoever started the run hears it too: the job's exit code, or the web call's status.
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit(1);
}

// --- Indexes of the checks, once after an update ---------------------------
//
// The last thing of a run, behind its stamp: a big table takes a while.
if ($bk_schema_day || !$response_own) {
    try {
        if (bk_logs_index_source($pdo)) {
            error_log('[cron] monitor_logs: the covering indexes hold source as well now');
        }
    } catch (Throwable $e) {
        error_log('[cron] monitor_logs: source could not be added to the covering indexes: ' . $e->getMessage());
    }
}

echo "Kontrola dokončena.\n";
