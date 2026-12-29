<?php
/**
 * Which server a monitored service runs on, and what the server's state says
 * about it: a service of a server that is down is down with it, and one that
 * is down while its server runs has to be started again there.
 *
 * Worked out when a page asks or a message is written, never stored. The state
 * in the database, the availability, the incidents and whether an alert goes
 * out stay those of the monitor's own checks. The public status page does not
 * ask this.
 *
 * A file of its own so functions.php does not grow. It is loaded by the
 * actions of api.php and by the messages that need it.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/hosting_panel.php';

/** Monitors made for an agent. They stand for a machine and never run on another monitor's. */
const BK_MACHINE_TYPES = ['vps', 'openwrt'];
/** A guild and a place that measures are no services of a machine. */
const BK_NOT_ON_A_MACHINE = ['discord', 'node', 'probe'];

/**
 * A device's server: of its monitors the one the agent reports into. That may
 * be a TeamSpeak as well as a server. Null when nobody has reported and none
 * of them is made for an agent. Pure.
 *
 * The newest report decides, because an agent that moved to another monitor
 * leaves its last one behind. Of two that both report, the monitor made for it
 * goes first and then the older one, so the server does not change with every
 * report. An agent looks after an agent_service and does not report into it.
 *
 * @param list<array<string, mixed>> $monitors rows of `monitors`, the archived ones left out
 * @return array<string, mixed>|null its row
 */
function bk_server_monitor(array $monitors): ?array {
    $heard = [];
    foreach ($monitors as $i => $monitor) {
        $type = strtolower((string)$monitor['type']);
        $details = bk_monitor_details($monitor);
        if ($type !== 'agent_service' && !in_array($type, BK_NOT_ON_A_MACHINE, true) && bk_monitor_has_agent($type, $details)) {
            $heard[$i] = bk_agent_alive_at($details);
        }
    }
    $best = null;
    foreach ($heard as $i => $at) {
        $rank = [max($heard) - $at > BK_HOSTING_SILENT_SECS, !in_array(strtolower((string)$monitors[$i]['type']), BK_MACHINE_TYPES, true), (int)$monitors[$i]['id']];
        if ($best === null || $rank < $best[0]) {
            $best = [$rank, $monitors[$i]];
        }
    }
    return $best[1] ?? null;
}

/**
 * What is known about a device's server and about each monitor on it. Pure.
 *
 * The states of the machine, which are not those of its monitor. A server's
 * monitor is also down when a process it watches is missing, and a TeamSpeak's
 * when only the TeamSpeak is:
 * - up: its agent reports
 * - agent_silent: the agent does not, but something on the machine answers
 * - quiet: nothing was heard from it for longer than between two reports
 * - down: and its monitor is down too. Never with agent_offline_timeout = 0,
 *   where nobody wants a silence to count as an outage.
 * - new: no agent has reported yet. maintenance and paused are its monitor's.
 *
 * `down` of a monitor: its own state does not say so, but its server is down.
 * Only for what the agent looks after. A check from outside knows for itself.
 *
 * `advice`, for a monitor that is down. That the server runs is said on the
 * word of its agent alone: a website behind a CDN answers also without it.
 * - out: its server is down as well
 * - reach: the hosting never gets to its address, so its check knows nothing
 *   and the agent has to watch it. Never of the server itself.
 * - runs: the agent was heard after it went down, so it has to be started
 *   again there. Not for a website and a job, whose own checks say more.
 * - closed: the same, but the agent saw its process run, so the way to it from
 *   outside comes first. A restart would throw out whoever is on it.
 * - likely: the agent was not, but something else on the server answers
 * - agent: the same, and the agent is silent for so long that nobody there
 *   would restart it. Of the server itself: only its agent went silent.
 * - process: the server itself, which runs without a process it should have
 * - silent: the server itself, from which nothing is heard at all
 * - unheard: the server was not heard since, so nobody knows which it is
 *
 * @param list<array<string, mixed>> $monitors rows of `monitors` of one device, the archived ones left out
 * @param ?int $offline_secs bk_agent_offline_secs()
 * @return array{id: int, name: string, type: string, state: string, since: ?int, heardAt: ?int,
 *               monitors: array<int, array{on: bool, down: bool, advice: ?string}>}|null null without a server
 */
