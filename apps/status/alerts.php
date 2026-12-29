<?php
/**
 * What goes out when the state of a monitor changes: who hears about it, on
 * which channels and in what words. Alerts that come together wait for each
 * other in alert_queue and go out as one message.
 *
 * A file of its own so functions.php does not grow. bootstrap.php loads the
 * two together.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

/**
 * Every alert by its status: its sign, its words on the channels that speak
 * Czech only, and the key of its words in an e-mail, which speaks the reader's
 * language. A status that is missing here goes out as an outage. That is how a
 * slow answer and an expiring certificate once arrived.
 */
const BK_ALERT_STATUSES = [
    'down' => ['🔴', 'DOWN (Výpadek)', 'alert_status_down'],
    'up' => ['🟢', 'ONLINE (Zpět v provozu)', 'alert_status_up'],
    'maintenance' => ['⚠️', 'ÚDRŽBA (Plánovaná odstávka)', 'alert_status_maintenance'],
    'agent_offline' => ['🔴', 'VPS AGENT NEAKTIVNÍ', 'alert_status_agent_offline'],
    'agent_online' => ['🟢', 'VPS AGENT ZASE HLÁSÍ', 'alert_status_agent_online'],
    'vps_warning' => ['⚠️', 'VPS METRIKY - VAROVÁNÍ', 'alert_status_vps_warning'],
    // The service runs, just slowly, hence a warning and not an outage.
    'latency_degraded' => ['🐢', 'POMALÁ ODEZVA', 'alert_status_latency_degraded'],
    'latency_recovered' => ['🟢', 'ODEZVA ZPĚT V NORMÁLU', 'alert_status_latency_recovered'],
    'lte_backup_lost' => ['📵', 'LTE ZÁLOHA NEFUNKČNÍ', 'alert_status_lte_backup_lost'],
    'lte_backup_restored' => ['🟢', 'LTE ZÁLOHA OBNOVENA', 'alert_status_lte_backup_restored'],
    'wan_lost' => ['🔌', 'PRIMÁRNÍ PŘIPOJENÍ (WAN) VÝPADEK', 'alert_status_wan_lost'],
    'wan_restored' => ['🟢', 'PRIMÁRNÍ PŘIPOJENÍ (WAN) OBNOVENO', 'alert_status_wan_restored'],
    'storage_failing' => ['💽', 'DISK SELHÁVÁ', 'alert_status_storage_failing'],
    'storage_warning' => ['⚠️', 'VAROVÁNÍ ÚLOŽIŠTĚ', 'alert_status_storage_warning'],
    'storage_recovered' => ['🟢', 'ÚLOŽIŠTĚ V POŘÁDKU', 'alert_status_storage_recovered'],
    'wan_link_degraded' => ['⚠️', 'PORT WAN SPOJEN POMALEJI', 'alert_status_wan_link_degraded'],
    'wan_link_restored' => ['🟢', 'PORT WAN OPĚT NA PLNÉ RYCHLOSTI', 'alert_status_wan_link_restored'],
    'conntrack_full' => ['⚠️', 'TABULKA SPOJENÍ JE PLNÁ', 'alert_status_conntrack_full'],
    'firewall_disabled' => ['🛡️', 'PRAVIDLA FIREWALLU NEJSOU NAČTENÁ', 'alert_status_firewall_disabled'],
    'firewall_restored' => ['🟢', 'PRAVIDLA FIREWALLU OPĚT NAČTENÁ', 'alert_status_firewall_restored'],
    'dns_resolver_failed' => ['⚠️', 'DNS RESOLVER ROUTERU NEODPOVÍDÁ', 'alert_status_dns_resolver_failed'],
    'dns_resolver_restored' => ['🟢', 'DNS RESOLVER ROUTERU OPĚT ODPOVÍDÁ', 'alert_status_dns_resolver_restored'],
    'public_ipv4_lost' => ['⚠️', 'ROUTER BEZ VEŘEJNÉ IPv4', 'alert_status_public_ipv4_lost'],
    'public_ipv4_restored' => ['🟢', 'VEŘEJNÁ IPv4 ROUTERU ZPĚT', 'alert_status_public_ipv4_restored'],
    'wan_ipv6_lost' => ['⚠️', 'WAN BEZ VEŘEJNÉ IPv6', 'alert_status_wan_ipv6_lost'],
    'wan_ipv6_restored' => ['🟢', 'VEŘEJNÁ IPv6 NA WAN ZPĚT', 'alert_status_wan_ipv6_restored'],
    // What a machine says of itself (agent_alerts.php).
    'server_rebooted' => ['🔄', 'SERVER SE RESTARTOVAL', 'alert_status_server_rebooted'],
    'oom_kill' => ['⚠️', 'SERVERU DOŠLA PAMĚŤ', 'alert_status_oom_kill'],
    'ups_on_battery' => ['🔋', 'NAPÁJENÍ Z BATERIE', 'alert_status_ups_on_battery'],
    'ups_power_back' => ['🟢', 'NAPÁJENÍ ZE SÍTĚ ZPĚT', 'alert_status_ups_power_back'],
    'service_failed' => ['🔴', 'SLUŽBA SERVERU SPADLA', 'alert_status_service_failed'],
    'service_restored' => ['🟢', 'SLUŽBA SERVERU V POŘÁDKU', 'alert_status_service_restored'],
    // The same of a unit that nobody has named: a nightly job, say.
    'unit_failed' => ['⚠️', 'SLUŽBA SYSTEMD SELHALA', 'alert_status_unit_failed'],
    'unit_restored' => ['🟢', 'SLUŽBA SYSTEMD V POŘÁDKU', 'alert_status_unit_restored'],
    // A warning about the future, not an outage now.
    'ssl_expiring' => ['🔒', 'SSL CERTIFIKÁT BRZY VYPRŠÍ', 'alert_status_ssl_expiring'],
    // The page answers, but a browser stops in front of it.
    'ssl_invalid' => ['🔒', 'CERTIFIKÁT NEPROŠEL OVĚŘENÍM', 'alert_status_ssl_invalid'],
    // No state of a monitor, but the one message about all that the quiet hours held back.
    'quiet_hours' => ['🌙', 'BĚHEM TICHÝCH HODIN', 'alert_status_quiet_hours'],
];

