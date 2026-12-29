<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * the report of an agent, a service under its server, the silence of an agent.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// 13. An agent report is stored as metrics
// =======================================================================
//
// The only test verifying the whole path: the agent sends JSON, the API writes
// it into columns and the chart then finds it. Right here 35 values used to
// get lost - sent every minute, ending only in the latest details snapshot.
$agent_key = $pdo->query("SELECT agent_key FROM monitors WHERE id = 2")->fetchColumn();
if (!$agent_key) {
    $agent_key = bin2hex(random_bytes(16));
    $stmt_ak = $pdo->prepare("UPDATE monitors SET agent_key = ? WHERE id = 2");
    $stmt_ak->execute([$agent_key]);
}

$agent_payload = [
    'agent_key' => $agent_key,
    'cpu' => 12.5, 'ram' => 44.0, 'hdd' => 61.0,
    // Newly stored metrics across types: latency, signal quality, counters.
    'wan_latency_ms' => 18.4,
    'dns_latency_ms' => 7.2,
    'lte_rsrq' => -11.5,
    'lte_sinr' => 9.0,
    'ups_battery_pct' => 97.0,
    'conntrack_count' => 1234,
    'ram_used_mb' => 812.5,
    'tcp_retrans' => 500,
    'fw_dropped' => 4200,
    'dns_queries' => 9000,
    // An unmeasured value - must stay NULL, not fall to zero.
    'entropy' => null,
    'oom_kills' => 'null',
];

// --- LTE backup alert (SIM / registration from the modem) ------------------
//
// The bug this guards: a HiLink modem's interface stays up with no SIM in it,
// so the old `lte_up` flag showed a working backup for nine days and nothing
// ever notified anyone. The verdict now comes from the modem's own report,
// with a two-report debounce and a latch (one alert, one recovery).
$post_agent = function (array $extra) use ($base, $agent_payload): int {
    $ch = curl_init($base . '/agent_api.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array_merge($agent_payload, $extra), JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 20,
    ]);
    curl_exec($ch);
    return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
};
// R157: a service imported on one router hid it on every other.
$pdo->exec("INSERT INTO assets (id, name) VALUES (9571, 'R157 A'), (9572, 'R157 B')");
$x157_found = json_encode(['discovered_services' => [['name' => 'kresd157', 'port' => 53, 'type' => 'dns', 'confidence' => 90]]]);
$pdo->prepare("INSERT INTO monitors (id, name, type, target, status, asset_id, last_details) VALUES
    (9571, 'R157 router A', 'openwrt', 'a.example.test', 'up', 9571, ?), (9572, 'R157 router B', 'openwrt', 'b.example.test', 'up', 9572, ?)")
    ->execute([$x157_found, $x157_found]);
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, asset_id) VALUES (9573, 'kresd157', 'port', 'a.example.test', 'up', 9571)");
[, $x157] = api_get_auth($base, 'action=discovered_services', $cookie_jar);
$x157_sources = array_values(array_map(fn ($s) => (int)$s['sourceMonitorId'], array_filter($x157['services'] ?? [], fn ($s) => $s['name'] === 'kresd157')));
check('služba hlídaná na routeru A se routeru B pořád nabídne, routeru A už ne', $x157_sources, [9572]);
$pdo->exec("DELETE FROM monitors WHERE id IN (9571, 9572, 9573)");
$pdo->exec("DELETE FROM assets WHERE id IN (9571, 9572)");

// R106: WireGuard and OpenVPN listen on UDP, which a check from the hosting
// (a TCP connect) cannot reach - the agent checks them. A web server on the
// same public router stays an active check.
$x106_found = json_encode(['discovered_services' => [
    ['name' => 'WireGuard VPN', 'type' => 'wireguard', 'port' => 51820, 'process' => '', 'confidence' => 99],
    ['name' => 'OpenVPN', 'type' => 'vpn', 'port' => 1194, 'process' => 'openvpn', 'confidence' => 99],
    ['name' => 'nginx106', 'type' => 'web', 'port' => 80, 'process' => 'nginx', 'confidence' => 90],
]]);
$pdo->prepare("INSERT INTO monitors (id, name, type, target, status, last_details) VALUES (9581, 'R106 router', 'openwrt', '1.1.1.1', 'up', ?)")
    ->execute([$x106_found]);
[, $x106] = api_get_auth($base, 'action=discovered_services', $cookie_jar);
$x106_modes = [];
foreach ($x106['services'] ?? [] as $s) {
    if ((int)$s['sourceMonitorId'] === 9581) {
        $x106_modes[$s['name']] = $s['mode'];
    }
}
ksort($x106_modes);
check('VPN na UDP kontroluje agent, web na veřejném routeru hosting (R106)', $x106_modes, ['OpenVPN' => 'agent', 'WireGuard VPN' => 'agent', 'nginx106' => 'active']);
$pdo->exec("DELETE FROM monitors WHERE id = 9581");

// A server whose agent reports into its TeamSpeak monitor. What was imported
// from it was checked on the machine's own name and down from the start.
$ds_found = json_encode(['agent_last_seen' => time(), 'hostname' => 'donald', 'discovered_services' => [
    ['name' => 'TeamSpeak', 'type' => 'teamspeak', 'port' => 10011, 'confidence' => 74, 'evidence' => ['process', 'port', 'active_verify']],
    ['name' => 'PostgreSQL', 'type' => 'postgresql', 'port' => 5432, 'confidence' => 99, 'evidence' => ['process', 'port', 'config', 'active_verify']],
    ['name' => 'Mosquitto', 'type' => 'mosquitto', 'port' => 1883, 'confidence' => 25, 'evidence' => ['config'], 'missing' => ['process', 'port']],
]]);
$pdo->exec("INSERT INTO assets (id, name) VALUES (9591, 'DS server')");
$pdo->prepare("INSERT INTO monitors (id, name, type, target, port, status, asset_id, category, agent_key, last_details) VALUES
    (9591, 'DS hlasový server', 'teamspeak', 'ds.example.test:8200', NULL, 'up', 9591, 'Test', 'k9591-agent-key', ?)")->execute([$ds_found]);
$pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, asset_id, category) VALUES
    (9592, 'DS podruhé', 'teamspeak', 'donald', 10011, 'down', 9591, 'Test'), (9593, 'DS Discord', 'discord', '123456789012345678', NULL, 'up', 9591, 'Test')");
$ds_row = fn (int $id): array => $pdo->query("SELECT type, target, port, status, asset_id FROM monitors WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC) ?: [];
try {
    $ds_offer = [];
    foreach (api_get_auth($base, 'action=discovered_services', $cookie_jar)[1]['services'] ?? [] as $s) {
        if ((int)$s['sourceMonitorId'] === 9591) {
            $ds_offer[$s['name']] = [$s['mode'], $s['target'], $s['process'], $s['importBlocked'] !== null];
        }
    }
    check('TeamSpeak zařízení se podruhé nenabídne, ostatní mají adresu zvenku a proces', $ds_offer, [
        'PostgreSQL' => ['active', 'ds.example.test', 'postgres', false], 'Mosquitto' => ['active', 'ds.example.test', null, true]]);
    // Without a port a watched one was known by its name only, and given
    // another it was offered again. One process may listen on more ports.
    $ds_names = fn (): array => array_column(array_filter(api_get_auth($base, 'action=discovered_services', $cookie_jar)[1]['services'] ?? [],
        fn (array $s): bool => (int)$s['sourceMonitorId'] === 9591), 'name');
    $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = 9591')->execute([json_encode(['agent_last_seen' => time(), 'hostname' => 'donald', 'discovered_services' => [
        ['name' => 'NUT', 'type' => 'ups', 'process' => 'upsd', 'confidence' => 90, 'evidence' => ['process']],
        ['name' => 'NUT síť', 'type' => 'ups', 'process' => 'upsd', 'port' => 3493, 'confidence' => 80, 'evidence' => ['process', 'port']],
        ['name' => 'Neznámá', 'type' => 'cosi', 'confidence' => 70, 'evidence' => ['process']]]])]);
    $ds_seen = [$ds_names()];
    $pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, asset_id, category) VALUES
        (9594, 'Záložní zdroj', 'agent_service', 'upsd', NULL, 'up', 9591, 'Test'), (9595, 'Jen port', 'agent_service', '', 1234, 'up', 9591, 'Test')");
    $ds_seen[] = $ds_names();
    $pdo->exec("INSERT INTO assets (id, name) VALUES (9592, 'DS vedle')");
    $pdo->exec('UPDATE monitors SET asset_id = 9592 WHERE id = 9594');
    $ds_seen[] = $ds_names();
    check('proces, který se na zařízení už hlídá pod jiným jménem, se znovu nenabídne', $ds_seen, [['NUT', 'NUT síť', 'Neznámá'], ['NUT síť', 'Neznámá'], ['NUT', 'NUT síť', 'Neznámá']]);
    $pdo->exec('DELETE FROM monitors WHERE id IN (9594, 9595)');
    $pdo->exec('DELETE FROM assets WHERE id = 9592');
    $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = 9591')->execute([$ds_found]);

    $ds_import = fn (array $more): array => api_post($base, 'action=import_discovered_service', $more + ['name' => 'DS databáze', 'type' => 'postgresql',
        'port' => 5432, 'target' => 'nonexistent.invalid', 'process' => 'postgres', 'mode' => 'active', 'sourceMonitorId' => 9591], $cookie_jar);
    [$ds_code, $ds_new] = $ds_import([]);
    $ds_id = (int)($ds_new['id'] ?? 0);
    check('kam se hosting nepřipojí, to hlídá agent', [$ds_code, $ds_new['agentTookOver'] ?? null, $ds_row($ds_id)],
        [200, true, ['type' => 'agent_service', 'target' => 'postgres', 'port' => 5432, 'status' => 'unknown', 'asset_id' => 9591]]);
    check_true('a událost to říká', str_contains((string)$pdo->query("SELECT description FROM monitor_events WHERE monitor_id = {$ds_id}")->fetchColumn(), 'hlídá ji agent'));
    [$ds_code, $ds_refused] = $ds_import(['name' => 'DS bez procesu', 'type' => 'web', 'port' => null, 'process' => '']);
    check('bez procesu a portu import skončí důvodem a nic nezaloží', [$ds_code, str_contains((string)($ds_refused['error'] ?? ''), 'nejde připojit'),
        (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE name = 'DS bez procesu'")->fetchColumn()], [400, true, 0]);
    [$ds_code] = $ds_import(['name' => 'DS jméno stroje', 'target' => 'donald']);
    check('jméno stroje import odmítne', $ds_code, 400);

    // The agent of a TeamSpeak monitor judges them like the one of a server.
    $ds_report = function (array $processes, array $more = []) use ($base, $agent_payload): int {
        return bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode(
            $more + ['agent_key' => 'k9591-agent-key', 'processes' => $processes, 'ports' => [22, 10011]] + $agent_payload))[0];
    };
    check('hlášení do monitoru TeamSpeaku posoudí hlídaný proces', [$ds_report(['ts3server', 'postgres']), $ds_row($ds_id)['status'] ?? null], [200, 'up']);
    $ds_report(['ts3server']);
    $ds_report(['ts3server']);
    check('proces, který zmizel, je výpadek', $ds_row($ds_id)['status'] ?? null, 'down');

    $ds_flags = function () use ($base, $cookie_jar): array {
        $flags = [];
        foreach (api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? [] as $m) {
            if (in_array((int)$m['id'], [9591, 9592, 9593], true)) {
                $flags[(int)$m['id']] = !empty($m['unreachableTarget']);
            }
        }
        ksort($flags);
        return $flags;
    };
    check('nedosažitelný cíl: jméno stroje ano, veřejná adresa a číslo Discordu ne', $ds_flags(), [9591 => false, 9592 => true, 9593 => false]);
    $pdo->exec("UPDATE monitors SET target = 'donald' WHERE id = 9591");
    check('monitoru s jediným agentem zařízení se převod nenabídne', $ds_flags(), [9591 => false, 9592 => true, 9593 => false]);
    check('a převést nejde, přišel by o agenta', [api_post($base, 'action=convert_to_agent_check', ['id' => 9591, 'process' => 'ts3server'], $cookie_jar)[0],
        $ds_row(9591)['type'] ?? null], [400, 'teamspeak']);
    check('druhý monitor převezme agent TeamSpeaku', [api_post($base, 'action=convert_to_agent_check', ['id' => 9592, 'process' => 'ts3server'], $cookie_jar)[0],
        $ds_report(['ts3server']), array_slice($ds_row(9592), 0, 4)], [200, 200, ['type' => 'agent_service', 'target' => 'ts3server', 'port' => 10011, 'status' => 'up']]);
    check('a převodem nezmizí z veřejné stránky', in_array(9592, array_map('intval', array_column(api_get($base, 'action=monitors&scope=public')[1]['monitors'] ?? [], 'id')), true), true);

    // The check from the hosting and the agent write into one monitor. The agent's own version is not that of the
    // game, and the public page called it so until the next check.
    $ds_details = fn (int $id): array => json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = {$id}")->fetchColumn(), true) ?: [];
    $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = 9591')->execute([json_encode(['version' => '3.13.7 [Build: 1]', 'agent_last_seen' => time() - 300])]);
    $ds_report(['ts3server'], ['version' => '0.1.7']);
    check('verze hry přežije hlášení agenta, ten má svoji', [$ds_details(9591)['version'] ?? null, $ds_details(9591)['agent_version'] ?? null], ['3.13.7 [Build: 1]', '0.1.7']);
    // Whether the TeamSpeak runs is said by the newest report alone (the advice in monitor_server.php).
    $ds_report(['ts3server'], ['ts3_process' => ['pid' => 812, 'cpu' => 1.5, 'ram_mb' => 90]]);
    $ds_pid = $ds_details(9591)['ts3_process']['pid'] ?? null;
    $ds_report(['ts3server'], ['ts3_process' => null]);
    check('proces TeamSpeaku, který skončil, v údajích nezůstane', [$ds_pid, $ds_details(9591)['ts3_process']['pid'] ?? null], [812, null]);

    // The app asks the same way: an agent reports there when the list says when (hasAgent in lib/monitor-type.ts).
    $ds_seen = array_column(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? [], 'agentLastSeen', 'id');
    check('seznam monitorů říká, kdy hlásil agent do monitoru TeamSpeaku', [is_int($ds_seen[9591] ?? null) && abs($ds_seen[9591] - time()) < 60, array_key_exists(9593, $ds_seen), $ds_seen[9593] ?? null], [true, true, null]);

    // A tile of a machine is offered by its agent, not by the type of its monitor.
    $pdo->exec('INSERT INTO vps_metrics (monitor_id, cpu_usage) VALUES (9593, 5)');
    $ds_tiles = array_column(api_get_auth($base, 'action=dashboard_layout', $cookie_jar)[1]['catalog'] ?? [], 'available', 'key');
    check('dlaždici stroje nabídne TeamSpeak s agentem, Discord ne', [$ds_tiles['metric_cpu_9591'] ?? null, $ds_tiles['metric_ram_9591'] ?? null, isset($ds_tiles['metric_cpu_9593'])], [true, true, false]);

    // Between two reports of the agent the check adds a row a minute with the load and the people only.
    $pdo->exec('DELETE FROM vps_metrics WHERE monitor_id = 9591');
    [$ds_rows, $ds_total] = [[], 1000];
    for ($i = 0; $i < 30; $i++) {
        $ds_total += 10 + $i;
        $ds_ago = (30 - $i) * 300;
        $ds_rows[] = "(9591, 10, 1234, {$ds_total}, " . 3 * $ds_total . ", NULL, NOW() - INTERVAL {$ds_ago} SECOND)";
        foreach ([60, 120, 180, 240] as $ds_later) {
            $ds_rows[] = '(9591, 10, NULL, NULL, NULL, 3, NOW() - INTERVAL ' . ($ds_ago - $ds_later) . ' SECOND)';
        }
    }
    $pdo->exec('INSERT INTO vps_metrics (monitor_id, cpu_usage, conntrack_count, tcp_retrans, fw_dropped, ts_clients_online, checked_at) VALUES ' . implode(', ', $ds_rows));
    $ds_related = array_column(api_get_auth($base, 'action=metric_detail&monitor_id=9591&metric=cpu', $cookie_jar)[1]['related'] ?? [], 'latest', 'key');
    check('související metriky mají poslední hodnotu agenta i mezi jeho hlášeními, počítadlo přírůstek',
        [$ds_related['conntrack_count'] ?? null, $ds_related['tcp_retrans'] ?? null, $ds_related['ts_clients'] ?? null], [1234, 39, 3]);
    $ds_pairs = array_column(api_get_auth($base, 'action=metric_correlations&monitor_id=9591&metric=tcp_retrans&period=24h&all=1', $cookie_jar)[1]['correlations'] ?? [], null, 'key');
    check('korelace počítadel jdou přes řádky kontroly', [$ds_pairs['fw_dropped']['r'] ?? null, $ds_pairs['fw_dropped']['pairs'] ?? null], [1, 29]);
    $pdo->exec('DELETE FROM vps_metrics WHERE monitor_id = 9591 AND conntrack_count IS NOT NULL AND checked_at > NOW() - INTERVAL 20 MINUTE');
    $ds_related = array_column(api_get_auth($base, 'action=metric_detail&monitor_id=9591&metric=cpu', $cookie_jar)[1]['related'] ?? [], 'latest', 'key');
    check('po dvaceti minutách bez agenta se jeho metriky nenabízejí', [isset($ds_related['conntrack_count']), $ds_related['ts_clients'] ?? null], [false, 3]);

    // Another type is another check: what the old one found says nothing about it.
    $ds_was = ['ssl_days_remaining' => 3, 'cert_state' => 'expired', 'cpanel_stats' => ['processes' => 4], 'last_ssl_warn' => 1, 'latency_alert_sent' => true];
    $ds_agent_was = ['agent_last_seen' => time() - 60, 'cpu' => 7, 'cpu_alert_sent' => true];
    $ds_retype = function (string $status, array $details, array $more) use ($pdo, $base, $cookie_jar, $ds_details): array {
        $pdo->prepare("REPLACE INTO monitors (id, name, type, target, status, asset_id, category, last_checked, last_status_change, last_details, maintenance)
            VALUES (9594, 'DS web', 'web', 'https://ds.example.test', ?, 9591, 'Test', NOW(), '2026-10-01 12:00:00', ?, ?)")->execute([$status, json_encode($details), (int)($status === 'maintenance')]);
        [$code] = api_post($base, 'action=save_monitor', $more + ['id' => 9594, 'name' => 'DS web', 'type' => 'web', 'target' => 'https://ds.example.test', 'asset_id' => 9591,
            'maintenance' => $status === 'maintenance'], $cookie_jar);
        $row = $pdo->query('SELECT type, status, last_checked, last_status_change FROM monitors WHERE id = 9594')->fetch();
        return [$code, $row['type'], $row['status'], $row['last_checked'] !== null, $row['last_status_change'] !== '2026-10-01 12:00:00', array_keys($ds_details(9594))];
    };
    check('stejný typ nic nemění', $ds_retype('up', $ds_was, []), [200, 'web', 'up', true, false, array_keys($ds_was)]);
    check('ani napsaný velkými písmeny', $ds_retype('up', $ds_was, ['type' => ' WEB ']), [200, 'web', 'up', true, false, array_keys($ds_was)]);
    check('z webu server: stav neznámý, certifikát a ostatní nálezy webu pryč', $ds_retype('up', $ds_was, ['type' => 'vps', 'target' => '']), [200, 'vps', 'unknown', false, true, []]);
    check('z webu heartbeat také', $ds_retype('down', $ds_was, ['type' => 'heartbeat', 'target' => '', 'heartbeat_interval' => 3600]), [200, 'heartbeat', 'unknown', false, true, []]);
    check('co hlásí agent, zůstane', $ds_retype('up', $ds_agent_was + $ds_was, ['type' => 'vps', 'target' => '']), [200, 'vps', 'unknown', false, true, array_keys($ds_agent_was)]);
    check('údržba změnou typu nekončí', $ds_retype('maintenance', $ds_was, ['type' => 'vps', 'target' => '']), [200, 'vps', 'maintenance', false, false, []]);
    // The page reads the stages of the last check, those of the website say nothing about a server.
    $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, check_stages, source) VALUES (9594, 'up', ?, 'cron')")->execute([json_encode(['tls' => ['state' => 'expired']])]);
    $ds_retype('up', $ds_was, ['type' => 'vps', 'target' => '']);
    check('poslední řádek historie je nový začátek', $pdo->query('SELECT status, check_stages, error_message FROM monitor_logs WHERE monitor_id = 9594 ORDER BY id DESC LIMIT 1')->fetch(),
        ['status' => 'unknown', 'check_stages' => null, 'error_message' => 'Monitor má jiný typ a čeká na první výsledek.']);
} finally {
    $ds_ids = implode(',', array_map('intval', $pdo->query("SELECT id FROM monitors WHERE asset_id = 9591")->fetchAll(PDO::FETCH_COLUMN)) ?: [0]);
    foreach (['monitor_logs', 'vps_metrics', 'monitor_events', 'process_samples', 'incidents'] as $ds_table) {
        $pdo->exec("DELETE FROM {$ds_table} WHERE monitor_id IN ({$ds_ids})");
    }
    $pdo->exec("DELETE FROM monitors WHERE id IN ({$ds_ids})");
    $pdo->exec("DELETE FROM assets WHERE id = 9591");
}

// --- A service under its server (monitor_server.php) ---
// Two shapes: a server with a TeamSpeak checked from outside and a process its
// agent looks after (9661 to 9663), and a TeamSpeak that the agent reports into
// itself, with a process beside it (9665 and 9666). Each has something more that
// answers from outside, not asked about before the end (9664 and 9667).
$sv_ids = '9661, 9662, 9663, 9664, 9665, 9666, 9667';
$sv_cleanup = function () use ($pdo, $sv_ids): void {
    foreach (['notification_log', 'monitor_logs', 'monitor_events', 'incidents', 'monitor_users'] as $sv_table) {
        $pdo->exec("DELETE FROM {$sv_table} WHERE monitor_id IN ({$sv_ids})");
    }
    $pdo->exec("DELETE FROM monitors WHERE id IN ({$sv_ids})");
    $pdo->exec('DELETE FROM assets WHERE id IN (9671, 9675)');
    $pdo->exec("DELETE FROM users WHERE username = 'sv_tester'");
};
$sv_cleanup();
$pdo->exec("INSERT INTO assets (id, name) VALUES (9671, 'SV stroj'), (9675, 'SV Donald')");
$pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, asset_id, category, is_public, agent_key) VALUES
    (9661, 'SV web01', 'vps', 'sv-web01', NULL, 'up', 9671, 'Test', 0, 'k9661-agent-key'), (9662, 'SV hlas', 'teamspeak', 'sv.example.test', NULL, 'up', 9671, 'Test', 1, 'k9662-agent-key'),
    (9663, 'SV broker', 'agent_service', 'mosquitto', 1883, 'up', 9671, 'Test', 1, 'k9663-agent-key'), (9665, 'SV Donald', 'teamspeak', 'sv2.example.test', NULL, 'up', 9675, 'Test', 0, 'k9665-agent-key'),
    (9666, 'SV proces', 'agent_service', 'mysqld', NULL, 'up', 9675, 'Test', 0, 'k9666-agent-key'),
    (9664, 'SV web', 'web', 'https://sv.example.test', NULL, 'unknown', 9671, 'Test', 0, 'k9664-agent-key'), (9667, 'SV port', 'port', 'sv2.example.test', 443, 'unknown', 9675, 'Test', 0, 'k9667-agent-key')");