function bk_server_view(array $monitors, ?int $offline_secs, int $now): ?array {
    $server = bk_server_monitor($monitors);
    if ($server === null) {
        return null;
    }
    $agent_at = $silent_since = 0;
    foreach ($monitors as $monitor) {
        $details = bk_monitor_details($monitor);
        $agent_at = max($agent_at, bk_agent_alive_at($details));
        $silent_since = max($silent_since, bk_agent_silent_since($details));
    }
    $heard_at = (int)bk_hosting_device_state($monitors, $now)['aliveAt'];
    $limit = min(BK_HOSTING_SILENT_SECS, $offline_secs ?? BK_HOSTING_SILENT_SECS);
    $quiet = static fn (int $at): bool => bk_listened_secs($at, $now) > $limit;
    $at = static fn (array $monitor, string $column): int => (int)strtotime((string)($monitor[$column] ?? ''));

    $status = strtolower((string)$server['status']);
    $state = match (true) {
        $status === 'maintenance' || is_in_maintenance($server) => 'maintenance',
        $status === 'paused' => 'paused',
        $agent_at === 0 => 'new',
        !$quiet($agent_at) => 'up',
        !$quiet($heard_at) => 'agent_silent',
        $status === 'down' && $offline_secs !== null && $quiet($silent_since) => 'down',
        default => 'quiet',
    };

    $out = [];
    foreach ($monitors as $monitor) {
        $type = strtolower((string)$monitor['type']);
        $status = strtolower((string)$monitor['status']);
        $carries = (int)$monitor['id'] === (int)$server['id'];
        $on = !$carries && !in_array($type, [...BK_MACHINE_TYPES, ...BK_NOT_ON_A_MACHINE], true);
        $by_agent = $type === 'agent_service';
        $down = $on && $by_agent && $state === 'down' && in_array($status, ['up', 'warning', 'unknown'], true)
            && bk_monitor_has_reported($monitor, bk_monitor_details($monitor)) && !is_in_maintenance($monitor);
        $advice = null;
        if ($down || ($status === 'down' && ($on || $carries))) {
            $changed = $at($monitor, 'last_status_change');
            // What the agent says about the service is its word too.
            $told_at = max($agent_at, $by_agent ? $at($monitor, 'last_checked') : 0);
            $advice = match (true) {
                in_array($type, BK_MACHINE_TYPES, true) => ['up' => 'process', 'agent_silent' => 'agent', 'quiet' => 'silent', 'down' => 'silent'][$state] ?? null,
                $state === 'down' => 'out',
                !in_array($state, ['up', 'agent_silent', 'quiet'], true) => null,
                $on && bk_target_out_of_reach($type, (string)($monitor['target'] ?? '')) => 'reach',
                max($heard_at, $told_at) < $changed => 'unheard',
                $state === 'quiet' || in_array($type, ['web', 'heartbeat'], true) => null,
                $state === 'agent_silent' => 'agent',
                $told_at < $changed => 'likely',
                // In every report, unlike the list of found services, which is kept for hours.
                $type === 'teamspeak' && !empty(bk_monitor_details($server)['ts3_process']['pid']) => 'closed',
                default => 'runs',
            };
        }
        $out[(int)$monitor['id']] = ['on' => $on, 'down' => $down, 'advice' => $advice];
    }
    return [
        'id' => (int)$server['id'],
        'name' => (string)$server['name'],
        'type' => strtolower((string)$server['type']),
        'state' => $state,
        // Its monitor may have been down for something else before the machine went silent.
        'since' => $state === 'down' ? max($at($server, 'last_status_change'), $heard_at) : null,
        // Of one that is up its agent's word, by which it is.
        'heardAt' => ($state === 'up' ? $agent_at : $heard_at) ?: null,
        'monitors' => $out,
    ];
}

/**
 * The advice in words, the same ones for the page of the service and for the
 * list of findings.
 *
 * @param ?string $server its name, null when it is not to be said
 * @param string $type of the monitor the advice is for
 */