/**
 * What waits for the end of the quiet hours: a warning, the end of one and a
 * planned maintenance. An outage and a return, also of an agent, a lost line, a
 * failing disk, a router without its firewall, a service from the agent's list
 * that has fallen over and a machine on its battery go out at once, and so does
 * every status that is missing here.
 */
const BK_ALERT_QUIET_STATUSES = ['maintenance', 'vps_warning', 'latency_degraded', 'latency_recovered', 'ssl_expiring',
    'ssl_invalid', 'storage_warning', 'storage_recovered', 'wan_link_degraded', 'wan_link_restored', 'conntrack_full', 'dns_resolver_failed',
    'dns_resolver_restored', 'public_ipv4_lost', 'public_ipv4_restored', 'wan_ipv6_lost', 'wan_ipv6_restored',
    'server_rebooted', 'oom_kill', 'unit_failed', 'unit_restored'];

/** How many times an alert is tried when an error ends the sending before it is done. */
const BK_ALERT_TRIES = 3;

/**
 * What an agent measures inside its machine: the limits of CPU, RAM and disk,
 * the state of a router's links, disks, firewall and resolver, and a server's
 * restart, memory, disks, power and services. One switch
 * in the settings turns all of them off (agent_notifications_enabled). By
 * default they go to administrators only (agent_notify_admin_only), and so do
 * agent_offline and agent_online, which the switch leaves alone: the timeout
 * of the agent turns them off.
 */
const BK_ALERT_AGENT_STATUSES = ['vps_warning', 'lte_backup_lost', 'lte_backup_restored', 'wan_lost', 'wan_restored',
    'storage_failing', 'storage_warning', 'storage_recovered', 'wan_link_degraded', 'wan_link_restored', 'conntrack_full',
    'firewall_disabled', 'firewall_restored', 'dns_resolver_failed', 'dns_resolver_restored',
    'public_ipv4_lost', 'public_ipv4_restored', 'wan_ipv6_lost', 'wan_ipv6_restored', 'server_rebooted', 'oom_kill',
    'ups_on_battery', 'ups_power_back', 'service_failed', 'service_restored', 'unit_failed', 'unit_restored'];

/**
 * Whether an alert says what an agent has measured. The status tells, except
 * for a slow response: a router's agent measures the line, everybody else's
 * response is that of a check.
 */
function bk_alert_from_agent(string $status, array $monitor): bool {
    return in_array($status, BK_ALERT_AGENT_STATUSES, true)
        || (($monitor['type'] ?? '') === 'openwrt' && in_array($status, ['latency_degraded', 'latency_recovered'], true));
}

/** An hour of the day as a setting holds it, null for anything else. */
function bk_setting_hour(string $value): ?int {
    return ctype_digit($value) && (int)$value <= 23 ? (int)$value : null;
}

/**
 * When the quiet hours end, or null when it is not their time. Switched on
 * with the same hour twice or with something that is no hour they are off: a
 * wrong setting must not keep alerts back.
 */
function bk_quiet_until(?int $now = null): ?int {
    $from = bk_setting_hour((string)get_setting('quiet_hours_from', '22'));
    $to = bk_setting_hour((string)get_setting('quiet_hours_to', '7'));
    if (get_setting('quiet_hours_enabled', '0') !== '1' || $from === null || $to === null || $from === $to) {
        return null;
    }
    $hour = (int)date('G', $now);
    if ($from < $to ? $hour < $from || $hour >= $to : $hour < $from && $hour >= $to) {
        return null;
    }
    $end = (int)strtotime(date('Y-m-d', $now) . " {$to}:00");
    return $hour < $to ? $end : (int)strtotime('+1 day', $end);
}

/**
 * Is it the time for a message that waits for the hour of the daily reminder
 * and for the end of the quiet hours? $last_sent is bk_daily_reminder_due()'s.
 *
 * With the reminder in the quiet hours it goes when they end. At 22, with quiet
 * hours from 22 to 7, the two never met and nothing went out on any day.
 */
function bk_daily_notice_due(string $last_sent, int $now): bool {
    $hour = bk_setting_hour((string)get_setting('daily_reminder_hour', '8')) ?? 8;
    $quiet = bk_quiet_until((int)strtotime(date('Y-m-d', $now) . " {$hour}:00"));
    return bk_quiet_until($now) === null
        && bk_daily_reminder_due($last_sent, $quiet === null ? $hour : (int)date('G', $quiet), $now);
}

/**
 * The state of a monitor has changed: opens or closes its incident and tells
 * everybody who is to hear about it.
 *
 * The alert waits for the others of the same run, bk_alert_flush() sends them.
 * With alert_grouping off, or when it cannot be queued, it goes out at once.
 * In quiet hours what can wait (BK_ALERT_QUIET_STATUSES) is held in the queue
 * until they end, whatever alert_grouping says.
 */