/** Status, minutes since its change and since the last check, and since the agent's report. */
$sv_put = function (array $states) use ($pdo): void {
    foreach ($states as $id => [$status, $changed, $checked, $agent]) {
        $pdo->prepare('UPDATE monitors SET status = ?, last_status_change = NOW() - INTERVAL ? MINUTE, last_checked = NOW() - INTERVAL ? MINUTE, last_details = ? WHERE id = ?')
            ->execute([$status, $changed, $checked, $agent === null ? null : json_encode(['agent_last_seen' => time() - 60 * $agent]), $id]);
    }
};
$sv_list = fn (string $jar, string $more = ''): array => array_column(api_get_auth($base, "action=monitors{$more}", $jar)[1]['monitors'] ?? [], null, 'id');
/** What the list, the monitor's page and the findings say of one monitor. */
$sv_says = function (int $id, string $jar) use ($base, $sv_list): array {
    $row = $sv_list($jar)[$id] ?? [];
    $page = api_get_auth($base, "action=monitor_insights&monitor_id={$id}&lang=cs", $jar)[1];
    $all = api_get_auth($base, 'action=findings&limit=500&lang=cs', $jar)[1]['findings'] ?? [];
    $own = api_get_auth($base, "action=findings&monitor_id={$id}&lang=cs", $jar)[1]['findings'] ?? [];
    $states = fn (array $findings): array => array_values(array_map(fn (array $f): array => [$f['kind'], $f['action']],
        array_filter($findings, fn (array $f): bool => $f['monitorId'] === $id && $f['source'] === 'status')));
    return ['stav' => [$row['status'] ?? null, $row['statusKey'] ?? null, $page['status']['key'] ?? null], 'server' => isset($row['server']) ? [$row['server']['name'], $row['server']['state']] : null,
        's ním' => $row['downWithServer'] ?? null, 'rada' => $page['advice'] ?? null, 'nálezy' => $states($all), 'na stránce totéž' => $states($own) === $states($all),
        'tipy' => array_values(array_filter(array_map(fn (array $f): string => $f['kind'], $own), fn (string $kind): bool => str_starts_with($kind, 'knowledge_tip_ts3_')))];
};
$sv_stored = fn (): array => [$pdo->query("SELECT id, status, last_status_change, last_checked FROM monitors WHERE id IN ({$sv_ids}) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
    ...array_map(fn (string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn(), ['incidents', 'notification_log', 'monitor_logs', 'monitor_events'])];
$sv_jar = tempnam(sys_get_temp_dir(), 'bk_test_sv');
try {
    // The TeamSpeak crashes and its server goes on.
    $sv_put([9661 => ['up', 9000, 1, 1], 9662 => ['down', 5, 0, null], 9663 => ['up', 9000, 1, null], 9665 => ['down', 5, 0, 2], 9666 => ['up', 9000, 2, null]]);
    $sv_runs = 'běží, ale tahle služba neodpovídá. Je potřeba se na ni podívat přímo na serveru, většinou pomůže restart.';
    check('TeamSpeak spadl sám: server se hlásí a všude je táž rada', $sv_says(9662, $cookie_jar), ['stav' => ['down', 'down', 'down'], 'server' => ['SV web01', 'up'],
        's ním' => false, 'rada' => "Server SV web01 {$sv_runs}", 'nálezy' => [['status_down', "Server SV web01 {$sv_runs}"]], 'na stránce totéž' => true, 'tipy' => []]);
    $sv_calm = ['stav' => ['up', 'up', 'up'], 'server' => null, 's ním' => false, 'rada' => null, 'nálezy' => [], 'na stránce totéž' => true, 'tipy' => []];
    check('ani server, ani druhá služba dole nejsou', [$sv_says(9661, $cookie_jar), $sv_says(9663, $cookie_jar)], [$sv_calm, array_replace($sv_calm, ['server' => ['SV web01', 'up']])]);
    check('TeamSpeak s vlastním agentem totéž bez jména, proces vedle něj běží', [$sv_says(9665, $cookie_jar), $sv_says(9666, $cookie_jar)],
        [['stav' => ['down', 'down', 'down'], 'server' => null, 's ním' => false, 'rada' => "Server {$sv_runs}", 'nálezy' => [['status_down', "Server {$sv_runs}"]], 'na stránce totéž' => true, 'tipy' => []],
            array_replace($sv_calm, ['server' => ['SV Donald', 'up']])]);
    check('stránka nikde neříká, že má server výpadek', str_contains((string)json_encode([$sv_list($cookie_jar), api_get_auth($base, 'action=findings&limit=500&lang=cs', $cookie_jar)[1]], JSON_UNESCAPED_UNICODE), 'SV web01 má výpadek'), false);

    // The whole server goes, and only the outage of what is checked from outside is stored.
    $sv_put([9661 => ['down', 10, 60, 60], 9662 => ['down', 58, 0, null], 9663 => ['unknown', 10, 60, null], 9665 => ['down', 12, 0, 14], 9666 => ['up', 9000, 14, null]]);
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, checked_at) VALUES (9663, 'up', NOW() - INTERVAL 2 HOUR)");
    $sv_before = $sv_stored();
    $sv_out = 'má výpadek, a s ním i tahle služba. Nejdřív je potřeba zprovoznit server.';
    $sv_fell = ['stav' => ['down', 'down', 'down'], 'server' => ['SV web01', 'down'], 's ním' => true, 'rada' => "Server SV web01 {$sv_out}",
        'nálezy' => [['status_down', "Server SV web01 {$sv_out}"]], 'na stránce totéž' => true, 'tipy' => []];
    check('server má výpadek a služba, kterou hlídá agent, s ním', $sv_says(9663, $cookie_jar), $sv_fell);
    $sv_lost = 'Server se neozývá. Je potřeba zjistit, jestli běží a jestli má připojení k internetu.';
    check('u serveru samotného stojí, co zjistit', array_slice($sv_says(9661, $cookie_jar), 0, 5), ['stav' => ['down', 'down', 'down'], 'server' => null, 's ním' => false, 'rada' => $sv_lost, 'nálezy' => [['status_down', $sv_lost]]]);
    check('TeamSpeak má výpadek svůj, rada je táž', $sv_says(9662, $cookie_jar), array_replace($sv_fell, ['s ním' => false]));
    check('i u agenta v TeamSpeaku', [$sv_says(9665, $cookie_jar), $sv_says(9666, $cookie_jar)],
        [array_replace($sv_fell, ['server' => null, 's ním' => false, 'rada' => "Server {$sv_out}", 'nálezy' => [['status_down', "Server {$sv_out}"]]]),
            array_replace($sv_fell, ['server' => ['SV Donald', 'down'], 'rada' => "Server SV Donald {$sv_out}", 'nálezy' => [['status_down', "Server SV Donald {$sv_out}"]]])]);
    $sv_rows = $sv_list($cookie_jar);
    // The list is asked without a language and answers in that of the last call that named one.
    $sv_told = fn (string $lang): array => [api_get_auth($base, "action=monitor_insights&monitor_id=9663&lang={$lang}", $cookie_jar)[1]['advice'] ?? null, $sv_list($cookie_jar)[9663]['advice'] ?? null];
    check('větu dostane stránka ve svém jazyce, seznam jen druh rady', [$sv_told('en'), $sv_told('cs')],
        [['Server SV web01 is down, and this service with it. Get the server running first.', 'out'], ["Server SV web01 {$sv_out}", 'out']]);
    check('výpadek služby začíná výpadkem serveru, dostupnost ani odezvu nemá', [$sv_rows[9663]['lastStatusChange'] ?? 0, $sv_rows[9663]['server']['since'] ?? 1, $sv_rows[9663]['uptimeSeconds'] ?? null,
        $sv_rows[9663]['responseMs'] ?? null], [$sv_rows[9661]['lastStatusChange'] ?? 2, $sv_rows[9661]['lastStatusChange'] ?? 2, null, null]);
    $sv_page = api_get_auth($base, 'action=monitor_insights&monitor_id=9663&lang=cs', $cookie_jar)[1];
    $sv_health = array_column(api_get_auth($base, 'action=health', $cookie_jar)[1]['assets'] ?? [], null, 'monitorId')[9663] ?? [];
    check('věta souhrnu mluví o výpadku, skóre zdraví je dál z uloženého stavu', [$sv_page['statusSentence'] ?? null, $sv_page['health']['score'] ?? null,
        array_values(array_intersect(['status_down', 'status_unknown_stale'], array_column($sv_page['health']['deductions'] ?? [], 'kind')))], ['SV broker je aktuálně nedostupný.', $sv_health['score'] ?? 'nic', ['status_unknown_stale']]);
    $sv_public = array_column(api_get($base, 'action=monitors&scope=public')[1]['monitors'] ?? [], null, 'id');
    check('veřejná stránka ukazuje stav vlastní kontroly a o serveru neví', [$sv_public[9663]['status'] ?? null, array_intersect(['server', 'downWithServer', 'advice'], array_keys($sv_public[9663] ?? [])), isset($sv_public[9661])], ['unknown', [], false]);
    check('nic z toho se neuložilo, neotevřelo incident ani neposlalo zprávu', $sv_stored(), $sv_before);

    // Whoever sees the services only learns that their server is down, not which one it is.
    api_post($base, 'action=save_user', ['username' => 'sv_tester', 'email' => 'sv@example.com', 'role' => 'user', 'password' => 'SvTester123!', 'monitor_ids' => [9662, 9663]], $cookie_jar);
    $sv_uid = (int)$pdo->query("SELECT id FROM users WHERE username = 'sv_tester'")->fetchColumn();
    $pdo->exec("REPLACE INTO monitor_users (monitor_id, user_id) VALUES (9662, {$sv_uid}), (9663, {$sv_uid})");
    api_post($base, 'action=login', ['username' => 'sv_tester', 'password' => 'SvTester123!'], $sv_jar, '');
    check('uživatel jen se službami: výpadek a rada beze jména serveru', $sv_says(9663, $sv_jar), array_replace($sv_fell, ['server' => null, 'rada' => "Server {$sv_out}", 'nálezy' => [['status_down', "Server {$sv_out}"]]]));
    $sv_raw = implode(' ', array_map(fn (string $query): string => (string)api_get_auth($base, $query, $sv_jar)[2],
        ['action=monitors', 'action=findings&limit=500&lang=cs', 'action=monitor_insights&monitor_id=9662&lang=cs', 'action=monitor_insights&monitor_id=9663&lang=cs']));
    check('jméno serveru v odpovědích není', [str_contains($sv_raw, 'SV broker'), str_contains($sv_raw, 'web01'), str_contains($sv_raw, '9661')], [true, false, false]);
    $sv_windows = function (string $more, string $jar) use ($base): array {
        [$code, $answer] = api_get_auth($base, "action=uptime_windows{$more}", $jar);
        return [$code, array_keys($answer['windows'] ?? [])];
    };
    check('dostupnost po oknech má uživatel jen u svých, na cizí se nedostane', [$sv_windows('', $sv_jar), $sv_windows('&monitor_id=9663', $sv_jar), $sv_windows('&monitor_id=9661', $sv_jar)],
        [[200, [9663]], [200, [9663]], [404, []]]);
    $pdo->exec("REPLACE INTO monitor_users (monitor_id, user_id) VALUES (9661, {$sv_uid})");
    check('kdo vidí i server, vidí i jeho jméno', [array_keys($sv_list($sv_jar)), $sv_says(9663, $sv_jar)], [[9661, 9662, 9663], $sv_fell]);

    // Only the agent stopped: the TeamSpeak answers from outside, so the machine most likely runs.
    $sv_put([9662 => ['up', 9000, 0, null]]);
    $sv_alive = 'Server nejspíš běží, něco na něm pořád odpovídá. Přestal z něj hlásit agent, je potřeba ho zkontrolovat přímo na serveru.';
    check('zmlkl jen agent: server nejspíš běží a jeho služba s ním dole není', [array_slice($sv_says(9661, $cookie_jar), 0, 5), $sv_list($cookie_jar)[9661]['advice'] ?? null, array_slice($sv_says(9663, $cookie_jar), 0, 4)],
        [['stav' => ['down', 'down', 'down'], 'server' => null, 's ním' => false, 'rada' => $sv_alive, 'nálezy' => [['status_down', $sv_alive]]], 'agent',
            ['stav' => ['unknown', 'unknown_stale', 'unknown_stale'], 'server' => ['SV web01', 'agent_silent'], 's ním' => false, 'rada' => null]]);

    // Only a website answers, as one behind a CDN does also without its server.
    // Nobody may claim by that that the server runs, and a silent agent restarts nothing.
    $sv_put([9662 => ['down', 5, 0, null], 9664 => ['up', 9000, 0, null], 9665 => ['down', 12, 0, 14], 9667 => ['up', 9000, 0, null]]);
    $sv_likely = 'nejspíš běží, něco na něm pořád odpovídá. Na tuhle službu je potřeba se podívat přímo na serveru.';
    $sv_down = fn (?array $server, string $advice): array => ['stav' => ['down', 'down', 'down'], 'server' => $server, 's ním' => false, 'rada' => $advice, 'nálezy' => [['status_down', $advice]]];
    $sv_kind = fn (int $id): array => [array_slice($sv_says($id, $cookie_jar), 0, 5), $sv_list($cookie_jar)[$id]['advice'] ?? null];
    check('agent mlčí a odpovídá jen web: o spadlé službě se netvrdí, že její server běží', [$sv_kind(9662), $sv_kind(9665)],
        [[$sv_down(['SV web01', 'agent_silent'], "Server SV web01 {$sv_likely}"), 'agent'], [$sv_down(null, "Server {$sv_likely}"), 'agent']]);
    $sv_put([9661 => ['up', 9000, 4, 4], 9662 => ['down', 1, 0, null]]);
    check('spadla po posledním slově agenta: totéž, ale agent ještě mlčet nemusí', $sv_kind(9662), [$sv_down(['SV web01', 'up'], "Server SV web01 {$sv_likely}"), 'likely']);
    $sv_put([9661 => ['up', 9000, 0, 0]]);
    check('agent se ozval, server běží', $sv_kind(9662), [$sv_down(['SV web01', 'up'], "Server SV web01 {$sv_runs}"), 'runs']);
    // The agent sees the TeamSpeak run, and then the hosting has only the machine's own name to ask.
    $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = 9661')->execute([json_encode(['agent_last_seen' => time(), 'ts3_process' => ['pid' => 812]])]);
    check('agent TeamSpeak vidí, jen neodpovídá zvenku', $sv_kind(9662), [$sv_down(['SV web01', 'up'],
        'Server SV web01 běží a agent na něm tuhle službu vidí, jen neodpovídá zvenku. Nejdřív je potřeba zkontrolovat její port a firewall na serveru, restart až potom.'), 'closed']);
    $pdo->exec("UPDATE monitors SET target = 'donald' WHERE id = 9662");
    $sv_reach = 'Hosting se na adresu téhle služby nedostane, takže neví, jestli běží. Restart nepomůže, zadejte veřejnou adresu, nebo ať ji hlídá agent na serveru.';
    $sv_kinds = fn (): array => array_column(array_filter(api_get_auth($base, 'action=findings&limit=500&lang=cs', $cookie_jar)[1]['findings'] ?? [], fn (array $f): bool => $f['monitorId'] === 9662), 'kind');
    check('na adresu se hosting nedostane: rada je jiná a o adrese je řeč jednou', [$sv_kind(9662), in_array('unreachable', $sv_kinds(), true)], [[$sv_down(['SV web01', 'up'], $sv_reach), 'reach'], false]);
    $sv_put([9662 => ['up', 5, 0, null]]);
    check('dokud služba dole není, o adrese mluví nález', in_array('unreachable', $sv_kinds(), true), true);
    $pdo->exec("UPDATE monitors SET target = 'sv.example.test', status = 'down', last_status_change = NOW() - INTERVAL 1 MINUTE WHERE id = 9662");

    // It is back: the agent's first word about the service decides again.
    $sv_put([9661 => ['up', 1, 1, 1]]);
    check('server je zpátky a o službě se čeká na slovo agenta', array_slice($sv_says(9663, $cookie_jar), 0, 4), ['stav' => ['unknown', 'unknown_stale', 'unknown_stale'], 'server' => ['SV web01', 'up'], 's ním' => false, 'rada' => null]);
    $pdo->exec('UPDATE monitors SET archived_at = NOW() WHERE id = 9661');
    check('server v archivu o službě nic neříká', [$sv_says(9663, $cookie_jar)['server'], $sv_list($cookie_jar, '&archived=1')[9661]['server'] ?? null], [null, null]);
    // The other way round: the server is down, and the service is not watched any more.
    $sv_put([9661 => ['down', 10, 60, 60], 9662 => ['down', 58, 0, null], 9663 => ['up', 9000, 60, null], 9664 => ['down', 58, 0, null]]);
    $pdo->exec('UPDATE monitors SET archived_at = IF(id = 9663, NOW(), NULL) WHERE id IN (9661, 9663)');
    $sv_page = api_get_auth($base, 'action=monitor_insights&monitor_id=9663&lang=cs', $cookie_jar)[1];
    check('ani výpadek serveru o službě v archivu', [$sv_page['advice'] ?? null, $sv_page['status']['key'] ?? null, $sv_page['statusSentence'] ?? null], [null, 'up', 'SV broker je v archivu, nekontroluje se.']);
} finally {
    @unlink($sv_jar);
    $sv_cleanup();
}

// --- A monitor put under a server in the form, and taken off it ---
$mv = [];
$mv_of = function (string $who) use ($pdo, &$mv): array {
    return $pdo->query("SELECT name, type, target, port, asset_id, restart_service FROM monitors WHERE id = {$mv[$who]['id']}")->fetch(PDO::FETCH_ASSOC) ?: [];
};
/** Saves a monitor as the form does, on the device it has or the one in $with. The code and the error. */
$mv_save = function (string $who, array $with = []) use ($base, $cookie_jar, $mv_of, &$mv): array {
    [$code, $body] = api_post($base, 'action=save_monitor', $with + ['id' => $mv[$who]['id']] + $mv_of($who), $cookie_jar);
    return [$code, $body['error'] ?? null];
};
/** The name of its device, whether it is the server there, and the server it runs on. */
$mv_place = function (string ...$names) use ($pdo, $sv_list, $cookie_jar, $mv_of, &$mv): array {
    $rows = $sv_list($cookie_jar);
    return array_map(fn (string $who): array => [$pdo->query('SELECT name FROM assets WHERE id = ' . (int)$mv_of($who)['asset_id'])->fetchColumn(),
        $rows[$mv[$who]['id']]['isServer'] ?? null, $rows[$mv[$who]['id']]['server']['name'] ?? null], $names);
};
$mv_asset = function (string $who) use (&$mv): array {
    return ['asset_id' => $mv[$who]['asset_id']];
};
try {
    foreach (['web01' => 'vps', 'web02' => 'vps', 'hlas' => 'teamspeak', 'Donald' => 'teamspeak'] as $mv_name => $mv_type) {
        $mv[$mv_name] = bk_monitor_create($pdo, ['name' => "MV {$mv_name}", 'type' => $mv_type, 'target' => 'mv.example.test']);
    }
    $mv['broker'] = bk_monitor_create($pdo, ['name' => 'MV broker', 'type' => 'agent_service', 'target' => 'mosquitto'], $mv['web01']['asset_id']);
    $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = ?')->execute([json_encode(['agent_last_seen' => time()]), $mv['Donald']['id']]);
    check('server je ten, do kterého hlásí agent, i když je to TeamSpeak', $mv_place('web01', 'hlas', 'Donald', 'broker'),
        [['MV web01', true, null], ['MV hlas', false, null], ['MV Donald', true, null], ['MV web01', false, 'MV web01']]);

    check('monitor jde zařadit pod server a jeho prázdné zařízení zmizí', [$mv_save('hlas', $mv_asset('web01')), $mv_place('hlas'),
        (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE id = {$mv['hlas']['asset_id']}")->fetchColumn()], [[200, null], [['MV web01', false, 'MV web01']], 0]);
    check('další uložení ho tam nechá', [$mv_save('hlas'), $mv_place('hlas')], [[200, null], [['MV web01', false, 'MV web01']]]);
    check('a jde zase osamostatnit', [$mv_save('hlas', ['asset_id' => null, 'new_asset_name' => 'MV hlas']), $mv_place('hlas')], [[200, null], [['MV hlas', false, null]]]);

    // A service the agent looks after goes nowhere without one.
    $mv['hlas']['asset_id'] = (int)$mv_of('hlas')['asset_id'];
    $mv_assets = fn (): int => (int)$pdo->query('SELECT COUNT(*) FROM assets')->fetchColumn();
    $mv_before = $mv_assets();
    $mv_no_agent = [400, 'Tuhle službu hlídá agent, takže musí být na serveru, ze kterého nějaký hlásí.'];
    check('služba pod agentem nejde osamostatnit ani dát tam, kde agent není', [$mv_save('broker', ['asset_id' => null]), $mv_save('broker', ['asset_id' => null, 'new_asset_name' => 'MV sama']),
        $mv_save('broker', ['new_asset_name' => 'MV sama']), $mv_save('broker', $mv_asset('hlas')), $mv_place('broker'), $mv_assets()],
        [$mv_no_agent, $mv_no_agent, $mv_no_agent, $mv_no_agent, [['MV web01', false, 'MV web01']], $mv_before]);
    // Its restart by itself was allowed on the first server only.
    $pdo->exec("UPDATE monitors SET restart_service = 'mosquitto' WHERE id = {$mv['broker']['id']}");
    $mv_rule = fn (): array => [$mv_of('broker')['restart_service'],
        $pdo->query("SELECT action FROM audit_log WHERE target_type = 'monitor' AND target_id = {$mv['broker']['id']} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)];
    check('uložení na místě pravidlo o restartu nechá', [$mv_save('broker')[0], $mv_rule()], [200, ['mosquitto', ['monitor_updated']]]);
    check('na jiném serveru ho hlídá tamní agent a pravidlo o restartu skončí', [$mv_save('broker', $mv_asset('web02')), $mv_place('broker'), $mv_rule()],
        [[200, null], [['MV web02', false, 'MV web02']], [null, ['monitor_updated', 'monitor_updated', 'service_restart_off']]]);

    // The link to the hosting's panel hangs on the device, with who may use it.
    $mv_hosted = $mv['hlas']['asset_id'];
    $pdo->exec("INSERT INTO hosting_links (asset_id, panel_origin, api_key, api_hash) VALUES ({$mv_hosted}, 'https://panel.example.test', 'x', 'y')");
    $mv_links = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM hosting_links WHERE asset_id = {$mv_hosted}")->fetchColumn();
    $mv_hosting = [409, 'Zařízení tohoto monitoru je propojené s panelem hostingu a jiný monitor na něm není. Přesunem by propojení zmizelo. Nejdřív ho v nastavení monitoru odeberte, potom ho založte u serveru.'];
    check('poslední monitor zařízení s panelem hostingu se nepřesune', [$mv_save('hlas', $mv_asset('web01')), $mv_place('hlas'), $mv_links()], [$mv_hosting, [['MV hlas', false, null]], 1]);
    $mv['web'] = bk_monitor_create($pdo, ['name' => 'MV web', 'type' => 'web', 'target' => 'https://mv.example.test'], $mv_hosted);
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$mv['web']['id']}");
    check('ani když na něm zůstane jen něco v archivu', [$mv_save('hlas', $mv_asset('web01')), $mv_links()], [$mv_hosting, 1]);
    $pdo->exec("UPDATE monitors SET archived_at = NULL WHERE id = {$mv['web']['id']}");
    check('když na něm něco zůstane, přesune se a propojení je dál u něj', [$mv_save('hlas', $mv_asset('web01')), $mv_place('hlas'), $mv_links()], [[200, null], [['MV web01', false, 'MV web01']], 1]);
} finally {
    $mv_ids = implode(',', array_column($mv, 'id') ?: [0]);
    foreach (['monitor_events', 'monitor_logs'] as $mv_table) {
        $pdo->exec("DELETE FROM {$mv_table} WHERE monitor_id IN ({$mv_ids})");
    }
    $pdo->exec("DELETE FROM audit_log WHERE target_type = 'monitor' AND target_id IN ({$mv_ids})");
    $pdo->exec("DELETE FROM monitors WHERE id IN ({$mv_ids})");
    $pdo->exec("DELETE FROM assets WHERE name LIKE 'MV %'");
}

// --- A server goes into maintenance together with its services -------------
// web01 has an agent of its own monitor, Donald's agent reports into the
// TeamSpeak. The services are named by the app, the server decides nothing.
$mw = [];
$mw_monitors = ['web01' => ['vps', 'mw-web01'], 'hlas' => ['teamspeak', 'mw.example.test', 'web01'], 'broker' => ['agent_service', 'mosquitto', 'web01'],
    'web' => ['web', 'https://mw.example.test', 'web01'], 'port' => ['port', 'mw.example.test', 'web01'],
    'Donald' => ['teamspeak', 'mw2.example.test'], 'proces' => ['agent_service', 'mysqld', 'Donald'], 'jinde' => ['web', 'https://mw3.example.test']];
$mw_toggle = function (bool $on, array $with) use ($base, $cookie_jar): array {
    [$code, $body] = api_post($base, 'action=toggle_maintenance', ['maintenance' => $on] + $with, $cookie_jar);
    return [$code, $body['changed'] ?? null, $body['kept'] ?? null];
};
$mw_id = function (string ...$names) use (&$mw): array {
    return array_map(fn (string $name): int => $mw[$name]['id'], $names);
};
/** Its window: the reason and the end, null when it has none. */
$mw_window = function (string ...$names) use ($pdo, $mw_id): array {
    return array_map(function (int $id) use ($pdo): ?array {
        $row = $pdo->query("SELECT * FROM monitors WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        return (int)$row['maintenance'] === 1 ? [$row['maintenance_description'], $row['maintenance_end']] : null;
    }, $mw_id(...$names));
};
try {
    foreach ($mw_monitors as $mw_name => $mw_row) {
        $mw[$mw_name] = bk_monitor_create($pdo, ['name' => "MW {$mw_name}", 'type' => $mw_row[0], 'target' => $mw_row[1]], isset($mw_row[2]) ? $mw[$mw_row[2]]['asset_id'] : null);
    }
    $pdo->prepare("UPDATE monitors SET agent_key = 'mw-donald-agent-key', last_details = ? WHERE id = ?")->execute([json_encode(['agent_last_seen' => time()]), $mw['Donald']['id']]);
    $pdo->exec("UPDATE monitors SET status = 'up', last_checked = NOW() WHERE id IN (" . implode(',', array_column($mw, 'id')) . ')');
    $mw_on = [];
    foreach (api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? [] as $mw_row) {
        $mw_on[$mw_row['server']['id'] ?? 0][] = $mw_row['id'];
    }
    check('služby zná aplikace ze seznamu, u serveru i u TeamSpeaku s agentem', [$mw_on[$mw['web01']['id']] ?? [], $mw_on[$mw['Donald']['id']] ?? []],
        [$mw_id('hlas', 'broker', 'web', 'port'), $mw_id('proces')]);

    // Two of them have a window already, one of these begins tomorrow.
    $mw_own = [date('Y-m-d H:i:s', time() + 1800), date('Y-m-d H:i:s', time() + 90000)];
    $pdo->prepare("UPDATE monitors SET maintenance = 1, maintenance_description = 'Nový certifikát', maintenance_start = NOW() - INTERVAL 1 HOUR, maintenance_end = ? WHERE id = ?")->execute([$mw_own[0], $mw['web']['id']]);
    $pdo->prepare("UPDATE monitors SET maintenance = 1, maintenance_description = 'Nový firewall', maintenance_start = NOW() + INTERVAL 1 DAY, maintenance_end = ? WHERE id = ?")->execute([$mw_own[1], $mw['port']['id']]);
    $mw_before = [['Nový certifikát', $mw_own[0]], ['Nový firewall', $mw_own[1]]];
    // Whoever switches it on sits in another zone than the server.
    $mw_ends = time() + 7200;
    $mw_far = (new DateTimeImmutable('@' . $mw_ends))->setTimezone(new DateTimeZone(date('Z') === '20700' ? '-03:30' : '+05:45'))->format('Y-m-d\TH:i:sP');
    $mw_disk = ['Výměna disku', date('Y-m-d H:i:s', $mw_ends)];
    check('údržba serveru platí i pro služby, vlastní okno služby zůstane a odpověď ho jmenuje',
        [$mw_toggle(true, ['monitor_ids' => $mw_id('web01'), 'services' => $mw_id('hlas', 'broker', 'web', 'port'), 'description' => 'Výměna disku', 'maintenance_end' => $mw_far]),
            $mw_window('web01', 'hlas', 'broker'), $mw_window('web', 'port'), $mw_window('Donald', 'proces', 'jinde')],
        [[200, 3, $mw_id('web', 'port')], [$mw_disk, $mw_disk, $mw_disk], $mw_before, [null, null, null]]);
    check('všechna tři okna začala ve stejnou chvíli', (int)$pdo->query('SELECT COUNT(DISTINCT maintenance_start) FROM monitors WHERE id IN (' . implode(',', $mw_id('web01', 'hlas', 'broker')) . ')')->fetchColumn(), 1);
    check('v auditu je jen to, co údržbu opravdu dostalo', $pdo->query("SELECT description FROM audit_log WHERE action = 'maintenance_on' ORDER BY id DESC LIMIT 1")->fetchColumn(), implode(', ', $mw_id('web01', 'hlas', 'broker')));
    check('vypnutí skončí jen u jmenovaných, ať přijdou v kterémkoli poli', [$mw_toggle(false, ['monitor_ids' => $mw_id('web01', 'hlas')]), $mw_window('web01', 'hlas', 'broker'),
        $mw_toggle(false, ['monitor_ids' => $mw_id('web01'), 'services' => $mw_id('broker')]), $mw_window('broker', 'web', 'port')],
        [[200, 2, []], [null, null, $mw_disk], [200, 2, []], [null, ...$mw_before]]);

    // The agent sees the process stop in the middle of the work on Donald, and again after it.
    $mw_report = function (array $processes) use ($base): int {
        $ch = curl_init($base . '/agent_api.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['agent_key' => 'mw-donald-agent-key', 'cpu' => 5.0, 'ram' => 30.0, 'hdd' => 40.0, 'processes' => $processes, 'ports' => [22]])]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    };
    $mw_process = fn (): array => [$pdo->query("SELECT status FROM monitors WHERE id = {$mw['proces']['id']}")->fetchColumn(), ...array_map(
        fn (string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM {$table} WHERE monitor_id = {$mw['proces']['id']}")->fetchColumn(), ['monitor_logs', 'incidents', 'notification_log'])];
    check('konec, jak ho posílá prohlížeč, i u TeamSpeaku s agentem', [$mw_toggle(true, ['monitor_ids' => $mw_id('Donald'), 'services' => $mw_id('proces'), 'maintenance_end' => gmdate('Y-m-d\TH:i:s.000\Z', $mw_ends)]),
        $mw_window('Donald', 'proces')], [[200, 2, []], [[null, $mw_disk[1]], [null, $mw_disk[1]]]]);
    check('proces, který při údržbě nejede, není výpadek', [$mw_report(['sshd']), $mw_process()], [200, ['up', 0, 0, 0]]);
    $mw_toggle(false, ['monitor_ids' => $mw_id('Donald', 'proces')]);
    check('po údržbě už výpadek je', [$mw_report(['sshd']), array_slice($mw_process(), 0, 3)], [200, ['down', 1, 1]]);

    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$mw['jinde']['id']}");
    check('se službou z archivu se nezmění nic', [$mw_toggle(true, ['monitor_ids' => $mw_id('web01'), 'services' => $mw_id('hlas', 'jinde')])[0], $mw_window('web01', 'hlas', 'jinde')], [409, [null, null, null]]);
    // The page was loaded before somebody deleted two of them.
    check('smazaný monitor ostatní nezdrží a nepočítá se', [$mw_toggle(true, ['monitor_ids' => [9990001, ...$mw_id('Donald')], 'services' => [9990002, ...$mw_id('proces')]]),
        $mw_window('Donald', 'proces'), $mw_toggle(false, ['monitor_ids' => $mw_id('Donald', 'proces')])[1]], [[200, 2, []], [[null, null], [null, null]], 2]);
    check('nezbyl-li ze jmenovaných žádný, je to 404', [$mw_toggle(true, ['monitor_ids' => [9990001], 'services' => $mw_id('hlas')])[0], $mw_window('hlas')], [404, [null]]);
    check('konec, který není čas, je 400 a nezmění se nic', [$mw_toggle(true, ['monitor_ids' => $mw_id('web01'), 'maintenance_end' => 'zítra ráno'])[0], $mw_window('web01')], [400, [null]]);
} finally {
    $mw_ids = implode(',', array_column($mw, 'id') ?: [0]);
    $pdo->exec("DELETE FROM incident_updates WHERE incident_id IN (SELECT id FROM incidents WHERE monitor_id IN ({$mw_ids}))");
    foreach (['notification_log', 'monitor_events', 'monitor_logs', 'incidents', 'vps_metrics', 'process_samples', 'alert_queue'] as $mw_table) {
        $pdo->exec("DELETE FROM {$mw_table} WHERE monitor_id IN ({$mw_ids})");
    }
    $pdo->exec("DELETE FROM monitors WHERE id IN ({$mw_ids})");
    $pdo->exec("DELETE FROM assets WHERE name LIKE 'MW %'");
}

// R330: a process list went into last_details as sent, and monitor.php
// printed its numbers raw. What is stored is what /app reads now.
check('hlášení se zlým seznamem procesů projde', $post_agent(['top_cpu_processes' => [
    ['name' => '<img src=x onerror=alert(1)>', 'cpu' => '<script>bk330()</script>', 'ram_mb' => 5, 'extra' => 'pryč'],
    'jen text', ['cpu' => 3], ['name' => str_repeat('a', 100), 'cpu' => 2.5],
]]), 200);
$x330 = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true)['top_cpu_processes'] ?? null;
check('uloží se jen jméno a dvě čísla', $x330, [
    ['name' => '<img src=x onerror=alert(1)>', 'cpu' => null, 'ram_mb' => 5],
    ['name' => str_repeat('a', 64), 'cpu' => 2.5, 'ram_mb' => null],
]);
// The report also stored them as process samples. Later tests count those.
$pdo->exec("DELETE FROM process_samples WHERE monitor_id = 2 AND (name LIKE '<img%' OR name LIKE 'aaaa%')");

// R163: monitors.port is the ServerQuery port. The agent's counts pair by the voice port.
$pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, agent_key) VALUES (9163, 'R163 TS', 'teamspeak', 'ts163.example.test', 10011, 'up', 'k163-agent-key')");
$x163_post = function (string $target, ?array $servers = null) use ($pdo, $base): ?int {
    if ($servers === null) {
        $pdo->prepare("UPDATE monitors SET target = ?, last_details = NULL WHERE id = 9163")->execute([$target]);
    }
    $ch = curl_init($base . '/agent_api.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode(['agent_key' => 'k163-agent-key', 'cpu' => 5.0, 'teamspeak_servers' => $servers ?? [
            ['port' => 9987, 'clients_online' => 5, 'clients_max' => 32, 'name' => 'Výchozí'],
            ['port' => 8200, 'clients_online' => 2, 'clients_max' => 16, 'name' => 'Jiný port'],
        ]])]);
    curl_exec($ch);
    return json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 9163")->fetchColumn(), true)['ts3_clients_online'] ?? null;
};
check('cíl bez portu páruje výchozí hlasový port, ne port ServerQuery', $x163_post('ts163.example.test'), 5);
check('cíl s portem páruje ten hlasový port', $x163_post('ts163.example.test:8200'), 2);
// ServerQuery gave no answer: how many people are there now nobody knows.
check('hlášení bez tohoto serveru starý počet lidí nenechá', [$x163_post('', [['port' => 9987, 'clients_online' => 5, 'clients_max' => 32]]),
    $x163_post('ts163.example.test:8200'), $x163_post('', [])], [null, 2, null]);
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 9163");
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9163");
$pdo->exec("DELETE FROM monitors WHERE id = 9163");

// R164: comm keeps 15 characters, so a longer watched name was always missing.
$x164_saved = $pdo->query("SELECT monitored_processes FROM monitors WHERE id = 2")->fetchColumn();
$pdo->exec("UPDATE monitors SET monitored_processes = 'systemd-resolved, sshd' WHERE id = 2");
$x164_missing = function (array $running) use ($pdo, $post_agent): ?array {
    $post_agent(['processes' => $running]);
    return json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true)['missing_processes'] ?? null;
};
check('dlouhé jméno procesu se najde podle 15 znaků z comm', $x164_missing(['sshd', 'systemd-resolve']), []);
check('chybějící proces se pořád ohlásí', $x164_missing(['systemd-resolve']), ['sshd']);
// Back up, and without the outage that check wrote: later tests read the logs.
$x164_missing(['sshd', 'systemd-resolve']);
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 2 AND error_message LIKE 'Chybí běžící proces%'");
$pdo->prepare("UPDATE monitors SET monitored_processes = ? WHERE id = 2")->execute([$x164_saved === false ? null : $x164_saved]);

$lte_events = function (string $type) use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 2 AND event_type = ?");
    $st->execute([$type]);
    return (int)$st->fetchColumn();
};
$lte_details = function () use ($pdo): array {
    return json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
};
$lte_bad = ['lte_up' => true, 'lte_uptime' => 778603, 'lte_connected' => false, 'lte_sim_state' => 'no_sim', 'lte_conn_code' => 902, 'lte_sim_code' => 255];
$lte_ok = ['lte_up' => true, 'lte_uptime' => 778700, 'lte_connected' => true, 'lte_sim_state' => 'ready', 'lte_conn_code' => 901, 'lte_sim_code' => 257];

check('1. špatné hlášení agent přijme', $post_agent($lte_bad), 200);
check('po jednom špatném hlášení se ještě nealertuje (debounce)', $lte_events('lte_backup_lost'), 0);
$d = $lte_details();
check('ale stav SIM je v details poctivě uložen', $d['lte_sim_state'] ?? null, 'no_sim');
check('a rozhraní zůstává hlášeno jako up (to je ta past)', $d['lte_up'] ?? null, true);
check('série špatných hlášení = 1', (int)($d['lte_backup_bad_streak'] ?? -1), 1);

check('2. špatné hlášení agent přijme', $post_agent($lte_bad), 200);
check('druhé špatné hlášení spustí alert', $lte_events('lte_backup_lost'), 1);
check_true('latch je nastaven', !empty($lte_details()['lte_backup_alert_sent']));
$lte_ev = $pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 2 AND event_type = 'lte_backup_lost' ORDER BY id DESC LIMIT 1")->fetchColumn();
check_true('událost říká proč (SIM nenalezena)', str_contains((string)$lte_ev, 'SIM'));

check('3. špatné hlášení agent přijme', $post_agent($lte_bad), 200);
check('třetí špatné hlášení alert neopakuje (latch)', $lte_events('lte_backup_lost'), 1);

// A round the modem says nothing: no verdict, so the latch must survive it.
check('hlášení bez slova od modemu agent přijme', $post_agent(['lte_up' => true, 'lte_uptime' => 778800]), 200);
check_true('bez verdiktu latch přežije (žádné falešné "obnoveno")', !empty($lte_details()['lte_backup_alert_sent']));
check('a žádné obnovení se nehlásí', $lte_events('lte_backup_restored'), 0);

check('dobré hlášení agent přijme', $post_agent($lte_ok), 200);
check('obnovení zálohy se ohlásí jednou', $lte_events('lte_backup_restored'), 1);
check_true('a latch se uvolní', empty($lte_details()['lte_backup_alert_sent']));
check('série špatných se vynuluje', (int)($lte_details()['lte_backup_bad_streak'] ?? -1), 0);

check('další dobré hlášení agent přijme', $post_agent($lte_ok), 200);
check('obnovení se neopakuje', $lte_events('lte_backup_restored'), 1);

// PIN state is a distinct reason, and carries the attempts left.
check('hlášení s PINem agent přijme', $post_agent(['lte_up' => true, 'lte_connected' => false, 'lte_sim_state' => 'pin_required', 'lte_sim_pin_left' => 2]), 200);
check('hlášení s PINem podruhé', $post_agent(['lte_up' => true, 'lte_connected' => false, 'lte_sim_state' => 'pin_required', 'lte_sim_pin_left' => 2]), 200);
$lte_ev = $pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 2 AND event_type = 'lte_backup_lost' ORDER BY id DESC LIMIT 1")->fetchColumn();
check_true('PIN alert nese důvod i zbývající pokusy', str_contains((string)$lte_ev, 'PIN') && str_contains((string)$lte_ev, '2'));
// The echo through the backup: registered, and no data.
$post_agent($lte_ok);
$le_before = [$lte_events('lte_backup_lost'), $lte_events('lte_backup_restored')];
$le_new = fn (): array => [$lte_events('lte_backup_lost') - $le_before[0], $lte_events('lte_backup_restored') - $le_before[1]];
$post_agent($lte_ok + ['lte_internet' => false]);
$post_agent($lte_ok + ['lte_internet' => false]);
check('ping přes zálohu, který nikdy neprošel, není výpadek', $le_new(), [0, 0]);
$post_agent($lte_ok + ['lte_internet' => true]);
$post_agent($lte_ok + ['lte_internet' => false]);
check('první hlášení bez dat ještě nic neříká', $le_new(), [0, 0]);
$post_agent($lte_ok + ['lte_internet' => false]);
check('druhé ano: modem je v síti, data neprojdou', $le_new(), [1, 0]);
$post_agent($lte_ok + ['lte_internet' => null]);
check('router po restartu ještě neměřil, to není obnovení', [$le_new(), $lte_details()['lte_internet'] ?? null], [[1, 0], false]);
$post_agent($lte_ok + ['lte_internet' => true]);
check('data zase procházejí', $le_new(), [1, 1]);

// Leave the monitor healthy for the tests that follow.
$post_agent($lte_ok);

// Agents up to 0.1.15 send the number of the cell.
$pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = 2')->execute([json_encode(['lte_cell_id' => '1234567'] + $lte_details(), JSON_UNESCAPED_UNICODE)]);
$post_agent($lte_ok + ['lte_pci' => 123, 'lte_cell_id' => 7654321]);
check('číslo buňky LTE se neuloží a dřív uložené zmizí', [$lte_details()['lte_pci'] ?? null, array_key_exists('lte_cell_id', $lte_details())], [123, false]);

// --- Primary link (WAN) alert ------------------------------------------------
//
// Same debounce and latch as the LTE backup, two signals: wan_up (interface)
// and wan_internet (one echo bound to the WAN device, agent 0.1.1+).
$wan_bad = ['wan_up' => true, 'wan_proto' => 'dhcp', 'wan_internet' => false];
$wan_ok = ['wan_up' => true, 'wan_proto' => 'dhcp', 'wan_internet' => true];
$post_agent($wan_bad);
$post_agent($wan_bad);
check('WAN: ping, který přes linku nikdy neprošel, není výpadek', [$lte_events('wan_lost'), $lte_details()['wan_internet_seen'] ?? null], [0, false]);
$post_agent($wan_ok);
check('WAN: první odpověď si server zapamatuje', [$lte_events('wan_restored'), $lte_details()['wan_internet_seen'] ?? null], [0, true]);
check('WAN: 1. špatné hlášení agent přijme', $post_agent($wan_bad), 200);
check('WAN: po jednom špatném hlášení se nealertuje (debounce)', $lte_events('wan_lost'), 0);
$d = $lte_details();
check_true('WAN: wan_internet=false je v details uloženo poctivě (false, ne 0 ani null)', array_key_exists('wan_internet', $d) && $d['wan_internet'] === false);
check('WAN: 2. špatné hlášení agent přijme', $post_agent($wan_bad), 200);
check('WAN: druhé špatné hlášení spustí alert', $lte_events('wan_lost'), 1);
check_true('WAN: latch nastaven', !empty($lte_details()['wan_alert_sent']));
$wan_ev = $pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 2 AND event_type = 'wan_lost' ORDER BY id DESC LIMIT 1")->fetchColumn();
check_true('WAN: událost říká, že linka je nahoře, ale ping neprojde', str_contains((string)$wan_ev, 'ping'));
check('WAN: 3. špatné hlášení agent přijme', $post_agent($wan_bad), 200);
check('WAN: alert se neopakuje (latch)', $lte_events('wan_lost'), 1);
check('WAN: hlášení bez WAN údajů agent přijme', $post_agent(['lte_up' => true]), 200);
check_true('WAN: bez verdiktu latch přežije', !empty($lte_details()['wan_alert_sent']));
check('WAN: bez pingu se konec výpadku nehlásí, i když je rozhraní nahoře',
    [$post_agent(['wan_internet' => null] + $wan_ok), $lte_events('wan_restored'), $lte_details()['wan_bad_reason'] ?? null], [200, 0, 'no_internet']);
check('WAN: dobré hlášení agent přijme', $post_agent($wan_ok), 200);
check('WAN: obnovení se ohlásí jednou', $lte_events('wan_restored'), 1);
check('WAN: latch se uvolní a důvod zmizí', [!empty($lte_details()['wan_alert_sent']), $lte_details()['wan_bad_reason'] ?? null], [false, null]);
check('WAN: další dobré hlášení', $post_agent($wan_ok), 200);
check('WAN: obnovení se neopakuje', $lte_events('wan_restored'), 1);
// The interface being down is the other reason - and an older agent that
// sends no wan_internet at all still gets the alert from wan_up alone.
check('WAN: rozhraní dole (starý agent) 1×', $post_agent(['wan_up' => false, 'wan_proto' => 'dhcp']), 200);
check('WAN: rozhraní dole 2×', $post_agent(['wan_up' => false, 'wan_proto' => 'dhcp']), 200);
check('WAN: výpadek rozhraní alertuje', $lte_events('wan_lost'), 2);
$wan_ev = $pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 2 AND event_type = 'wan_lost' ORDER BY id DESC LIMIT 1")->fetchColumn();
check_true('WAN: důvod je vypnuté rozhraní', str_contains((string)$wan_ev, 'vypnuté'));
check('WAN: starý agent hlásí rozhraní zpět', $post_agent(['wan_up' => true, 'wan_proto' => 'dhcp']), 200);
check('WAN: obnovení i bez wan_internet', $lte_events('wan_restored'), 2);
// An access point: no netifd interface called wan at all. Agents before
// 0.1.1 sent wan_up=false for that - with no protocol and no echo it is no
// verdict, not an outage.
check('WAN: AP bez rozhraní wan (starý agent) 1×', $post_agent(['wan_up' => false]), 200);
check('WAN: AP bez rozhraní wan 2×', $post_agent(['wan_up' => false]), 200);
check('WAN: AP nespouští wan_lost', $lte_events('wan_lost'), 2);
$post_agent($wan_ok);

// What an update finds: details of the version before it do not say whether an
// echo has ever come back. Every loss told has to get its end told.
$wan_from_old = function (array $before, array $report) use ($pdo, $post_agent, $lte_events, $lte_details): array {
    $details = array_diff_key($lte_details(), ['wan_internet_seen' => 1, 'wan_alert_sent' => 1, 'wan_lost_at' => 1, 'wan_bad_streak' => 1, 'wan_bad_reason' => 1]);
    $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = 2')->execute([json_encode($before + $details, JSON_UNESCAPED_UNICODE)]);
    $events = fn (): array => [$lte_events('wan_lost'), $lte_events('wan_restored')];
    $start = $events();
    $post_agent($report);
    $post_agent($report);
    $end = $events();
    return [$end[0] - $start[0], $end[1] - $start[1], !empty($lte_details()['wan_alert_sent']), $lte_details()['wan_internet_seen'] ?? null];
};
$wan_max = (int)$pdo->query('SELECT MAX(id) FROM monitor_events')->fetchColumn();
$wan_told = ['wan_internet' => false, 'wan_alert_sent' => true, 'wan_lost_at' => time() - 90000, 'wan_bad_streak' => 1500, 'wan_bad_reason' => 'no_internet'];
check('aktualizace: linka, která dřív odpovídala, se dál hlídá', $wan_from_old(['wan_internet' => true], $wan_bad), [1, 0, true, true]);
$post_agent($wan_ok);
check('aktualizace: ohlášený výpadek trvá, když router může hlásit přes LTE', $wan_from_old($wan_told, $wan_bad + ['lte_up' => true]), [0, 0, true, true]);
check('aktualizace: a skončí první odpovědí', [$post_agent($wan_ok), !empty($lte_details()['wan_alert_sent'])], [200, false]);
check('aktualizace: stejně tak s jinou linkou v mwan3', $wan_from_old(['wan_bad_reason' => null] + $wan_told, $wan_bad + ['mwan3_active_gw' => 'wanb']), [0, 0, true, true]);
check('aktualizace: bez jiné cesty hlášení přišlo přes tuhle linku a výpadek nebyl', $wan_from_old($wan_told, $wan_bad), [0, 1, false, false]);
$wan_ev = fn (): string => (string)$pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 2 AND event_type = 'wan_restored' ORDER BY id DESC LIMIT 1")->fetchColumn();
check_true('aktualizace: konec řekne, že jde jen o ping', str_contains($wan_ev(), 'je nahoře. Ping přes něj neprojde'));
check('linka bez pingu: spadlé rozhraní se ohlásí a jeho návrat také',
    [$wan_from_old(['wan_internet_seen' => false], ['wan_up' => false] + $wan_bad), $post_agent($wan_bad), !empty($lte_details()['wan_alert_sent']), str_contains($wan_ev(), 'je nahoře')],
    [[1, 0, true, false], 200, false, true]);
$post_agent($wan_ok);
$pdo->exec("DELETE FROM monitor_events WHERE monitor_id = 2 AND id > {$wan_max}"); // the outages are counted below

// --- Wi-Fi clients per band and their Wi-Fi 6E support -------------------------
//
// Only the total used to be stored, so "how many were on 2.4 GHz" had no answer
// once the next report replaced the radio list. The server sums each band from
// the radios. 6E support comes from agent 0.1.6+ and stays null when unknown.
$wifi_before_id = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM vps_metrics")->fetchColumn();
$wifi_ni = fn ($v) => $v === null ? null : (int)$v;
$wifi_row = function () use ($pdo): array {
    return $pdo->query("SELECT wifi_clients_24g, wifi_clients_5g, wifi_clients_6g, wifi_6e_capable_24g, wifi_6e_known_24g, wifi_6e_capable_5g, wifi_6e_known_5g FROM vps_metrics WHERE monitor_id = 2 ORDER BY id DESC LIMIT 1")->fetch() ?: [];
};
check('hlášení s rádii a podporou 6E agent přijme', $post_agent([
    'wifi_clients_count' => 12,
    'wifi_radios' => [
        // `channel` decides whether the claimed band is believed: a disabled
        // 0.1.6 radio prints "2.4GHz" with no channel and no clients, and its
        // stale band must not land in a chart (sanitizer, D6).
        ['radio' => 'wlan0', 'band' => '2.4GHz', 'channel' => 6, 'clients' => 7, 'clients_6ghz_capable' => 2, 'clients_caps_known' => 6],
        ['radio' => 'wlan1', 'band' => '5GHz', 'channel' => 36, 'clients' => 4, 'clients_6ghz_capable' => 3, 'clients_caps_known' => 4],
        ['radio' => 'wlan2', 'band' => '2.4GHz', 'channel' => 11, 'clients' => 1, 'clients_6ghz_capable' => null, 'clients_caps_known' => null],
    ],
]), 200);
$w = $wifi_row();
check('klienti na 2.4 GHz se sečtou přes obě rádia', $wifi_ni($w['wifi_clients_24g'] ?? null), 8);
check('klienti na 5 GHz se uloží', $wifi_ni($w['wifi_clients_5g'] ?? null), 4);
check_true('bez rádia na 6 GHz je počet neznámý, ne nula', array_key_exists('wifi_clients_6g', $w) && $w['wifi_clients_6g'] === null);
check('na 2.4 GHz umí 6E dva klienti ze šesti známých', [$wifi_ni($w['wifi_6e_capable_24g']), $wifi_ni($w['wifi_6e_known_24g'])], [2, 6]);
check('na 5 GHz umí 6E tři ze čtyř', [$wifi_ni($w['wifi_6e_capable_5g']), $wifi_ni($w['wifi_6e_known_5g'])], [3, 4]);
check('hlášení staršího agenta bez podpory 6E agent přijme', $post_agent([
    'wifi_radios' => [
        ['radio' => 'wlan0', 'band' => '2.4GHz', 'channel' => 1, 'clients' => 5],
        ['radio' => 'wlan1', 'band' => '6GHz', 'channel' => 37, 'clients' => 2],
    ],
]), 200);
$w = $wifi_row();
check('starší agent: pásma se přesto sečtou', [$wifi_ni($w['wifi_clients_24g']), $wifi_ni($w['wifi_clients_5g']), $wifi_ni($w['wifi_clients_6g'])], [5, null, 2]);
check('starší agent: podpora 6E zůstane neznámá, ne nulová', [$w['wifi_6e_capable_24g'], $w['wifi_6e_known_24g']], [null, null]);
// A radio that claims a band but has no channel is the shape a DISABLED 0.1.6
// radio has. Believing it would draw yesterday's clients as today's.
check('vypnuté rádio bez kanálu agent přijme', $post_agent([
    'wifi_radios' => [['radio' => 'wlan0', 'band' => '2.4GHz', 'channel' => null, 'clients' => 3]],
]), 200);
$w = $wifi_row();
check('vypnuté rádio (pásmo bez kanálu) se do pásem nepočítá', [$w['wifi_clients_24g'], $w['wifi_clients_5g'], $w['wifi_clients_6g']], [null, null, null]);
[, $wifi_batch] = api_get_auth($base, 'action=metric_series_batch&monitor_id=2&period=24h', $cookie_jar);
check_true('graf klientů na 2.4 GHz je v grafech routeru', count($wifi_batch['series']['wifi_clients_24g']['points'] ?? []) >= 2);
[$wifi_s_code, $wifi_s] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=wifi_6e_capable_24g&period=24h', $cookie_jar);
check('metric_series zná podporu 6E na 2.4 GHz', $wifi_s_code, 200);
check_true('a vrátí změřenou hodnotu', in_array(2.0, array_map(fn ($p) => (float)$p[1], $wifi_s['points'] ?? []), true));
$pdo->prepare("DELETE FROM vps_metrics WHERE monitor_id = 2 AND id > ?")->execute([$wifi_before_id]);

// --- First report after a reboot: the load is not measured yet ---------------------
//
// Agents send cpu/ram/hdd as null on their first run and after a reboot. The
// server answered 400, so a new router's first report ended in an error.
check('hlášení s neznámým CPU, RAM a diskem agent přijme', $post_agent(['cpu' => null, 'ram' => null, 'hdd' => null]), 200);
$null_row = $pdo->query("SELECT cpu_usage, ram_usage, hdd_usage FROM vps_metrics WHERE monitor_id = 2 ORDER BY id DESC LIMIT 1")->fetch() ?: [];
check('neznámé hodnoty zůstanou NULL, ne nula', [$null_row['cpu_usage'] ?? 'chybí', $null_row['ram_usage'] ?? 'chybí', $null_row['hdd_usage'] ?? 'chybí'], ['chybí', 'chybí', 'chybí']);
check_true('a řádek se opravdu uložil', array_key_exists('cpu_usage', $null_row) && $null_row['cpu_usage'] === null);
check('hlášení bez klíče se dál odmítne', $post_agent(['agent_key' => '']), 400);
// R59: an agent that sends no heavy-operation interval (agent.sh) got an
// invented 24, and the device page printed "Kontrola 1× za 24h".
$post_agent(['heavy_op_interval_hours' => null]);
$hoi = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true);
check('neposlaný interval těžkých operací zůstane neznámý, ne 24', is_array($hoi) ? ($hoi['heavy_op_interval_hours'] ?? null) : 'chybí', null);

// --- Remote Action result: its own POST, one list of states -------------------------
//
// Every agent acknowledges an action with a separate POST without telemetry,
// which takes only executed or failed. A second reader inside the full
// report took any string as the state. No agent ever sent one there.
$ra_post = fn (array $body): array => bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode($body, JSON_UNESCAPED_UNICODE));
$ra_ids = [];
$ra_action = function () use ($pdo, &$ra_ids): int {
    $pdo->exec("INSERT INTO agent_actions (monitor_id, action_type, service_name, status) VALUES (2, 'restart_service', 'nginx', 'sent')");
    return $ra_ids[] = (int)$pdo->lastInsertId();
};
$ra_row = fn (int $id): array => $pdo->query("SELECT status, result_message FROM agent_actions WHERE id = {$id}")->fetch() ?: [];
try {
    $ra_done = $ra_action();
    [$ra_code] = $ra_post(['agent_key' => $agent_key, 'action_result' => ['action_id' => $ra_done, 'status' => 'executed', 'message' => "Služba 'nginx' restartována"]]);
    check('potvrzení akce se uloží', [$ra_code, $ra_row($ra_done)], [200, ['status' => 'executed', 'result_message' => "Služba 'nginx' restartována"]]);
    $ra_odd = $ra_action();
    $ra_post(['agent_key' => $agent_key, 'action_result' => ['action_id' => $ra_odd, 'status' => 'owned', 'message' => 'x']]);
    check('stav mimo executed a failed se uloží jako failed', $ra_row($ra_odd)['status'] ?? null, 'failed');
    $ra_full = $ra_action();
    check('plné hlášení s výsledkem akce agent přijme', $post_agent(['action_result' => ['action_id' => $ra_full, 'status' => 'owned']]), 200);
    check('ale výsledek akce z něj nečte, ten chodí zvlášť', $ra_row($ra_full)['status'] ?? null, 'sent');
    // Both mini-requests share one check of the key.
    foreach (['action_result' => ['action_id' => $ra_done, 'status' => 'failed'], 'service_check_results' => []] as $ra_kind => $ra_value) {
        [$ra_none] = $ra_post([$ra_kind => $ra_value]);
        [$ra_unknown] = $ra_post(['agent_key' => 'neexistujici-klic', $ra_kind => $ra_value]);
        check("{$ra_kind}: bez klíče 400, s neznámým klíčem 401", [$ra_none, $ra_unknown], [400, 401]);
    }
    check('odmítnuté potvrzení stav akce nezmění', $ra_row($ra_done)['status'] ?? null, 'executed');

    // R111: an action whose type is no longer allowed stayed pending and, as
    // the oldest, blocked every newer allowed one for good.
    $ra_mon = $pdo->query("SELECT remote_actions_enabled, allowed_actions FROM monitors WHERE id = 2")->fetch();
    try {
        $pdo->exec("UPDATE monitors SET remote_actions_enabled = 1, allowed_actions = 'restart_service' WHERE id = 2");
        $pdo->exec("INSERT INTO agent_actions (monitor_id, action_type, status) VALUES (2, 'reboot_router', 'pending')");
        $ra_ids[] = $ra_old = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO agent_actions (monitor_id, action_type, service_name, status) VALUES (2, 'restart_service', 'nginx', 'pending')");
        $ra_ids[] = $ra_new = (int)$pdo->lastInsertId();
        [, , $ra_body] = $ra_post($agent_payload);
        $ra_sent = json_decode((string)$ra_body, true)['pending_action']['action_id'] ?? null;
        check('zakázaná čekající akce selže s důvodem a novější povolená se odešle',
            [$ra_row($ra_old)['status'] ?? null, str_contains((string)($ra_row($ra_old)['result_message'] ?? ''), 'není povolený'), $ra_sent, $ra_row($ra_new)['status'] ?? null],
            ['failed', true, $ra_new, 'sent']);
    } finally {
        $pdo->prepare("UPDATE monitors SET remote_actions_enabled = ?, allowed_actions = ? WHERE id = 2")
            ->execute([$ra_mon['remote_actions_enabled'] ?? 0, $ra_mon['allowed_actions'] ?? null]);
    }
} finally {
    foreach ($ra_ids as $ra_id) {
        $pdo->exec("DELETE FROM agent_actions WHERE id = {$ra_id}");
    }
}