function bk_server_advice_text(string $kind, string $server_type, ?string $server, string $type): string {
    $machine = $server_type === 'openwrt' ? 'router' : 'server';
    $word = t('server_advice_' . $machine);
    $text = match (true) {
        $kind === 'runs' && $type === 'agent_service' => 'runs_agent',
        $kind === 'agent' && !in_array($type, BK_MACHINE_TYPES, true) => 'likely',
        default => $kind,
    };
    return sprintf(t('server_advice_' . $text), $server !== null ? $word . ' ' . $server : $word, strtolower($word), t('server_advice_on_' . $machine));
}

/**
 * bk_server_view() of the devices of these monitors, for a viewer: by the
 * monitor's id, only the servers and what runs on them.
 *
 * All the monitors of a device decide, also those the viewer may not see. Of a
 * server they may not see they learn that it is down, not its name.
 *
 * @param list<array<string, mixed>> $rows rows of `monitors`
 * @param ?list<int> $visible bk_visible_monitor_ids()
 * @return array<int, array{isServer: bool, server: ?array{id: int, name: string, type: string, state: string, since: ?string, heardAt: ?string},
 *                          down: bool, since: ?int, advice: ?array{kind: string, text: string}}>
 */
function bk_monitor_servers(PDO $pdo, array $rows, ?array $visible, ?int $now = null): array {
    $devices = $asked = [];
    foreach ($rows as $row) {
        if (empty($row['archived_at']) && $row['asset_id'] !== null) {
            $devices[(int)$row['asset_id']][] = $row;
            $asked[(int)$row['id']] = true;
        }
    }
    if ($devices === []) {
        return [];
    }
    $in = static fn (array $ids): string => implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, name, type, target, status, asset_id, last_checked, last_status_change, last_heartbeat, last_details,
                                  maintenance, maintenance_start, maintenance_end
                           FROM monitors WHERE archived_at IS NULL AND asset_id IN ({$in($devices)}) AND id NOT IN ({$in($asked)})");
    $stmt->execute([...array_keys($devices), ...array_keys($asked)]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $devices[(int)$row['asset_id']][] = $row;
    }

    $iso = static fn (?int $at): ?string => $at === null ? null : date('c', $at);
    $out = [];
    foreach ($devices as $monitors) {
        $view = bk_server_view($monitors, bk_agent_offline_secs(), $now ?? time());
        if ($view === null) {
            continue;
        }
        $seen = $visible === null || in_array($view['id'], $visible, true);
        foreach ($monitors as $monitor) {
            $id = (int)$monitor['id'];
            ['on' => $on, 'down' => $down, 'advice' => $advice] = $view['monitors'][$id];
            $carries = $id === $view['id'];
            if (!isset($asked[$id]) || (!$on && !$carries)) {
                continue;
            }
            $out[$id] = [
                'isServer' => $carries,
                'server' => $on && $seen ? ['id' => $view['id'], 'name' => $view['name'], 'type' => $view['type'], 'state' => $view['state'],
                    'since' => $iso($view['since']), 'heardAt' => $iso($view['heardAt'])] : null,
                'down' => $down,
                'since' => $down ? $view['since'] : null,
                'advice' => $advice === null ? null : ['kind' => $advice, 'text' => bk_server_advice_text($advice, $view['type'],
                    $on && $seen ? $view['name'] : null, strtolower((string)$monitor['type']))],
            ];
        }
    }
    return $out;
}

/**
 * What to do about each of these monitors that is down, for a message whose
 * readers have a language and a view of their own: by the monitor's id, the
 * parts of bk_server_advice_line(). It leaves out
 * - unheard: nobody knows yet. Most of what a check from outside has just
 *   found is that, as the agent has not reported since
 * - silent: the reason of that outage says itself what to check
 * - a service the monitoring restarts itself, for the hour its attempts take.
 *   It writes about each of them.
 *
 * Empty when it cannot be worked out. The message is worth more than the
 * advice in it.
 *
 * @param int[] $ids of monitors
 * @return array<int, array{kind: string, type: string, serverId: int, serverType: string, server: ?string}>
 */
