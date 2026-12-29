<?php
/**
 * Restarting a service on a server that allows it: after an administrator's
 * click, and by the monitoring itself when a monitor that watches the service
 * is down and the server's agent says that the service does not run. And the
 * WAN of a router that says it runs on its backup (bk_wan_restart_due).
 *
 * What may be restarted is the server's own word, RESTART_SERVICES in the
 * agent.cfg of agent.sh and agent.py. The agent reports those names with
 * their state, the app offers nothing else, and the agent refuses any other
 * name however well signed.
 *
 * A file of its own so functions.php does not grow. It is loaded by the
 * agents' endpoint and by the actions of api.php that need it.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

/** What an agent takes for the name of a service (bk_valid_service_name in agent.sh). */
const BK_SERVICE_NAME = '/^[A-Za-z0-9_][A-Za-z0-9_.@$-]{0,127}$/D';
/**
 * The states it reports: systemd's words, `exited` for a service that systemd
 * has for started though it sees no process of it, and two for one that cannot
 * be started.
 */
const BK_SERVICE_STATES = ['active', 'reloading', 'exited', 'inactive', 'failed', 'activating', 'deactivating', 'masked', 'missing'];
/** systemd restarts many services itself. The monitoring comes after it, not together with it. */
const BK_RESTART_DOWN_SECS = 120;
/** A short outage of a line ends by itself, and netifd and pppd keep trying too. */
const BK_RESTART_WAN_DOWN_SECS = 300;
/** A machine that has just started is still starting its services. */
const BK_RESTART_BOOT_SECS = 300;
/** Between two restarts of one service, and how many the monitoring does itself in 24 hours. */
const BK_RESTART_RETRY_SECS = 900;
const BK_RESTART_TRIES = 3;
/** An agent this quiet is not just between two reports (bk_agent_backup_says_up counts the same way). */
const BK_RESTART_SILENT_SECS = 660;
/** An action no report came for in a quarter of an hour is not carried out later. */
const BK_ACTION_EXPIRES_SECS = 900;
/** The agent gives a restart two minutes. After five without an answer there will be none. */
const BK_RESTART_ANSWER_SECS = 300;

/**
 * The services a report offers for a restart, null when it offers none. Pure.
 *
 * @return list<array{name: string, state: ?string}>|null
 */
function bk_restart_services_read(mixed $raw): ?array {
    $out = [];
    foreach (is_array($raw) ? array_slice($raw, 0, 10) : [] as $row) {
        $name = is_array($row) ? ($row['name'] ?? null) : null;
        if (is_string($name) && preg_match(BK_SERVICE_NAME, $name) === 1) {
            $state = $row['state'] ?? null;
            $out[$name] = ['name' => $name, 'state' => in_array($state, BK_SERVICE_STATES, true) ? $state : null];
        }
    }
    return $out === [] ? null : array_values($out);
}

/**
 * The device a monitor belongs to, by name, with its monitors. A monitor
 * without a device is one of its own.
 *
 * @return array{name: string, monitors: list<array<string, mixed>>} without monitors when all are archived
 */