// --- Archive: a monitor gone for good ------------------------------------------------
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, agent_key, created_at) VALUES (97, 'Starý router', 'openwrt', 'Turris - domov', 'down', 'Síť', 'archive-test-key-97', DATE_SUB(NOW(), INTERVAL 1 HOUR))");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at) VALUES (97, 'up', NULL, DATE_SUB(NOW(), INTERVAL 1 HOUR)), (97, 'down', 'Agent routeru neodpovídá', NOW())");
$pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('Výpadek: Starý router', 'major', 'investigating', 97)");
$arc_incident = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO agent_actions (monitor_id, action_type, status) VALUES (97, 'reboot_router', 'pending')");
$arc_ids = fn (?array $list): array => array_map(fn ($m) => (int)$m['id'], $list['monitors'] ?? []);
// A full disk in its last report and an answer that takes longer every day.
$pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = 97')->execute([json_encode(['agent_last_seen' => time(), 'hdd' => 97])]);
for ($arc_ago = 10; $arc_ago > 0; $arc_ago--) {
    $pdo->exec("INSERT INTO uptime_daily (monitor_id, day, secs_up, avg_response_ms) VALUES (97, CURDATE() - INTERVAL {$arc_ago} DAY, 86400, 200 - 15 * {$arc_ago})");
}
$arc_advice = fn (): array => array_map(fn (string $part): int => count(api_get_auth($base, 'action=monitor_insights&monitor_id=97&lang=cs', $cookie_jar)[1][$part] ?? []), ['tips', 'insights']);
check('dokud se kontroluje, má radu i postřeh', $arc_advice(), [1, 1]);
[, $arc_status_before] = api_get_auth($base, 'action=public_status', $cookie_jar);
[, $arc_live_before] = api_get_auth($base, 'action=monitors', $cookie_jar);
check_true('před archivací je monitor v seznamu', in_array(97, $arc_ids($arc_live_before), true));