function bk_server_advice(PDO $pdo, array $ids, ?int $now = null): array {
    if ($ids === []) {
        return [];
    }
    try {
        $rows = $pdo->query('SELECT * FROM monitors WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')')->fetchAll(PDO::FETCH_ASSOC);
        $servers = bk_monitor_servers($pdo, $rows, null, $now);
    } catch (Throwable $e) {
        error_log('[server] no advice for a message: ' . $e->getMessage());
        return [];
    }
    $out = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $kind = $servers[$id]['advice']['kind'] ?? 'unheard';
        $by_itself = $kind === 'runs' && isset($row['restart_service']) && ($now ?? time()) - (int)strtotime((string)$row['last_status_change']) < 3600;
        if (!in_array($kind, ['unheard', 'silent'], true) && !$by_itself) {
            $type = strtolower((string)$row['type']);
            ['id' => $server_id, 'type' => $server_type, 'name' => $name] = $servers[$id]['server'] ?? ['id' => $id, 'type' => $type, 'name' => null];
            $out[$id] = ['kind' => $kind, 'type' => $type, 'serverId' => $server_id, 'serverType' => $server_type, 'server' => $name];
        }
    }
    return $out;
}

/**
 * The advice for one reader of a message, in the language set when it is
 * called. The server has its name only for who hears about it as well.
 *
 * @param array{kind: string, type: string, serverId: int, serverType: string, server: ?string} $advice one of bk_server_advice()
 */
function bk_server_advice_line(array $advice): string {
    return bk_server_advice_text($advice['kind'], $advice['serverType'], $advice['server'], $advice['type']);
}

/**
 * Why a monitor may not go to another device, null when it may.
 *
 * - no_agent: it is a service the agent looks after, and none reports from there
 * - hosting: nobody else watches the device it leaves, and that one is linked
 *   to the panel of its hosting. The link would go with the empty device, and
 *   with it who may switch the server on.
 *
 * @param string $type of the monitor, as it is being saved
 * @param ?int $to null for a device of its own
 */
function bk_monitor_move_refused(PDO $pdo, int $monitor_id, string $type, ?int $from, ?int $to): ?string {
    $stmt = $pdo->prepare('SELECT id, type, last_details FROM monitors WHERE asset_id = ? AND id <> ? AND archived_at IS NULL');
    $others = static function (?int $asset_id) use ($stmt, $monitor_id): array {
        $stmt->execute([$asset_id, $monitor_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    if ($type === 'agent_service' && bk_server_monitor($others($to)) === null) {
        return 'no_agent';
    }
    return $from !== null && $others($from) === [] && bk_hosting_link($pdo, $from) !== null ? 'hosting' : null;
}

/**
 * A monitor's row as the pages show it: a service that is down with its
 * server is down, and since the server is.
 *
 * @param array<string, mixed> $row a row of `monitors`
 * @param ?array{down: bool, since: ?int} $server bk_monitor_servers() of it
 * @return array<string, mixed>
 */
function bk_row_with_server(array $row, ?array $server): array {
    return $server !== null && $server['down']
        ? ['status' => 'down', 'last_status_change' => date('Y-m-d H:i:s', (int)$server['since'])] + $row : $row;
}

/**
 * The tips that are left beside an advice. It says itself that the service
 * does not answer, and on a server that is down, or at an address the hosting
 * never gets to, the rest is only what follows from that. The certificate, the
 * version and the domain stay. Pure.
 *
 * @param list<array{icon: string, severity: string, text: string, kind: string}> $tips bk_get_knowledge_tips()
 * @param ?string $advice its kind
 * @return list<array{icon: string, severity: string, text: string, kind: string}>
 */
function bk_tips_beside_advice(array $tips, ?string $advice): array {
    $said = match ($advice) {
        null => [],
        'out' => ['ts3_availability', 'ts3_process', 'ts3_serverquery', 'ts3_ports', 'ts3_vps', 'ts3_clients',
            'web_tcp_fail', 'web_http_fail', 'web_no_page', 'agent_old'],
        'reach' => ['ts3_availability', 'ts3_serverquery', 'ts3_ports', 'web_tcp_fail', 'web_http_fail', 'web_no_page'],
        default => ['ts3_availability'],
    };
    return array_values(array_filter($tips, static fn (array $tip): bool => !in_array(substr($tip['kind'], strlen('knowledge_tip_')), $said, true)));
}