function trigger_notifications($pdo, $monitor, $new_status, $error_msg = '') {
    // An archived monitor is out of service for good: nobody is told anything about it.
    if (!empty($monitor['archived_at']) || ($pdo instanceof PDO && !empty($monitor['id']) && bk_monitor_is_archived($pdo, (int)$monitor['id']))) {
        return;
    }
    bk_incident_lifecycle($pdo, $monitor, $new_status, $error_msg);
    if (bk_alert_from_agent((string)$new_status, (array)$monitor) && get_setting('agent_notifications_enabled', '1') !== '1') {
        return;
    }
    $status = (string)$new_status;
    $reason = (string)$error_msg;
    $held = in_array($status, BK_ALERT_QUIET_STATUSES, true) && bk_quiet_until() !== null;
    if (!empty($monitor['id']) && ($held || get_setting('alert_grouping', '1') === '1')) {
        try {
            $pdo->prepare('INSERT INTO alert_queue (monitor_id, status, reason, occurred_at, held) VALUES (?, ?, ?, ?, ?)')
                ->execute([(int)$monitor['id'], $status, $reason, date('Y-m-d H:i:s'), (int)$held]);
            if (!$held) {
                $GLOBALS['bk_alerts_waiting'][(int)$pdo->lastInsertId()] = microtime(true);
            }
            return;
        } catch (Throwable $e) {
            error_log('[alerts] not queued, sent at once: ' . $e->getMessage());
        }
    }
    bk_alert_send($pdo, $status, [['monitor' => $monitor, 'status' => $status, 'reason' => $reason, 'time' => date('d.m.Y H:i:s')]]);
}

/**
 * Sends the alerts this process has queued, once the oldest has waited $after
 * seconds. Cron calls it between two monitors and after the last one, an
 * agent's report at its end.
 *
 * $adopt also takes what another process left behind: unclaimed for two
 * minutes, or claimed ten minutes ago and still there. That process has died,
 * and an alert that comes twice is better than one that never comes. And it
 * takes what was held once the quiet hours are over or switched off. That is
 * one message, after those of this run: they cannot wait for it.
 *
 * Never throws. The checks before it are done, and a message must not turn
 * them into a failed run.
 */