[$arc_code, $arc_res] = api_post($base, 'action=archive_monitor', ['id' => 97], $cookie_jar);
check('admin monitor archivuje', $arc_code, 200);
check_true('archivace zapíše čas', $pdo->query("SELECT archived_at FROM monitors WHERE id = 97")->fetchColumn() !== null);
check('otevřený incident se při archivaci uzavře', $pdo->query("SELECT status FROM incidents WHERE id = {$arc_incident}")->fetchColumn(), 'resolved');
check('a server řekne kolik jich uzavřel', $arc_res['incidentsClosed'] ?? null, 1);
check('čekající vzdálená akce selže', $pdo->query("SELECT status FROM agent_actions WHERE monitor_id = 97")->fetchColumn(), 'failed');
[$arc_again] = api_post($base, 'action=archive_monitor', ['id' => 97], $cookie_jar);
check('archivovaný monitor znovu archivovat nejde', $arc_again, 409);
[$arc_get] = api_get_auth($base, 'action=archive_monitor', $cookie_jar);
check('archivace přes GET se odmítne', $arc_get, 405);

[, $arc_live] = api_get_auth($base, 'action=monitors', $cookie_jar);
check_false('archivovaný monitor zmizí ze seznamu', in_array(97, $arc_ids($arc_live), true));
[, $arc_list] = api_get_auth($base, 'action=monitors&archived=1', $cookie_jar);
check('archiv vypíše jen archivované monitory', $arc_ids($arc_list), [97]);
check_true('i s časem archivace', !empty($arc_list['monitors'][0]['archivedAt'] ?? null));
[, $arc_public] = api_get($base, 'action=monitors&scope=public&archived=1');
check_false('veřejný pohled archiv neukáže', in_array(97, $arc_ids($arc_public), true));
[, $arc_status] = api_get_auth($base, 'action=public_status', $cookie_jar);
check('souhrn archivovaný monitor nepočítá', (int)($arc_status['totalMonitors'] ?? 0), (int)($arc_status_before['totalMonitors'] ?? 0) - 1);
[, $arc_incidents] = api_get_auth($base, 'action=incidents', $cookie_jar);
check_false('probíhající výpadky ho nevypíšou', in_array(97, array_map(fn ($i) => (int)($i['monitor_id'] ?? 0), $arc_incidents['incidents'] ?? []), true));
[, $arc_windows] = api_get_auth($base, 'action=uptime_windows', $cookie_jar);
check_false('dostupnost po oknech ho vynechá', isset($arc_windows['windows']['97']) || isset($arc_windows['windows'][97]));
$arc_own = fn (int $id): array => array_keys(api_get_auth($base, "action=uptime_windows&monitor_id={$id}", $cookie_jar)[1]['windows'] ?? []);
check('na vlastní stránce ji má i archivovaný a nikdo jiný v odpovědi není', [$arc_own(97), $arc_own(1)], [[97], [1]]);
// It was down when it was put away, and up in the second question.
$arc_said = [];
foreach (['down', 'up'] as $arc_state) {
    $pdo->exec("UPDATE monitors SET status = '{$arc_state}' WHERE id = 97");
    $arc_page = api_get_auth($base, 'action=monitor_insights&monitor_id=97&lang=cs', $cookie_jar)[1];
    $arc_said[] = [$arc_page['statusSentence'] ?? null, $arc_page['summary'] ?? null, $arc_page['tips'] ?? null, $arc_page['insights'] ?? null,
        $arc_page['health']['paused'] ?? null, $arc_page['health']['score'] ?? null, count($arc_page['timeline'] ?? []) > 0];
}
check('o archivovaném se neříká, jak na tom je teď, ať šel do archivu v jakémkoli stavu', $arc_said,
    array_fill(0, 2, ['Starý router je v archivu, nekontroluje se.', 'Starý router je v archivu, nekontroluje se.', [], [], true, null, true]));
$pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 97");
[$arc_history_code, $arc_history] = api_get_auth($base, 'action=events&monitor_id=97&limit=5', $cookie_jar);
check('historie archivovaného monitoru zůstane čitelná', $arc_history_code, 200);
check_true('a nese jeho záznamy', count($arc_history['events'] ?? []) > 0);

[$arc_save] = api_post($base, 'action=save_monitor', ['id' => 97, 'name' => 'Přejmenovaný', 'type' => 'openwrt'], $cookie_jar);
check('archivovaný monitor nejde upravit', $arc_save, 409);
check('jméno zůstane', $pdo->query("SELECT name FROM monitors WHERE id = 97")->fetchColumn(), 'Starý router');
[$arc_maint] = api_post($base, 'action=toggle_maintenance', ['monitor_ids' => [97], 'maintenance' => true], $cookie_jar);
check('ani mu nejde zapnout údržbu', $arc_maint, 409);
[$arc_info] = api_get_auth($base, 'action=agent_install_info&monitor_id=97', $cookie_jar);
check('instalační údaje archivovaného monitoru se nevydají', $arc_info, 409);
$arc_metrics_before = (int)$pdo->query("SELECT COUNT(*) FROM vps_metrics WHERE monitor_id = 97")->fetchColumn();
check('hlášení agenta archivovaného monitoru se odmítne', $post_agent(['agent_key' => 'archive-test-key-97']), 403);
check('a nic se z něj neuloží', (int)$pdo->query("SELECT COUNT(*) FROM vps_metrics WHERE monitor_id = 97")->fetchColumn(), $arc_metrics_before);
$arc_action = (int)$pdo->query("SELECT id FROM agent_actions WHERE monitor_id = 97")->fetchColumn();
[$arc_ack, , $arc_ack_body] = $ra_post(['agent_key' => 'archive-test-key-97', 'action_result' => ['action_id' => $arc_action, 'status' => 'executed']]);
[$arc_sc, , $arc_sc_body] = $ra_post(['agent_key' => 'archive-test-key-97', 'service_check_results' => []]);
check('potvrzení akce i výsledky služeb se odmítnou stejně', [$arc_ack, json_decode($arc_ack_body, true)['archived'] ?? null, $arc_sc, json_decode($arc_sc_body, true)['archived'] ?? null],
    [403, true, 403, true]);
check('a selhaná akce tak zůstane', $pdo->query("SELECT status FROM agent_actions WHERE id = {$arc_action}")->fetchColumn(), 'failed');