function bk_restart_device(PDO $pdo, int $monitor_id): array {
    $stmt = $pdo->prepare("SELECT m.id, m.name, m.type, m.status, m.last_status_change, m.last_details, m.restart_service,
                                  m.maintenance, m.maintenance_start, m.maintenance_end, a.name AS device,
                                  (SELECT MAX(s.requested_at) FROM hosting_starts s WHERE s.asset_id = m.asset_id) AS start_sent_at
                           FROM monitors me
                           JOIN monitors m ON m.id = me.id OR m.asset_id = me.asset_id
                           LEFT JOIN assets a ON a.id = m.asset_id
                           WHERE me.id = ? AND m.archived_at IS NULL ORDER BY m.id");
    $stmt->execute([$monitor_id]);
    $monitors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return ['name' => (string)($monitors[0]['device'] ?? $monitors[0]['name'] ?? ''), 'monitors' => $monitors];
}

/**
 * Whose agent restarts the services of a device: of its monitors the one with
 * the newest report among those that offer any. Null when none does. Pure.
 *
 * @param list<array<string, mixed>> $monitors bk_restart_device()
 * @return array{id: int, name: string, seenAt: int, services: list<array{name: string, state: ?string}>}|null
 */
function bk_restart_agent(array $monitors): ?array {
    $agent = null;
    foreach ($monitors as $monitor) {
        $details = bk_monitor_details($monitor);
        $services = bk_restart_services_read($details['restart_services'] ?? null);
        $seen_at = bk_agent_alive_at($details);
        if ($services !== null && ($agent === null || $seen_at > $agent['seenAt'])) {
            $agent = ['id' => (int)$monitor['id'], 'name' => (string)$monitor['name'], 'seenAt' => $seen_at, 'services' => $services];
        }
    }
    return $agent;
}

/**
 * The restarts given to an agent in the last $secs seconds, the newest first:
 * of one service, of all of them (null), or of a router's WAN ($action).
 *
 * @return list<array{service: string, automatic: bool, status: string, message: ?string, at: int, sentAt: ?int}>
 */
function bk_restarts(PDO $pdo, int $agent_id, ?string $service, int $now, int $secs = 86400, string $action = 'restart_service'): array {
    $stmt = $pdo->prepare("SELECT service_name, automatic, status, result_message, created_at, sent_at FROM agent_actions
                           WHERE monitor_id = ? AND action_type = ? AND created_at > ?
                             AND (? IS NULL OR service_name = ?) ORDER BY id DESC");
    $stmt->execute([$agent_id, $action, date('Y-m-d H:i:s', $now - $secs), $service, $service]);
    return array_map(static fn (array $row): array => [
        'service' => (string)$row['service_name'],
        'automatic' => (bool)$row['automatic'],
        'status' => (string)$row['status'],
        'message' => $row['result_message'],
        'at' => (int)strtotime((string)$row['created_at']),
        'sentAt' => $row['sent_at'] !== null ? (int)strtotime((string)$row['sent_at']) : null,
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Reads the past restarts and writes the next one under the lock of the
 * agent's monitor, so that of two at the same moment the second one sees the
 * first. $decide says whether there will be one.
 *
 * @param ?string $service null for the WAN
 * @param callable(list<array{service: string, automatic: bool, status: string, message: ?string, at: int, sentAt: ?int}>): string $decide
 *        returns restart, or why not
 * @return array{0: string, 1: int} what $decide said and the id of the action
 */
function bk_restart_write(PDO $pdo, int $agent_id, string $action, ?string $service, bool $automatic, int $now, callable $decide): array {
    $pdo->beginTransaction();
    try {
        $pdo->prepare("SELECT id FROM monitors WHERE id = ? FOR UPDATE")->execute([$agent_id]);
        $said = $decide(bk_restarts($pdo, $agent_id, $service, $now, 86400, $action));
        if ($said === 'restart') {
            // An automatic one goes out in the answer to the report that is just being handled.
            $at = date('Y-m-d H:i:s', $now);
            $pdo->prepare("INSERT INTO agent_actions (monitor_id, action_type, service_name, automatic, status, created_at, sent_at)
                           VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([$agent_id, $action, $service, (int)$automatic, $automatic ? 'sent' : 'pending', $at, $automatic ? $at : null]);
        }
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return [$said, $id];
}

/**
 * What to do about a service whose monitor is down, or about a WAN. Pure.
 *
 * Only the agent's own word in this very report starts anything. A service
 * that runs while its monitor is down has some other trouble, and one that is
 * just starting is already somebody's work. An `exited` one may run outside
 * systemd's sight, but not when its monitor is down as well.
 *
 * @param ?string $state of the service, as the agent reports it
 * @param ?int $uptime of the machine, in seconds
 * @param int $down_since when the first of its monitors went down
 * @param list<array{automatic: bool, at: int}> $restarts bk_restarts() of the last 24 hours
 * @param int $down_secs how long it has to be down first
 * @return string restart, wait or gave_up
 */
function bk_restart_next(?string $state, ?int $uptime, int $down_since, array $restarts, int $now, int $down_secs = BK_RESTART_DOWN_SECS): string {
    if (!in_array($state, ['inactive', 'failed', 'exited'], true)
        || $uptime === null || $uptime < BK_RESTART_BOOT_SECS
        || $now - $down_since < $down_secs
        || $now - max([0, ...array_column($restarts, 'at')]) < BK_RESTART_RETRY_SECS) {
        return 'wait';
    }
    $tries = array_filter($restarts, static fn (array $r): bool => $r['automatic']);
    return count($tries) >= BK_RESTART_TRIES ? 'gave_up' : 'restart';
}

/**
 * The turn of an agent that has just reported: is there a service of its
 * device to restart? Only for monitors that are down and have one set
 * (monitors.restart_service). Those that share it are judged as one, and
 * nothing is done while any monitor of the device is in maintenance.
 *
 * The attempt is written down before the agent hears of it. After the last
 * one of the day it is told once that nothing more will be tried, and nothing
 * is until the outage ends. That belongs to the service: another monitor of it
 * that goes down later tells nobody again, and one that is set to another
 * service in the middle of an outage begins anew.
 *
 * @param list<array{name: string, state: ?string}>|null $services bk_restart_services_read() of the report
 * @param ?callable(string, callable, int): mixed $notify replaces the channels in the suites
 * @return array{id: int, action_type: string, service_name: string}|null the action for the agent
 */
function bk_restart_due(PDO $pdo, int $agent_id, ?array $services, ?int $uptime, ?int $now = null, ?callable $notify = null): ?array {
    if ($services === null) {
        return null;
    }
    $now ??= time();
    $states = array_column($services, 'state', 'name');
    $device = bk_restart_device($pdo, $agent_id);
    $down = [];
    foreach ($device['monitors'] as $monitor) {
        if (is_in_maintenance($monitor)) {
            return null;
        }
        if ($monitor['status'] === 'down' && $monitor['restart_service'] !== null) {
            $down[(string)$monitor['restart_service']][] = $monitor;
        }
    }
    foreach ($down as $service => $all) {
        $service = (string)$service;
        $tries = array_column(array_filter(bk_restarts($pdo, $agent_id, $service, $now, $now), static fn (array $r): bool => $r['automatic']), 'at');
        $watchers = array_values(array_filter($all, static function (array $monitor) use ($pdo, $tries): bool {
            // Down without the time of it is down for long.
            $said_at = bk_restart_gave_up($pdo, (int)$monitor['id'], 'service_restart_gave_up', $monitor['last_status_change'] ?? '1970-01-02 00:00:00');
            // It was about this service only when the attempts before it were.
            return $said_at === null
                || count(array_filter($tries, static fn (int $at): bool => $at <= $said_at && $said_at - $at < 86400)) < BK_RESTART_TRIES;
        }));
        if ($watchers === []) {
            continue;
        }
        $since = min(array_map(static fn (array $m): int => (int)strtotime((string)$m['last_status_change']), $watchers));
        [$next, $action_id] = bk_restart_write($pdo, $agent_id, 'restart_service', $service, true, $now,
            static fn (array $restarts): string => bk_restart_next($states[$service] ?? null, $uptime, $since, $restarts, $now));
        if ($next === 'restart') {
            bk_audit_log($pdo, 'service_restart_automatic', "{$device['name']}: {$service}", 'monitor', $agent_id);
            return ['id' => $action_id, 'action_type' => 'restart_service', 'service_name' => $service];
        }
        if ($next === 'gave_up') {
            bk_restart_tell($pdo, 'gave_up', $service, $device['name'], $watchers, BK_RESTART_TRIES,
                count($watchers) < count($all) ? static fn (): null => null : $notify);
        }
    }
    return null;
}

/** When did the monitoring last say, since $since, that it tries no more? Null when it did not. */
function bk_restart_gave_up(PDO $pdo, int $monitor_id, string $event, string $since): ?int {
    $stmt = $pdo->prepare("SELECT MAX(occurred_at) FROM monitor_events WHERE monitor_id = ? AND event_type = ? AND occurred_at >= ?");
    $stmt->execute([$monitor_id, $event, $since]);
    $at = $stmt->fetchColumn();
    return is_string($at) ? (int)strtotime($at) : null;
}

/**
 * A router's WAN as bk_restart_next() takes it: failed when a restart may help,
 * null when it is to be left alone. Pure.
 *
 * wan_internet is one ping. Where the provider drops pings it is false on a
 * line that works. The reports then come over that very line, and a restart
 * would cut it. So the router itself has to say that its traffic goes another
 * way: the interface is down, or mwan3 has left it. A port without a link
 * waits for a cable or for the provider's box, which no restart brings back.
 *
 * @param array<string, mixed> $report wan_up, wan_internet, wan_internet_seen, wan_proto, wan_link_dev, wan_link_mbit and mwan3_active_gw of this very report
 */
function bk_wan_restart_state(array $report): ?string {
    $elsewhere = $report['wan_up'] === false || !in_array($report['mwan3_active_gw'], [null, 'wan'], true);
    $no_link = $report['wan_link_dev'] !== null && $report['wan_link_mbit'] === null;
    return bk_wan_link_state($report)['ok'] === false && $elsewhere && !$no_link ? 'failed' : null;
}

/**
 * The turn of a router that has just reported: restart its WAN? Only when that
 * is switched on (monitors.restart_wan). The caller has checked that its
 * remote actions allow restart_wan. The rest is as with a service: nothing in
 * maintenance, the attempt written down first, and once given up nothing more
 * until the WAN is back.
 *
 * @param array<string, mixed> $router the row of its monitor
 * @param array<string, mixed> $report bk_wan_restart_state()
 * @param ?int $lost_at since when the WAN is lost (wan_alert_sent), null when it is not
 * @param ?callable(string, callable, int): mixed $notify
 * @return array{id: int, action_type: string, service_name: null}|null the action for the agent
 */
function bk_wan_restart_due(PDO $pdo, array $router, array $report, ?int $uptime, ?int $lost_at, ?int $now = null, ?callable $notify = null): ?array {
    if (empty($router['restart_wan']) || $lost_at === null) {
        return null;
    }
    $now ??= time();
    $router_id = (int)$router['id'];
    $device = bk_restart_device($pdo, $router_id);
    if (array_filter($device['monitors'], 'is_in_maintenance') !== []
        || bk_restart_gave_up($pdo, $router_id, 'wan_restart_gave_up', date('Y-m-d H:i:s', $lost_at)) !== null) {
        return null;
    }
    [$next, $action_id] = bk_restart_write($pdo, $router_id, 'restart_wan', null, true, $now, static fn (array $restarts): string
        => bk_restart_next(bk_wan_restart_state($report), $uptime, $lost_at, $restarts, $now, BK_RESTART_WAN_DOWN_SECS));
    if ($next === 'wait') {
        return null;
    }
    $tries = array_filter(bk_restarts($pdo, $router_id, null, $now, 86400, 'restart_wan'), static fn (array $r): bool => $r['automatic']);
    if ($next === 'restart') {
        bk_audit_log($pdo, 'wan_restart_automatic', $device['name'], 'monitor', $router_id);
        bk_wan_restart_tell($pdo, 'sent', $router, $device['name'], count($tries), $notify);
        return ['id' => $action_id, 'action_type' => 'restart_wan', 'service_name' => null];
    }
    // A router that allows no remote actions does not even refuse them, and an
    // answer sent over a WAN that is still broken is lost.
    $silent = array_unique(array_column($tries, 'status')) === ['sent'];
    bk_wan_restart_tell($pdo, $silent ? 'silent' : 'gave_up', $router, $device['name'], count($tries), $notify);
    return null;
}

/**
 * Was the WAN that is back restarted by the monitoring a while ago? Goes with
 * the news of it, without a word on whether that is why it came back.
 */
function bk_wan_was_restarted(PDO $pdo, int $router_id, int $now): bool {
    $last = bk_restarts($pdo, $router_id, null, $now, BK_RESTART_RETRY_SECS, 'restart_wan')[0] ?? null;
    return $last !== null && $last['automatic'] && $last['status'] === 'executed';
}

/**
 * The agent answered an action it was given. An automatic restart goes into
 * the history of the monitors it was for and of the agent's own, and the
 * administrators are told. The answer to a click is in the app. A router that
 * restarts its WAN says only that it will, so there just a refusal is news.
 * An order still without an answer comes from bk_restart_unanswered().
 *
 * @param ?callable(string, callable, int): mixed $notify
 */
function bk_restart_answered(PDO $pdo, int $action_id, ?int $now = null, ?callable $notify = null): void {
    $stmt = $pdo->prepare("SELECT monitor_id, action_type, service_name, status FROM agent_actions WHERE id = ? AND automatic = 1");
    $stmt->execute([$action_id]);
    $action = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($action === false) {
        return;
    }
    [$agent_id, $service] = [(int)$action['monitor_id'], (string)$action['service_name']];
    $device = bk_restart_device($pdo, $agent_id);
    $tries = array_filter(bk_restarts($pdo, $agent_id, $action['service_name'], $now ?? time(), 86400, $action['action_type']),
        static fn (array $r): bool => $r['automatic']);
    if ($action['action_type'] === 'restart_wan') {
        $router = array_column($device['monitors'], null, 'id')[$agent_id] ?? null;
        if ($action['status'] !== 'executed' && $router !== null) {
            bk_wan_restart_tell($pdo, 'failed', $router, $device['name'], count($tries), $notify);
        }
        return;
    }
    $concerned = array_values(array_filter($device['monitors'],
        static fn (array $m): bool => (int)$m['id'] === $agent_id || $m['restart_service'] === $service));
    $what = ['executed' => 'done', 'sent' => 'silent'][$action['status']] ?? 'failed';
    bk_restart_tell($pdo, $what, $service, $device['name'], $concerned, count($tries), $notify);
}

/**
 * Cron's look at the automatic restarts of a service that no answer came to.
 * An agent sends its answer once, and it is lost when it cannot get through or
 * the server goes down with the service. Whoever used the service was cut off
 * all the same, so the history and the administrators get to know of it.
 *
 * executed_at closes such an order, so each is told once. An answer that comes
 * after all still counts. What is over an hour old is no news any more.
 *
 * @param ?callable(string, callable, int): mixed $notify
 * @return int how many there were
 */
function bk_restart_unanswered(PDO $pdo, int $now, ?callable $notify = null): int {
    $ago = static fn (int $secs): string => date('Y-m-d H:i:s', $now - $secs);
    $stmt = $pdo->prepare("SELECT id FROM agent_actions WHERE automatic = 1 AND action_type = 'restart_service'
                           AND status = 'sent' AND executed_at IS NULL AND sent_at > ? AND sent_at <= ?");
    $stmt->execute([$ago(3600), $ago(BK_RESTART_ANSWER_SECS)]);
    $close = $pdo->prepare("UPDATE agent_actions SET executed_at = ? WHERE id = ? AND status = 'sent' AND executed_at IS NULL");
    $told = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $action_id) {
        $close->execute([$ago(0), $action_id]);
        if ($close->rowCount() === 1) {
            bk_restart_answered($pdo, (int)$action_id, $now, $notify);
            $told++;
        }
    }
    return $told;
}

/**
 * Writes what became of a restart into the history of $monitors and tells the
 * administrators. What the agent said about it stays in /app: messages also
 * go to shared channels.
 *
 * @param string $what done, failed, gave_up, or silent: the agent took it and did not answer
 * @param list<array<string, mixed>> $monitors
 * @param ?callable(string, callable, int): mixed $notify
 */
function bk_restart_tell(PDO $pdo, string $what, string $service, string $device, array $monitors, int $try, ?callable $notify): void {
    $sent = in_array($what, ['done', 'silent'], true);
    bk_tell_repair($pdo, $monitors, $sent ? 'service_restart' : "service_restart_{$what}", $device,
        static fn (string $part): string => vsprintf(t("svcrestart_{$what}_{$part}"), [$service, $device, $try, BK_RESTART_TRIES]),
        "restart_{$what}", $sent ? '#f39c12' : '#ef233c', $what === 'gave_up' ? 1 : 0,
        $notify ?? static fn (string $status, callable $render, int $priority): array => bk_send_admin_notice($pdo, $status, $render, $priority));
}

/**
 * The same about a router's WAN. A restart on its way is only in the history:
 * the administrators know of the outage and will hear of its end.
 *
 * @param string $what sent, failed, gave_up, or silent: given up and the router answered none
 * @param array<string, mixed> $router the row of its monitor
 * @param ?callable(string, callable, int): mixed $notify
 */
function bk_wan_restart_tell(PDO $pdo, string $what, array $router, string $device, int $try, ?callable $notify): void {
    $event = ['sent' => 'wan_restart', 'failed' => 'wan_restart_failed'][$what] ?? 'wan_restart_gave_up';
    $notify ??= static fn (string $status, callable $render, int $priority): array => bk_send_admin_notice($pdo, $status, $render, $priority);
    bk_tell_repair($pdo, [$router], $event, $device,
        static fn (string $part): string => vsprintf(t("wanrestart_{$what}_{$part}"), [$device, $try, BK_RESTART_TRIES]),
        $event, '#ef233c', $event === 'wan_restart_gave_up' ? 1 : 0, $what === 'sent' ? null : $notify);
}

/**
 * Queues a restart an administrator asked for. The agent gets it in the
 * answer to its next report.
 *
 * @param array{id: int, seenAt: int, services: list<array{name: string, state: ?string}>}|null $agent bk_restart_agent()
 * @return ?string why not: not_offered, silent or waiting
 */
function bk_restart_queue(PDO $pdo, ?array $agent, string $service, int $now): ?string {
    if ($agent === null || !in_array($service, array_column($agent['services'], 'name'), true)) {
        return 'not_offered';
    }
    if ($now - $agent['seenAt'] > BK_RESTART_SILENT_SECS) {
        return 'silent';
    }
    [$said] = bk_restart_write($pdo, $agent['id'], 'restart_service', $service, false, $now, static fn (array $restarts): string =>
        $restarts !== [] && in_array(bk_restart_stage($restarts[0], $now), ['waiting', 'running'], true) ? 'waiting' : 'restart');
    return $said === 'restart' ? null : $said;
}

/**
 * How far a restart got. Pure.
 *
 * @param array{status: string, at: int, sentAt: ?int} $restart bk_restarts()
 * @return string waiting for the agent's report, running, done, failed, or silent: the agent never came for it or never answered
 */
function bk_restart_stage(array $restart, int $now): string {
    return match ($restart['status']) {
        'executed' => 'done',
        'failed' => 'failed',
        'pending' => $now - $restart['at'] < BK_ACTION_EXPIRES_SECS ? 'waiting' : 'silent',
        default => $now - (int)$restart['sentAt'] < BK_RESTART_ANSWER_SECS ? 'running' : 'silent',
    };
}

/**
 * What the app shows at a monitor: the services its server lets be restarted,
 * the one restarted by itself when this monitor is down, and the last three
 * restarts of 30 days.
 *
 * @return array{agent: ?array{monitorId: int, name: string, seenAt: ?string}, services: list<array{name: string, state: ?string}>,
 *               rule: ?string, restarts: list<array{service: string, automatic: bool, at: string, stage: string, message: ?string}>}
 */
function bk_restart_out(PDO $pdo, int $monitor_id, int $now): array {
    $monitors = bk_restart_device($pdo, $monitor_id)['monitors'];
    $agent = bk_restart_agent($monitors);
    $rules = array_column($monitors, 'restart_service', 'id');
    $restarts = $agent === null ? [] : array_slice(bk_restarts($pdo, $agent['id'], null, $now, 30 * 86400), 0, 3);
    return [
        'agent' => $agent === null ? null : ['monitorId' => $agent['id'], 'name' => $agent['name'],
            'seenAt' => $agent['seenAt'] > 0 ? date('c', $agent['seenAt']) : null],
        'services' => $agent['services'] ?? [],
        'rule' => $rules[$monitor_id] ?? null,
        'restarts' => array_map(static fn (array $r): array => [
            'service' => $r['service'],
            'automatic' => $r['automatic'],
            'at' => date('c', $r['at']),
            'stage' => bk_restart_stage($r, $now),
            'message' => $r['message'],
        ], $restarts),
    ];
}

/**
 * The automatic restarts that would do nothing now, because the agent does
 * not offer the service or the server cannot start it: as reasons for the
 * findings (bk_attention_reason_text) by the id of the monitor. An agent that
 * is silent has findings of its own.
 *
 * @return array<int, list<array{kind: string, severity: string, params: list<string>}>>
 */
function bk_restart_reasons(PDO $pdo, int $now): array {
    $out = [];
    foreach ($pdo->query("SELECT id, restart_service FROM monitors WHERE restart_service IS NOT NULL AND archived_at IS NULL")
            ->fetchAll(PDO::FETCH_KEY_PAIR) as $monitor_id => $service) {
        $agent = bk_restart_agent(bk_restart_device($pdo, (int)$monitor_id)['monitors']);
        if ($agent !== null && $now - $agent['seenAt'] > 86400) {
            continue;
        }
        $states = array_column($agent['services'] ?? [], 'state', 'name');
        $why = array_key_exists($service, $states) ? $states[$service] : 'not_offered';
        if (in_array($why, ['not_offered', 'missing', 'masked'], true)) {
            $out[(int)$monitor_id] = [['kind' => 'service_restart_broken', 'severity' => 'warning', 'params' => [(string)$service, $why]]];
        }
    }
    return $out;
}