function bk_alert_flush(PDO $pdo, int $after = 0, bool $adopt = false): void {
    $own = $GLOBALS['bk_alerts_waiting'] ?? [];
    if ($own === [] ? !$adopt : microtime(true) - min($own) < $after) {
        return;
    }
    try {
        $batch = bin2hex(random_bytes(8));
        // One statement, so two processes never take the same row. How old a
        // row is says the clock of the database, which wrote both times.
        $held = bk_quiet_until() === null ? 'held = 1 OR' : 'held = 0 AND';
        $pdo->prepare('UPDATE alert_queue SET batch = ?, claimed_at = NOW()
            WHERE (batch IS NULL AND id IN (' . implode(',', [0, ...array_keys($own)]) . '))' . ($adopt ? "
               OR (batch IS NULL AND ({$held} created_at < NOW() - INTERVAL 2 MINUTE))
               OR claimed_at < NOW() - INTERVAL 10 MINUTE" : ''))->execute([$batch]);
        $GLOBALS['bk_alerts_waiting'] = [];
        $stmt = $pdo->prepare("
            SELECT q.id AS queue_id, IF(q.held = 1, 'quiet_hours', q.status) AS alert_status, q.status AS own_status, q.reason, q.occurred_at, q.tries,
                   m.archived_at, m.id, m.name, m.type, m.target, m.port, m.discord_webhook_url, m.slack_webhook_url, m.telegram_bot_token, m.telegram_chat_id
            FROM alert_queue q JOIN monitors m ON m.id = q.monitor_id
            WHERE q.batch = ? ORDER BY q.held, q.id");
        $stmt->execute([$batch]);
        $groups = bk_alert_groups($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        error_log('[alerts] the queue cannot be read: ' . $e->getMessage());
        return;
    }
    foreach ($groups as $group) {
        try {
            $rows = implode(',', array_column($group, 'queue_id'));
            // Archived since it was queued: nobody is told anything about it.
            $alerts = array_map(fn (array $row): array => ['monitor' => $row, 'status' => (string)$row['own_status'], 'reason' => (string)$row['reason'],
                'time' => date('d.m.Y H:i:s', (int)strtotime((string)$row['occurred_at']))],
                array_values(array_filter($group, fn (array $row): bool => $row['archived_at'] === null)));
            if ($alerts !== [] && (int)$group[0]['tries'] >= BK_ALERT_TRIES) {
                bk_alert_give_up($pdo, (string)$group[0]['alert_status'], $alerts);
            } elseif ($alerts !== []) {
                // Counted first: a message that ends the process must not be tried for ever.
                $pdo->exec("UPDATE alert_queue SET tries = tries + 1 WHERE id IN ({$rows})");
                bk_alert_send($pdo, (string)$group[0]['alert_status'], $alerts, $after === 0);
            }
            $pdo->exec("DELETE FROM alert_queue WHERE id IN ({$rows})");
        } catch (Throwable $e) {
            // The rows stay for the next try.
            error_log('[alerts] ' . get_class($e) . ': ' . $e->getMessage());
        }
    }
}

/**
 * What the quiet hours hold back, for the page of outgoing messages: how many
 * alerts, of which monitors and until when. Null when nothing waits.
 * `untilIso` is null once the hours are over or switched off, the next run of
 * cron sends it all then.
 *
 * @return ?array{count: int, untilIso: ?string, monitors: list<array{id: int, name: string}>}
 */
function bk_alerts_held(PDO $pdo): ?array {
    $rows = $pdo->query('SELECT m.id, m.name, COUNT(*) AS alerts FROM alert_queue q JOIN monitors m ON m.id = q.monitor_id
        WHERE q.held = 1 AND q.batch IS NULL AND m.archived_at IS NULL GROUP BY m.id, m.name ORDER BY m.name, m.id')->fetchAll(PDO::FETCH_ASSOC);
    $until = bk_quiet_until();
    return $rows === [] ? null : [
        'count' => (int)array_sum(array_column($rows, 'alerts')),
        'untilIso' => $until === null ? null : date('c', $until),
        'monitors' => array_map(fn (array $row): array => ['id' => (int)$row['id'], 'name' => (string)$row['name']], $rows),
    ];
}

/**
 * The queued alerts by status, in the order the states changed. A monitor that
 * has changed twice keeps its order, so nobody reads about its return before
 * its outage. What is out of tries does not hold up the rest.
 *
 * @param list<array<string, mixed>> $rows by queue_id, what the quiet hours held back last
 * @return list<list<array<string, mixed>>>
 */
function bk_alert_groups(array $rows): array {
    $groups = [];
    $latest = [];
    $kind = fn (array $row): array => [(string)$row['alert_status'], (int)$row['tries'] >= BK_ALERT_TRIES];
    foreach ($rows as $row) {
        $at = $latest[$row['id']] ?? 0;
        while (isset($groups[$at]) && $kind($groups[$at][0]) !== $kind($row)) {
            $at++;
        }
        $groups[$at][] = $row;
        $latest[$row['id']] = $at;
    }
    return $groups;
}

/**
 * Alerts that could not be sent in BK_ALERT_TRIES tries, each of them ended by
 * an error. The outgoing log says so: they are deleted from the queue.
 *
 * @param non-empty-list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}> $alerts
 */
function bk_alert_give_up(PDO $pdo, string $status, array $alerts): void {
    $status = bk_alert_message_status($status, $alerts);
    [$subject, $why] = bk_with_email_lang((string)get_setting('email_lang', 'cs'),
        fn (): array => [bk_alert_subject($status, $alerts), t('alert_gave_up')]);
    bk_log_notification($pdo, bk_alert_monitor_ids($alerts), $status, 'none', null, false, $why, 'alert', $subject, delivery: 'failed');
}

/** @param list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}> $alerts */
function bk_alert_monitor_ids(array $alerts): array {
    return array_values(array_unique(array_map(fn (array $alert): int => (int)($alert['monitor']['id'] ?? 0), $alerts)));
}

/**
 * Alerts of one status as messages for one receiver: a single message when
 * they are about more than one monitor. Two disks of one router stay two
 * messages, each with its own reason. What the quiet hours held back is a
 * single message in any case.
 *
 * @param list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}> $alerts
 * @return list<list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}>>
 */
function bk_alert_messages(string $status, array $alerts): array {
    return count($alerts) > 1 && ($status === 'quiet_hours' || count(bk_alert_monitor_ids($alerts)) > 1) ? [$alerts]
        : array_map(fn (array $alert): array => [$alert], $alerts);
}

/**
 * The status a message goes out as. What waited for the end of the quiet hours
 * alone reads as if nothing had held it.
 *
 * @param non-empty-list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}> $message
 */
function bk_alert_message_status(string $status, array $message): string {
    return count($message) === 1 ? $message[0]['status'] : $status;
}

/**
 * "Web 1, Web 2 (+3)": the names that fit into $room characters, the first one
 * in any case, and how many are left.
 *
 * @param array<int, string> $names by monitor
 */
function bk_alert_names(array $names, int $room): string {
    $list = (string)array_shift($names);
    while ($names !== [] && mb_strlen($list . ', ' . reset($names), 'UTF-8') <= $room) {
        $list .= ', ' . array_shift($names);
    }
    return $list . ($names === [] ? '' : ' (+' . count($names) . ')');
}

/**
 * The subject of an alert mail, in the language set when it is called.
 *
 * @param list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}> $alerts
 */
function bk_alert_subject(string $status, array $alerts): string {
    [$emoji, , $label] = BK_ALERT_STATUSES[$status] ?? BK_ALERT_STATUSES['down'];
    return "$emoji " . t($label) . ': ' . bk_alert_names(array_column(array_column($alerts, 'monitor'), 'name', 'id'), 60);
}

/**
 * An alert mail, in the language set when it is called: about one monitor,
 * about several that are in the same state, or about what the quiet hours held
 * back, where each alert has a state of its own.
 *
 * Everything is inline and in a real <table>, with no <style> block: Gmail,
 * Outlook and most webmails strip <style> and <head> on delivery, and the mail
 * would arrive unformatted. render_email_wrapper() (the digest) does the same.
 *
 * @param list<array{monitor: array<string, mixed>, status: string, reason: string, time: string, advice?: array<string, mixed>}> $alerts
 * @param array<int, string> $still_down names of other monitors that are down
 * @return array{0: string, 1: string} subject and HTML
 */
function bk_alert_email(string $status, array $alerts, array $still_down = []): array {
    $color = fn (string $status): string => ['good' => '#1ec773', 'warn' => '#f39c12', 'bad' => '#c1121f'][bk_alert_color_class($status)];
    $label = fn (string $status): string => htmlspecialchars(t((BK_ALERT_STATUSES[$status] ?? BK_ALERT_STATUSES['down'])[2]));
    $color_theme = $color($status);
    $font = "font-family: Arial, Helvetica, sans-serif;";
    $site_title = htmlspecialchars((string)get_setting('site_title', 'Blood Kings Status'));
    $many = count($alerts) > 1;
    $quiet = $status === 'quiet_hours';
    $line = fn (string $text): string => '
                                <p style="' . $font . '">' . htmlspecialchars($text) . '</p>';
    $content = $line($quiet ? sprintf(t('alert_quiet_intro'), count($alerts))
            : ($many ? sprintf(t('alert_group_intro'), count(bk_alert_monitor_ids($alerts))) : t('alert_email_intro')))
        . ($still_down === [] ? '' : $line(sprintf(t('alert_group_still_down'), bk_alert_names($still_down, 400))));
    // Gmail cuts a mail at about 100 kB, a box has one.
    foreach (array_slice($alerts, 0, 50) as $alert) {
        ['monitor' => $monitor, 'status' => $own, 'reason' => $reason, 'time' => $time] = $alert;
        // A return has no error to describe.
        $reason_label = t(bk_alert_color_class($own) === 'good' ? 'alert_email_label_note' : 'alert_email_label_error');
        $address = bk_monitor_address((string)$monitor['type'], (string)$monitor['target'], $monitor['port'] === null ? null : (int)$monitor['port']);
        $content .= '
                                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#12121a; margin:20px 0;">
                                    <tr>
                                        <td style="border-left:3px solid ' . $color($own) . '; padding:15px; ' . $font . '">
                                            <strong>' . htmlspecialchars(t('alert_email_label_name')) . '</strong> ' . htmlspecialchars($monitor['name']) . '<br>
                                            ' . ($quiet ? '<strong>' . htmlspecialchars(t('alert_email_label_status')) . '</strong> ' . $label($own) . '<br>
                                            ' : '') . '<strong>' . htmlspecialchars(t('alert_email_label_type')) . '</strong> ' . htmlspecialchars(strtoupper($monitor['type'])) . '<br>
                                            <strong>' . htmlspecialchars(t('alert_email_label_target')) . '</strong> ' . htmlspecialchars($address) . '<br>
                                            <strong>' . htmlspecialchars(t('alert_email_label_changed_at')) . '</strong> ' . $time . '<br>
                                            ' . (!empty($reason) ? '<strong>' . htmlspecialchars($reason_label) . '</strong> ' . htmlspecialchars($reason) . '<br>' : '')
                                            . (isset($alert['advice']) ? '<strong>' . htmlspecialchars(t('alert_email_label_advice')) . '</strong> ' . htmlspecialchars(bk_server_advice_line($alert['advice'])) . '<br>' : '') . '
                                        </td>
                                    </tr>
                                </table>';
    }
    $rest = array_column(array_column(array_slice($alerts, 50), 'monitor'), 'name', 'id');
    $content .= ($rest === [] ? '' : $line(sprintf(t('alert_group_more'), bk_alert_names($rest, 2000))))
        . $line(t($many ? 'alert_group_outro' : 'alert_email_outro'));
    $html = '
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>' . $site_title . '</title>
    </head>
    <body style="margin:0; padding:20px; background-color:#0f0f13; ' . $font . '">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
            <tr>
                <td align="center">
                    <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px; width:100%; background-color:#1a1a24; border-radius:8px; border-top:5px solid ' . $color_theme . '; overflow:hidden;">
                        <tr>
                            <td style="padding:25px; text-align:center; background-color:#12121a;">
                                <h1 style="margin:0; font-size:22px; color:#ffffff; ' . $font . '">' . $site_title . '</h1>
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:30px; line-height:1.6; color:#e1e1e6; font-size:14px; ' . $font . '">
                                <span style="display:inline-block; padding:6px 12px; border-radius:4px; font-weight:bold; color:#ffffff; background-color:' . $color_theme . '; margin-bottom:20px; text-transform:uppercase; ' . $font . '">' . $label($status) . '</span>' . $content . '
                            </td>
                        </tr>
                        <tr>
                            <td style="padding:15px 30px; text-align:center; font-size:12px; color:#888896; border-top:1px solid #22222f; background-color:#12121a; ' . $font . '">
                                ' . htmlspecialchars(t('alert_email_footer')) . '
                            </td>
                        </tr>
                    </table>
                </td>
            </tr>
        </table>
    </body>
    </html>';
    return [bk_alert_subject($status, $alerts), $html];
}

/**
 * The words of an alert on a channel that speaks Czech only.
 *
 * About several monitors: a line for each while it fits, then how many are
 * left. The message says what was seen, never what the monitors have in common.
 * What the quiet hours held back has a line for each alert, with its own time
 * and state.
 *
 * @param list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}> $alerts
 * @param array<int, string> $still_down names of other monitors that are down
 */
function bk_alert_text(string $channel, string $status, array $alerts, array $still_down = []): string {
    [$emoji, $status_text] = BK_ALERT_STATUSES[$status] ?? BK_ALERT_STATUSES['down'];
    ['monitor' => $monitor, 'reason' => $reason, 'time' => $time] = $alerts[0];
    if (count($alerts) === 1) {
        $name = (string)$monitor['name'];
        return match ($channel) {
            'discord' => bk_alert_discord_description($name, $status_text, $time, $reason),
            'slack' => "$emoji *Blood Kings Alert*:\n*Monitor:* " . bk_slack_text($name) . "\n*Status:* $status_text\n*Čas:* $time"
                . ($reason === '' ? '' : "\n*Detaily:* " . bk_slack_text($reason)),
            'telegram' => bk_alert_telegram_text($emoji, $name, $status_text, $time, $reason),
            'sms', 'whatsapp' => bk_alert_sms_body($status, $emoji, $name, $status_text, $time, $reason),
            default => rtrim("$emoji Monitor $name je $status_text. $reason"),
        };
    }
    $names = array_column(array_column($alerts, 'monitor'), 'name', 'id');
    $quiet = $status === 'quiet_hours';
    if ($channel === 'sms') {
        return "$emoji $status_text: " . bk_alert_names($names, 120) . '. ' . ($quiet ? 'Upozornění: ' . count($alerts) : "Čas: $time") . '.'
            . ($still_down === [] ? '' : ' Dál nejde: ' . bk_alert_names($still_down, 60) . '.');
    }
    // How many characters the channel takes with some to spare, its bold, its
    // escapes and its first line.
    [$room, $bold, $escape, $text] = match ($channel) {
        'discord' => [3500, '**', fn (string $raw): string => $raw, "**Status:** $status_text"],
        'slack' => [3500, '*', bk_slack_text(...), "$emoji *Blood Kings Alert*:\n*Status:* " . $status_text],
        'telegram' => [3500, '*', bk_telegram_md(...), "$emoji *Blood Kings Alert*:\n*Status:* " . bk_telegram_md($status_text)],
        default => [900, '', fn (string $raw): string => $raw, "$emoji $status_text"],
    };
    $text .= "\n{$bold}Monitory:{$bold} " . count($names) . ($quiet ? "\n{$bold}Upozornění:{$bold} " . count($alerts) : '')
        . "\n{$bold}Čas:{$bold} " . ($quiet ? implode(' až ', array_unique([substr($time, 0, 16), substr($alerts[count($alerts) - 1]['time'], 0, 16)])) : $time);
    if ($still_down !== []) {
        $text .= "\n{$bold}Dál nejde:{$bold} " . $escape(bk_alert_names($still_down, 120));
    }
    $used = mb_strlen($text, 'UTF-8');
    foreach ($alerts as $i => ['monitor' => $monitor, 'status' => $own, 'reason' => $reason, 'time' => $time]) {
        // Cut before it is escaped, and always a whole line: half an escape or
        // an open bold makes Telegram refuse the message.
        $reason = $reason === '' ? '' : ' ' . mb_strimwidth($reason, 0, intdiv($room, 10), '…', 'UTF-8');
        $sign = '•';
        if ($quiet) {
            $sign = BK_ALERT_STATUSES[$own][0] . ' ' . substr($time, 11, 5);
            $reason = ' ' . BK_ALERT_STATUSES[$own][1] . ($reason === '' ? '' : ".$reason");
        }
        $used += mb_strlen("\n$sign {$monitor['name']}:$reason", 'UTF-8');
        if ($used > $room) {
            $text .= "\n… a ještě " . (count($alerts) - $i);
            break;
        }
        $text .= "\n$sign $bold" . $escape((string)$monitor['name']) . ($reason === '' ? '' : ':') . $bold . $escape($reason);
    }
    return $text;
}

/**
 * An alert for the chat of one person, as plain text in the language set when
 * it is called. The first line is the subject of the e-mail, because a locked
 * phone shows little more. The last one leads to the monitor, or to the
 * overview when there are more of them.
 *
 * @param non-empty-list<array{monitor: array<string, mixed>, status: string, reason: string, time: string, advice?: array<string, mixed>}> $alerts
 * @param array<int, string> $still_down names of other monitors that are down
 */
function bk_alert_own_text(string $status, array $alerts, array $still_down = []): string {
    $text = bk_alert_subject($status, $alerts);
    $many = count($alerts) > 1;
    $quiet = $status === 'quiet_hours';
    foreach ($alerts as $i => $alert) {
        ['monitor' => $monitor, 'status' => $own, 'reason' => $reason, 'time' => $time] = $alert;
        $line = match (true) {
            $quiet => BK_ALERT_STATUSES[$own][0] . ' ' . substr($time, 11, 5) . " {$monitor['name']}: " . t(BK_ALERT_STATUSES[$own][2]) . ($reason === '' ? '' : ". $reason"),
            $many => "• {$monitor['name']}" . ($reason === '' ? '' : ": $reason"),
            default => $reason,
        };
        $line = mb_strimwidth($line, 0, $many ? 300 : 1500, '…', 'UTF-8');
        if (isset($alert['advice'])) {
            $line = ltrim("$line\n" . bk_server_advice_line($alert['advice']));
        }
        if (mb_strlen($text . $line, 'UTF-8') > 3000) {
            $text .= "\n" . sprintf(t('own_text_more'), count($alerts) - $i);
            break;
        }
        $text .= $line === '' ? '' : "\n$line";
    }
    if ($still_down !== []) {
        $text .= "\n" . sprintf(t('alert_group_still_down'), bk_alert_names($still_down, 200));
    }
    // What the quiet hours held back happened at more than one time.
    $first = $alerts[0]['time'];
    $text .= "\n" . ($quiet ? implode(' – ', array_unique([substr($first, 0, 16), substr($alerts[count($alerts) - 1]['time'], 0, 16)])) : $first);
    $app = bk_site_origin((string)get_setting('site_url', ''));
    $ids = bk_alert_monitor_ids($alerts);
    return $text . ($app === '' ? '' : "\n$app/app/" . (count($ids) === 1 ? "infrastructure/{$ids[0]}" : ''));
}

/** Slack reads these three as its own markup, a name with a "<" would vanish. */
function bk_slack_text(string $text): string {
    return strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
}

/**
 * Sends alerts of one status on every channel somebody hears about them on,
 * and logs each attempt. With the status 'quiet_hours' each alert has its own,
 * and who hears only one of them gets it as if nothing had held it.
 *
 * The e-mail and the own chat of an account in Telegram speak the language of
 * their reader, and they alone say what to do on the server of a service that
 * is down (bk_server_advice()). SMS, WhatsApp, the shared chats, Pushover and
 * PagerDuty speak Czech. One chat in Telegram hears of an alert once: what the
 * own one was told is not repeated when a shared one is the same chat.
 *
 * @param list<array{monitor: array<string, mixed>, status: string, reason: string, time: string}> $alerts
 * @param bool $whole_run every monitor of the run has been checked. A message
 *        about several returns then says what is still down.
 */
function bk_alert_send(PDO $pdo, string $status, array $alerts, bool $whole_run = false): void {
    $ids = bk_alert_monitor_ids($alerts);
    $down = [];
    if ($whole_run && $status === 'up' && count($ids) > 1) {
        $down = $pdo->query("SELECT id, name, discord_webhook_url, slack_webhook_url, telegram_bot_token, telegram_chat_id FROM monitors
            WHERE status = 'down' AND archived_at IS NULL AND id NOT IN (" . implode(',', $ids) . ') ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    }
    $advice = [];
    if ($status === 'down') {
        require_once __DIR__ . '/monitor_server.php';
        $advice = bk_server_advice($pdo, $ids);
    }
    // The messages for a receiver that hears what $hears says of a monitor and
    // a status: the alerts, the names of those that are still down and the
    // status the message goes out as.
    $messages = function (callable $hears) use ($status, $alerts, $down): array {
        $still = array_column(array_filter($down, fn (array $monitor): bool => $hears($monitor, $status)), 'name', 'id');
        return array_map(fn (array $message): array => [$message, count($message) > 1 ? $still : [], bk_alert_message_status($status, $message)],
            bk_alert_messages($status, array_values(array_filter($alerts, fn (array $alert): bool => $hears($alert['monitor'], $alert['status'])))));
    };
    $log = function (array $message, string $as, string $channel, ?string $recipient, bool $ok, ?string $error, string $delivery, ?string $reply = null) use ($pdo): void {
        bk_log_notification($pdo, bk_alert_monitor_ids($message), $as, $channel, $recipient, $ok, $error, 'alert', delivery: $delivery, reply: $reply);
    };

    // What an agent says about its machine is for administrators only by default.
    $admins_only = get_setting('agent_notify_admin_only', '1') === '1';
    $for_all = fn (string $status, array $monitor): bool => !($admins_only
        && (in_array($status, ['agent_offline', 'agent_online'], true) || bk_alert_from_agent($status, $monitor)));
    $recipients = bk_alert_audience($pdo, [...$ids, ...array_column($down, 'id'), ...array_column($advice, 'serverId')],
        array_filter($alerts, fn (array $alert): bool => $for_all($alert['status'], $alert['monitor'])) === []);
    // Once per language, not once per recipient.
    $mails = $own_texts = [];
    // What the own chats were told, by the bot and the chat.
    $told = [];
    $key = fn (array $monitor, string $status): string => ($monitor['id'] ?? 0) . " $status";
    // Where a chat hears about a monitor: at its own address, or at the shared one.
    $at = fn (array $monitor, string ...$keys): array => array_map(
        fn (string $key): string => (string)(!empty($monitor[$key]) ? $monitor[$key] : get_setting($key)), $keys);
    $bot = (string)get_setting('telegram_bot_token', '');

    foreach ($recipients as $rec) {
        // No channels for a monitor: the account hears nothing about it.
        $on = fn (string $channel, ?callable $also = null): array => $messages(
            fn (array $monitor, string $status): bool => !empty($rec['monitors'][(int)($monitor['id'] ?? 0)][$channel])
                && ($rec['role'] === 'admin' || $for_all($status, $monitor)) && ($also === null || $also($monitor, $status)));
        // The server has its name only for who hears about it as well.
        $advised = fn (array $message): array => array_map(function (array $alert) use ($advice, $rec): array {
            $what = $advice[(int)($alert['monitor']['id'] ?? 0)] ?? null;
            return $what === null ? $alert : $alert + ['advice' => isset($rec['monitors'][$what['serverId']]) ? $what : ['server' => null] + $what];
        }, $message);
        if (!empty($rec['email'])) {
            foreach ($on('email') as [$message, $still, $as]) {
                $message = $advised($message);
                $mail = $mails[serialize([$message, $still])] ??= bk_render_per_lang(fn (): array => bk_alert_email($as, $message, $still));
                [$subject, $html] = $mail(bk_recipient_lang($rec));
                // send_email() writes the row of the log itself.
                send_email($rec['email'], $subject, $html, [], ['kind' => 'alert', 'monitor_id' => bk_alert_monitor_ids($message), 'status' => $as]);
            }
        }

        // SMS (Twilio or SMSbrana) and WhatsApp (CallMeBot) do not depend on each other.
        if (!empty($rec['phone']) && in_array(get_setting('sms_gateway_type', ''), ['twilio', 'smsbrana'], true)) {
            foreach ($on('sms') as [$message, $still, $as]) {
                $sms_ok = (bool)send_sms($rec['phone'], bk_alert_text('sms', $as, $message, $still));
                $log($message, $as, 'sms', $rec['phone'], $sms_ok, $sms_ok ? null : ($GLOBALS['last_sms_error'] ?? null), $sms_ok ? 'sent' : 'failed');
            }
        }

        // The key belongs to one phone number, so every account has its own.
        // Switched on without a key or a number: bk_send_whatsapp() makes no
        // request and says why.
        foreach ($on('whatsapp') as [$message, $still, $as]) {
            $wa = bk_send_whatsapp((string)$rec['phone'], bk_alert_text('whatsapp', $as, $message, $still), (string)$rec['whatsapp_apikey']);
            $log($message, $as, 'whatsapp', $rec['phone'], $wa['delivery'] !== 'failed', $wa['reason'], $wa['delivery'], $wa['reply']);
        }

        // The account's own chat in Telegram. Two accounts may have the same one.
        $chat_id = (string)$rec['telegram_chat_id'];
        $here = "$bot\n$chat_id";
        foreach ($on('telegram', fn (array $monitor, string $status): bool => !isset($told[$here][$key($monitor, $status)])) as [$message, $still, $as]) {
            $message = $advised($message);
            $own_text = $own_texts[serialize([$message, $still])] ??= bk_render_per_lang(fn (): string => bk_alert_own_text($as, $message, $still));
            $said = bk_telegram_tell($bot, $chat_id, $own_text(bk_recipient_lang($rec)));
            $log($message, $as, 'telegram', $chat_id, $said['delivery'] !== 'failed', $said['reason'], $said['delivery']);
            foreach ($said['delivery'] === 'failed' ? [] : $message as $alert) {
                $told[$here][$key($alert['monitor'], $alert['status'])] = true;
            }
        }
    }

    // Public subscribers (no accounts): outage and recovery only. Agent
    // internals are operations, not public news.
    try {
        bk_public_sub_notify($pdo, array_column($alerts, 'monitor'), $status, $down);
    } catch (Throwable $e) {
        error_log('[pubsub] ' . $e->getMessage());
    }

    // The chats get one message per event, at the monitor's own address when
    // it has one and at the shared one otherwise. Nothing is sent to an address
    // that is not complete.
    $chat = function (string ...$keys) use ($alerts, $messages, $at, $told, $key): array {
        $addresses = [];
        foreach ($alerts as $alert) {
            $address = $at($alert['monitor'], ...$keys);
            if (!in_array('', $address, true)) {
                $addresses[implode("\n", $address)] = $address;
            }
        }
        $found = [];
        foreach ($addresses as $here => $address) {
            foreach ($messages(fn (array $monitor, string $status): bool => $at($monitor, ...$keys) === $address
                && !isset($told[$here][$key($monitor, $status)])) as $message) {
                $found[] = [$address, ...$message];
            }
        }
        return $found;
    };
    $post = function (array $message, string $as, string $channel, string $url, array $payload) use ($log): void {
        $ok = send_webhook_post($url, json_encode($payload));
        $log($message, $as, $channel, null, $ok, $ok ? null : ($GLOBALS['last_webhook_error'] ?? null), bk_webhook_logged_delivery($ok));
    };
    foreach ($chat('discord_webhook_url') as [[$url], $message, $still, $as]) {
        $post($message, $as, 'discord', $url, ['embeds' => [[
            'title' => 'Blood Kings Status Alert',
            'description' => bk_alert_text('discord', $as, $message, $still),
            'color' => ['good' => 3066993, 'warn' => 15965202, 'bad' => 15073280][bk_alert_color_class($as)],
        ]]]);
    }
    foreach ($chat('slack_webhook_url') as [[$url], $message, $still, $as]) {
        $post($message, $as, 'slack', $url, ['text' => bk_alert_text('slack', $as, $message, $still)]);
    }
    foreach ($chat('telegram_bot_token', 'telegram_chat_id') as [[$token, $chat_id], $message, $still, $as]) {
        $said = bk_telegram_call($token, 'sendMessage',
            ['chat_id' => $chat_id, 'text' => bk_alert_text('telegram', $as, $message, $still), 'parse_mode' => 'Markdown']);
        $log($message, $as, 'telegram', $chat_id, $said['delivery'] === 'sent', $said['reason'], $said['delivery']);
    }

    // Pushover: only an outage is loud.
    $po_user = get_setting('pushover_user_key');
    $po_token = get_setting('pushover_api_token');
    foreach (!empty($po_user) && !empty($po_token) ? $messages(fn (): bool => true) : [] as [$message, $still, $as]) {
        $names = bk_alert_names(array_column(array_column($message, 'monitor'), 'name', 'id'), 200);
        $po_ok = (bool)send_pushover_alert($po_user, $po_token, "Blood Kings Alert: $names",
            bk_alert_text('pushover', $as, $message, $still), $as === 'down' ? 1 : 0);
        $log($message, $as, 'pushover', null, $po_ok, $po_ok ? null : ($GLOBALS['last_webhook_error'] ?? null), $po_ok ? 'sent' : 'failed');
    }

    // PagerDuty: an outage pages, its recovery resolves the same incident
    // (bk_pagerduty_dedup_key), and a warning stays off it. Every status but
    // "down" used to go out as "resolve", so an agent going silent or a lost
    // WAN closed the open incident instead of paging. An incident belongs to
    // one monitor, so nothing is grouped here.
    $pd_key = get_setting('pagerduty_routing_key');
    $pd_action = empty($pd_key) ? null : bk_pagerduty_action($status);
    foreach ($pd_action === null ? [] : $alerts as $alert) {
        $pd_ok = (bool)send_pagerduty_event($pd_key, $pd_action, bk_alert_text('pagerduty', $status, [$alert]),
            'Blood Kings Monitoring', bk_pagerduty_dedup_key((int)($alert['monitor']['id'] ?? 0), $status, (string)($alert['monitor']['type'] ?? '')));
        $log([$alert], $status, 'pagerduty', $pd_action, $pd_ok, $pd_ok ? null : ($GLOBALS['last_webhook_error'] ?? null), $pd_ok ? 'sent' : 'failed');
    }
}