[$arc_restore] = api_post($base, 'action=unarchive_monitor', ['id' => 97], $cookie_jar);
check('admin monitor obnoví', $arc_restore, 200);
[, $arc_live_after] = api_get_auth($base, 'action=monitors', $cookie_jar);
check_true('obnovený monitor je zpět v seznamu', in_array(97, $arc_ids($arc_live_after), true));
check('a jeho stav je neznámý do příští kontroly', $pdo->query("SELECT status FROM monitors WHERE id = 97")->fetchColumn(), 'unknown');
check('hlášení obnoveného monitoru se zase uloží', $post_agent(['agent_key' => 'archive-test-key-97']), 200);
check_true('archivace i obnovení jsou v auditu', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action IN ('monitor_archived', 'monitor_restored') AND target_id = 97")->fetchColumn() === 2);
// Deleted, nobody would ever come back to close its incident. It stayed open
// for good and the escalation called it an outage that lasts.
$pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('Výpadek: Starý router', 'major', 'investigating', 97)");
$arc_incident = (int)$pdo->lastInsertId();
[$arc_delete] = api_post($base, 'action=delete_monitor', ['id' => 97], $cookie_jar);
check('smazání monitoru uzavře i jeho incident a napíše proč', [$arc_delete, $pdo->query("SELECT CONCAT(i.status, ', ', i.resolved_at IS NOT NULL, ', ', u.message) FROM incidents i
    JOIN incident_updates u ON u.incident_id = i.id WHERE i.id = {$arc_incident}")->fetchColumn()], [200, 'resolved, 1, Monitor byl smazán, incident je uzavřen.']);

// --- Install details for an agent ------------------------------------------------------
//
// The app never showed the key, so an agent installed by its instructions
// stopped at "AGENT_KEY is not set".
[$ai_code, $ai] = api_get_auth($base, 'action=agent_install_info&monitor_id=2', $cookie_jar);
check('admin dostane údaje pro instalaci agenta', $ai_code, 200);
check('klíč je ten z databáze', $ai['agentKey'] ?? null, $pdo->query("SELECT agent_key FROM monitors WHERE id = 2")->fetchColumn());
check_true('adresa API míří na agent_api.php', str_ends_with((string)($ai['apiUrl'] ?? ''), '/agent_api.php'));
check_true('a nabídne skript routeru', str_ends_with((string)($ai['files']['openwrt'] ?? ''), '/agent_openwrt.sh'));
check_true('čtení klíče se zapíše do auditu', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'agent_key_viewed'")->fetchColumn() > 0);
[$ai_anon] = api_get($base, 'action=agent_install_info&monitor_id=2');
check('anonym klíč agenta nedostane', $ai_anon, 403);

// --- Threshold hysteresis -----------------------------------------------------
//
// The CPU alert clears five points below the threshold, and a latch set under
// a different threshold is stale. Default CPU threshold: 90.
$thr_before = $lte_events('threshold_exceeded');
$cpu_at = fn (float $cpu) => ['cpu' => $cpu, 'ram' => 10.0, 'hdd' => 10.0];
check('hystereze: 95 % přijato', $post_agent($cpu_at(95)), 200);
check('hystereze: překročení alertuje', $lte_events('threshold_exceeded'), $thr_before + 1);
check('hystereze: 88 % přijato', $post_agent($cpu_at(88)), 200);
check('hystereze: 95 % podruhé přijato', $post_agent($cpu_at(95)), 200);
check('hystereze: kmitání kolem limitu (88 → 95) neposílá nový alert', $lte_events('threshold_exceeded'), $thr_before + 1);
check('hystereze: 84 % přijato (pod pásmo)', $post_agent($cpu_at(84)), 200);
check('hystereze: 95 % potřetí přijato', $post_agent($cpu_at(95)), 200);
check('hystereze: po poklesu pod pásmo se překročení hlásí znovu', $lte_events('threshold_exceeded'), $thr_before + 2);
if ($pdo->query("SHOW COLUMNS FROM monitors LIKE 'cpu_threshold'")->fetch()) {
    // Latched at 95 with threshold 90. The admin raises the limit to 97.
    // The original value is put back afterwards - later tests read it.
    $thr_orig = $pdo->query("SELECT cpu_threshold FROM monitors WHERE id = 2")->fetchColumn();
    $pdo->exec("UPDATE monitors SET cpu_threshold = 97 WHERE id = 2");
    check('hystereze: 95 % po zvýšení limitu přijato', $post_agent($cpu_at(95)), 200);
    check('hystereze: 98 % přijato', $post_agent($cpu_at(98)), 200);
    check('hystereze: starý latch nepolyká překročení nového limitu', $lte_events('threshold_exceeded'), $thr_before + 3);
    $pdo->prepare("UPDATE monitors SET cpu_threshold = ? WHERE id = 2")->execute([$thr_orig === false ? null : $thr_orig]);
}
$post_agent($cpu_at(12.5));

// --- Traffic by link role (link_traffic) + the LTE throughput series -----------
//
// Roles come from the agent (wan_l3_device / lte_device). The daily totals per
// interface are the existing table, the backup periods come from the wan_lost /
// wan_restored events the WAN tests above produced.
check('hlášení s rolemi linek a LTE rychlostí agent přijme', $post_agent(['wan_up' => true, 'wan_proto' => 'dhcp', 'wan_internet' => true, 'wan_l3_device' => 'eth0', 'lte_device' => 'wwan0', 'net_lte' => 123.4]), 200);
$lte_row = $pdo->query("SELECT net_lte_kbps FROM vps_metrics WHERE monitor_id = 2 ORDER BY id DESC LIMIT 1")->fetch();
check('LTE rychlost se uložila jako metrika', round((float)($lte_row['net_lte_kbps'] ?? -1), 1), 123.4);
[$ls_code, $ls] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=net_lte&period=24h', $cookie_jar);
check('metric_series zná net_lte', $ls_code, 200);
check_true('a vrací body', count($ls['points'] ?? []) >= 1);

$pdo->exec("DELETE FROM monitor_interface_traffic WHERE monitor_id = 2");
$pdo->exec("INSERT INTO monitor_interface_traffic (monitor_id, iface, date, rx_bytes_total, tx_bytes_total) VALUES
    (2, 'eth0', CURDATE(), 1000, 2000),
    (2, 'eth0', DATE_SUB(CURDATE(), INTERVAL 3 DAY), 10000, 20000),
    (2, 'wwan0', CURDATE(), 300, 400),
    (2, 'br-lan', CURDATE(), 99999, 99999)");
[$lt_code, $lt] = api_get_auth($base, 'action=link_traffic&monitor_id=2', $cookie_jar);
check('link_traffic vrací 200', $lt_code, 200);
// Interface names and per-link traffic are for signed-in accounts only (owner's decision).
[$lt_anon_code] = api_get($base, 'action=link_traffic&monitor_id=2');
check('link_traffic bez přihlášení je odmítnut', $lt_anon_code, 401);
check('primární linka je zařízení z wan_l3_device', $lt['primary']['iface'] ?? null, 'eth0');
check('záloha je zařízení z lte_device', $lt['backup']['iface'] ?? null, 'wwan0');
check('dnešní provoz primární linky (rx)', (float)($lt['primary']['today']['rx_bytes'] ?? -1), 1000.0);
check('7 dní primární linky sečte i starší den (tx)', (float)($lt['primary']['7d']['tx_bytes'] ?? -1), 22000.0);
check('dnešní provoz zálohy (tx)', (float)($lt['backup']['today']['tx_bytes'] ?? -1), 400.0);
check('výpadky primární linky = dva z testů výše', count($lt['wan_down_periods'] ?? []), 2);
check_true('primární linka teď neleží', ($lt['wan_down_now'] ?? null) === false);
check_true('LAN se do rolí nepočítá, ale v seznamu rozhraní je', in_array('br-lan', $lt['interfaces'] ?? [], true) && ($lt['primary']['iface'] ?? '') !== 'br-lan');
// A window with no rows at all is unknown, not "0 B transferred".
$pdo->exec("DELETE FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface = 'wwan0'");
$pdo->exec("INSERT INTO monitor_interface_traffic (monitor_id, iface, date, rx_bytes_total, tx_bytes_total)
            VALUES (2, 'wwan0', DATE_SUB(CURDATE(), INTERVAL 20 DAY), 500, 600)");
[, $lt_gap] = api_get_auth($base, 'action=link_traffic&monitor_id=2', $cookie_jar);
// `??` would turn the null we are asserting on into the fallback - the very
// trap this project has a rule about.
check_true('okno bez jediného měření je null, ne nula bajtů',
    is_array($lt_gap['backup'] ?? null) && array_key_exists('today', $lt_gap['backup']) && $lt_gap['backup']['today'] === null);
check('a okno, kde měření je, se spočítá', (float)($lt_gap['backup']['30d']['rx_bytes'] ?? -1), 500.0);
// An agent before 0.1.3 sends no wan_l3_device: the primary side is unknown, not guessed.
check('hlášení starého agenta bez rolí', $post_agent(['wan_up' => true, 'wan_proto' => 'dhcp']), 200);
[, $lt_old] = api_get_auth($base, 'action=link_traffic&monitor_id=2', $cookie_jar);
check_true('bez wan_l3_device je primární strana null', array_key_exists('primary', $lt_old) && $lt_old['primary'] === null);
check_true('a seznam rozhraní zůstává', in_array('eth0', $lt_old['interfaces'] ?? [], true));
[$lt404, ] = api_get_auth($base, 'action=link_traffic&monitor_id=999999', $cookie_jar);
check('neexistující monitor = 404', $lt404, 404);
$post_agent(['wan_up' => true, 'wan_proto' => 'dhcp', 'wan_internet' => true, 'wan_l3_device' => 'eth0', 'lte_device' => 'wwan0']);

// An outage that started before the window and never ended. Its events fall
// outside the query, so the whole period used to vanish and the answer was
// "never on the backup" for a router sitting on the backup right now.
$pdo->exec("DELETE FROM monitor_events WHERE monitor_id = 2 AND event_type IN ('wan_lost', 'wan_restored')");
$pdo->exec("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at)
            VALUES (2, 'Router bez metrik', 'openwrt', 'wan_lost', 'Výpadek před oknem', DATE_SUB(NOW(), INTERVAL 5 DAY))");
[, $lt_open] = api_get_auth($base, 'action=link_traffic&monitor_id=2&days=2', $cookie_jar);
check_true('výpadek z doby před oknem se neztratí', ($lt_open['wan_down_now'] ?? null) === true);
check('a je z něj jedno běžící období', count($lt_open['wan_down_periods'] ?? []), 1);
check_true('doba výpadku pokrývá celé okno', ($lt_open['wan_down_seconds'] ?? 0) >= 2 * 86400 - 120);
$pdo->exec("DELETE FROM monitor_events WHERE monitor_id = 2 AND event_type IN ('wan_lost', 'wan_restored')");

// --- The events of a metric's chart reach as far back as the chart ---------
//
// A year's chart marked the last 30 days alone, and the text under it counted
// "the events of the period shown". The checks are deleted after a month, so
// the older outages come from the incidents.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES (93, 'Router s historií', 'openwrt', '10.0.0.93', 'up', 'Test')");
$md_event = $pdo->prepare("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at)
                           VALUES (93, 'Router s historií', 'openwrt', ?, ?, DATE_SUB(NOW(), INTERVAL ? DAY))");
foreach ([['wan_lost', 'WAN mimo provoz', 400], ['wan_restored', 'WAN jede', 399], ['wan_lost', 'WAN mimo provoz', 200], ['wan_restored', 'WAN jede', 199],
    ['wan_lost', 'WAN mimo provoz', 1]] as $md_row) {
    $md_event->execute($md_row);
}
// The app writes the incidents itself, only their time is moved. One outage
// began more than a year ago and ended within it, the return of another one is
// still in the checks, and one of this week is in them whole.
$md_long = 'Timeout 40 ' . str_repeat('ž', 120);
foreach ([[370, 364, 'Timeout 370'], [100, 99, 'Timeout 100'], [40, 25, $md_long], [3, 2, 'Timeout 3']] as [$md_ago, $md_back, $md_why]) {
    bk_incident_lifecycle($pdo, ['id' => 93, 'name' => 'Router s historií'], 'down', $md_why);
    bk_incident_lifecycle($pdo, ['id' => 93, 'name' => 'Router s historií'], 'up');
    $pdo->exec("UPDATE incident_updates u JOIN incidents i ON i.id = u.incident_id
                SET u.created_at = DATE_SUB(NOW(), INTERVAL IF(u.message LIKE 'Automaticky%', {$md_ago}, {$md_back}) DAY),
                    i.created_at = DATE_SUB(NOW(), INTERVAL {$md_ago} DAY), i.resolved_at = DATE_SUB(NOW(), INTERVAL {$md_back} DAY)
                WHERE i.monitor_id = 93 AND u.created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
}
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at) VALUES
            (93, 'down', 'Timeout 40', DATE_SUB(NOW(), INTERVAL 29 DAY)), (93, 'up', NULL, DATE_SUB(NOW(), INTERVAL 25 DAY)), (93, 'up', NULL, DATE_SUB(NOW(), INTERVAL 4 DAY)),
            (93, 'down', 'Timeout 3', DATE_SUB(NOW(), INTERVAL 3 DAY)), (93, 'up', NULL, DATE_SUB(NOW(), INTERVAL 2 DAY))");
$md_days_ago = fn (int $ms): int => (int)round((time() - $ms / 1000) / 86400);
$md_ask = fn (string $more): array => (array)api_get_auth($base, "action=metric_detail&monitor_id=93&{$more}", $cookie_jar)[1];
$md_events = fn (string $more): array => array_map(fn (array $e): array => [$md_days_ago($e['t']), $e['type'], $e['label']], $md_ask($more)['events'] ?? []);
$md_month = [[1, 'wan_lost', 'WAN mimo provoz'], [2, 'status_changed_up', 'status_changed_up'], [3, 'status_changed_down', 'Timeout 3'], [25, 'status_changed_up', 'status_changed_up']];
$md_quarter = array_merge($md_month, [[40, 'status_changed_down', mb_substr($md_long, 0, 120)]]);
$md_year = array_merge($md_quarter, [[99, 'status_changed_up', 'status_changed_up'], [100, 'status_changed_down', 'Timeout 100'],
    [199, 'wan_restored', 'WAN jede'], [200, 'wan_lost', 'WAN mimo provoz'], [364, 'status_changed_up', 'status_changed_up']]);
check('události metriky: bez days měsíc, za rok všechno, výpadek z incidentu jen tam, kde už kontroly nejsou',
    [$md_events('metric=cpu'), $md_events('metric=cpu&days=90'), $md_events('metric=cpu&days=365'), $md_events('metric=cpu&days=9999')],
    [$md_month, $md_quarter, $md_year, $md_year]);
$md_wan = fn (string $more): array => array_map(fn (array $p): array => [$md_days_ago($p['from']), $p['to'] === null ? null : $md_days_ago($p['to'])], $md_ask($more)['wanDown'] ?? ['chybí']);
check('výpadky primární linky jdou s grafem obou linek za stejnou dobu, ten poslední trvá',
    [$md_wan('metric=net'), $md_wan('metric=net_lte&days=365'), $md_wan('metric=cpu&days=365')], [[[1, null]], [[200, 199], [1, null]], []]);
foreach (['monitor_events', 'monitor_logs', 'incidents'] as $md_table) {
    $pdo->exec("DELETE FROM {$md_table} WHERE monitor_id = 93");
}
$pdo->exec('DELETE FROM monitors WHERE id = 93');

// --- One monitor of an asset must not answer for another -----------------
//
// `WHERE id = ? OR asset_id = ?` with a bare LIMIT 1 let MySQL return the
// sibling with the lower id, so a chart could show a different monitor's data.
$pdo->exec("DELETE FROM monitors WHERE id IN (91, 92)");
$pdo->exec("DELETE FROM assets WHERE id = 92");
$pdo->exec("INSERT INTO assets (id, name) VALUES (92, 'Asset se dvěma monitory')");
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, asset_id, category)
            VALUES (91, 'Sourozenec s nižším id', 'web', '10.0.0.91', 'up', 92, 'Test'),
                   (92, 'Cílový monitor', 'vps', '10.0.0.92', 'up', 92, 'Test')");
for ($i = 0; $i < 3; $i++) {
    $pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (92, 42, DATE_SUB(NOW(), INTERVAL " . ($i + 1) . " MINUTE))");
}
[$sib_code, $sib] = api_get_auth($base, 'action=metric_series&monitor_id=92&metric=cpu&period=24h', $cookie_jar);
check('metric_series pro monitor se sourozencem vrací 200', $sib_code, 200);
check('a vrátí měření cílového monitoru, ne sourozencova', count($sib['points'] ?? []), 3);
[, $sib_detail] = api_get_auth($base, 'action=metric_detail&monitor_id=92&metric=cpu', $cookie_jar);
check('metric_detail ukazuje ten správný monitor', $sib_detail['monitor']['name'] ?? null, 'Cílový monitor');
[, $sib_corr] = api_get_auth($base, 'action=metric_correlations&monitor_id=92&metric=cpu&period=24h', $cookie_jar);
check('metric_correlations počítá z jeho vzorků', $sib_corr['samples'] ?? 0, 3);
// A counter's chip showed the lifetime total next to a chart of increments (R278).
$pdo->exec("UPDATE vps_metrics SET fw_dropped = CASE WHEN checked_at < DATE_SUB(NOW(), INTERVAL 150 SECOND) THEN 999990
    WHEN checked_at < DATE_SUB(NOW(), INTERVAL 90 SECOND) THEN 1000000 ELSE 1000040 END WHERE monitor_id = 92");
[, $sib_detail] = api_get_auth($base, 'action=metric_detail&monitor_id=92&metric=cpu', $cookie_jar);
$sib_fw = array_values(array_filter($sib_detail['related'] ?? [], fn ($r) => ($r['key'] ?? '') === 'fw_dropped'))[0] ?? [];
check('čip čítače ukazuje poslední přírůstek jako graf, ne součet od startu', $sib_fw['latest'] ?? 'chybí', 40);
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 92");
$pdo->exec("DELETE FROM monitors WHERE id IN (91, 92)");
$pdo->exec("DELETE FROM assets WHERE id = 92");

// R97: nothing stored opened the form with every section unticked.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, enabled_metrics) VALUES (9097, 'R97 web', 'web', 'https://r97.example.test', 'up', NULL), (9098, 'R97 vlastní', 'web', 'https://r98.example.test', 'up', '[\"headers\"]')");
[, $r97_list] = api_get_auth($base, 'action=monitors', $cookie_jar);
$r97 = array_column($r97_list['monitors'] ?? [], 'enabledMetrics', 'id');
check('bez uložené sady přijde doporučená, ne prázdná', $r97[9097] ?? null, ['check_pipeline', 'response_breakdown', 'ssl_card']);
check('uložená sada zůstává, jak je', $r97[9098] ?? null, ['headers']);
$pdo->exec("DELETE FROM monitors WHERE id IN (9097, 9098)");

// R39: a node's latency was its newest one in the current state, however old.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status) VALUES (9039, 'R39 uzel', 'vps', 'r39.example.test', 'up')");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (9039, 'up', 23, NOW() - INTERVAL 2 DAY)");
$r39_latency = function () use ($base, $cookie_jar) {
    [, $ps] = api_get_auth($base, 'action=public_status', $cookie_jar);
    $node = array_values(array_filter($ps['nodes'] ?? [], fn ($n) => $n['name'] === 'R39 uzel'))[0] ?? null;
    [, $list] = api_get_auth($base, 'action=monitors', $cookie_jar);
    return [$node === null ? 'chybí' : $node['latencyMs'], array_column($list['monitors'] ?? [], 'responseMs', 'id')[9039] ?? null];
};
check('uzel bez nedávné kontroly nemá starou latenci, na mapě ani v seznamu', $r39_latency(), [null, null]);
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, source, checked_at) VALUES (9039, 'up', 180, 'probe', NOW())");
check('odezva regionální sondy není odezva monitoru', $r39_latency(), [null, null]);
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (9039, 'up', 25, NOW())");
check('čerstvá kontrola latenci má', $r39_latency(), [25, 25]);
// Cron once an hour: its last answer stands until the next run, the one before it does not.
$pdo->exec("UPDATE monitor_logs SET checked_at = NOW() - INTERVAL 50 MINUTE WHERE monitor_id = 9039 AND response_time = 25");
$r39_rhythm = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'collection_rhythm'")->fetchColumn();
$pdo->prepare("REPLACE INTO settings (key_name, key_value) VALUES ('collection_rhythm', ?)")->execute([json_encode(['at' => time() - 3000, 'step' => 3600, 'standstills' => []])]);
check('při cronu jednou za hodinu platí odezva i po padesáti minutách', $r39_latency(), [25, 25]);
$pdo->exec("DELETE FROM settings WHERE key_name = 'collection_rhythm'");
if ($r39_rhythm !== false) {
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('collection_rhythm', ?)")->execute([$r39_rhythm]);
}
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9039");
$pdo->exec("DELETE FROM monitors WHERE id = 9039");

// R36: a list showed the last response ever measured and a silent agent's load.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status) VALUES (9360, 'R36', 'vps', 'r36.example.test', 'up')");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (9360, 'up', 42, NOW())");
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage, checked_at) VALUES (9360, 23.5, 40, 50, NOW())");
$r36_row = function () use ($base, $cookie_jar): array {
    [, $list] = api_get_auth($base, 'action=monitors', $cookie_jar);
    return array_values(array_filter($list['monitors'] ?? [], fn ($m) => (int)$m['id'] === 9360))[0] ?? [];
};
$r36 = $r36_row();
check('běžící monitor: odezva a vytížení platí', [$r36['responseMs'] ?? null, $r36['cpu'] ?? null], [42, 23.5]);
$pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 9360");
check('monitor ve výpadku nemá starou odezvu', $r36_row()['responseMs'], null);
$pdo->prepare("UPDATE monitors SET status = 'up', last_details = ? WHERE id = 9360")->execute([json_encode(['agent_last_seen' => time() - 7 * 86400])]);
$pdo->exec('UPDATE vps_metrics SET checked_at = NOW() - INTERVAL 7 DAY WHERE monitor_id = 9360');
$r36 = $r36_row();
check('tichý agent nemá staré vytížení', [$r36['agentSilent'], $r36['cpu'], $r36['ram'], $r36['hdd']], [true, null, null, null]);
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 9360")->execute([json_encode(['agent_last_seen' => time() - 30])]);
$pdo->exec('UPDATE vps_metrics SET checked_at = NOW() - INTERVAL 30 SECOND WHERE monitor_id = 9360');
check('agent, který právě hlásí, vytížení má', $r36_row()['cpu'] ?? null, 23.5);
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 9360");
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9360");
$pdo->exec("DELETE FROM monitors WHERE id = 9360");

// R86: writes from /app left no trace, where admin.php's left both.
$r86_audit = function (string $action) use ($pdo): array {
    $stmt = $pdo->prepare("SELECT description, target_id FROM audit_log WHERE action = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$action]);
    return $stmt->fetch() ?: [];
};
$r86_events = function (string $type, string $name) use ($pdo): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM monitor_events WHERE event_type = ? AND monitor_name = ?");
    $stmt->execute([$type, $name]);
    return (int)$stmt->fetchColumn();
};
[$r86_code, $r86_new] = api_post($base, 'action=save_monitor', ['name' => 'R86 monitor', 'type' => 'web', 'target' => 'https://r86.example.test', 'category' => 'Testy'], $cookie_jar);
$r86_id = (int)($r86_new['id'] ?? 0);
check('audit: nový monitor', [$r86_code, $r86_audit('monitor_created')['description'] ?? null, (int)($r86_audit('monitor_created')['target_id'] ?? 0), $r86_events('monitor_added', 'R86 monitor')], [200, 'R86 monitor', $r86_id, 1]);
api_post($base, 'action=save_monitor', ['id' => $r86_id, 'name' => 'R86 monitor', 'type' => 'web', 'target' => 'https://r86.example.test', 'category' => 'Testy'], $cookie_jar);
check('audit: úprava monitoru', [$r86_audit('monitor_updated')['description'] ?? null, $r86_events('config_changed', 'R86 monitor')], ['R86 monitor', 1]);
// Its daily summaries have no foreign key that would take them along, and the
// privacy page says they go with the device.
$r86_days = fn (): array => array_map(fn (string $table): array => $pdo->query("SELECT monitor_id FROM {$table}
    WHERE monitor_id IN (2, {$r86_id}, 987654) AND day = '2020-02-02' ORDER BY monitor_id")->fetchAll(PDO::FETCH_COLUMN), ['uptime_daily', 'metrics_daily']);
$r86_measured = function (int ...$ids) use ($pdo): void {
    foreach ($ids as $id) {
        $pdo->exec("INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up) VALUES ({$id}, '2020-02-02', 1, 1)");
        $pdo->exec("INSERT INTO metrics_daily (monitor_id, day, metric_key, avg_val, samples) VALUES ({$id}, '2020-02-02', 'cpu', 5, 1), ({$id}, '2020-02-02', 'ram', 6, 1)");
    }
};
$r86_measured(2, $r86_id);
api_post($base, 'action=delete_monitor', ['id' => $r86_id], $cookie_jar);
check('smazání monitoru vezme i jeho denní souhrny, cizí nechá', $r86_days(), [[2], [2, 2]]);
// A run of cron that was counting it at that moment writes its day again.
$r86_measured(987654);
check('úklid smaže denní souhrny monitoru, který už není', [bk_prune_deleted_monitors($pdo), $r86_days(), bk_prune_deleted_monitors($pdo)], [3, [[2], [2, 2]], 0]);
$pdo->exec("DELETE FROM uptime_daily WHERE day = '2020-02-02'");
$pdo->exec("DELETE FROM metrics_daily WHERE day = '2020-02-02'");
check('audit: smazání monitoru přežije jeho řádek', [$r86_audit('monitor_deleted')['description'] ?? null, (int)($r86_audit('monitor_deleted')['target_id'] ?? 0), $r86_events('monitor_removed', 'R86 monitor')], ['R86 monitor', $r86_id, 1]);
$r86_title = get_setting('site_title', '');
$r86_count = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'settings_updated'")->fetchColumn();
$r86_before = $r86_count();
api_post($base, 'action=save_settings', ['settings' => ['site_title' => 'R86 tajemství', 'smtp_pass' => 'R86-heslo']], $cookie_jar);
$r86_changed = (string)($r86_audit('settings_updated')['description'] ?? '');
check_true('audit: nastavení jmenuje klíče', str_contains($r86_changed, 'site_title') && $r86_count() === $r86_before + 1);
check_true('audit: hodnoty do záznamu nejdou', !str_contains($r86_changed, 'tajemství') && !str_contains($r86_changed, 'R86-heslo'));
api_post($base, 'action=save_settings', ['settings' => ['site_title' => 'R86 tajemství']], $cookie_jar);
check('audit: uložení beze změny nic nezapíše', $r86_count(), $r86_before + 1);
api_post($base, 'action=save_settings', ['settings' => ['site_title' => $r86_title, 'smtp_pass' => '']], $cookie_jar);
[, $r86_token] = api_post($base, 'action=generate_metrics_token', [], $cookie_jar);
check_true('audit: nový token bez tokenu v záznamu', isset($r86_audit('metrics_token_generated')['description']) && !str_contains((string)$r86_audit('metrics_token_generated')['description'], (string)($r86_token['metricsToken'] ?? 'x')));
[, $r86_inc] = api_post($base, 'action=create_incident', ['title' => 'R86 incident'], $cookie_jar);
check('audit: nový incident', [$r86_audit('incident_created')['description'] ?? null, (int)($r86_audit('incident_created')['target_id'] ?? 0)], ['R86 incident', (int)($r86_inc['id'] ?? -1)]);
$pdo->exec("DELETE FROM incidents WHERE title = 'R86 incident'");

// R172: an open incident fell off a list of the latest 50.
$pdo->exec("INSERT INTO incidents (id, title, impact, status) VALUES (917200, 'R172 otevřený', 'minor', 'investigating')");
$r172_ins = $pdo->prepare("INSERT INTO incidents (id, title, impact, status, resolved_at) VALUES (?, 'R172 uzavřený', 'minor', 'resolved', NOW())");
for ($r172_i = 1; $r172_i <= 55; $r172_i++) {
    $r172_ins->execute([917200 + $r172_i]);
}
[, $r172] = api_get_auth($base, 'action=incidents', $cookie_jar);
$r172_ids = array_column($r172['manualIncidents'] ?? [], 'id');
check_true('starý otevřený incident v seznamu zůstane', in_array(917200, $r172_ids, true));
check('uzavřených je nejvýš 50', count(array_filter($r172['manualIncidents'] ?? [], fn ($i) => $i['status'] === 'resolved')) <= 50, true);
// The page said 50 for the number of closed ones, whatever it was. A visitor is told only about what is public.
[, $r172_anon] = api_get($base, 'action=incidents');
$r172_all = (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE status = 'resolved'")->fetchColumn();
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, is_public) VALUES (9172, 'R172 skrytý', 'vps', 'r172.example.test', 'up', 0)");
$pdo->exec("INSERT INTO incidents (id, title, impact, status, resolved_at, monitor_id) VALUES (917256, 'R172 skrytý', 'minor', 'resolved', NOW(), 9172)");
[, $r172_admin2] = api_get_auth($base, 'action=incidents', $cookie_jar);
[, $r172_anon2] = api_get($base, 'action=incidents');
check('kolik je uzavřených celkem, i když seznam končí po 50', [$r172['resolvedTotal'] ?? null, $r172_admin2['resolvedTotal'] ?? null], [$r172_all, $r172_all + 1]);
check('návštěvník se o incidentu skrytého monitoru nedozví ani z počtu', [is_int($r172_anon['resolvedTotal'] ?? null), ($r172_anon['resolvedTotal'] ?? 0) >= 55, $r172_anon2['resolvedTotal'] ?? null],
    [true, true, $r172_anon['resolvedTotal'] ?? 'chybí']);
$pdo->exec('DELETE FROM incidents WHERE id = 917256');
$pdo->exec('DELETE FROM monitors WHERE id = 9172');
$r172_sorted = $r172_ids;
rsort($r172_sorted);
check('seznam jde dál od nejnovějšího', $r172_ids, $r172_sorted);
$pdo->exec("DELETE FROM incidents WHERE id BETWEEN 917200 AND 917255");

// --- What the status page keeps of a monitor that got another name or went away ---
//
// The app names an incident after its monitor, so a renamed one was on the
// status page and in the feed under its old name for good. And an outage that
// ended in the archive stood among the past ones as if the service were back.
$pn_was = '2026-11-02 08:00:00';
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES (9173, 'Eshop', 'web', 'https://eshop.example.test', 'down', 'Testy')");
$pn_ins = $pdo->prepare("INSERT INTO incidents (id, title, impact, status, monitor_id, created_at, updated_at, resolved_at) VALUES (?, ?, 'major', ?, ?, ?, ?, ?)");
$pn_said = $pdo->prepare("INSERT INTO incident_updates (incident_id, status, automatic, message) VALUES (?, 'investigating', ?, ?)");
try {
    foreach ([
        [917301, 'Výpadek: Eshop', 'resolved', 9173], [917302, 'Výpadek: Eshop', 'investigating', 9173],
        [917303, 'Výpadek: Eshop', 'investigating', 9173], [917304, 'Výpadek: Eshop', 'investigating', 9173],
        [917305, 'Výpadek: Eshop', 'investigating', 9173], [917306, 'Vypadek: eshop', 'investigating', 9173],
        [917307, 'Výpadek: Eshop a sklad', 'resolved', 9173], [917308, 'Výpadek: Eshop', 'resolved', 1],
    ] as [$pn_id, $pn_title, $pn_status, $pn_monitor]) {
        $pn_ins->execute([$pn_id, $pn_title, $pn_status, $pn_monitor, $pn_was, $pn_was, $pn_status === 'resolved' ? $pn_was : null]);
    }
    // The outage that nobody wrote about, one taken over, two with a message, the
    // second from before the updates said who wrote them.
    foreach ([[917302, 1, 'Automaticky detekován výpadek. Důvod: HTTP 500'], [917303, 1, 'Incident převzal: admin'],
        [917304, 0, '[admin] Voláme technika.'], [917305, null, '[admin] Voláme technika.']] as $pn_row) {
        $pn_said->execute($pn_row);
    }
    $pn_titles = fn (): array => array_column($pdo->query("SELECT id, CONCAT(title, ' | ', updated_at) AS said FROM incidents
        WHERE id BETWEEN 917301 AND 917308 ORDER BY id")->fetchAll(), 'said', 'id');
    $pn_before = $pn_titles();
    $pn_save = fn (string $name): int => api_post($base, 'action=save_monitor', ['id' => 9173, 'name' => $name, 'type' => 'web',
        'target' => 'https://eshop.example.test', 'category' => 'Testy'], $cookie_jar)[0];
    check('uložení beze změny jména incidenty nechá', [$pn_save('Eshop'), $pn_titles()], [200, $pn_before]);
    $pn_new = "Výpadek: E-shop | {$pn_was}";
    check('přejmenovaný monitor má nové jméno i u svých incidentů, slova člověka a cizí incident zůstanou', [$pn_save('E-shop'), $pn_titles()],
        [200, array_fill(917301, 5, $pn_new) + $pn_before]);

    // [ids of the monitor's incidents, how many closed ones the answer counts]
    $pn_list = function (?string $jar) use ($base): array {
        [, $said] = $jar === null ? api_get($base, 'action=incidents') : api_get_auth($base, 'action=incidents', $jar);
        $ids = array_column(array_filter($said['manualIncidents'] ?? [], fn (array $i): bool => $i['monitorId'] === 9173), 'id');
        sort($ids);
        return [$ids, $said['resolvedTotal'] ?? null];
    };
    $pn_feed = function () use ($base): array {
        preg_match_all('/incident-(91730\d)-opened/', bk_raw_request($base . '/rss.php')[2], $found);
        $ids = array_map('intval', array_unique($found[1]));
        sort($ids);
        return $ids;
    };
    [$pn_ids, $pn_closed] = $pn_list(null);
    [, $pn_closed_app] = $pn_list($cookie_jar);
    check('dokud výpadky trvají, návštěvník je vidí', [$pn_ids, $pn_feed()], [range(917301, 917307), range(917301, 917308)]);
    check('archivace je uzavře', api_post($base, 'action=archive_monitor', ['id' => 9173], $cookie_jar)[1]['incidentsClosed'] ?? null, 5);
    $pn_stay = [917301, 917304, 917305, 917306, 917307];
    check('návštěvník nevidí výpadek, který skončil v archivu a nikdo k němu nic nenapsal, a nedozví se o něm ani z počtu a z RSS',
        [$pn_list(null), $pn_feed()], [[$pn_stay, $pn_closed + 3], [...$pn_stay, 917308]]);
    check('v aplikaci zůstane všechno', $pn_list($cookie_jar), [range(917301, 917307), $pn_closed_app + 5]);
    api_post($base, 'action=incident_action', ['id' => 917302, 'op' => 'postmortem', 'postmortem' => 'E-shop jsme zrušili.'], $cookie_jar);
    check('s postmortem je zase vidět', [in_array(917302, $pn_list(null)[0], true), in_array(917302, $pn_feed(), true)], [true, true]);
} finally {
    $pdo->exec('DELETE FROM incidents WHERE id BETWEEN 917301 AND 917308');
    $pdo->exec('DELETE FROM monitors WHERE id = 9173');
}

// R13: a silent agent's 'unknown' read as "Obnovení provozu".
$pdo->exec("INSERT INTO monitors (id, name, type, target, status) VALUES (9130, 'R13', 'vps', 'r13.example.test', 'unknown')");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, checked_at) VALUES (9130, 'up', NOW() - INTERVAL 3 HOUR), (9130, 'down', NOW() - INTERVAL 2 HOUR), (9130, 'up', NOW() - INTERVAL 90 MINUTE), (9130, 'unknown', NOW() - INTERVAL 1 HOUR), (9130, 'maintenance', NOW() - INTERVAL 30 MINUTE)");
$tl_types = array_values(array_filter(array_column(bk_get_monitor_timeline($pdo, 9130, 1), 'event_type'), fn ($type) => str_starts_with($type, 'status_changed_')));
$tl_types = array_values(array_unique($tl_types));
sort($tl_types);
check('časová osa: neznámý stav není obnovení', $tl_types, ['status_changed_down', 'status_changed_maintenance', 'status_changed_unknown', 'status_changed_up']);
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9130");
$pdo->exec("DELETE FROM monitors WHERE id = 9130");

// R12: only a server known to be down fails availability.
$ts_avail = function (string $status): array {
    $health = bk_compute_health_score(build_teamspeak_health_areas(['id' => 1, 'type' => 'teamspeak'], $status, [], [], null));
    return [$health['areas'][0]['status'], $health['score']];
};
check('TS: běžící server dostupnost splní', $ts_avail('up'), ['ok', 100]);
check('TS: zhoršený server pořád odpovídá', $ts_avail('warning'), ['ok', 100]);
check('TS: výpadek dostupnost nesplní', $ts_avail('down'), ['fail', 0]);
foreach (['unknown', 'maintenance', 'paused', ''] as $ts_state) {
    check("TS: stav '{$ts_state}' nemá skóre, ne nulu", $ts_avail($ts_state), ['na', null]);
}

// --- TeamSpeak's version area reads the number, not the build (R150) ------------
// version_compare() takes "3.13.7 [Build: 1655727713]" for older than "3.13.7".
$tv_area = function (string $latest, ?string $reported) use ($pdo): array {
    $GLOBALS['system_settings']['ts3_latest_version'] = $latest;
    $areas = build_teamspeak_health_areas(['id' => 1, 'type' => 'teamspeak'], 'up', $reported === null ? [] : ['version' => $reported], [], $pdo);
    foreach ($areas as $area) {
        if ($area['key'] === 'version') {
            return [$area['status'], $area['score_pct']];
        }
    }
    return [];
};
check('TS3: aktuální verze s číslem buildu', $tv_area('3.13.7', '3.13.7 [Build: 1655727713]'), ['ok', 100]);
check('TS3: starší verze s číslem buildu', $tv_area('3.13.8', '3.13.7 [Build: 1655727713]'), ['warn', 70]);
check('TS3: novější než zadaná', $tv_area('3.13.7', '3.13.10 [Build: 1]'), ['ok', 100]);
check('TS3: číslo buildu i v nastavení', $tv_area('3.13.7 [Build: 1655727713]', '3.13.7'), ['ok', 100]);
check('TS3: bez čísla verze se nehodnotí', $tv_area('3.13.7', 'neznámá'), ['na', 0]);
check('TS3: bez hlášené verze se nehodnotí', $tv_area('3.13.7', null), ['na', 0]);
unset($GLOBALS['system_settings']['ts3_latest_version']);

// --- TeamSpeak's process and VPS areas score only a fresh agent report (R48) -----
// A dead agent's last report kept "TeamSpeak proces" and "Výkon VPS" at ok.
$ta_areas = function (array $agent): array {
    $out = [];
    foreach (build_teamspeak_health_areas(['id' => 1, 'type' => 'teamspeak'], 'up', [], $agent, null) as $area) {
        if (in_array($area['key'], ['process', 'vps'], true)) {
            $out[$area['key']] = $area['status'];
        }
    }
    return $out;
};
$ta_agent = ['cpu' => 10, 'ram' => 20, 'ts3_process' => ['pid' => 7]];
check('TS3: čerstvé hlášení agenta se hodnotí', $ta_areas($ta_agent + ['agent_last_seen' => time() - 60]), ['process' => 'ok', 'vps' => 'ok']);
check('TS3: čerstvé půjčené od agenta stroje taky', $ta_areas($ta_agent + ['borrowed_agent_last_seen' => time() - 60]), ['process' => 'ok', 'vps' => 'ok']);
check('TS3: hlášení staré hodinu se nehodnotí', $ta_areas($ta_agent + ['agent_last_seen' => time() - 3600]), ['process' => 'na', 'vps' => 'na']);
check('TS3: proces chybí jen podle čerstvého hlášení', $ta_areas(['cpu' => 10, 'ram' => 20, 'agent_last_seen' => time() - 3600]), ['process' => 'na', 'vps' => 'na']);
check('TS3: chybějící proces se pozná i na stroji, který nic nedělá', $ta_areas(['cpu' => 0, 'ram' => 20, 'agent_last_seen' => time() - 60])['process'], 'fail');
check('TS3: bez zátěže stroje se o procesu nic netvrdí', $ta_areas(['ram' => 20, 'agent_last_seen' => time() - 60])['process'], 'na');

// --- A tip names who loaded the machine over the whole period (R147) ------------
// The duration is in minutes, the tip's process history wants seconds: the window
// came out 60× too short, and the tip fell back on who is busy this very minute.
require_once $root . '/lang.php';
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 147");
$pdo->exec("DELETE FROM process_samples WHERE monitor_id = 147");
$pdo->exec("DELETE FROM monitors WHERE id = 147");
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, cpu_threshold) VALUES (147, 'R147 server', 'vps', 'server-r147', 'up', 'Test', 50)");
// A sample every five minutes, as from a reporting agent: a gap ends the run.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, checked_at) VALUES "
    . implode(', ', array_map(fn ($m) => "(147, 99, 99, NOW() - INTERVAL {$m} MINUTE)", range(90, 0, -5))));
$pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb) VALUES
    (147, NOW() - INTERVAL 70 MINUTE, 'cpu', 'vinik-cpu', 1, 88, 10),
    (147, NOW() - INTERVAL 70 MINUTE, 'ram', 'vinik-ram', 2, 1, 900)");
$td_mon = $pdo->query("SELECT * FROM monitors WHERE id = 147")->fetch();
$td_tips = implode(' | ', array_column(bk_get_knowledge_tips($td_mon, [
    'cpu' => 99, 'ram' => 99,
    'top_cpu_processes' => [['name' => 'snimek-cpu', 'cpu' => 10]],
    'top_ram_processes' => [['name' => 'snimek-ram', 'ram_mb' => 10]],
], [], 'up', null, $pdo), 'text'));
check_true('tip CPU jmenuje viníka celého období', str_contains($td_tips, 'vinik-cpu') && !str_contains($td_tips, 'snimek-cpu'));
check_true('tip RAM jmenuje viníka celého období', str_contains($td_tips, 'vinik-ram') && !str_contains($td_tips, 'snimek-ram'));
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 147");
$pdo->exec("DELETE FROM process_samples WHERE monitor_id = 147");
$pdo->exec("DELETE FROM monitors WHERE id = 147");

// --- Borrowed agent data comes from the same asset only (R82) ---------------------
// Two more lookups used to follow, by target address and for any agent reporting
// ts3_process. They ordered by a column monitors does not have, so they never
// ran. This holds the line if someone reaches for them again.
$pdo->exec("DELETE FROM monitors WHERE id BETWEEN 146 AND 151");
$pdo->exec("DELETE FROM assets WHERE id = 148");
$pdo->exec("INSERT INTO assets (id, name) VALUES (148, 'R82 stroj')");
$bd_agent = json_encode(['cpu' => 12, 'ts3_process' => ['pid' => 1], 'agent_last_seen' => 1790000000, 'swap_pct' => 35, 'log_errors_24h' => 8, 'entropy' => 256]);
$pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, agent_key, last_details, asset_id) VALUES
    (148, 'R82 agent', 'vps', 'r82.example.test', 'up', 'Test', 'r82-key', ?, 148)")->execute([$bd_agent]);
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, asset_id) VALUES
    (149, 'R82 cizí TS', 'teamspeak', 'r82.example.test', 'up', 'Test', NULL),
    (150, 'R82 TS na stroji', 'teamspeak', 'r82.example.test', 'up', 'Test', 148)");
$bd_row = fn (int $id): array => $pdo->query("SELECT * FROM monitors WHERE id = {$id}")->fetch();
$bd_foreign = [];
bk_enrich_monitor_details($pdo, $bd_row(149), $bd_foreign, true);
check('monitor bez stroje si od cizího agenta nic nepůjčí', $bd_foreign, []);
$bd_own = [];
bk_enrich_monitor_details($pdo, $bd_row(150), $bd_own, true);
check('monitor na stejném stroji ano', [$bd_own['cpu'] ?? null, $bd_own['ts3_process'] ?? null], [12, ['pid' => 1]]);
check('a s časem hlášení, ze kterého jsou (R48)', $bd_own['borrowed_agent_last_seen'] ?? null, 1790000000);
$bd_own = ['swap_pct' => 0, 'log_errors_24h' => 0, 'entropy' => null];
bk_enrich_monitor_details($pdo, $bd_row(150), $bd_own, true);
check('vlastní naměřená nula není mezera k doplnění, nezměřená hodnota ano', [$bd_own['swap_pct'], $bd_own['log_errors_24h'], $bd_own['entropy']], [0, 0, 256]);
// Every monitor has an agent_key, so a website of the machine and an agent that was replaced stood in the way.
$pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, agent_key, last_details, asset_id) VALUES
    (146, 'R82 web', 'web', 'https://r82.example.test', 'up', 'Test', 'r82-web-key', '{\"ssl_days_remaining\":40}', 148),
    (147, 'R82 starý agent', 'vps', 'r82-old.example.test', 'down', 'Test', 'r82-old-key', '{\"cpu\":99,\"agent_last_seen\":1780000000}', 148),
    (151, 'R82 třetí agent', 'vps', 'r82-3.example.test', 'down', 'Test', 'r82-3-key', '{\"cpu\":98,\"agent_last_seen\":1785000000}', 148)")->execute();
$bd_own = [];
bk_enrich_monitor_details($pdo, $bd_row(150), $bd_own, true);
check('z monitorů zařízení půjčuje ten, jehož agent hlásil naposledy',
    [$bd_own['cpu'] ?? null, $bd_own['borrowed_agent_last_seen'] ?? null, isset($bd_own['ssl_days_remaining'])], [12, 1790000000, false]);
$pdo->exec("DELETE FROM monitors WHERE id BETWEEN 146 AND 151");
$pdo->exec("DELETE FROM assets WHERE id = 148");

// --- A signed-in password prompt has the login's limit on guesses (R355) -----------
// Only the login counted failures, so a stolen session could try the account's
// password here for as long as it liked. Every prompt shares the one lockout.
$pa_clear = fn () => $pdo->exec("DELETE FROM audit_log WHERE action = 'login_failed'");
$pa_clear();
$pa_prompts = [
    ['oauth_link_start', ['provider' => 'github', 'password' => 'nespravne-heslo']],
    ['update_profile', ['email' => 'jinam@example.com', 'phone' => '', 'oldPassword' => 'nespravne-heslo']],
    ['update_profile', ['email' => 'admin@example.com', 'phone' => '', 'oldPassword' => 'nespravne-heslo', 'newPassword' => 'NoveHeslo123!']],
    ['oauth_unlink', ['password' => 'nespravne-heslo']],
    ['totp_disable', ['password' => 'nespravne-heslo']],
];
$pa_codes = [];
foreach ($pa_prompts as [$pa_action, $pa_body]) {
    [$pa_codes[]] = api_post($base, 'action=' . $pa_action, $pa_body, $cookie_jar);
}
check('každá výzva odmítne špatné heslo a započítá ho', [array_values(array_unique($pa_codes)),
    (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'login_failed'")->fetchColumn()], [[400], 5]);
[$pa_locked, $pa_res] = api_post($base, 'action=oauth_link_start', ['provider' => 'github', 'password' => $bk_test_admin_password], $cookie_jar);
check('po pěti pokusech neprojde ani správné heslo', $pa_locked, 429);
check_true('a odpověď řekne proč', str_contains((string)($pa_res['error'] ?? ''), 'Příliš mnoho'));
[$pa_login] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password], tempnam(sys_get_temp_dir(), 'bk_test_pa'), '');
check('zámek platí i pro přihlášení', $pa_login, 429);
$pa_clear();
[$pa_ok] = api_post($base, 'action=oauth_link_start', ['provider' => 'github', 'password' => $bk_test_admin_password], $cookie_jar);
check('po uplynutí zámku správné heslo projde', $pa_ok, 200);
$pa_rows = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'login_failed'")->fetchColumn();
check('správné heslo se nepočítá', $pa_rows, 0);
// The database finds the account by a name with invisible characters behind
// it, and a name longer than its column was never counted.
$pa_guess = fn (string $name, string $password): int => api_post($base, 'action=login', ['username' => $name, 'password' => $password], tempnam(sys_get_temp_dir(), 'bk_test_pa'), '')[0];
foreach (['krátké' => 3, 'delší než sloupec' => 60, 'delší než popis' => 25000] as $pa_what => $pa_times) {
    $pa_tries = array_map(fn (int $i): int => $pa_guess('admin' . str_repeat("\u{200D}", $pa_times), 'nespravne-heslo'), range(1, 5));
    check("jméno s neviditelnými znaky ({$pa_what}) limit na hesla neobejde",
        [$pa_tries, $pa_guess('admin', $bk_test_admin_password)], [[401, 401, 401, 401, 401], 429]);
    $pa_clear();
}

// --- A new password ends the other sign-ins of the account --------------------------
// A browser left signed in, or a stolen cookie, kept every right after the
// password was changed because of it.
$pw_id = (int)api_post($base, 'action=save_user', ['username' => 'nove_heslo', 'email' => 'nove@example.com', 'role' => 'user', 'password' => 'PrvniHeslo123!'], $cookie_jar)[1]['id'];
$pw_login = function (string $password) use ($base): array {
    $jar = tempnam(sys_get_temp_dir(), 'bk_test_pw');
    $answer = api_post($base, 'action=login', ['username' => 'nove_heslo', 'password' => $password], $jar, '')[1];
    return [$jar, (string)($answer['csrfToken'] ?? '')];
};
$pw_in = fn (array $session): bool => (bool)(api_get_auth($base, 'action=session', $session[0])[1]['authenticated'] ?? null);
$pw_here = $pw_login('PrvniHeslo123!');
$pw_there = $pw_login('PrvniHeslo123!');
check('dvě přihlášení jednoho účtu', [$pw_in($pw_here), $pw_in($pw_there)], [true, true]);
$pw_profile = ['email' => 'nove@example.com', 'phone' => '', 'oldPassword' => 'PrvniHeslo123!'];
[$pw_code] = api_post($base, 'action=update_profile', $pw_profile + ['newPassword' => ''], $pw_here[0], $pw_here[1]);
check('uložení profilu bez hesla nikoho neodhlásí', [$pw_code, $pw_in($pw_here), $pw_in($pw_there)], [200, true, true]);
[$pw_code] = api_post($base, 'action=update_profile', $pw_profile + ['newPassword' => 'DruheHeslo123!'], $pw_here[0], $pw_here[1]);
check('po změně hesla zůstane přihlášený jen ten, kdo ho změnil', [$pw_code, $pw_in($pw_here), $pw_in($pw_there)], [200, true, false]);
check('a cizí přihlášení už nic nepřečte', api_get_auth($base, 'action=my_profile', $pw_there[0])[0], 401);
$pw_set = fn (int $id, string $name, string $email, string $role, string $password): int => api_post($base, 'action=save_user',
    ['id' => $id, 'username' => $name, 'email' => $email, 'role' => $role, 'password' => $password], $cookie_jar)[0];
check('heslo od správce ukončí všechna přihlášení toho účtu', [$pw_set($pw_id, 'nove_heslo', 'nove@example.com', 'user', 'TretiHeslo123!'), $pw_in($pw_here)], [200, false]);
$pw_admin = $pdo->query("SELECT username, email, password_hash FROM users WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
check('správce si vlastní heslo změní i ve správě uživatelů a přihlášený zůstane',
    [$pw_set(1, $pw_admin['username'], $pw_admin['email'], 'admin', 'JineHeslo123!'), api_get_auth($base, 'action=session', $cookie_jar)[1]['authenticated'] ?? null], [200, true]);
$pw_link = $pw_login('TretiHeslo123!');
$pdo->prepare("UPDATE users SET password_reset_token_hash = ?, password_reset_expires = NOW() + INTERVAL 1 HOUR WHERE id = ?")->execute([hash('sha256', 'nove-heslo-token'), $pw_id]);
[$pw_code] = api_post($base, 'action=set_password', ['token' => 'nove-heslo-token', 'password' => 'CtvrteHeslo123!'], tempnam(sys_get_temp_dir(), 'bk_test_pw'), '');
check('heslo nastavené přes odkaz také', [$pw_code, $pw_in($pw_link)], [200, false]);
// The administrator's password as the rest of the suite knows it.
check('zpět na původní heslo', $pw_set(1, $pw_admin['username'], $pw_admin['email'], 'admin', $bk_test_admin_password), 200);
api_post($base, 'action=delete_user', ['id' => $pw_id], $cookie_jar);

// --- An agent's alerts wait for the end of a maintenance window (R161) ------------
// A router rebooted on purpose used to page. What is still wrong after the window
// has to be heard, and its latch was set inside it.
$mw_clean = function () use ($pdo): void {
    foreach (['notification_log', 'monitor_logs', 'monitor_events', 'vps_metrics', 'process_samples', 'metrics_daily'] as $mw_table) {
        $pdo->exec("DELETE FROM {$mw_table} WHERE monitor_id = 161");
    }
    $pdo->exec("DELETE FROM monitors WHERE id = 161");
};
$mw_clean();
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, agent_key, maintenance)
            VALUES (161, 'R161 router', 'openwrt', 'r161.test', 'maintenance', 'Test', 'r161-key', 1)");
$mw_report = function (bool $wan_ok, float $cpu = 5.0) use ($base): int {
    [$code] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode([
        'agent_key' => 'r161-key', 'cpu' => $cpu, 'ram' => 30.0, 'hdd' => 40.0,
        'wan_up' => true, 'wan_proto' => 'dhcp', 'wan_internet' => $wan_ok,
    ]));
    return $code;
};
$mw_window = fn (int $on) => $pdo->exec("UPDATE monitors SET maintenance = {$on}, status = '" . ($on ? 'maintenance' : 'up') . "' WHERE id = 161");
$mw_any = fn (string $status): int => (int)$pdo->query("SELECT COUNT(*) FROM notification_log WHERE monitor_id = 161 AND status = '{$status}'")->fetchColumn();
$mw_events = fn (string $type): int => (int)$pdo->query("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 161 AND event_type = '{$type}'")->fetchColumn();
$mw_held = fn (): mixed => json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 161")->fetchColumn(), true)['maintenance_held'] ?? null;

check('v okně: agent hlášení přijme', [$mw_report(true), $mw_report(false), $mw_report(false)], [200, 200, 200]);
check('v okně: událost na časové ose je, oznámení ne', [$mw_events('wan_lost'), $mw_any('wan_lost')], [1, 0]);
check('v okně: výpadek WAN čeká', array_keys((array)$mw_held()), ['wan_lost']);
$mw_window(0);
$mw_report(false);
check_true('po okně: co trvá, se oznámí', $mw_any('wan_lost') > 0);
$mw_after = $mw_any('wan_lost');
$mw_report(false);
check('po okně: a jen jednou', $mw_any('wan_lost'), $mw_after);
check('po okně: nic už nečeká', $mw_held(), null);

$mw_window(1);
$mw_report(true);
check('v okně: obnovení alertu z doby před oknem čeká', [$mw_any('wan_restored'), array_keys((array)$mw_held())], [0, ['wan_restored']]);
$mw_window(0);
$mw_report(true);
check_true('po okně: a pak ho uzavře', $mw_any('wan_restored') > 0);

$pdo->exec("DELETE FROM notification_log WHERE monitor_id = 161");
$mw_window(1);
$mw_report(false);
$mw_report(false);
$mw_report(true);
check('v okně: výpadek, který v okně skončil, nikdo řešit nemusí', $mw_held(), []);
$mw_window(0);
$mw_report(true);
check('po okně: nepřijde ani jedno z nich', [$mw_any('wan_lost'), $mw_any('wan_restored')], [0, 0]);

$mw_window(1);
$mw_report(true, 99.0);
check('v okně: přetížení nikoho nebudí', $mw_any('vps_warning'), 0);
$mw_window(0);
$mw_report(true, 99.0);
check_true('po okně: trvá-li, ozve se', $mw_any('vps_warning') > 0);
// What it says, read where the quiet hours hold the messages back.
$mw_report(true);
$pdo->exec("DELETE FROM monitor_events WHERE monitor_id = 161");
$set_setting('quiet_hours_from', date('G'));
$set_setting('quiet_hours_to', (string)(((int)date('G') + 2) % 24));
$set_setting('quiet_hours_enabled', '1');
bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode([
    'agent_key' => 'r161-key', 'cpu' => 95.5, 'ram' => 97.0, 'hdd' => 92.4, 'wan_up' => true, 'wan_proto' => 'dhcp', 'wan_internet' => true]));
$set_setting('quiet_hours_enabled', '0');
check('překročený limit: zpráva i událost mají desetinnou čárku a mezeru před procentem', [
    $pdo->query('SELECT reason FROM alert_queue WHERE monitor_id = 161 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
    $pdo->query('SELECT description FROM monitor_events WHERE monitor_id = 161 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
], [
    ['Vytížení CPU dosáhlo 95,5 %.', 'Vytížení RAM dosáhlo 97 %.', 'Vytížení disku (HDD) dosáhlo 92,4 %.'],
    ['CPU dosáhlo 95,5 % (limit 90 %)', 'RAM dosáhla 97 % (limit 95 %)', 'Disk (HDD) dosáhl 92,4 % (limit 90 %)'],
]);
$pdo->exec('DELETE FROM alert_queue WHERE monitor_id = 161');
$mw_clean();

// --- A silent agent reports again -----------------------------------------
//
// Of a server or a router that is its "up". Whoever heard that the agent next to a
// game server or a website is silent never heard that it was back.
$ao_clean = function () use ($pdo): void {
    foreach (['incidents', 'notification_log', 'monitor_logs', 'monitor_events', 'vps_metrics', 'process_samples', 'metrics_daily'] as $ao_table) {
        $pdo->exec("DELETE FROM {$ao_table} WHERE monitor_id = 9701");
    }
    $pdo->exec('DELETE FROM monitors WHERE id = 9701');
};
/** What two reports after 3 h 12 min of silence say to one receiver, how many events are left, and what a maintenance holds. */
$ao_back = function (string $type, string $status, mixed $told) use ($pdo, $base, $ao_clean): array {
    $ao_clean();
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, agent_key, maintenance, last_details) VALUES (9701, 'Hlasový server', ?, 'ao.test', ?, 'Test', 'ao-agent-key', ?, ?)")
        ->execute([$type, $status, (int)($status === 'maintenance'), json_encode(['agent_last_seen' => time() - 11520, 'agent_alert_sent' => $told])]);
    for ($report = 0; $report < 2; $report++) {
        bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode(['agent_key' => 'ao-agent-key', 'cpu' => 5.0, 'ram' => 30.0, 'hdd' => 40.0]));
    }
    return [$pdo->query("SELECT status, MAX(n) FROM (SELECT status, COUNT(*) AS n FROM notification_log WHERE monitor_id = 9701 GROUP BY status, channel, recipient) sent GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR),
        (int)$pdo->query("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 9701 AND event_type = 'agent_connected'")->fetchColumn(),
        json_decode((string)$pdo->query('SELECT last_details FROM monitors WHERE id = 9701')->fetchColumn(), true)['maintenance_held'] ?? null];
};
try {
    foreach ([
        'u herního serveru' => ['teamspeak', 'up', true, ['agent_online' => 1], 1], 'u webu' => ['web', 'up', true, ['agent_online' => 1], 1],
        // The machine was off, the outage of the service has been told and the silence waited with it.
        'o jehož mlčení nikdo neslyšel' => ['teamspeak', 'up', 'held', [], 1], 'který nemlčel' => ['teamspeak', 'up', false, [], 0],
        'server řekne, že je zpět' => ['vps', 'down', true, ['up' => 1], 1], 'router také' => ['openwrt', 'down', true, ['up' => 1], 1],
    ] as $ao_label => [$ao_type, $ao_status, $ao_told, $ao_sent, $ao_events]) {
        check("agent se zase ozval, {$ao_label}", $ao_back($ao_type, $ao_status, $ao_told), [$ao_sent, $ao_events, null]);
    }
    check('agent se zase ozval v údržbě: řekne se to po ní, i s tím, jak dlouho mlčel', $ao_back('teamspeak', 'maintenance', true),
        [[], 1, ['agent_online' => ['agent_online', "Agent serveru monitoru 'Hlasový server' zase hlásí data, mlčel 3 h 12 min."]]]);
} finally {
    $ao_clean();
}

// --- The limit of a router's response --------------------------------------
//
// The form offered it and nobody judged it: cron does, and it checks no
// router. The report that measures the line does it now, by the same rule.
require_once $root . '/lang.php';
require_once $root . '/cron_check.php';
$rl_set = fn (string $what) => $pdo->exec("UPDATE monitors SET {$what} WHERE id = 162");
$rl_clean = function () use ($pdo): void {
    foreach (['notification_log', 'monitor_logs', 'monitor_events', 'vps_metrics', 'process_samples', 'incidents'] as $rl_table) {
        $pdo->exec("DELETE FROM {$rl_table} WHERE monitor_id = 162");
    }
};
$rl_clean();
$pdo->exec('DELETE FROM monitors WHERE id = 162');
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, agent_key, latency_threshold_ms, latency_threshold_mins)
    VALUES (162, 'Router s limitem', 'openwrt', 'r162.test', 'up', 'Test', 'r162-key', 100, 5)");
/** What has been said about the response so far: the events, and how many messages of each kind one receiver got. */
$rl_said = fn (): array => [
    $pdo->query("SELECT event_type FROM monitor_events WHERE monitor_id = 162 AND event_type LIKE 'latency%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
    $pdo->query("SELECT status, MAX(n) FROM (SELECT status, COUNT(*) AS n FROM notification_log WHERE monitor_id = 162 AND status LIKE 'latency%'
        GROUP BY status, channel, recipient) sent GROUP BY status ORDER BY status")->fetchAll(PDO::FETCH_KEY_PAIR)];
$rl_report = function (?float $ms, array $more = [], int $times = 1) use ($base, $rl_said): array {
    for ($i = 0; $i < $times; $i++) {
        bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode(
            $more + ['agent_key' => 'r162-key', 'cpu' => 5.0, 'ram' => 30.0, 'hdd' => 40.0, 'wan_latency_ms' => $ms]));
    }
    return $rl_said();
};
$rl_text = fn (): string => (string)$pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 162 AND event_type LIKE 'latency%' ORDER BY id DESC LIMIT 1")->fetchColumn();
/** What it says when so many seconds have passed since the last one. */
$rl_later = function (int $secs, ?float $ms, array $more = []) use ($pdo, $rl_report): array {
    $pdo->exec("UPDATE monitor_logs SET checked_at = checked_at - INTERVAL {$secs} SECOND WHERE monitor_id = 162");
    return $rl_report($ms, $more);
};
try {
    $rl_once = [['latency_degraded'], ['latency_degraded' => 1]];
    check('limit routeru: z jednoho měření ani ze dvou minut se nesoudí', [$rl_report(1480.4), $rl_later(60, 1480.4), $rl_later(60, 1480.4)], array_fill(0, 3, [[], []]));
    check('limit routeru: drží-li se odezva nad ním celou dobu, ohlásí se', $rl_later(120, 1480.4), $rl_once);
    check('limit routeru: zpráva mluví o připojení', $rl_text(),
        "Odezva připojení routeru 'Router s limitem' je 1 480 ms a drží se nad limitem 100 ms už 5 min (kontrol: 4).");
    $rl_report(1480.4, [], 3);
    ob_start();
    bk_cron_check_monitor($pdo, $pdo->query('SELECT * FROM monitors WHERE id = 162')->fetch());
    ob_end_clean();
    $rl_set("maintenance = 1, status = 'maintenance'");
    $rl_report(1480.4, [], 3);
    $rl_set("maintenance = 0, status = 'up'");
    check('limit routeru: deset pomalých hlášení, běh cronu a okno údržby jsou jedna zpráva', $rl_report(1480.4, [], 2), $rl_once);
    check('limit routeru: neměřená odezva není návrat, ani rychlá z minuty s testem rychlosti',
        [$rl_report(null), $rl_report(95.0, ['speedtest_active' => true])], [$rl_once, $rl_once]);
    check('limit routeru: ani jedna rychlá mezi pomalými, ani první po hodině bez měření', [$rl_report(80.0), $rl_later(3600, 80.0)], [$rl_once, $rl_once]);
    $rl_twice = [['latency_degraded', 'latency_recovered'], ['latency_degraded' => 1, 'latency_recovered' => 1]];
    check('limit routeru: návrat se ohlásí jednou', [$rl_later(240, 90.0), $rl_later(60, 80.0)], [$rl_twice, $rl_twice]);
    check('limit routeru: a řekne, kolik to teď dělá', $rl_text(),
        "Odezva připojení routeru 'Router s limitem' je zpět pod limitem 100 ms, za posledních 5 min v průměru 85 ms.");

    // Slow for four minutes already, so whoever judges the next report says so.
    $rl_slow = function () use ($pdo, $rl_clean, $rl_set): void {
        $rl_clean();
        $rl_set("last_details = NULL, status = 'up', maintenance = 0, monitored_processes = NULL");
        $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, source, checked_at) VALUES
            (162, 'up', 480, 'agent', NOW() - INTERVAL 4 MINUTE), (162, 'up', 480, 'agent', NOW() - INTERVAL 2 MINUTE)");
    };
    foreach ([['test rychlosti', ['speedtest_active' => true], ''], ['hlášení zkrácené kvůli testu rychlosti', ['reduced' => 'wan_probe'], ''],
        ['okno údržby', [], "maintenance = 1, status = 'maintenance'"], ['okno údržby, o kterém cron ještě neví', [], 'maintenance = 1'],
        ['router, který kvůli chybějícímu procesu nejede', ['processes' => ['cron']], "monitored_processes = 'nginx'"]] as [$rl_label, $rl_more, $rl_state]) {
        $rl_slow();
        if ($rl_state !== '') {
            $rl_set($rl_state);
        }
        check("limit routeru: nesoudí se, {$rl_label}", $rl_report(480.0, $rl_more), [[], []]);
    }
    $rl_slow();
    bk_setting_set($pdo, 'agent_notifications_enabled', '0');
    check('limit routeru: s vypnutými upozorněními z agentů zůstane jen v historii', $rl_report(480.0), [['latency_degraded'], []]);
    bk_setting_set($pdo, 'agent_notifications_enabled', '1');
    $rl_slow();
    $rl_set('latency_threshold_ms = NULL');
    check('limit routeru: bez limitu není co hlídat', $rl_report(480.0), [[], []]);
    // Taken out while the alert was on, and put back an hour later.
    $rl_slow();
    $rl_set('latency_threshold_ms = 100');
    $rl_first = $rl_report(480.0);
    $rl_set('latency_threshold_ms = NULL');
    $rl_none = $rl_report(480.0);
    $rl_set('latency_threshold_ms = 200');
    check('limit routeru: kdo limit zruší, nedostane nic, a s novým se odezva posoudí znovu', [$rl_first, $rl_none, $rl_report(480.0)],
        [$rl_once, $rl_once, [['latency_degraded', 'latency_degraded'], ['latency_degraded' => 2]]]);
} finally {
    bk_setting_set($pdo, 'agent_notifications_enabled', '1');
    $rl_clean();
    $pdo->exec('DELETE FROM monitors WHERE id = 162');
}

// --- An agent-side service in maintenance keeps cron's status ------------
//
// R141: the agent's result overwrote 'maintenance' with up/down, cron set it
// back on its next run and announced the maintenance again - every minute,
// with a DOWN alert in between while the service was stopped for the window.
// The windows are real ones around now, so is_in_maintenance() decides by
// their start and end, not by the flag alone.
$sm_at = fn (int $offset): string => date('Y-m-d H:i:s', time() + $offset);
$sm_cleanup = function () use ($pdo): void {
    $pdo->exec("DELETE FROM incident_updates WHERE incident_id IN (SELECT id FROM incidents WHERE monitor_id IN (142, 144))");
    $pdo->exec("DELETE FROM incidents WHERE monitor_id IN (142, 144)");
    foreach (['notification_log', 'monitor_logs', 'monitor_events', 'vps_metrics', 'process_samples', 'metrics_daily'] as $sm_table) {
        $pdo->exec("DELETE FROM {$sm_table} WHERE monitor_id IN (141, 142, 143, 144)");
    }
    $pdo->exec("DELETE FROM monitors WHERE id IN (141, 142, 143, 144)");
    $pdo->exec("DELETE FROM assets WHERE id IN (141, 143)");
};
$sm_cleanup();
$pdo->exec("INSERT INTO assets (id, name) VALUES (141, 'Router s kontrolou služby'), (143, 'Server s kontrolou služby')");
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, asset_id, category, agent_key)
            VALUES (141, 'R141 router', 'openwrt', 'router-r141', 'up', 141, 'Test', 'r141-agent-key'),
                   (143, 'R141 server', 'vps', 'server-r141', 'up', 143, 'Test', 'r141-server-key')");
$pdo->prepare("INSERT INTO monitors (id, name, type, target, port, status, asset_id, category, maintenance, maintenance_start, maintenance_end)
               VALUES (142, 'R141 kresd', 'agent_service', 'kresd', 53, 'maintenance', 141, 'Test', 1, ?, ?)")
    ->execute([$sm_at(-3600), $sm_at(3600)]);
// The router's agent sends its results as service_check_results.
$sm_post = function (bool $running) use ($base): array {
    $ch = curl_init($base . '/agent_api.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['agent_key' => 'r141-agent-key', 'service_check_results' => [
            ['monitor_id' => 142, 'running' => $running, 'detail' => $running ? '' : "Agent nehlásí proces 'kresd'."],
        ]]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($body, true) ?: []];
};
// A server agent lists its processes and ports in the report itself.
$sm_report = function (bool $running) use ($base): int {
    $ch = curl_init($base . '/agent_api.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['agent_key' => 'r141-server-key', 'cpu' => 5.0, 'ram' => 30.0, 'hdd' => 40.0,
            'processes' => $running ? ['sshd', 'nginx'] : ['sshd'], 'ports' => $running ? [22, 443] : [22]]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 20,
    ]);
    curl_exec($ch);
    return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
};
$sm_status = fn (int $id): ?string => ($v = $pdo->query("SELECT status FROM monitors WHERE id = {$id}")->fetchColumn()) === false ? null : (string)$v;
$sm_agent_logs = fn (int $id): int => (int)$pdo->query("SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = {$id} AND checked_from = 'Agent'")->fetchColumn();
$sm_incidents = fn (int $id): array => $pdo->query("SELECT status FROM incidents WHERE monitor_id = {$id} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
try {
    [$sm_code, $sm_body] = $sm_post(false);
    check('údržba: agent_api výsledek přijme, ale nepočítá ho jako zapsaný', [$sm_code, $sm_body['applied'] ?? null], [200, 0]);
    check('údržba: služba zastavená kvůli údržbě nepřepíše stav na down', $sm_status(142), 'maintenance');
    check('údržba: a nevznikne z toho incident (DOWN alert se neposlal)', $sm_incidents(142), []);
    $sm_post(true);
    check('údržba: běžící služba stav taky nepřepíše, cron nemá co znovu ohlásit', $sm_status(142), 'maintenance');
    check('údržba: výsledky z okna se do historie nezapíšou (okno zapisuje cron)', $sm_agent_logs(142), 0);
    // The window has ended and the flag is still on, as until cron's next
    // run clears it: the window decides, and the result is written again.
    $pdo->prepare("UPDATE monitors SET maintenance_start = ?, maintenance_end = ? WHERE id = 142")->execute([$sm_at(-7200), $sm_at(-60)]);
    [$sm_code, $sm_body] = $sm_post(true);
    check('po skončeném okně se výsledek agenta zase zapíše', [$sm_code, $sm_body['applied'] ?? null, $sm_status(142), $sm_agent_logs(142)],
        [200, 1, 'up', 1]);
    check('konec údržby bez otevřeného incidentu je tichý', [$sm_incidents(142),
        (int)$pdo->query("SELECT COUNT(*) FROM notification_log WHERE monitor_id = 142")->fetchColumn()], [[], 0]);

    // The same through the report of a server agent. The service fails
    // before its window starts: that outage is written and opens an incident.
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, port, status, asset_id, category, maintenance, maintenance_start, maintenance_end)
                   VALUES (144, 'R141 nginx', 'agent_service', 'nginx', 443, 'up', 143, 'Test', 1, ?, ?)")
        ->execute([$sm_at(3600), $sm_at(7200)]);
    check('hlášení serverového agenta je přijato', $sm_report(false), 200);
    check('výpadek před začátkem okna se zapíše a otevře incident', [$sm_status(144), $sm_agent_logs(144), $sm_incidents(144)],
        ['down', 1, ['investigating']]);
    // The window starts and cron writes 'maintenance' (done here by hand).
    $pdo->prepare("UPDATE monitors SET status = 'maintenance', maintenance_start = ?, maintenance_end = ? WHERE id = 144")
        ->execute([$sm_at(-3600), $sm_at(3600)]);
    $sm_report(false);
    $sm_report(true);
    check('údržba: ani hlášení serverového agenta stav ani historii nepřepíše', [$sm_status(144), $sm_agent_logs(144)], ['maintenance', 1]);
    // After the window the service runs: the incident opened before it is a
    // real outage, and the recovery closes it, as cron does for its checks.
    $pdo->prepare("UPDATE monitors SET maintenance_start = ?, maintenance_end = ? WHERE id = 144")->execute([$sm_at(-7200), $sm_at(-60)]);
    $sm_report(true);
    check('po okně se služba zapíše jako běžící', [$sm_status(144), $sm_agent_logs(144)], ['up', 2]);
    check('a incident otevřený před oknem se uzavře', $sm_incidents(144), ['resolved']);
} finally {
    $sm_cleanup();
}

// --- A list of processes nobody read is not a list of nothing ---------------
//
// A failed `ps` sent `[]`, every watched process counted as missing and a
// healthy server went DOWN, with its messages. An unread list changes neither
// the monitor nor the services known by their process.
$up_cleanup = function () use ($pdo): void {
    foreach (['notification_log', 'monitor_logs', 'monitor_events', 'vps_metrics', 'incidents'] as $up_table) {
        $pdo->exec("DELETE FROM {$up_table} WHERE monitor_id BETWEEN 9641 AND 9645");
    }
    $pdo->exec("DELETE FROM monitors WHERE id BETWEEN 9641 AND 9645");
    $pdo->exec("DELETE FROM assets WHERE id = 9641");
};
$up_cleanup();
$pdo->exec("INSERT INTO assets (id, name) VALUES (9641, 'Server bez seznamu')");
$pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, asset_id, category, agent_key, monitored_processes) VALUES
    (9641, 'Server 9641', 'vps', 'server-9641', NULL, 'up', 9641, 'Test', 'k9641-agent-key', 'nginx, mysqld'),
    (9642, 'nginx s portem', 'agent_service', 'nginx', 443, 'up', 9641, 'Test', NULL, NULL),
    (9643, 'jen proces', 'agent_service', 'mysqld', NULL, 'up', 9641, 'Test', NULL, NULL),
    (9644, 'jen port', 'agent_service', '', 5432, 'up', 9641, 'Test', NULL, NULL)");
$up_report = fn (array $extra): int => bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'],
    (string)json_encode(['agent_key' => 'k9641-agent-key', 'cpu' => 5.0, 'ram' => 30.0, 'hdd' => 40.0] + $extra))[0];
$up_state = fn (): array => $pdo->query("SELECT status FROM monitors WHERE id BETWEEN 9641 AND 9644 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$up_details = fn (): array => json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 9641")->fetchColumn(), true) ?: [];
$up_rows = fn (int $id): int => (int)$pdo->query("SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = {$id}")->fetchColumn();
$up_reason = fn (): ?string => ($v = $pdo->query("SELECT error_message FROM monitor_logs WHERE monitor_id = 9641 ORDER BY id DESC LIMIT 1")->fetchColumn()) === false ? null : $v;
$up_sent = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM notification_log WHERE monitor_id BETWEEN 9641 AND 9644")->fetchColumn();
$up_tips = function () use ($base, $cookie_jar): array {
    [, $up_found] = api_get_auth($base, 'action=findings&monitor_id=9641', $cookie_jar);
    $up_tips = array_filter($up_found['findings'] ?? [], fn ($f) => str_starts_with((string)($f['kind'] ?? ''), 'knowledge_tip_process'));
    return array_values(array_map(fn ($f) => [$f['kind'], $f['severity']], $up_tips));
};
$up_all = ['nginx', 'mysqld', 'sshd'];
$up_ports = [22, 443, 5432];
try {
    check('vše běží', [$up_report(['processes' => $up_all, 'ports' => $up_ports]), $up_state(), $up_details()['processes_unknown_since'] ?? 'klíč není'],
        [200, ['up', 'up', 'up', 'up'], 'klíč není']);
    check_true('údaj o seznamu se zapisuje vždy, i když se přečetl', array_key_exists('processes_unknown_since', $up_details()));
    $up_before = [$up_rows(9642), $up_rows(9643), $up_rows(9644), $up_sent()];
    $up_unread = ['prázdný' => ['processes' => []], 'null' => ['processes' => null], 'null v poli' => ['processes' => [null]],
        'prázdné jméno' => ['processes' => ['']], 'bez klíče' => []];
    $up_got = [];
    foreach ($up_unread as $up_name => $up_extra) {
        $up_got[$up_name] = [$up_report($up_extra + ['ports' => [22]]), array_slice($up_state(), 0, 3), $up_details()['missing_processes'] ?? null];
    }
    check('nepřečtený seznam zdravý server ani službu neshodí', $up_got, array_fill_keys(array_keys($up_unread), [200, ['up', 'up', 'up'], []]));
    check('o službách, které se poznají i podle procesu, se nic nezapíše, o portu ano',
        [$up_rows(9642) - $up_before[0], $up_rows(9643) - $up_before[1], $up_rows(9644) - $up_before[2], $up_state()[3]], [0, 0, 5, 'down']);
    $up_since = $up_details()['processes_unknown_since'] ?? null;
    check_true('od kdy se seznam nečte, se ví', is_int($up_since) && abs(time() - $up_since) < 60);
    check('a řekne to nález, ne výpadek', $up_tips(), [['knowledge_tip_processes_unknown', 'warning']]);
    $pdo->exec("UPDATE monitors SET last_details = JSON_SET(last_details, '$.processes_unknown_since', 1700000000) WHERE id = 9641");
    $up_report(['ports' => $up_ports]);
    check('začátek se dalším hlášením neposune', [$up_details()['processes_unknown_since'] ?? null, $up_state()], [1700000000, ['up', 'up', 'up', 'up']]);

    $up_report(['processes' => ['mysqld', 'sshd'], 'ports' => $up_ports]);
    check('přečtený seznam bez hlídaného procesu je výpadek a nález zmizí', [$up_state()[0], $up_reason(), $up_details()['processes_unknown_since'] ?? null, $up_tips()],
        ['down', 'Chybí běžící proces: nginx', null, [['knowledge_tip_process_missing', 'critical']]]);
    $up_quiet = $up_sent();
    foreach ($up_unread as $up_extra) {
        $up_report($up_extra + ['ports' => $up_ports]);
    }
    check('nepřečtený seznam není návrat: proces chybí dál, se stejným důvodem a bez zprávy',
        [$up_state()[0], $up_reason(), $up_details()['missing_processes'] ?? null, $up_sent() - $up_quiet], ['down', 'Chybí běžící proces: nginx', ['nginx'], 0]);
    check('nález řekne obojí', $up_tips(), [['knowledge_tip_process_missing', 'critical'], ['knowledge_tip_processes_unknown', 'warning']]);
    // The names decide while the list is unread, so the size limit may not
    // shed them. Long strings go only after every list went.
    $up_report(['ports' => $up_ports] + array_fill_keys(array_map(fn ($i) => "long_{$i}", range(1, 9)), str_repeat('x', 8000)));
    $up_dropped = $up_details()['details_dropped'] ?? [];
    check('ani když se údaje nevejdou a zahodí se všechny seznamy', [array_values(array_intersect(['ports', 'missing_processes', 'long_1'], $up_dropped)),
        $up_details()['missing_processes'] ?? null, $up_state()[0]], [['ports', 'long_1'], ['nginx'], 'down']);
    $pdo->exec("UPDATE monitors SET last_details = NULL WHERE id = 9641");
    $up_report(['processes' => $up_all, 'ports' => $up_ports]);
    check('návrat přijde až s přečteným seznamem', [$up_state()[0], $up_details()['missing_processes'] ?? null], ['up', []]);

    // Silence took it DOWN, and the report proves that it runs.
    $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 9641");
    $up_report(['ports' => $up_ports]);
    check('server, který mlčel, se vrátí i s nepřečteným seznamem', $up_state()[0], 'up');
    // Stored by an older version, which could not tell the two apart.
    $pdo->exec("UPDATE monitors SET status = 'down', last_details = '{\"missing_processes\":[\"nginx\",\"mysqld\"]}' WHERE id = 9641");
    $up_report(['ports' => $up_ports]);
    check('výpadek z údajů starší verze se nedrží, řekne to nález', [$up_state()[0], $up_tips()], ['up', [['knowledge_tip_processes_unknown', 'warning']]]);
} finally {
    $up_cleanup();
}

// --- What a silent machine last said is no finding ---------------------------
//
// The newest values were judged however old they were: a machine silent for a
// week "had" its CPU at 95 % and a full disk. Now one line says that they are
// old, and an outage found by silence says it itself.
$old_cleanup = function () use ($pdo): void {
    foreach (['notification_log', 'monitor_logs', 'monitor_events', 'vps_metrics', 'incidents'] as $old_table) {
        $pdo->exec("DELETE FROM {$old_table} WHERE monitor_id BETWEEN 9651 AND 9655");
    }
    $pdo->exec("DELETE FROM monitors WHERE id BETWEEN 9651 AND 9655");
    $pdo->exec("DELETE FROM assets WHERE id = 9651");
    bk_setting_set($pdo, 'agent_offline_timeout', '50');
};
$old_cleanup();
$pdo->exec("INSERT INTO assets (id, name) VALUES (9651, 'Zmlklý stroj')");
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, asset_id, category, monitored_processes, last_status_change) VALUES
    (9651, 'TS s agentem', 'teamspeak', 'ts-9651.test', 'up', NULL, 'Test', 'mysqld', NOW()),
    (9652, 'Server', 'vps', 'server-9652', 'up', 9651, 'Test', NULL, NOW()),
    (9653, 'TS na serveru', 'teamspeak', 'ts-9653.test', 'up', 9651, 'Test', NULL, NOW()),
    (9654, 'Router', 'openwrt', 'router-9654', 'up', NULL, 'Test', NULL, NOW()),
    (9655, 'Web s cPanelem', 'web', 'https://web-9655.test', 'up', NULL, 'Test', NULL, NOW())");
$pdo->exec("UPDATE monitors SET agent_key = 'k9652-agent-key' WHERE id = 9652");
$pdo->exec("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at)
    SELECT 9654, 'Router', 'openwrt', 'wan_reconnected', '', NOW() - INTERVAL d DAY FROM (SELECT 1 AS d UNION SELECT 2 UNION SELECT 3) days");
// Nineteen days of a calm processor, so that 97 % of today is unusual, and
// of a disk that fills up by a percent a day.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, hdd_usage, checked_at) VALUES "
    . implode(', ', array_map(fn (int $i): string => '(9651, 10, ' . (84 - round($i * 16 / 24, 1)) . ', NOW() - INTERVAL ' . (4 * 24 + 8 + $i * 16) . ' HOUR)', range(1, 30))));
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, source, checked_at) VALUES "
    . implode(', ', array_map(fn (int $i): string => "(9654, 'up', 10, 'agent', NOW() - INTERVAL " . (4 * 24 + 8 + $i * 16) . ' HOUR)', range(1, 30))));
/** Everybody's last report came $mins ago: the details, the measured rows and the router's response. */
$old_said = function (int $mins) use ($pdo): void {
    $pdo->exec("DELETE FROM vps_metrics WHERE monitor_id BETWEEN 9651 AND 9655 AND checked_at > NOW() - INTERVAL 3 DAY");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id BETWEEN 9651 AND 9655 AND checked_at > NOW() - INTERVAL 3 DAY");
    $pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage, checked_at) VALUES "
        . implode(', ', array_map(fn (int $id): string => "({$id}, 97, 96, 92, NOW() - INTERVAL {$mins} MINUTE), ({$id}, 97, 96, 92, NOW() - INTERVAL " . ($mins + 20) . ' MINUTE)', range(9651, 9655))));
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, source, checked_at) VALUES (9654, 'up', 890, 'agent', NOW() - INTERVAL {$mins} MINUTE)");
    $said = ['agent_last_seen' => time() - 60 * $mins, 'agent_version' => '99.0', 'cpu' => 97.0, 'ram' => 96.0, 'hdd' => 92.0,
        'inode_usage' => 95, 'missing_processes' => ['mysqld'], 'processes_unknown_since' => null];
    $router = $said + ['conntrack_pct' => 95, 'ups_status' => 'OB', 'wan_up' => false, 'wan_proto' => 'dhcp', 'lte_up' => false,
        'oom_kills' => 2, 'oom_kill_at' => time() - 60 * $mins, 'top_cpu_processes' => [['name' => 'hostapd', 'cpu' => 80]]];
    foreach ([9651 => $said, 9652 => $said, 9653 => null, 9654 => $router, 9655 => null] as $id => $details) {
        $pdo->prepare('UPDATE monitors SET last_details = ? WHERE id = ?')->execute([$details === null ? null : json_encode($details), $id]);
    }
};
/** The kinds of one device's findings with their severity, an insight by its text. */
$old_found = function (int $id) use ($base, $cookie_jar): array {
    [, $answer] = api_get_auth($base, "action=findings&monitor_id={$id}&lang=cs&limit=500", $cookie_jar);
    $kinds = array_map(fn (array $f): string => ($f['source'] === 'insight' ? $f['title'] : $f['kind']) . ' ' . $f['severity'], $answer['findings'] ?? []);
    sort($kinds);
    return $kinds;
};
$old_load = function (int $id) use ($base, $cookie_jar): array {
    [, $answer] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $row = array_column($answer['monitors'] ?? [], null, 'id')[$id] ?? [];
    return [$row['cpu'] ?? null, $row['ram'] ?? null, $row['hdd'] ?? null];
};
$old_summary = fn (int $id): string => (string)(api_get_auth($base, "action=monitor_insights&monitor_id={$id}&lang=cs", $cookie_jar)[1]['summary'] ?? '');
$old_starts = fn (array $kinds, string $with): array => array_values(array_filter($kinds, fn (string $k): bool => str_starts_with($k, $with)));
$old_calm = 'Žádné aktuální problémy';
try {
    $old_said(2);
    $old_now = $old_found(9651);
    $old_grows = 'Disk roste přibližně o ';
    check('hlášení před dvěma minutami se posuzuje', [array_values(array_filter($old_now, fn ($k) => !str_contains($k, 'ts3') && !str_starts_with($k, $old_grows))), $old_load(9651)],
        [['Neobvyklé využití CPU: 97,0 %. warning', 'knowledge_tip_inode_high critical', 'knowledge_tip_process_missing critical',
            'metric_high warning', 'metric_high warning', 'metric_high warning'], [97, 96, 92]]);
    $old_days = bk_days_to_full($pdo, 9651);
    check('rostoucí disk dostane předpověď a štítek u grafu tentýž počet dní', [array_keys($old_days), count(array_filter($old_starts($old_now, $old_grows),
        fn (string $k): bool => str_contains($k, " {$old_days['hdd']} ")))], [['hdd'], 1]);
    // The same findings in the other language, and both sides of the forecast.
    $old_titles = function (string $lang) use ($base, $cookie_jar): array {
        [, $answer] = api_get_auth($base, "action=findings&monitor_id=9651&lang={$lang}&limit=500", $cookie_jar);
        return array_values(array_filter(array_merge(array_column($answer['findings'] ?? [], 'title'), array_column($answer['findings'] ?? [], 'detail')),
            fn (?string $text): bool => preg_match('~97[.,]0|/den|/day|: 92[.,]0~', (string)$text) === 1));
    };
    $old_plain = fn (array $texts): string => (string)preg_replace(['/\d+(?= d[na]| days)/', '~\d+([.,])\d\d(?= ?%/)~'], ['N', 'N$1NN'], implode(' | ', $texts));
    check('odhad i neobvyklou hodnotu píše jazyk čtenáře', [$old_plain($old_titles('cs')), $old_plain($old_titles('en'))], [
        'Neobvyklé využití CPU: 97,0 %. | Disk roste přibližně o N,NN %/den - při tomto tempu bude plný přibližně za N dní. | Aktuální hodnota: 92,0 %.',
        'Unusual CPU utilization: 97.0%. | Disk usage is growing by roughly N.NN%/day - at this rate it will be full in about N days. | Current value: 92.0%.',
    ]);
    $pdo->exec('UPDATE vps_metrics SET ram_usage = 20 WHERE monitor_id = 9651 AND ram_usage IS NULL');
    $old_ram = fn (string $lang): array => bk_with_email_lang($lang, fn (): array => array_values(preg_grep('/RAM/', array_column(bk_get_anomaly_insights($pdo, ['id' => 9651, 'last_details' => null]), 'text'))));
    check('u paměti také', [$old_ram('cs'), $old_ram('en')], [['Neobvyklé využití RAM: 96,0 %.'], ['Unusual RAM utilization: 96.0%.']]);
    $pdo->exec('UPDATE vps_metrics SET ram_usage = NULL WHERE monitor_id = 9651 AND ram_usage = 20');
    $old_router_now = $old_found(9654);
    check_true('u routeru i síť, odezva a proces, který ho zatěžuje', count($old_router_now) >= 11
        && $old_starts($old_router_now, 'knowledge_tip_ow_hostapd') !== [] && $old_starts($old_router_now, 'Neobvyklá latence') !== []);
    check('a web s cPanelem také', [$old_starts($old_found(9655), 'metric_high'), $old_load(9655)], [array_fill(0, 3, 'metric_high warning'), [97, 96, 92]]);
    check_true('tlak na procesor se počítá', bk_metric_pressure($pdo, 9651, 'cpu_usage', 85.0) !== null);

    $old_said(120);
    $old_line = 'Poslední zpracované hlášení agenta je z ' . date('d.m.Y H:i', time() - 7200);
    check('služba běží a agent dvě hodiny mlčí: řekne to jediný nález', array_values(array_filter($old_found(9651), fn ($k) => !str_contains($k, 'ts3'))),
        ['knowledge_tip_agent_old warning']);
    [, $old_answer] = api_get_auth($base, 'action=findings&monitor_id=9651&lang=cs', $cookie_jar);
    check_true('i s časem posledního hlášení', str_contains(implode(' ', array_column($old_answer['findings'] ?? [], 'title')), $old_line));
    check('seznam monitorů staré hodnoty neukáže', [$old_load(9651), $old_load(9655)], [[null, null, null], [null, null, null]]);
    check('ani web, kterému cPanel přestal odpovídat', $old_starts($old_found(9655), 'metric_high'), []);
    check('u služby na cizím agentovi také', $old_starts($old_found(9653), 'knowledge_tip_'), ['knowledge_tip_agent_old warning']);
    check('starý tlak na procesor není tlak a z dneška se nepočítá, kdy dojde místo', [bk_metric_pressure($pdo, 9651, 'cpu_usage', 85.0), bk_days_to_full($pdo, 9651)], [null, []]);
    check('routeru zůstane, co se stalo a jak si vedl, a řádek o starém hlášení', $old_found(9654), [
        'Latence se za posledních 14 dní zvýšila přibližně o 1100 %. warning', 'OOM killer od startu systému zasáhl 2× - dochází paměť. warning',
        'WAN se za posledních 7 dní odpojila 3× (měřeno čítačem agenta). warning', 'knowledge_tip_agent_old warning']);
    check_true('souhrn netvrdí klid', str_contains($old_summary(9651), $old_line) && !str_contains($old_summary(9651), $old_calm));

    $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 9652");
    check('server, který kvůli mlčení nejede, to neříká dvakrát', $old_found(9652), ['status_down critical']);
    $pdo->exec("UPDATE monitors SET status = 'unknown', last_checked = NOW() WHERE id = 9652");
    check('ani když se o něm jen neví', $old_found(9652), ['status_unknown_stale warning']);
    $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 9651");
    check('služba kontrolovaná zvenku řekne obojí', $old_starts($old_found(9651), 'knowledge_tip_agent_old'), ['knowledge_tip_agent_old warning']);
    foreach (['paused', 'maintenance'] as $old_status) {
        $pdo->exec("UPDATE monitors SET status = '{$old_status}' WHERE id IN (9651, 9652)");
        check("ve stavu {$old_status} se o mlčení nemluví", [$old_starts($old_found(9651), 'knowledge_tip_agent_old'), $old_found(9652)], [[], []]);
    }
    $pdo->exec("UPDATE monitors SET status = 'up' WHERE id IN (9651, 9652)");

    // Nobody is told that an agent is silent, but its figures are as old.
    bk_setting_set($pdo, 'agent_offline_timeout', '0');
    check('bez hlídání mlčení je to jen informace', [$old_found(9652), $old_load(9652)], [['knowledge_tip_agent_old info'], [null, null, null]]);
    check_true('ani tehdy souhrn netvrdí klid', str_contains($old_summary(9652), $old_line) && !str_contains($old_summary(9652), $old_calm));
    bk_setting_set($pdo, 'agent_offline_timeout', '180');
    check('delší limit platí i pro nálezy', [$old_starts($old_found(9652), 'metric_high'), $old_load(9652)], [array_fill(0, 3, 'metric_high warning'), [97, 96, 92]]);
    bk_setting_set($pdo, 'agent_offline_timeout', '50');

    // The report by e-mail: the machine stays in the table, its old load does not.
    $old_digest = build_digest_data($pdo, 'weekly');
    $old_rows = array_column($old_digest['agent_health'], null, 'name');
    check('report: zmlklý stroj zůstane v tabulce bez staré zátěže', [$old_rows['Server']['cpu_usage'], $old_rows['Server']['hdd_usage'], abs($old_rows['Server']['last_report'] - (time() - 7200)) < 60], [null, null, true]);
    check_true('e-mail řekne, z kdy je poslední hlášení', str_contains(render_digest_html($old_digest), 'Server (poslední hlášení ' . date('d.m.Y H:i', $old_rows['Server']['last_report']) . ')'));
    $old_said(2);
    $old_digest = build_digest_data($pdo, 'weekly');
    check('report: stroj, který hlásí, má svoje hodnoty', [(float)array_column($old_digest['agent_health'], null, 'name')['Server']['cpu_usage'],
        isset(array_column($old_digest['agent_health'], null, 'name')['Server']['last_report'])], [97.0, false]);
    // One row for a machine, whoever wrote into the table last: the check of a Minecraft or a Discord
    // server stores its people there, and two rows of one second doubled the machine.
    $pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage, ts_clients_online, checked_at) VALUES
        (9652, 31, 32, 33, NULL, NOW() - INTERVAL 1 MINUTE), (9652, 41, 42, 43, NULL, NOW() - INTERVAL 1 MINUTE), (9652, NULL, NULL, NULL, 7, NOW())");
    $pdo->exec('DELETE FROM vps_metrics WHERE monitor_id = 9653');
    $pdo->exec('INSERT INTO vps_metrics (monitor_id, ts_clients_online) VALUES (9653, 12)');
    $old_table = array_values(array_filter(build_digest_data($pdo, 'weekly')['agent_health'], fn (array $r): bool => in_array($r['name'], ['Server', 'TS na serveru'], true)));
    check('report: stroj je v tabulce jednou s poslední zátěží a služba bez zátěže vůbec',
        array_map(fn (array $r): array => [$r['name'], (float)$r['cpu_usage']], $old_table), [['Server', 41.0]]);
    // The limits are those the alerts use: a preset of the monitor goes before its own.
    // The mail prints eight recommendations, so the rest of the fleet stays out of it.
    $pdo->beginTransaction();
    $pdo->exec('UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL AND id <> 9652');
    $pdo->exec("INSERT INTO metric_presets (id, name, cpu_threshold) VALUES (9651, 'Report preset', 40)");
    $pdo->exec('UPDATE monitors SET preset_id = 9651, cpu_threshold = 95, ram_threshold = 95, hdd_threshold = 95 WHERE id = 9652');
    check('report: doporučení počítá s limitem presetu', array_values(array_filter(build_digest_data($pdo, 'weekly')['recommendations'],
        fn (string $r): bool => str_contains($r, 'Server Server '))), [sprintf(t('digest_cpu_high'), 'Server', 40)]);
    $pdo->rollBack();
    // An agent that reports while its disk does not answer (a dead network mount).
    $pdo->exec('UPDATE vps_metrics SET hdd_usage = NULL WHERE monitor_id = 9651 AND checked_at > NOW() - INTERVAL 1 DAY');
    check('disk, který agent nepřečetl, předpověď nemá', bk_days_to_full($pdo, 9651), []);
} finally {
    $old_cleanup();
}
