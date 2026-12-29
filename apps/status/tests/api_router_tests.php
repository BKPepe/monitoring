<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * what a router reports, its speed tests, events and recommendations.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// --- Admin role of account 1 across a schema bump -------------------------
// Every schema bump used to run "UPDATE users SET role = 'admin' WHERE id = 1",
// giving full rights back to an account an admin had deliberately demoted.
$role_of = function (int $uid) use ($pdo): ?string {
    $st = $pdo->prepare("SELECT role FROM users WHERE id = ?");
    $st->execute([$uid]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string)$v;
};
$force_schema_bump = function () use ($pdo): void {
    $pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('schema_version', 'test-old') ON DUPLICATE KEY UPDATE key_value = 'test-old'");
};
// The one-time data fixes that ran (migrations.php keeps their ids), and a
// database from before one of them: its id leaves the record.
$data_fixes_applied = function () use ($pdo): array {
    $ids = json_decode((string)$pdo->query("SELECT key_value FROM settings WHERE key_name = 'data_fixes_applied'")->fetchColumn(), true);
    return is_array($ids) ? $ids : [];
};
$forget_data_fix = function (string $id) use ($pdo, $data_fixes_applied): void {
    $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'data_fixes_applied'")
        ->execute([json_encode(array_values(array_diff($data_fixes_applied(), [$id])))]);
};
check('první běh migrací zapsal všechny jednorázové opravy dat', $data_fixes_applied(), [
    'cpanel-monitors-to-web', 'agent-keys', 'one-asset-per-monitor', 'speedtest-source-turris', 'speedtest-below-0.1-mbps',
    'cloudflare-location-history', 'sms-profile-switch-keeps-delivery', 'lte-cell-id-forgotten', 'telegram-quiet-where-all-is-off',
]);
$pdo->prepare("INSERT INTO users (username, email, password_hash, role) VALUES ('second_admin', 'second_admin@example.com', ?, 'admin')")
    ->execute([password_hash('DruheHeslo123!', PASSWORD_DEFAULT)]);
$second_admin_id = (int)$pdo->lastInsertId();
$role1_before = $role_of(1);
$pdo->exec("UPDATE users SET role = 'user' WHERE id = 1");
$force_schema_bump();
api_get($base, 'action=public_status');
check_true('migrace skutečně proběhla', $pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn() !== 'test-old');
check('degradovaný účet 1 zůstane uživatelem, když jiný admin existuje', $role_of(1), 'user');
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$second_admin_id]);
$force_schema_bump();
api_get($base, 'action=public_status');
check('bez jediného admina migrace účtu 1 roli admin vrátí', $role_of(1), 'admin');
$pdo->prepare("UPDATE users SET role = ? WHERE id = 1")->execute([$role1_before ?? 'admin']);

// --- Ingest of an 0.1.7 report (fixture: the user's Turris Omnia) -------------
//
// The payload of a real router goes in and what comes out is checked column by
// column: the sanitizers, the band totals and the step metrics all sit on this
// one path, and a value that quietly became 0 or a bound would look exactly
// like a measurement on the page.
$omnia_fx = require __DIR__ . '/fixtures/omnia_router.php';
$omnia_pl = $omnia_fx['payload'];
$omnia_before_id = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM vps_metrics")->fetchColumn();
$omnia_details = function () use ($pdo): array {
    return json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
};
$omnia_metrics = function (string $cols) use ($pdo): array {
    return $pdo->query("SELECT {$cols} FROM vps_metrics WHERE monitor_id = 2 ORDER BY id DESC LIMIT 1")->fetch() ?: [];
};
$omnia_num = fn ($v) => $v === null ? null : (float)$v;
// `?? ` cannot tell a key that is missing from one that is honestly null.
$omnia_at = fn ($a, string $k) => is_array($a) && array_key_exists($k, $a) ? $a[$k] : 'chybí';

// The router's clock is read as the distance from ours, so the fixture's own
// moment (2026-09-16) would be stored as a five-day skew.
check('Omnia 0.1.7: hlášení z fixture agent přijme', $post_agent(array_merge($omnia_pl, ['agent_time' => time()])), 200);
$om = $omnia_metrics('wifi_noise_24g, wifi_noise_5g, wifi_noise_6g, wifi_busy_24g, wifi_busy_5g, wifi_busy_6g, wifi_busy_other_24g, wifi_busy_other_5g, wifi_busy_other_6g, wifi_weak_clients, wifi_wpa2_clients, wifi_6e_unserved, wifi_5g_capable_24g');
check('Omnia: šum a vytížení kanálu na 5 GHz', [$omnia_num($om['wifi_noise_5g']), $omnia_num($om['wifi_busy_5g']), $omnia_num($om['wifi_busy_other_5g'])], [-92.0, 3.5, 1.2]);
check('Omnia: slabý klient jeden, WPA2 klientů opravdu nula', [$omnia_num($om['wifi_weak_clients']), $omnia_num($om['wifi_wpa2_clients'])], [1.0, 0.0]);
check('Omnia: dva klienti s 6 GHz bez 6GHz rádia = 1', $omnia_num($om['wifi_6e_unserved']), 1.0);
check('Omnia: pásma bez rádia zůstanou NULL, ne nula', [
    $om['wifi_noise_24g'], $om['wifi_noise_6g'], $om['wifi_busy_24g'], $om['wifi_busy_6g'],
    $om['wifi_busy_other_24g'], $om['wifi_busy_other_6g'], $om['wifi_5g_capable_24g'],
], [null, null, null, null, null, null, null]);
$om_wan = $omnia_metrics('wan_link_mbit, cpu_core_max, cpu_core_max_softirq, wan_rx_mbps, wan_tx_mbps, wan_errors, wan_drops, wan_ring_drops, wan_link_flaps, conntrack_drops, agent_run_ms, clock_skew_s, conntrack_pct');
check('Omnia: rychlost linky WAN se uloží', $omnia_num($om_wan['wan_link_mbit']), 2500.0);
check('Omnia: nezměřené CPU jádro, rychlosti WAN a doba běhu zůstanou NULL', [
    $om_wan['cpu_core_max'], $om_wan['cpu_core_max_softirq'], $om_wan['wan_rx_mbps'],
    $om_wan['wan_tx_mbps'], $om_wan['agent_run_ms'], $om_wan['conntrack_pct'],
], [null, null, null, null, null, null]);
check('Omnia: první hlášení nemá s čím porovnat, kroky jsou NULL', [
    $om_wan['wan_errors'], $om_wan['wan_drops'], $om_wan['wan_ring_drops'],
    $om_wan['wan_link_flaps'], $om_wan['conntrack_drops'],
], [null, null, null, null, null]);
check_true('Omnia: odchylka hodin je změřená a malá', ($om_wan['clock_skew_s'] ?? null) !== null && (int)$om_wan['clock_skew_s'] <= 5);

$omd = $omnia_details();
check('Omnia: rádio dostane odvozenou generaci a šířku', [$omd['wifi_radios'][0]['generation'] ?? null, $omd['wifi_radios'][0]['width_mhz'] ?? null], [6, 80]);
check('Omnia: nástroje routeru jsou striktní booly', [
    $omd['agent_tools']['librespeed_cli'] ?? 'chybí', $omd['agent_tools']['ethtool'] ?? 'chybí',
    $omd['agent_tools']['tc'] ?? 'chybí', $omd['agent_tools']['pkg_manager'] ?? 'chybí',
], [true, false, false, 'opkg']);
check('Omnia: cesta WAN si nese conduit a strop portů LAN', [
    $omd['wan_path']['lan_port_cap_mbit'] ?? null, $omd['wan_path']['lan_conduits'][0]['dev'] ?? null,
    $omd['wan_path']['lan_conduits'][0]['mbit'] ?? null, $omnia_at($omd['wan_path'] ?? null, 'wan_rx_ring_drops'),
], [1000, 'eth1', 1000, null]);
// The wired switch (0.1.8). Five ports, two without a cable: their rate and
// duplex must arrive as null - a dead socket showing "1000 Mbit/s" would be
// read as a working one. lan1 at 100 is the partner's limit, not a fault.
$omd_lan = is_array($omd['lan_ports'] ?? null) ? $omd['lan_ports'] : [];
check('Omnia: přepínač dorazí port po portu, bez kabelu bez rychlosti', [
    array_column($omd_lan['ports'] ?? [], 'name'), array_column($omd_lan['ports'] ?? [], 'link'),
    array_column($omd_lan['ports'] ?? [], 'speed_mbit'),
], [['lan0', 'lan1', 'lan2', 'lan3', 'lan4'], [true, true, false, false, true], [1000, 100, null, null, 1000]]);
check('Omnia: 100 Mbit na lan1 je strop protistrany, port sám umí 1000', [
    $omd_lan['ports'][1]['partner_max_mbit'] ?? null, $omd_lan['ports'][1]['max_mbit'] ?? null,
    $omnia_at($omd_lan['ports'][2] ?? null, 'partner_max_mbit'),
], [100, 1000, null]);
check('Omnia: jedno gigabitové vedení ke CPU a nezměřené počty zůstanou null', [
    $omd_lan['conduits'] ?? null, $omd_lan['bridge'] ?? null,
    $omnia_at($omd_lan, 'clients_total'), $omnia_at($omd_lan['ports'][0] ?? null, 'clients'),
    $omd_lan['ports'][3]['clients'] ?? 'chybí',
], [[['dev' => 'eth1', 'link' => true, 'speed_mbit' => 1000, 'duplex' => 'full']], 'br-lan', null, null, 0]);
// A router that could not look must say so, and the section must not be kept
// from an older report - the cable picture goes stale within a minute.
check('Omnia: router, který se nemohl podívat, hlásí null místo starého obrázku', [
    $post_agent(array_merge($omnia_pl, ['agent_time' => time(), 'lan_ports' => null])),
    $omnia_at($omnia_details(), 'lan_ports'),
], [200, null]);
$omnia_lan_dirty = array_merge($omnia_pl, ['agent_time' => time()]);
$omnia_lan_dirty['lan_ports']['ports'][0]['mac'] = 'aa:bb:cc:dd:ee:ff';
$omnia_lan_dirty['lan_ports']['ports'][0]['clients'] = -3;
$omnia_lan_dirty['lan_ports']['hostnames'] = ['notebook'];
check('Omnia: hlášení s MAC a jménem stanice u portu agent přijme', $post_agent($omnia_lan_dirty), 200);
$omd_lan2 = $omnia_details()['lan_ports'] ?? [];
check('MAC, jména stanic ani záporný počet se k portu nedostanou', [
    array_keys($omd_lan2['ports'][0] ?? []), array_key_exists('hostnames', $omd_lan2),
    $omnia_at($omd_lan2['ports'][0] ?? null, 'clients'),
], [['name', 'link', 'speed_mbit', 'duplex', 'max_mbit', 'partner_max_mbit', 'clients'], false, null]);
check_false('a ani hodnota té MAC nikde v details není',
    str_contains((string)json_encode($omnia_details()), 'aa:bb:cc'));
// It reaches the app on the router detail path that already exists - the
// `details` object of action=monitors - so there is no new endpoint to guard.
// The public view is an allow-list, and the household's wiring is not on it.
check('Omnia: čisté hlášení se uloží zpět', $post_agent(array_merge($omnia_pl, ['agent_time' => time()])), 200);
[, $lan_app] = api_get_auth($base, 'action=monitors', $cookie_jar);
$lan_app_router = null;
foreach ($lan_app['monitors'] ?? [] as $m) {
    if ((int)$m['id'] === 2) { $lan_app_router = $m; }
}
check('aplikace dostane přepínač stávající cestou detailu routeru, bez nového endpointu', [
    array_column($lan_app_router['details']['lan_ports']['ports'] ?? [], 'name'),
    $lan_app_router['details']['lan_ports']['conduits'][0]['speed_mbit'] ?? null,
], [['lan0', 'lan1', 'lan2', 'lan3', 'lan4'], 1000]);
[, $lan_anon, $lan_anon_raw] = api_get($base, 'action=monitors');
$lan_anon_router = null;
foreach ($lan_anon['monitors'] ?? [] as $m) {
    if ((int)$m['id'] === 2) { $lan_anon_router = $m; }
}
check_false('anonym zapojení kabelů v domácnosti nevidí',
    array_key_exists('lan_ports', $lan_anon_router['details'] ?? []) || str_contains($lan_anon_raw, 'lan_ports'));
check('Omnia: seznam disků se uloží i s časem odběru a klíčem', [
    count($omd['storage_disks'] ?? []), strlen((string)($omd['storage_disks'][0]['key'] ?? '')),
    isset($omd['storage_disks_at']), $omnia_at($omd['storage_disks'][0] ?? null, 'emmc'),
], [1, 16, true, null]);
check('Omnia: čisté hlášení nehlásí žádnou ztrátu dat', [$omnia_at($omd, 'details_dropped'), $omnia_at($omd, 'ingest_issues')], [[], []]);

// G24: co router nepozná, dojde jako null a null také zůstane. Agent 0.1.7
// posílá null, když žádnou konfiguraci SQM nenašel ani resolver nerozpoznal.
// Dřív se z toho na serveru stala tvrzení „shaper vypnutý" a „Dnsmasq".
$omnia_unknown = array_merge($omnia_pl, ['agent_time' => time(),
    'sqm_enabled' => null, 'dns_engine' => null, 'dns_encryption' => null,
    'dns_servers' => null, 'wan_reconnect_count' => null]);
check('G24: hlášení, kde router pět věcí nepozná, agent přijme', $post_agent($omnia_unknown), 200);
$omd_unknown = $omnia_details();
check('G24: neznámý stav SQM a resolveru zůstane null, ne tvrzení', [
    $omnia_at($omd_unknown, 'sqm_enabled'), $omnia_at($omd_unknown, 'dns_engine'),
    $omnia_at($omd_unknown, 'dns_encryption'), $omnia_at($omd_unknown, 'dns_servers'),
], [null, null, null, null]);
// Starší agent posílá booly dál a nic se mu nemění.
check('G24: agent, který SQM zná, hlásí dál true/false', [
    $post_agent(array_merge($omnia_pl, ['agent_time' => time(), 'sqm_enabled' => false])),
    $omnia_at($omnia_details(), 'sqm_enabled'),
], [200, false]);

// --- Agent 0.1.9: CPU time of the previous run, runs the takeover stopped -----
//
// agent_prev_cpu_ms is a stored metric (the fleet's measured cost per release),
// runs_skipped_killed a counter in last_details for the reports_missing issue.
// An agent up to 0.1.8 sends neither key, and "not measured" must stay null:
// a 0 would read as a free run and as "nothing was killed".
$cpu_col = function () use ($omnia_metrics) {
    $row = $omnia_metrics('agent_prev_cpu_ms');
    if (!array_key_exists('agent_prev_cpu_ms', $row)) {
        return 'chybí';
    }
    return $row['agent_prev_cpu_ms'] === null ? null : (int)$row['agent_prev_cpu_ms'];
};
$cpu_seen = function () use ($cpu_col, $omnia_details, $omnia_at): array {
    $d = $omnia_details();
    return [$cpu_col(), $omnia_at($d, 'agent_prev_cpu_ms'), $omnia_at($d, 'runs_skipped_killed')];
};
$omnia_018 = array_merge($omnia_pl, ['agent_time' => time()]);
unset($omnia_018['agent_prev_cpu_ms'], $omnia_018['runs_skipped_killed']);
check('0.1.9: hlášení agenta 0.1.8 bez nových klíčů agent přijme', $post_agent($omnia_018), 200);
check('0.1.9: agent 0.1.8 CPU čas ani ukončené běhy neměří - null ve sloupci i v details, ne nula',
    $cpu_seen(), [null, null, null]);
$omnia_019 = array_merge($omnia_pl, ['agent_time' => time()]);
check('0.1.9: hlášení s CPU časem a ukončenými běhy agent přijme',
    $post_agent(array_merge($omnia_019, ['agent_prev_cpu_ms' => 190, 'runs_skipped_killed' => 2])), 200);
check('0.1.9: CPU čas předchozího běhu se uloží jako metrika i do details, ukončené běhy do details',
    $cpu_seen(), [190, 190, 2]);
check('0.1.9: skutečná nula je měření, ne neznámo',
    [$post_agent(array_merge($omnia_019, ['agent_prev_cpu_ms' => 0, 'runs_skipped_killed' => 0])), $cpu_seen()],
    [200, [0, 0, 0]]);
check('0.1.9: horní meze (600 s CPU, 100 000 běhů) ještě platí',
    [$post_agent(array_merge($omnia_019, ['agent_prev_cpu_ms' => 600000, 'runs_skipped_killed' => 100000])), $cpu_seen()],
    [200, [600000, 600000, 100000]]);
// Out of range is dropped, never clamped: a clamped 600000 would read as a
// real ten-minute run. The pass-through must not store the raw value either.
foreach ([
    'nad mezí' => [600001, 100001],
    'záporné' => [-10, -1],
    'text' => ['abc', 'dva'],
    'desetinné' => [190.5, 2.5],
    'bool' => [true, true],
    'pole' => [[190], [2]],
] as $cpu_case => [$cpu_bad, $killed_bad]) {
    check("0.1.9: {$cpu_case} CPU čas a počet ukončených běhů se zahodí na null",
        [$post_agent(array_merge($omnia_019, ['agent_prev_cpu_ms' => $cpu_bad, 'runs_skipped_killed' => $killed_bad])), $cpu_seen()],
        [200, [null, null, null]]);
}
check('0.1.9: celé číslo poslané jako text se přečte',
    [$post_agent(array_merge($omnia_019, ['agent_prev_cpu_ms' => '260', 'runs_skipped_killed' => '1'])), $cpu_seen()],
    [200, [260, 260, 1]]);
// The app reads the series under the same key. Unmeasured minutes are gaps,
// not zeros (the only 0 in it is the one the agent really measured).
[$cpu_s_code, $cpu_s] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=agent_prev_cpu_ms&period=1h', $cookie_jar);
// Reports of one second tie on checked_at, so the values are compared sorted.
$cpu_s_vals = array_map(fn ($p) => (float)$p[1], $cpu_s['points'] ?? []);
sort($cpu_s_vals);
check('0.1.9: řada agent_prev_cpu_ms vrací jen naměřené body v ms', [$cpu_s_code, $cpu_s['unit'] ?? null, $cpu_s_vals],
    [200, 'ms', [0.0, 190.0, 260.0, 600000.0]]);

// Identifiers injected at three levels: the allow-lists must drop every one of
// them, whatever the agent calls itself. Nothing here may reach last_details.
$omnia_dirty = array_merge($omnia_pl, ['agent_time' => time()]);
$omnia_dirty['wifi_radios'][0]['bssid'] = 'aa:bb:cc:dd:ee:ff';
$omnia_dirty['wifi_radios'][0]['hwmodes'] = ['a', 'n', 'ac'];
$omnia_dirty['storage_disks'][0]['serial_number'] = 'SN50026B7683';
$omnia_dirty['storage_disks'][0]['smart']['wwn'] = '0x50026b7683';
$omnia_dirty['storage_disks'][0]['partitions'][0]['eui64'] = 'ABCDEF0123456789';
check('Omnia: hlášení s vloženými identifikátory agent přijme', $post_agent($omnia_dirty), 200);
$omd = $omnia_details();
check('vložený sériový klíč, WWN ani BSSID se do details nedostanou',
    preg_grep('/serial|wwn|eui|guid|cid|bssid|hwmodes/i', array_keys(array_merge(
        $omd['wifi_radios'][0] ?? [], $omd['storage_disks'][0] ?? [],
        $omd['storage_disks'][0]['smart'] ?? [], $omd['storage_disks'][0]['partitions'][0] ?? []
    ))), []);
check_true('a ani jejich hodnota nikde v details není',
    !str_contains((string)json_encode($omd), '50026b7683') && !str_contains(strtolower((string)json_encode($omd)), 'aa:bb:cc'));

// --- Step metrics of the WAN port: what grew since the previous report --------
//
// The stored series is the STEP, never the lifetime total: a counter that shows
// 4 000 errors since boot says nothing about this minute, and a reboot would
// otherwise book its whole bring-up as one minute's spike.
$omnia_counters = function (array $extra) use ($post_agent, $omnia_pl): int {
    return $post_agent(array_merge($omnia_pl, ['agent_time' => time()], $extra));
};
$wan_cols = 'wan_errors, wan_drops, wan_ring_drops, wan_link_flaps, conntrack_drops';
$wan_base = ['uptime' => 100000, 'wan_link_dev' => 'eth2', 'wan_rx_errors' => 10, 'wan_tx_errors' => 5,
    'wan_rx_dropped' => 7, 'wan_tx_dropped' => 3, 'conntrack_drop' => 2, 'wan_carrier_down_count' => 1];
check('WAN kroky: základní hlášení agent přijme', $omnia_counters($wan_base), 200);
check('WAN kroky: proti čemu porovnat se teprve uložilo', $omnia_metrics($wan_cols),
    ['wan_errors' => null, 'wan_drops' => null, 'wan_ring_drops' => null, 'wan_link_flaps' => null, 'conntrack_drops' => null]);
check('WAN kroky: další hlášení s vyššími čítači agent přijme', $omnia_counters(array_merge($wan_base, [
    'uptime' => 100060, 'wan_rx_errors' => 14, 'wan_tx_errors' => 5, 'wan_rx_dropped' => 9, 'wan_tx_dropped' => 3,
    'conntrack_drop' => 5, 'wan_carrier_down_count' => 3,
])), 200);
check('WAN kroky: uloží se přírůstek, ne celkový součet', $omnia_metrics($wan_cols),
    ['wan_errors' => 4, 'wan_drops' => 2, 'wan_ring_drops' => null, 'wan_link_flaps' => 2, 'conntrack_drops' => 3]);
check('WAN kroky: po restartu (nižší uptime) hlášení agent přijme', $omnia_counters(array_merge($wan_base, [
    'uptime' => 120, 'wan_rx_errors' => 20, 'wan_tx_errors' => 5, 'wan_rx_dropped' => 12, 'wan_tx_dropped' => 3,
    'conntrack_drop' => 8, 'wan_carrier_down_count' => 4,
])), 200);
check('WAN kroky: restart nevyrobí špičku, kroky jsou NULL', $omnia_metrics($wan_cols),
    ['wan_errors' => null, 'wan_drops' => null, 'wan_ring_drops' => null, 'wan_link_flaps' => null, 'conntrack_drops' => null]);
check('WAN kroky: hlášení z jiného portu WAN agent přijme', $omnia_counters(array_merge($wan_base, [
    'uptime' => 180, 'wan_link_dev' => 'eth0', 'wan_rx_errors' => 25, 'wan_tx_errors' => 5,
    'wan_rx_dropped' => 14, 'wan_tx_dropped' => 3, 'conntrack_drop' => 9, 'wan_carrier_down_count' => 5,
])), 200);
check('WAN kroky: cizí port není krok toho starého', $omnia_metrics($wan_cols),
    ['wan_errors' => null, 'wan_drops' => null, 'wan_ring_drops' => null, 'wan_link_flaps' => null, 'conntrack_drops' => null]);

// Ring drops come from ethtool once an hour: their step belongs to the report
// that carries a NEW wan_path.checked_at, every other minute is null.
$wan_path_ring = function (int $checked_at, ?int $ring) use ($omnia_pl): array {
    $path = $omnia_pl['wan_path'];
    $path['checked_at'] = $checked_at;
    $path['wan_rx_ring_drops'] = $ring;
    return $path;
};
$ring_base = array_merge($wan_base, ['uptime' => 200000, 'wan_link_dev' => 'eth2']);
check('prstenec: první hodinové čtení agent přijme', $omnia_counters(array_merge($ring_base, ['wan_path' => $wan_path_ring(1789600000, 40)])), 200);
check('prstenec: druhé čtení s novým časem agent přijme', $omnia_counters(array_merge($ring_base, [
    'uptime' => 200060, 'wan_path' => $wan_path_ring(1789603600, 46),
])), 200);
check('prstenec: krok se zapíše na hlášení s novým hodinovým čtením', $omnia_metrics('wan_ring_drops'), ['wan_ring_drops' => 6]);
check('prstenec: minuta beze změny času agent přijme', $omnia_counters(array_merge($ring_base, [
    'uptime' => 200120, 'wan_path' => $wan_path_ring(1789603600, 46),
])), 200);
check('prstenec: minuta beze změny času nemá krok', $omnia_metrics('wan_ring_drops'), ['wan_ring_drops' => null]);

// --- The WAN port's own counters and the speed-test flag (schema r022) --------
//
// Agent 0.1.13 splits what wan_errors and the ring lump together. The six
// counters ride the ring's hourly gate. The SFP facts stay in last_details.
// speedtest_active is stored per minute: 1 / 0, and NULL when not reported.
$pc_cols = 'wan_rx_overrun, wan_rx_discard, wan_crc_errors, wan_mac_rx_errors, wan_refill_errors, wan_oversize, wan_ring_drops';
$pc_path = function (int $checked_at, array $counters) use ($omnia_pl): array {
    $path = $omnia_pl['wan_path'];
    $path['checked_at'] = $checked_at;
    return array_merge($path, $counters);
};
$pc_sfp = ['sfp_temp_mc' => 49000, 'sfp_temp_max_mc' => 70000, 'sfp_temp_crit_mc' => 75000, 'sfp_rx_power_uw' => null,
    'sfp_rx_power_min_uw' => null, 'sfp_rx_power_lcrit_uw' => null, 'sfp_phy_hwmon' => true];
$pc_first = ['wan_rx_ring_drops' => 7, 'rx_overrun' => 2, 'rx_discard' => 5, 'bad_crc_event' => 3, 'mac_receive_error' => 1,
    'refill_errors' => 4, 'oversize_received' => 0] + $pc_sfp;
$pc_base = array_merge($wan_base, ['uptime' => 250000, 'wan_link_dev' => 'eth2']);
check('čítače portu: první hodinové čtení agent přijme', $omnia_counters(array_merge($pc_base, [
    'speedtest_active' => true, 'wan_path' => $pc_path(1789700000, $pc_first)])), 200);
check('čítače portu: první čtení nemá krok ani v jednom sloupci', array_values(array_unique(array_values($omnia_metrics($pc_cols)), SORT_REGULAR)), [null]);
check('test rychlosti: příznak true se uloží jako 1', $omnia_num($omnia_metrics('speedtest_active')['speedtest_active']), 1.0);
check('čítače portu: další hodinové čtení agent přijme', $omnia_counters(array_merge($pc_base, [
    'uptime' => 250060, 'speedtest_active' => false,
    'wan_path' => $pc_path(1789703600, ['wan_rx_ring_drops' => 17, 'rx_overrun' => 12, 'rx_discard' => 5, 'bad_crc_event' => 3,
        'mac_receive_error' => 1, 'refill_errors' => 9, 'oversize_received' => 0] + $pc_sfp)])), 200);
check('čítače portu: kroky jsou přírůstky, změřená nula zůstane nulou',
    array_map($omnia_num, $omnia_metrics($pc_cols)),
    ['wan_rx_overrun' => 10.0, 'wan_rx_discard' => 0.0, 'wan_crc_errors' => 0.0, 'wan_mac_rx_errors' => 0.0,
        'wan_refill_errors' => 5.0, 'wan_oversize' => 0.0, 'wan_ring_drops' => 10.0]);
check('test rychlosti: příznak false se uloží jako 0, ne NULL', $omnia_num($omnia_metrics('speedtest_active')['speedtest_active']), 0.0);
$pc_d = $omnia_details()['wan_path'] ?? [];
check('modul SFP: údaje zůstanou v last_details i s neznámým výkonem',
    [$pc_d['sfp_temp_mc'] ?? 'chybí', $pc_d['sfp_temp_max_mc'] ?? 'chybí', $pc_d['sfp_phy_hwmon'] ?? 'chybí',
        $omnia_at($pc_d, 'sfp_rx_power_uw'), $pc_d['bad_crc_event'] ?? 'chybí'],
    [49000, 70000, true, null, 3]);
$pc_no_flag = $omnia_pl;
unset($pc_no_flag['speedtest_active']);
check('čítače portu: minuta beze změny času agent přijme', $post_agent(array_merge($pc_no_flag, $pc_base, [
    'agent_time' => time(), 'uptime' => 250120,
    'wan_path' => $pc_path(1789703600, ['wan_rx_ring_drops' => 17, 'rx_overrun' => 12] + $pc_first)])), 200);
check('čítače portu: minuta beze změny času nemá krok', array_values(array_unique(array_values($omnia_metrics($pc_cols)), SORT_REGULAR)), [null]);
check('test rychlosti: agent, který příznak neposlal, má NULL, ne 0', $omnia_metrics('speedtest_active')['speedtest_active'], null);

// --- Nothing is dropped silently (details_dropped, ingest_issues) -------------
//
// last_details is one 64 KB column. A report that does not fit used to shed its
// largest lists with nothing but an error_log line, so a router whose disk list
// was dropped looked exactly like a router without disks.
$omnia_now = fn (array $extra = []) => array_merge($omnia_pl, ['agent_time' => time()], $extra);
// Each list is under the pass-through's own 8 KB cap, so they really are
// stored - and together they push the blob over the column.
$omnia_pad = [];
foreach (range(1, 9) as $pad_n) {
    $omnia_pad["pad_{$pad_n}"] = array_fill(0, 70, str_repeat('x', 100 + 9 - $pad_n));
}
check('přetečení: hlášení s devíti seznamy agent přijme', $post_agent($omnia_now(array_merge(['uptime' => 300000], $omnia_pad))), 200);
$omd = $omnia_details();
$omnia_shed = $omd['details_dropped'] ?? [];
check_true('přetečení: zahozené klíče jsou pojmenované a jdou od největšího',
    $omnia_shed !== [] && $omnia_shed[0] === 'pad_1' && preg_grep('/^pad_\d$/', $omnia_shed) === $omnia_shed);
check_true('přetečení: details se vejdou a malé klíče přežijí',
    isset($omd['wifi_radios'], $omd['storage_disks'], $omd['ingest_issues'], $omd['wan_counters_prev'])
    && strlen((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn()) <= 60000);
check('přetečení: další hlášení, které se vejde, agent přijme', $post_agent($omnia_now(['uptime' => 300060])), 200);
check('přetečení: seznam zahozených klíčů se vyprázdní sám', $omnia_details()['details_dropped'] ?? null, []);

// The pass-through has its own limits (8 KB per key, 64 new keys). What it
// refuses is named in ingest_issues instead of vanishing.
check('příjem: hlášení s přerostlým klíčem agent přijme', $post_agent($omnia_now([
    'uptime' => 300120, 'obri_klic' => str_repeat('y', 9000),
])), 200);
$omd = $omnia_details();
check('příjem: přerostlý klíč se nezapíše a je vidět v ingest_issues',
    [array_key_exists('obri_klic', $omd), $omd['ingest_issues'][0]['type'] ?? null, $omd['ingest_issues'][0]['key'] ?? null, $omd['ingest_issues'][0]['bytes'] ?? null],
    [false, 'passthrough_too_large', 'obri_klic', 9000]);
check('příjem: seznam, který se vešel minule a teď ne, se za dnešní nevydává', [$post_agent($omnia_now(['uptime' => 300130, 'dlouhy_seznam' => ['a', 'b']])),
    $omnia_details()['dlouhy_seznam'] ?? null, $post_agent($omnia_now(['uptime' => 300140, 'dlouhy_seznam' => array_fill(0, 900, 'dvanact znaku')])),
    $omnia_details()['dlouhy_seznam'] ?? null], [200, ['a', 'b'], 200, null]);
check('příjem: čisté hlášení seznam problémů vynuluje', [$post_agent($omnia_now(['uptime' => 300180])), $omnia_details()['ingest_issues'] ?? null], [200, []]);

// X15: a light run that stepped aside for the router's own speed test measured
// almost nothing ON PURPOSE. It is no evidence of loss, so it neither raises
// the two records nor clears what the last full report put there.
check('zkrácené hlášení: nejdřív přetečení agent přijme', $post_agent($omnia_now(array_merge(['uptime' => 300240], $omnia_pad))), 200);
$omnia_shed = $omnia_details()['details_dropped'] ?? [];
check_true('zkrácené hlášení: předtím je co ztratit', $omnia_shed !== []);
check('zkrácené hlášení agent přijme', $post_agent([
    'agent_type' => 'openwrt', 'version' => '0.1.7', 'agent_time' => time(),
    'uptime' => 300300, 'reduced' => 'wan_probe', 'speedtest_active' => true,
]), 200);
$omd = $omnia_details();
check('zkrácené hlášení ztrátu nevyvolá ani nesmaže', [$omd['details_dropped'] ?? null, $omd['reduced'] ?? null], [$omnia_shed, 'wan_probe']);
check('po zkráceném hlášení plné hlášení seznam uklidí', [$post_agent($omnia_now(['uptime' => 300360])), $omnia_details()['details_dropped'] ?? null], [200, []]);

// --- An 0.1.6 report must not erase what 0.1.7 measured -----------------------
// The old agent sends no storage_disks at all. Treating "absent" as "no disks"
// would wipe the list the router reported a minute ago.
check('agent 0.1.6 (bez seznamu disků) hlášení pošle', $post_agent([
    'agent_type' => 'openwrt', 'version' => '0.1.6', 'uptime' => 300420,
    'wifi_radios' => [['radio' => 'phy0-ap0', 'band' => '5GHz', 'channel' => 36, 'clients' => 4]],
]), 200);
$omd = $omnia_details();
check('agent 0.1.6 seznam disků nepřepíše', [count($omd['storage_disks'] ?? []), $omd['storage_disks'][0]['name'] ?? null], [1, 'sda']);
check('agent 0.1.6 nemá nástroje ani cestu WAN, a null se nepředstírá',
    [$omnia_at($omd, 'agent_tools'), $omnia_at($omd, 'wan_path')], [null, null]);

// --- The new series reach the charts -----------------------------------------
[, $om_batch] = api_get_auth($base, 'action=metric_series_batch&monitor_id=2&period=24h', $cookie_jar);
check_true('graf šumu na 5 GHz je mezi grafy routeru', isset($om_batch['series']['wifi_noise_5g']));
[$om_s_code, $om_s] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=wifi_busy_5g&period=24h', $cookie_jar);
check('metric_series zná vytížení kanálu na 5 GHz', $om_s_code, 200);
check_true('a vrátí změřenou hodnotu 3,5 %', in_array(3.5, array_map(fn ($p) => (float)$p[1], $om_s['points'] ?? []), true));
[$om_e_code, $om_e] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=wan_errors&period=24h', $cookie_jar);
check('metric_series zná krokovou metriku chyb na WAN', $om_e_code, 200);
check_true('a krok 4 chyb je v ní vidět', in_array(4.0, array_map(fn ($p) => (float)$p[1], $om_e['points'] ?? []), true));
$pdo->prepare("DELETE FROM vps_metrics WHERE monitor_id = 2 AND id > ?")->execute([$omnia_before_id]);

// --- A step metric is summed, never averaged ---------------------------------
//
// The 90-day view reads metrics_daily, where a step metric's day is
// avg_val x samples. Drawing avg_val instead would show a day with 2 880
// errors as "2 errors" and the chart would look healthy.
$pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key IN ('wan_errors', 'cpu_core_max')")->execute();
$pdo->prepare("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples) VALUES (2, DATE_SUB(CURDATE(), INTERVAL 3 DAY), 'wan_errors', 0, 2, 40, 1440)")->execute();
$pdo->prepare("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples) VALUES (2, DATE_SUB(CURDATE(), INTERVAL 3 DAY), 'cpu_core_max', 3, 12.5, 97, 1440)")->execute();
[$step_code, $step_s] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=wan_errors&period=90d', $cookie_jar);
check('90 dní: kroková metrika se načte', $step_code, 200);
check('90 dní: den kroků je součet, ne průměr (2 × 1440)', array_map(fn ($p) => (float)$p[1], $step_s['points'] ?? []), [2880.0]);
[, $avg_s] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu_core_max&period=90d', $cookie_jar);
check('90 dní: běžná metrika zůstává průměrem', array_map(fn ($p) => (float)$p[1], $avg_s['points'] ?? []), [12.5]);
[$step_d_code, $step_d] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=wan_errors', $cookie_jar);
check('detail metriky přizná, že jde o krok', [$step_d_code, $step_d['metric']['step'] ?? null, $step_d['metric']['counter'] ?? null], [200, true, false]);
[, $avg_d] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=cpu_core_max', $cookie_jar);
check('a u běžné metriky ne', $avg_d['metric']['step'] ?? null, false);
$pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key IN ('wan_errors', 'cpu_core_max')")->execute();


// --- Disk tables: what one hourly SMART reading writes (CORE 3.4) -------------
//
// last_details keeps only the LATEST reading, so without these two tables
// "did the bad blocks grow since spring" has no answer at all. The reading is
// hourly, which means every gate here has to be proved on real reports: a
// report replayed twice must not become two samples, and a router whose disk
// list did not fit must not get one upsert per disk per minute.
$st_wipe = function () use ($pdo): void {
    $pdo->prepare("DELETE FROM storage_disks WHERE monitor_id = 2")->execute();
    $st_d = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
    unset($st_d['storage_sample_at'], $st_d['storage_disks'], $st_d['storage_disks_at'], $st_d['fs_alerts']);
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($st_d)]);
};
// Opens the hourly gate without waiting an hour - and ONLY the gate, so what
// the database decides about freshness stays visible.
$st_force = function () use ($pdo): void {
    $st_d = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
    unset($st_d['storage_sample_at']);
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($st_d)]);
};
$st_strip_list = function () use ($pdo): void {
    $st_d = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
    unset($st_d['storage_disks']);
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($st_d)]);
};
$st_disk = fn (): array => $pdo->query("SELECT * FROM storage_disks WHERE monitor_id = 2 ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$st_day = fn (): array => $pdo->query("SELECT d.* FROM storage_disk_daily d JOIN storage_disks s ON s.id = d.disk_id WHERE s.monitor_id = 2 ORDER BY d.day DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
$st_ev = function (string $type) use ($pdo): int {
    $q = $pdo->prepare("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 2 AND event_type = ?");
    $q->execute([$type]);
    return (int)$q->fetchColumn();
};
$st_report = function (int $checked, array $smart = [], array $extra = []) use ($post_agent, $omnia_pl): int {
    $pl = array_merge($omnia_pl, ['agent_time' => time()], $extra);
    $pl['storage_disks'][0]['smart'] = array_merge($pl['storage_disks'][0]['smart'], $smart, ['checked_at' => $checked]);
    return $post_agent($pl);
};
$st_checked = (int)$omnia_pl['storage_disks'][0]['smart']['checked_at'];

$st_wipe();
check('Disky: hlášení s čerstvým čtením SMART agent přijme', $st_report($st_checked), 200);
$st_r = $st_disk();
check('Disky: disk dostane řádek s 16znakovým klíčem', [
    strlen((string)($st_r['disk_key'] ?? '')), $st_r['name'] ?? null, $st_r['transport'] ?? null,
    $st_r['smart_model'] ?? null, (int)($st_r['last_checked_at'] ?? 0),
], [16, 'sda', 'sata', 'KINGSTON SUV500MS120G', $st_checked]);
$st_d1 = $st_day();
check('Disky: den disku má jeden vzorek a nezměřené čítače zůstanou NULL', [
    (int)$st_d1['samples'], (int)$st_d1['temp_max'], (int)$st_d1['temp_n'], (int)$st_d1['unsafe_shutdowns'],
    (int)$st_d1['runtime_bad_blocks'], $st_d1['offline_uncorrectable'], $st_d1['host_written_bytes'],
], [1, 67, 1, 227, 3, null, null]);

check('Disky: stejné hlášení podruhé neotevře ani bránu', $st_report($st_checked), 200);
check('Disky: a nepřidá vzorek', (int)$st_day()['samples'], 1);
$st_force();
$st_report($st_checked);
check('Disky: ani s otevřenou bránou - o čerstvosti rozhoduje databáze', (int)$st_day()['samples'], 1);
$st_report($st_checked + 60);
$st_d2 = $st_day();
check('Disky: novější checked_at přidá vzorek', [(int)$st_d2['samples'], (int)$st_d2['temp_n']], [2, 2]);

// The dropped disk list (storage_list_dropped) must fall back to the SCALAR
// throttle: three reports in three minutes are one hourly pass, not three.
$st_wipe();
$st_strip_list();
$st_report($st_checked + 100, ['temperature_c' => 70]);
$st_sampled_at = $st_disk()['last_sample_at'] ?? null;
for ($st_i = 1; $st_i < 3; $st_i++) {
    $st_strip_list();
    $st_report($st_checked + 100 + $st_i, ['temperature_c' => 70]);
}
$st_d3 = $st_day();
$st_state = json_decode((string)($st_disk()['alert_state'] ?? ''), true) ?: [];
$st_temp0 = $st_ev('disk_temp_critical');
check('Disky bez seznamu v details: tři hlášení za tři minuty dají jeden vzorek',
    [(int)$st_d3['samples'], (int)$st_d3['temp_n']], [1, 1]);
check('a druhé ani třetí hlášení do storage_disks nesáhne', $st_disk()['last_sample_at'] ?? null, $st_sampled_at);
check('teplotní série je 1, takže 70 °C zatím neupozorní',
    [$st_state['temp_streak'] ?? null, $st_temp0], [1, 0]);

// --- Host writes: the kernel counter is 32-bit and restarts at every boot ------
$st_wipe();
$pdo->exec("DELETE FROM storage_disk_daily");
$st_dev = fn (int $sectors, int $uptime): array => [
    'uptime' => $uptime,
    'disk_devices' => [['device' => 'sda', 'read_kbps' => null, 'write_kbps' => null,
        'read_sectors_total' => 10, 'write_sectors_total' => $sectors]],
];
$st_report($st_checked + 200, [], $st_dev(1000, 100000));
check('Zápisy hostitele: první vzorek nepřičte nic', $st_day()['host_written_bytes'], null);

// An hour of wall clock, faked on the row the delta is measured against.
$st_hour_ago = function () use ($pdo): void {
    $pdo->exec("UPDATE storage_disks SET last_sample_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE monitor_id = 2");
    $pdo->exec("DELETE FROM storage_disk_daily");
};
$st_hour_ago();
$st_report($st_checked + 201, [], $st_dev(3048, 103600));
check('Zápisy hostitele: 2048 sektorů za hodinu = 1 MiB', (int)$st_day()['host_written_bytes'], 1048576);

$st_hour_ago();
$st_report($st_checked + 202, [], $st_dev(500, 300));
$st_d4 = $st_day();
check('Zápisy hostitele: po restartu se počítá od nuly a den je neúplný',
    [(int)$st_d4['host_written_bytes'], (int)$st_d4['host_written_partial']], [256000, 1]);

$st_hour_ago();
$pdo->exec("UPDATE storage_disks SET last_write_sectors = 5000, last_uptime = 300 WHERE monitor_id = 2");
$st_report($st_checked + 203, [], $st_dev(400, 3900));
$st_d5 = $st_day();
check('Zápisy hostitele: nižší čítač při plynulém uptime nepřičte nic, jen označí den',
    [$st_d5['host_written_bytes'], (int)$st_d5['host_written_partial']], [null, 1]);

// Three days without the line: nobody knows which of them it was written on, and it is not today.
$st_hour_ago();
$pdo->exec("UPDATE storage_disks SET last_sample_at = NOW() - INTERVAL 3 DAY WHERE monitor_id = 2");
$st_report($st_checked + 204, [], $st_dev(900400, 3900 + 3 * 86400));
$st_gap = $st_day();
$st_hour_ago();
$st_report($st_checked + 205, [], $st_dev(902448, 7500 + 3 * 86400));
check('Zápisy hostitele: po třech dnech bez hlášení je den neúplný a další vzorek se počítá zase normálně',
    [$st_gap['host_written_bytes'], (int)$st_gap['host_written_partial'], (int)$st_day()['host_written_bytes']], [null, 1, 1048576]);

// --- Disk and filesystem alerts (CORE 3.5) -------------------------------------
$st_wipe();
$pdo->exec("DELETE FROM storage_disk_daily");
$st_notif = function () use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM notification_log WHERE monitor_id = 2 AND status = 'storage_warning'")->fetchColumn();
};
// An earlier block of this suite leaves the agent switch off. The alert path
// is only observable with it on, so it is set here and restored afterwards.
$st_agent_switch = (string)$pdo->query("SELECT key_value FROM settings WHERE key_name = 'agent_notifications_enabled'")->fetchColumn();
$set_setting('agent_notifications_enabled', '1');
$st_grow0 = $st_ev('disk_errors_growing');
$st_notif0 = $st_notif();
$st_report($st_checked + 300);
check('Upozornění: první pohled na 3 vadné bloky je tichý', $st_ev('disk_errors_growing') - $st_grow0, 0);
$st_report($st_checked + 301, ['runtime_bad_blocks' => 4]);
check('Upozornění: 3 → 4 vadné bloky dají právě jednu událost', $st_ev('disk_errors_growing') - $st_grow0, 1);
$st_warn_ev = $pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 2 AND event_type = 'disk_errors_growing' ORDER BY id DESC LIMIT 1")->fetchColumn();
check_true('a událost říká, který čítač a z čeho kam', str_contains((string)$st_warn_ev, 'vadné bloky 3 → 4'));
check('a se zapnutými zprávami agenta odejde i notifikace', $st_notif() - $st_notif0, 1);
$st_report($st_checked + 302, ['runtime_bad_blocks' => 4]);
check('Upozornění: stejné čtení se už neohlásí', $st_ev('disk_errors_growing') - $st_grow0, 1);

// The gate of agent_notifications_enabled must silence the NOTIFICATION, never
// the event: the timeline is the record that the disk is getting worse.
$pdo->exec("UPDATE storage_disks SET alert_state = '{\"base\":{\"badblk\":6}}' WHERE monitor_id = 2");
$st_n0 = $st_notif();
$st_e0 = $st_ev('disk_errors_growing');
$set_setting('agent_notifications_enabled', '0');
$st_report($st_checked + 304, ['runtime_bad_blocks' => 7]);
check('Upozornění: s vypnutými zprávami agenta událost vznikne, notifikace ne',
    [$st_ev('disk_errors_growing') - $st_e0, $st_notif() - $st_n0], [1, 0]);
$set_setting('agent_notifications_enabled', $st_agent_switch === '' ? '1' : $st_agent_switch);

// The user's SSD idles at 67 °C with a lifetime maximum of 68 - forever.
$st_wipe();
$st_temp1 = $st_ev('disk_temp_critical');
for ($st_i = 0; $st_i < 5; $st_i++) {
    $st_report($st_checked + 400 + $st_i, ['temperature_c' => 67]);
}
check('Upozornění: 67 °C pětkrát po sobě nic nehlásí', $st_ev('disk_temp_critical') - $st_temp1, 0);

$st_fs = fn (float $pct, string $mount = '/srv'): array => ['filesystems' => [[
    'mount' => $mount, 'device' => '/dev/sda1', 'fstype' => 'btrfs',
    'total_kb' => 117217792, 'used_kb' => 1, 'avail_kb' => 1, 'used_pct' => $pct,
]]];
$st_full0 = $st_ev('fs_full');
$st_freed0 = $st_ev('fs_freed');
$st_report($st_checked + 500, [], $st_fs(95));
check('Oddíl: jedno hlášení nad limitem ještě nealertuje', $st_ev('fs_full') - $st_full0, 0);
$st_report($st_checked + 501, [], $st_fs(95));
check('Oddíl: /srv na 95 % dvakrát = jedna událost fs_full', $st_ev('fs_full') - $st_full0, 1);
$st_report($st_checked + 502, [], $st_fs(84));
check('Oddíl: 84 % uvolní a ohlásí fs_freed', $st_ev('fs_freed') - $st_freed0, 1);
$st_report($st_checked + 503, [], $st_fs(99, '/'));
$st_report($st_checked + 504, [], $st_fs(99, '/'));
check('Oddíl: kořen zůstává na starém hdd alertu', $st_ev('fs_full') - $st_full0, 1);
$st_wipe();
// --- Speed tests: ack, repair of damaged rows, nothing lost silently ---------
//
// W01 divided real speeds by 125000, W02 threw the files away on a bare 200.
// Both are fixed here: the response says how far the batch was dealt with, and
// a re-sent file repairs the damaged row instead of being ignored.
$pdo->exec("DELETE FROM speedtest_results WHERE monitor_id = 2");
$sp_post = function (array $extra) use ($base, $agent_payload): array {
    $ch = curl_init($base . '/agent_api.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(array_merge($agent_payload, $extra), JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 20,
    ]);
    $body = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($body, true) ?: []];
};
$sp_rows = function () use ($pdo): array {
    return $pdo->query("SELECT measured_at, download_mbps, upload_mbps, ping_ms, source, iface, tool, link_mbit,"
        . " bytes_received, bytes_sent, diagnostics FROM speedtest_results WHERE monitor_id = 2 ORDER BY measured_at")->fetchAll();
};
$sp_details = function () use ($pdo): array {
    return json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
};
$sp_ts1 = '2026-09-19T05:23:41+02:00';
$sp_ts2 = '2026-09-20T05:11:07+02:00';
$sp_probe = [
    'timestamp' => $sp_ts2, 'download_mbps' => 1350.12, 'upload_mbps' => 902.4, 'ping_ms' => 2.1, 'jitter_ms' => 0.3,
    'server' => 'Prague, Czech Republic (CESNET)', 'bytes_received' => 2531000000, 'bytes_sent' => 1692000000,
    'started_by' => 'agent', 'iface' => 'eth2', 'tool' => 'go-1.0.12', 'link_mbit' => 2500,
    'diagnostics' => ['v' => 1, 'cpu_measured' => true, 'path_verified' => true, 'samples' => 45,
        'dl' => ['secs' => 15.0, 'wan_mbps' => 1400.0, 'core' => 0, 'core_busy_pct' => 100.0], 'client' => ['ip' => '10.0.0.1']],
];
$sp_turris = ['timestamp' => $sp_ts1, 'download_mbps' => 830.0, 'upload_mbps' => 560.0,
    'bytes_received' => 1556250000, 'bytes_sent' => 1050000000, 'started_by' => 'turris', 'link_mbit' => 2500];

[$sp_code, $sp_body] = $sp_post(['speedtests' => [$sp_turris, $sp_probe]]);
check('Speedtesty: dávku agent přijme', $sp_code, 200);
check('Speedtesty: odpověď potvrdí nejnovější vyřízenou položku (holá 200 stačit nesmí)',
    $sp_body['speedtests_acked'] ?? null, $sp_ts2);
$sp_r = $sp_rows();
check('Speedtesty: obě měření se uloží se svým původem', [count($sp_r), $sp_r[0]['source'], $sp_r[1]['source']], [2, 'turris', 'agent']);
check('Speedtesty: kontext měření se uloží do nových sloupců',
    [(float)$sp_r[1]['download_mbps'], $sp_r[1]['iface'], $sp_r[1]['tool'], (int)$sp_r[1]['link_mbit'], (int)$sp_r[1]['bytes_received']],
    [1350.12, 'eth2', 'go-1.0.12', 2500, 2531000000]);
check('Speedtesty: měření z Turrisu rozhraní nevymýšlí', [$sp_r[0]['iface'], $sp_r[0]['tool']], [null, null]);
check_true('Speedtesty: diagnostika se uloží bez bloku client',
    str_contains((string)$sp_r[1]['diagnostics'], '"wan_mbps"') && !str_contains((string)$sp_r[1]['diagnostics'], '10.0.0.1'));
$spd = $sp_details();
check('Speedtesty: dávka se do details nedostane ani jako neznámý klíč',
    [array_key_exists('speedtests', $spd), $spd['ingest_issues'] ?? null], [false, []]);

// A row damaged by the pre-0.1.7 unit bug is repaired by the file the agent
// re-sends once. A healthy row is the same measurement and stays as it is.
$pdo->exec("UPDATE speedtest_results SET download_mbps = 0.0148, upload_mbps = NULL, iface = NULL WHERE monitor_id = 2 AND source = 'agent'");
$pdo->exec("UPDATE speedtest_results SET download_mbps = 830, upload_mbps = 560 WHERE monitor_id = 2 AND source = 'turris'");
[$sp_code2] = $sp_post(['speedtests' => [array_merge($sp_turris, ['download_mbps' => 111.0]), $sp_probe]]);
$sp_r = $sp_rows();
check('Speedtesty: opakovaná dávka projde', $sp_code2, 200);
check('Speedtesty: poškozený řádek se opraví (a doplní chybějící kontext)',
    [(float)$sp_r[1]['download_mbps'], (float)$sp_r[1]['upload_mbps'], $sp_r[1]['iface']], [1350.12, 902.4, 'eth2']);
check('Speedtesty: zdravý řádek se nepřepíše pomalejším čtením', (float)$sp_r[0]['download_mbps'], 830.0);
check('Speedtesty: dávka se neduplikuje', count($sp_r), 2);

// An item from an agent before 0.1.7: no byte counter, and 0.01 Mbit/s is the
// artefact of the unit bug, not a line. Unmeasured is NULL.
$sp_old = ['timestamp' => '2026-09-18T04:02:00+02:00', 'download_mbps' => 0.0148, 'upload_mbps' => 0.0095];
[, $sp_body3] = $sp_post(['speedtests' => [$sp_old]]);
$sp_r = $sp_rows();
check('Speedtesty: poškozená hodnota bez bajtů se uloží jako NULL, ne jako 0.01',
    [$sp_r[0]['download_mbps'], $sp_r[0]['upload_mbps'], $sp_r[0]['source']], [null, null, 'turris']);
check('Speedtesty: i tak je položka vyřízená a potvrzená', $sp_body3['speedtests_acked'] ?? null, $sp_old['timestamp']);

// A rejected item is acked (re-sending repairs nothing) and NAMED.
[, $sp_body4] = $sp_post(['speedtests' => [['download_mbps' => 500.0], $sp_probe]]);
$spd = $sp_details();
check('Speedtesty: položka bez času měření se odmítne a je vidět',
    [$spd['ingest_issues'][0]['type'] ?? null, $sp_body4['speedtests_acked'] ?? null], ['speedtest_rejected', $sp_ts2]);
[, $sp_body5] = $sp_post(['speedtests' => [array_merge($sp_probe, ['timestamp' => '2026-09-21T05:00:00+02:00', 'download_mbps' => 0.0148])]]);
$spd = $sp_details();
check('Speedtesty: neshoda jednotek se uloží i ohlásí',
    [$spd['ingest_issues'][0]['type'] ?? null, $sp_body5['speedtests_acked'] ?? null], ['unit_mismatch', '2026-09-21T05:00:00+02:00']);
check_true('Speedtesty: a je u samotného měření',
    str_contains((string)($pdo->query("SELECT diagnostics FROM speedtest_results WHERE monitor_id = 2 ORDER BY measured_at DESC LIMIT 1")->fetchColumn()), '"unit_mismatch":true'));
check('Speedtesty: hlášení bez dávky klíč speedtests_acked vůbec nenese',
    array_key_exists('speedtests_acked', $sp_post([])[1]), false);
$pdo->exec("DELETE FROM speedtest_results WHERE monitor_id = 2");

// Agent 0.1.11 says which line carried the test. The Turris ran its nightly
// test over the LTE backup and the page used to show 47 Mbit/s as the WAN.
$ul_wan = ['timestamp' => date('c', time() - 3600), 'download_mbps' => 393.09, 'upload_mbps' => 435.67, 'ping_ms' => 3.49,
    'started_by' => 'turris', 'iface' => 'pppoe-wan', 'uplink' => 'wan', 'uplink_evidence' => 'counters', 'proto' => 'https'];
$ul_lte = ['timestamp' => date('c', time() - 7200), 'download_mbps' => 47.18, 'upload_mbps' => 44.08, 'ping_ms' => 37.75,
    'started_by' => 'turris', 'iface' => 'eth3', 'uplink' => 'backup', 'uplink_evidence' => 'counters', 'proto' => 'http'];
$ul_bad = ['timestamp' => date('c', time() - 9000), 'download_mbps' => 10.0, 'upload_mbps' => 10.0,
    'started_by' => 'turris', 'uplink' => 'lte', 'uplink_evidence' => 'guess', 'proto' => 'ftp'];
check('Linka: dávku s linkami agent přijme', $sp_post(['speedtests' => [$ul_bad, $ul_lte, $ul_wan]])[0], 200);
$ul_db = $pdo->query("SELECT uplink, uplink_source, proto FROM speedtest_results WHERE monitor_id = 2 ORDER BY measured_at")->fetchAll(PDO::FETCH_NUM);
check('Linka: uloží se změřená linka, důkaz i protokol, neplatné hodnoty jako NULL',
    $ul_db, [[null, null, null], ['backup', 'counters', 'http'], ['wan', 'counters', 'https']]);
$sp_post(['speedtests' => [array_diff_key($ul_lte, ['uplink' => 1, 'uplink_evidence' => 1])]]);
check('Linka: opakované poslání od staršího agenta změřenou linku nesmaže',
    $pdo->query("SELECT uplink FROM speedtest_results WHERE monitor_id = 2 AND ABS(download_mbps - 47.18) < 0.001")->fetchColumn(), 'backup');
[$ul_code, $ul_hist] = api_get_auth($base, 'action=speedtest_history&monitor_id=2', $cookie_jar);
check('Linka: historie odpoví', $ul_code, 200);
check('Linka: každé měření nese svou linku a protokol',
    array_map(fn ($m) => [$m['uplink'], $m['uplinkSource'], $m['proto']], $ul_hist['measurements'] ?? []),
    [['wan', 'counters', 'https'], ['backup', 'counters', 'http'], [null, null, null]]);
check('Linka: týdenní průměr WAN LTE nestáhne dolů (WAN + neznámý řádek)',
    [$ul_hist['averages']['week']['samples'] ?? null, $ul_hist['averages']['week']['unknownSamples'] ?? null,
     (float)($ul_hist['averages']['week']['downloadMinMbps'] ?? -1)], [2, 1, 10.0]);
check('Linka: LTE má vlastní průměr',
    [$ul_hist['backupAverages']['week']['samples'] ?? null, $ul_hist['backupAverages']['week']['downloadMbps'] ?? null], [1, 47.18]);
$pdo->exec("DELETE FROM speedtest_results WHERE monitor_id = 2");

// X17: while the router's own test runs, the CPU of that minute is the test.
// The latch is left exactly as it was - not set, and not cleared either.
$sp_thr = function () use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 2 AND event_type = 'threshold_exceeded'")->fetchColumn();
};
$sp_latch = fn () => $sp_details()['cpu_alert_sent'] ?? null;
$pdo->exec("UPDATE monitors SET last_details = JSON_SET(COALESCE(last_details, '{}'), '$.cpu_alert_sent', false) WHERE id = 2");
$sp_thr0 = $sp_thr();
// What the app says of that load: the list of findings, the advice and the
// flag its own overview goes by.
$sp_judged = function () use ($base, $cookie_jar): array {
    $found = array_filter(api_get_auth($base, 'action=findings&monitor_id=2&lang=cs', $cookie_jar)[1]['findings'] ?? [],
        fn (array $f): bool => $f['kind'] === 'knowledge_tip_cpu_high' || ($f['kind'] === 'metric_high' && str_contains($f['title'] . $f['detail'], 'CPU')));
    $listed = array_column(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? [], 'details', 'id')[2] ?? [];
    return [count($found), $listed['speedtest_active'] ?? null];
};
$sp_post(['cpu' => 97.0, 'speedtest_active' => true]);
check('test rychlosti v minutě hlášení nespustí poplach CPU',
    [$sp_thr() - $sp_thr0, $sp_latch()], [0, false]);
check('test rychlosti: ani mezi zjištěními ta zátěž není', $sp_judged(), [0, true]);
$sp_post(['cpu' => 97.0, 'speedtests' => [['timestamp' => date('c', time() - 1)] + $sp_probe]]);
check('test rychlosti: o výsledku v hlášení, které příznak nemá, vědí všichni stejně', [$sp_thr() - $sp_thr0, ...$sp_judged()], [0, 0, true]);
$sp_post(['cpu' => 97.0, 'speedtest_active' => false]);
check('Hygiena: bez měření se stejná hodnota ohlásí', [$sp_thr() - $sp_thr0, $sp_latch()], [1, true]);
check('Hygiena: a mezi zjištěními je', $sp_judged(), [1, false]);
$sp_post(['cpu' => 12.5, 'speedtest_active' => true]);
check('Hygiena: hlášení s měřením západku ani nezhasne', $sp_latch(), true);
$sp_post(['cpu' => 12.5, 'speedtests' => [array_merge($sp_probe, ['timestamp' => date('c')])]]);
check('Hygiena: měření v téhle minutě si hlášení označí samo (agent o něm vědět nemusel)',
    [$sp_latch(), $sp_thr() - $sp_thr0], [true, 1]);
$sp_post(['cpu' => 12.5]);
check('Hygiena: čisté hlášení pod limitem západku zhasne', $sp_latch(), false);
$pdo->exec("DELETE FROM speedtest_results WHERE monitor_id = 2");

// --- Latches and events of the router (X14, alert sheet 2.2) -----------------
//
// Every one of them follows the debounce the WAN and LTE alerts already use: a
// streak, a latch so the alert goes out once, and a recovery that clears it.
// The timeline-only events (a restart, an emptied connection table, an OOM
// kill) must NOT turn into a notification - a router that loses power every
// few days would otherwise wake somebody up every few days.
$ra_ev = function (string $type) use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 2 AND event_type = ?");
    $st->execute([$type]);
    return (int)$st->fetchColumn();
};
$ra_notif = function (string $status) use ($pdo): int {
    $st = $pdo->prepare("SELECT COUNT(*) FROM notification_log WHERE monitor_id = 2 AND status = ?");
    $st->execute([$status]);
    return (int)$st->fetchColumn();
};
$ra_details = function () use ($pdo): array {
    return json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
};
// Only the keys of these rules are reset: the blocks around this one live in
// the same column.
$ra_reset = function (array $keys) use ($pdo, $ra_details): void {
    $details = $ra_details();
    foreach ($keys as $key) {
        unset($details[$key]);
    }
    $st = $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2");
    $st->execute([json_encode($details, JSON_UNESCAPED_UNICODE)]);
};
$ra_switch = (string)$pdo->query("SELECT key_value FROM settings WHERE key_name = 'agent_notifications_enabled'")->fetchColumn();
$set_setting('agent_notifications_enabled', '1');

// Link rate of the WAN port (W14).
$ra_reset(['wan_link_baseline', 'wan_link_low_since', 'wan_link_bad_streak', 'wan_link_alert_sent']);
$ra_deg0 = $ra_ev('wan_link_degraded');
$ra_notif0 = $ra_notif('wan_link_degraded');
$post_agent(['wan_link_mbit' => 2500, 'wan_link_dev' => 'eth2']);
check('Port WAN: první rychlost je jen základ', $ra_ev('wan_link_degraded') - $ra_deg0, 0);
$post_agent(['wan_link_mbit' => 1000, 'wan_link_dev' => 'eth2']);
$post_agent(['wan_link_mbit' => 1000, 'wan_link_dev' => 'eth2']);
check('Port WAN: dvě pomalejší hlášení ještě mlčí', $ra_ev('wan_link_degraded') - $ra_deg0, 0);
$post_agent(['wan_link_mbit' => 1000, 'wan_link_dev' => 'eth2']);
check('Port WAN: třetí pomalejší hlášení ohlásí degradaci právě jednou',
    [$ra_ev('wan_link_degraded') - $ra_deg0, $ra_notif('wan_link_degraded') - $ra_notif0], [1, 1]);
$post_agent(['wan_link_mbit' => 1000, 'wan_link_dev' => 'eth2']);
check('Port WAN: opakování už neohlásí nic', $ra_ev('wan_link_degraded') - $ra_deg0, 1);
$ra_res0 = $ra_ev('wan_link_restored');
$post_agent(['wan_link_mbit' => 2500, 'wan_link_dev' => 'eth2']);
check('Port WAN: návrat na plnou rychlost se ohlásí jednou',
    [$ra_ev('wan_link_restored') - $ra_res0, (float)($ra_details()['wan_link_baseline']['mbit'] ?? 0)], [1, 2500.0]);

// Connection table (W09).
$ra_reset(['conntrack_bad_streak', 'conntrack_full_sent']);
$ra_ct0 = $ra_ev('conntrack_full');
$ra_ctn0 = $ra_ev('conntrack_normal');
$post_agent(['conntrack_pct' => 92.0]);
check('Tabulka spojení: jedno hlášení na 92 % nealertuje', $ra_ev('conntrack_full') - $ra_ct0, 0);
$post_agent(['conntrack_pct' => 92.0]);
check('Tabulka spojení: druhé hlášení ohlásí plnou tabulku', $ra_ev('conntrack_full') - $ra_ct0, 1);
$post_agent(['conntrack_pct' => 80.0]);
check('Tabulka spojení: pod 85 % jde návrat do normálu jen do časové osy',
    [$ra_ev('conntrack_normal') - $ra_ctn0, $ra_notif('conntrack_normal')], [1, 0]);

// Firewall (G20): only a device with a WAN role.
$ra_reset(['firewall_bad_streak', 'firewall_alert_sent', 'firewall_off_since']);
$ra_fw0 = $ra_ev('firewall_disabled');
$post_agent(['firewall_enabled' => false, 'wan_up' => true]);
$post_agent(['firewall_enabled' => false, 'wan_up' => true]);
check('Firewall: dvě hlášení bez pravidel ještě mlčí', $ra_ev('firewall_disabled') - $ra_fw0, 0);
$post_agent(['firewall_enabled' => false, 'wan_up' => true]);
check('Firewall: tři hlášení po sobě ohlásí nenačtená pravidla a zapamatují si čas',
    [$ra_ev('firewall_disabled') - $ra_fw0, isset($ra_details()['firewall_off_since'])], [1, true]);
$ra_fwr0 = $ra_ev('firewall_restored');
$post_agent(['firewall_enabled' => true, 'wan_up' => true]);
check('Firewall: načtená pravidla ohlásí zotavení a čas zapomenou',
    [$ra_ev('firewall_restored') - $ra_fwr0, array_key_exists('firewall_off_since', $ra_details())], [1, true]);
check('Firewall: a čas je opravdu prázdný, ne jen chybějící', $ra_details()['firewall_off_since'], null);
$ra_reset(['firewall_bad_streak', 'firewall_alert_sent', 'firewall_off_since']);
$ra_fw1 = $ra_ev('firewall_disabled');
for ($ra_i = 0; $ra_i < 3; $ra_i++) {
    $post_agent(['firewall_enabled' => false, 'wan_up' => null]);
}
check('AP bez WAN role nedostane poplach o firewallu', $ra_ev('firewall_disabled') - $ra_fw1, 0);

// Local DNS resolver (G41): judged only while the line itself works.
$ra_reset(['dns_resolver_bad_streak', 'dns_resolver_alert_sent']);
$ra_dns0 = $ra_ev('dns_resolver_failed');
$post_agent(['dns_resolver_ok' => false, 'wan_internet' => false, 'wan_up' => true]);
$post_agent(['dns_resolver_ok' => false, 'wan_internet' => false, 'wan_up' => true]);
check('DNS resolver: při výpadku linky se nesoudí (mluví poplach o WAN)', $ra_ev('dns_resolver_failed') - $ra_dns0, 0);
$post_agent(['dns_resolver_ok' => false, 'wan_internet' => null, 'wan_up' => true]);
check('DNS resolver: bez měření dosažitelnosti taky ne', $ra_ev('dns_resolver_failed') - $ra_dns0, 0);
$post_agent(['dns_resolver_ok' => false, 'wan_internet' => true, 'wan_up' => true]);
$post_agent(['dns_resolver_ok' => false, 'wan_internet' => true, 'wan_up' => true]);
check('DNS resolver: dvě selhání s funkční linkou ohlásí výpadek resolveru', $ra_ev('dns_resolver_failed') - $ra_dns0, 1);
$ra_dnsr0 = $ra_ev('dns_resolver_restored');
$post_agent(['dns_resolver_ok' => true, 'wan_internet' => true, 'wan_up' => true]);
check('DNS resolver: odpovídající resolver ohlásí návrat', $ra_ev('dns_resolver_restored') - $ra_dnsr0, 1);

// Public addresses (IPv6 first, phase 1). A loss needs the public address
// seen first, goes out as a notification without the address in it, and the
// derived scope reaches last_details for the router page.
$ra_reset(['public_ipv4_seen', 'public_ipv4_bad_streak', 'public_ipv4_alert_sent',
    'wan_ipv6_seen', 'wan_ipv6_bad_streak', 'wan_ipv6_alert_sent']);
$ra_line = ['wan_up' => true, 'wan_proto' => 'dhcp', 'wan_internet' => true];
$ra_v4_0 = $ra_ev('public_ipv4_lost');
$ra_v4n0 = $ra_notif('public_ipv4_lost');
$post_agent($ra_line + ['wan_ipv4' => '203.0.113.10', 'wan_ipv6' => '2001:db8::1']);
check('Veřejná adresa: rozsah IPv4 a globální IPv6 jsou v details',
    [$ra_details()['wan_ipv4_scope'] ?? null, $ra_details()['wan_ipv6_global'] ?? null], ['public', true]);
$post_agent($ra_line + ['wan_ipv4' => '100.64.3.4', 'wan_ipv6' => '2001:db8::1']);
check('Veřejná adresa: jedno hlášení za CGNAT ještě mlčí', $ra_ev('public_ipv4_lost') - $ra_v4_0, 0);
$post_agent($ra_line + ['wan_ipv4' => '100.64.3.4', 'wan_ipv6' => '2001:db8::1']);
check('Veřejná adresa: druhé hlášení za CGNAT ohlásí ztrátu právě jednou, i notifikací',
    [$ra_ev('public_ipv4_lost') - $ra_v4_0, $ra_notif('public_ipv4_lost') - $ra_v4n0, $ra_details()['wan_ipv4_scope'] ?? null],
    [1, 1, 'cgnat']);
$ra_v4_desc = (string)$pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 2 AND event_type = 'public_ipv4_lost' ORDER BY id DESC LIMIT 1")->fetchColumn();
check_true('Veřejná adresa: událost adresu neprozradí', str_contains($ra_v4_desc, 'CGNAT') && !str_contains($ra_v4_desc, '100.64'));
$ra_v6_0 = $ra_ev('wan_ipv6_lost');
$post_agent($ra_line + ['wan_ipv4' => '100.64.3.4']);
$post_agent($ra_line + ['wan_ipv4' => '100.64.3.4']);
check('Veřejná adresa: dvě hlášení bez IPv6 ještě mlčí', $ra_ev('wan_ipv6_lost') - $ra_v6_0, 0);
$post_agent($ra_line + ['wan_ipv4' => '100.64.3.4']);
check('Veřejná adresa: třetí hlášení bez IPv6 ohlásí ztrátu', $ra_ev('wan_ipv6_lost') - $ra_v6_0, 1);
$ra_v6r0 = $ra_ev('wan_ipv6_restored');
$ra_v4r0 = $ra_ev('public_ipv4_restored');
$post_agent($ra_line + ['wan_ipv4' => '203.0.113.10', 'wan_ipv6' => '2001:db8::2']);
check('Veřejná adresa: návrat IPv4 i IPv6 se ohlásí každý jednou',
    [$ra_ev('public_ipv4_restored') - $ra_v4r0, $ra_ev('wan_ipv6_restored') - $ra_v6r0], [1, 1]);
// A line that has never answered a ping still has its addresses watched.
$ra_reset(['wan_internet_seen', 'wan_internet']);
$ra_v4_0 = $ra_ev('public_ipv4_lost');
$ra_quiet = ['wan_internet' => false, 'wan_ipv6' => '2001:db8::2'] + $ra_line;
$post_agent($ra_quiet + ['wan_ipv4' => '203.0.113.10']);
$post_agent($ra_quiet + ['wan_ipv4' => '100.64.3.4']);
$post_agent($ra_quiet + ['wan_ipv4' => '100.64.3.4']);
check('Veřejná adresa: hlídá se i na lince, která neodpovídá na ping', $ra_ev('public_ipv4_lost') - $ra_v4_0, 1);
$post_agent($ra_line + ['wan_ipv4' => '203.0.113.10', 'wan_ipv6' => '2001:db8::2']);
// The blocks below post payloads without wan_ipv6. With the latch armed
// they would raise wan_ipv6_lost into suites that count events by type.
$ra_reset(['public_ipv4_seen', 'public_ipv4_bad_streak', 'public_ipv4_alert_sent',
    'wan_ipv6_seen', 'wan_ipv6_bad_streak', 'wan_ipv6_alert_sent']);

// Restart (G21) and OOM kills (G31): timeline only. A server says them out
// loud (agent_alerts.php), a router does not.
$ra_router = ['agent_type' => 'openwrt'];
$ra_rb0 = $ra_ev('router_rebooted');
$post_agent($ra_router + ['uptime' => 400000, 'oom_kills' => 1]);
$post_agent($ra_router + ['uptime' => 400060, 'oom_kills' => 1]);
check('Restart: rostoucí uptime restart není', $ra_ev('router_rebooted') - $ra_rb0, 0);
$post_agent($ra_router + ['uptime' => 90, 'oom_kills' => 0]);
check('Restart: klesající uptime je událost, notifikace ne',
    [$ra_ev('router_rebooted') - $ra_rb0, $ra_notif('router_rebooted') + $ra_notif('server_rebooted')], [1, 0]);
$ra_oom0 = $ra_ev('oom_kill');
$post_agent($ra_router + ['uptime' => 150, 'oom_kills' => 0]);
$post_agent($ra_router + ['uptime' => 210, 'oom_kills' => 2]);
check('OOM: růst čítače je událost a zapíše si čas, notifikace ne',
    [$ra_ev('oom_kill') - $ra_oom0, isset($ra_details()['oom_kill_at']), $ra_notif('oom_kill')], [1, true, 0]);
$post_agent($ra_router + ['uptime' => 270, 'oom_kills' => 2]);
check('OOM: stejný čítač už událost nevyrobí', $ra_ev('oom_kill') - $ra_oom0, 1);

// A router with an LTE backup reports while its WAN is down and knows then
// neither how often the WAN has connected nor its address. Such a reconnect was
// counted nowhere.
$ra_max = (int)$pdo->query('SELECT MAX(id) FROM monitor_events')->fetchColumn();
$ra_metric = (int)$pdo->query('SELECT MAX(id) FROM vps_metrics')->fetchColumn();
$ra_up = $ra_router + $ra_line;
$ra_down = $ra_router + ['wan_up' => false, 'wan_proto' => 'dhcp', 'wan_internet' => false, 'lte_up' => true, 'wan_reconnect_count' => null];
$ra_reset(['wan_last']);
$post_agent($ra_up + ['uptime' => 271, 'wan_reconnect_count' => 5, 'wan_ipv6' => '2001:db8:1::2']);
$post_agent($ra_down + ['uptime' => 272]);
$post_agent($ra_down + ['uptime' => 273]);
$post_agent($ra_up + ['uptime' => 274, 'wan_reconnect_count' => 6, 'wan_ipv6' => '2001:db8:2::2']);
$post_agent($ra_up + ['uptime' => 275, 'wan_reconnect_count' => 6, 'wan_ipv6' => '2001:db8:2::3']);
check('WAN vedle zálohy: odpojení, které hlášení viděla, se počítá, a nový prefix také',
    $pdo->query("SELECT event_type, description FROM monitor_events WHERE id > {$ra_max} AND event_type IN ('wan_reconnected', 'ipv6_prefix_changed') ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR),
    ['wan_reconnected' => 'WAN reconnect (5 -> 6)', 'ipv6_prefix_changed' => '2001:db8:1::2 -> 2001:db8:2::2']);
check('WAN vedle zálohy: a v grafu nechybí', array_sum(bk_counter_deltas(array_map(fn (mixed $n): ?float => $n === null ? null : (float)$n,
    $pdo->query("SELECT wan_reconnect_count FROM vps_metrics WHERE monitor_id = 2 AND id > {$ra_metric} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)))), 1.0);
$post_agent($ra_up + ['uptime' => 30, 'wan_reconnect_count' => null, 'wan_ipv6' => '2001:db8:2::3']);
$post_agent($ra_up + ['uptime' => 90, 'wan_reconnect_count' => 0, 'wan_ipv6' => '2001:db8:2::3']);
check('WAN: počítadlo, které začalo po restartu znovu, odpojení není', (int)$pdo->query("SELECT COUNT(*) FROM monitor_events WHERE id > {$ra_max} AND event_type = 'wan_reconnected'")->fetchColumn(), 1);
$ra_reset(['wan_ipv6_seen', 'wan_ipv6_bad_streak', 'wan_ipv6_alert_sent', 'wan_reconnect_count', 'wan_last']);

// The reason of a gap is in one report, the next one starts at zero.
$pdo->exec("UPDATE monitors SET last_details = JSON_SET(JSON_REMOVE(last_details, '$.runs_lost'), '$.agent_last_seen', " . (time() - 10800) . ") WHERE id = 2");
$post_agent($ra_up + ['uptime' => 100, 'runs_skipped_lock' => 0, 'runs_skipped_post' => 179]);
$post_agent($ra_up + ['uptime' => 160, 'runs_skipped_lock' => 1, 'runs_skipped_post' => 0]);
check('důvod chybějících hlášení zůstane i po dalším hlášení', $ra_details()['runs_lost']['day'] ?? null, ['lock' => 1, 'post' => 179, 'killed' => null]);

// The count of Btrfs has its own memory: a report without it must not make the
// next number look new.
$post_agent($ra_router + ['uptime' => 330, 'btrfs_errors' => 3]);
$ra_btrfs = $ra_details()['btrfs_seen'] ?? null;
$pdo->exec("UPDATE monitors SET last_details = JSON_SET(last_details, '$.btrfs_seen.at', 1700000000) WHERE id = 2");
$post_agent($ra_router + ['uptime' => 390]);
$post_agent($ra_router + ['uptime' => 450, 'btrfs_errors' => 3]);
check('Btrfs: stejný počet po hlášení bez čísla není nová chyba', [$ra_btrfs['errors'] ?? null, time() - ($ra_btrfs['at'] ?? 0) < 60, $ra_details()['btrfs_seen'] ?? null],
    [3, true, ['errors' => 3, 'at' => 1700000000]]);
$post_agent($ra_router + ['uptime' => 510, 'btrfs_errors' => 0]);

// The step of the connection table is the `drop` column ALONE: insert_failed
// counts unresolved clashes and early_drop successful evictions (WAN 3.1.4),
// and summing them would report a busy router as one refusing connections.
$ra_ct_base = ['uptime' => 500000, 'wan_link_dev' => 'eth2', 'conntrack_drop' => 2,
    'conntrack_insert_failed' => 100, 'conntrack_early_drop' => 200];
$post_agent($ra_ct_base);
$post_agent(array_merge($ra_ct_base, ['uptime' => 500060, 'conntrack_drop' => 5,
    'conntrack_insert_failed' => 140, 'conntrack_early_drop' => 260]));
check('krok conntracku je jen sloupec drop',
    (int)$pdo->query("SELECT conntrack_drops FROM vps_metrics WHERE monitor_id = 2 ORDER BY id DESC LIMIT 1")->fetchColumn(), 3);

// ... and the other two columns are kept as evidence: early_drop is the
// sentence under the rule conntrack_drops ("evicted to make room"),
// insert_failed is support material that no rule reads. Typed on the way in,
// not left to the pass-through - a rule renders one of them.
$ra_ct_det = $ra_details();
check('vytlačená a neuložená spojení se ukládají jako čísla',
    [$ra_ct_det['conntrack_early_drop'] ?? 'chybí', $ra_ct_det['conntrack_insert_failed'] ?? 'chybí'], [260, 140]);
$post_agent(array_merge($ra_ct_base, ['uptime' => 500120, 'conntrack_early_drop' => 'nesmysl',
    'conntrack_insert_failed' => -5]));
$ra_ct_det = $ra_details();
check('nečíselný čítač se neuloží jako text',
    [$ra_ct_det['conntrack_early_drop'], $ra_ct_det['conntrack_insert_failed']], [null, null]);

// G26: the metric column used to be NULL every minute - the list is a list.
$post_agent(['wireguard_peers' => [
    ['public_key' => 'aaa', 'latest_handshake' => 1789891000],
    ['public_key' => 'bbb', 'latest_handshake' => 1789891100],
]]);
check('WireGuard: do sloupce se uloží počet protějšků, ne NULL',
    (int)$pdo->query("SELECT wireguard_peers FROM vps_metrics WHERE monitor_id = 2 ORDER BY id DESC LIMIT 1")->fetchColumn(), 2);

// The first report of an interface carries its counters since boot. Booked
// as today's traffic it made a new agent look like it moved terabytes today.
$pdo->exec("DELETE FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface = 'lan9'");
$if_row = function () use ($pdo) {
    return $pdo->query("SELECT rx_bytes_total, tx_bytes_total, last_rx_bytes FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface = 'lan9'")->fetch();
};
$post_agent(['interfaces' => [['iface' => 'lan9', 'rx_bytes' => 5e12, 'tx_bytes' => 7e11, 'rx_packets' => 9e9, 'tx_packets' => 8e8]]]);
$if1 = $if_row();
check('Provoz rozhraní: první hlášení je jen výchozí bod, ne dnešní provoz',
    [(float)($if1['rx_bytes_total'] ?? -1), (float)($if1['tx_bytes_total'] ?? -1)], [0.0, 0.0]);
check('Provoz rozhraní: a čítač od startu se uloží jako výchozí bod', (float)($if1['last_rx_bytes'] ?? -1), 5e12);
$post_agent(['interfaces' => [['iface' => 'lan9', 'rx_bytes' => 5e12 + 1500, 'tx_bytes' => 7e11 + 300, 'rx_packets' => 9e9 + 3, 'tx_packets' => 8e8 + 2]]]);
$if2 = $if_row();
check('Provoz rozhraní: další hlášení přičte jen rozdíl',
    [(float)($if2['rx_bytes_total'] ?? -1), (float)($if2['tx_bytes_total'] ?? -1)], [1500.0, 300.0]);
// Packets nobody counted are not a counter that went back to zero.
$if_packets = fn () => array_map('floatval', $pdo->query("SELECT rx_packets_total, last_rx_packets FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface = 'lan9'")->fetch(PDO::FETCH_NUM));
$post_agent(['interfaces' => [['iface' => 'lan9', 'rx_bytes' => 5e12 + 1600, 'tx_bytes' => 7e11 + 400, 'rx_packets' => null, 'tx_packets' => null]]]);
check('Provoz rozhraní: pakety, které nikdo nespočítal, nic nepřičtou a čítač zůstane', $if_packets(), [3.0, 9e9 + 3]);
$post_agent(['interfaces' => [['iface' => 'lan9', 'rx_bytes' => 5e12 + 1700, 'tx_bytes' => 7e11 + 500, 'rx_packets' => 9e9 + 10, 'tx_packets' => 8e8 + 9]]]);
check('Provoz rozhraní: a další měření přičte vše od posledního', $if_packets(), [10.0, 9e9 + 10]);
$pdo->exec("DELETE FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface = 'lan9'");

// G42: the hourly cron pass. Without it the banner could never say how many
// minutes are missing - the pure function has no database to count with.
// Only the router's agent runs every minute, so monitor 2 reports as one here.
$ra_put = function (array $set) use ($pdo, $ra_details): void {
    $st = $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2");
    $st->execute([json_encode(array_merge($ra_details(), $set), JSON_UNESCAPED_UNICODE)]);
};
$ra_agent_type = $ra_details()['agent_type'] ?? null;
$ra_reset(['reports_24h', 'boot_time']);
$ra_put(['agent_type' => 'openwrt']);
check_true('Hlášení za 24 h: hodinový krok cronu monitor přepočítá', bk_update_reports_24h($pdo) >= 1);
$ra_rep = $ra_details()['reports_24h'] ?? [];
// R152: owed from the first report on, not from a full day before it.
$ra_first = (int)$pdo->query("SELECT UNIX_TIMESTAMP(MIN(checked_at)) FROM vps_metrics WHERE monitor_id = 2")->fetchColumn();
$ra_owed = intdiv(time() - max(time() - 86400, $ra_first), 60);
check('Hlášení za 24 h: uloží se očekávání, skutečnost i čas výpočtu',
    [is_int($ra_rep['expected'] ?? null) && abs($ra_rep['expected'] - $ra_owed) <= 1, is_int($ra_rep['received'] ?? null), is_int($ra_rep['checked_at'] ?? null)], [true, true, true]);
check_true('Hlášení za 24 h: napočítá právě ta, která opravdu dorazila',
    ($ra_rep['received'] ?? 0) === (int)$pdo->query("SELECT COUNT(*) FROM vps_metrics WHERE monitor_id = 2 AND checked_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn());
check('Hlášení za 24 h: do hodiny se nepočítá znovu', bk_update_reports_24h($pdo), 0);
// The window of a maintenance is forgotten the minute it ends: three planned
// hours without the line were 180 lost reports until the next day. The router
// here lost an hour, and reported through a third of its window.
$ra_kept = $pdo->query("SELECT GROUP_CONCAT(id) FROM vps_metrics WHERE monitor_id = 2")->fetchColumn();
$pdo->exec("UPDATE vps_metrics SET monitor_id = 1 WHERE monitor_id = 2");
$ra_now = intdiv(time(), 60) * 60;
$ra_minutes = $pdo->prepare('INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (2, 5, FROM_UNIXTIME(?))');
$ra_window = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, checked_at, source) VALUES (2, 'maintenance', FROM_UNIXTIME(?), 'cron')");
$pdo->beginTransaction();
for ($ago = 1439; $ago >= 0; $ago--) {
    $planned = $ago >= 300 && $ago < 480;
    if ($planned) {
        $ra_window->execute([$ra_now - $ago * 60]);
    }
    if (($ago < 100 || $ago >= 160) && (!$planned || $ago >= 420)) {
        $ra_minutes->execute([$ra_now - $ago * 60]);
    }
}
$pdo->commit();
$ra_reset(['reports_24h', 'boot_time']);
bk_update_reports_24h($pdo, $ra_now);
$ra_rep = $ra_details()['reports_24h'] ?? [];
check('Hlášení za 24 h: údržba se nečeká a nezapočítá ani to, co router v ní poslal, hodina výpadku chybí',
    [abs(($ra_rep['expected'] ?? 0) - 1260) <= 1, abs(($ra_rep['received'] ?? 0) - 1200) <= 1], [true, true]);
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 2 AND status = 'maintenance'");
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
$pdo->exec("UPDATE vps_metrics SET monitor_id = 2 WHERE id IN ({$ra_kept})");
// R140: agent.sh on its 5-minute cron sends 288 a day. Held to 1440 minutes,
// every healthy server showed "1152 of 1440 missing". That stored count goes.
$ra_put(['agent_type' => 'bash', 'reports_24h' => ['expected' => 1440, 'received' => 288, 'checked_at' => time() - 7200]]);
bk_update_reports_24h($pdo);
check('Hlášení za 24 h: serverový agent se minutami nesoudí a starý počet zmizí',
    array_key_exists('reports_24h', $ra_details()), false);
$ra_put(['agent_type' => $ra_agent_type]);
$set_setting('agent_notifications_enabled', $ra_switch === '' ? '1' : $ra_switch);

// --- The Routers section of the weekly digest (CORE 3.8) ----------------------
//
// The engine is only worth as much as what reaches the e-mail, and that path
// touches the database three times: the inputs batch, the weekly snapshot and
// the build itself. The snapshot is the dangerous one - it decides what counts
// as "new this week", so a wrong write would either mail the whole list again
// every Monday or never mail anything again.
$dg_state = fn (): array => $pdo->query("SELECT rec_key, active, severity, first_digest_week, raised_digest_week, UNIX_TIMESTAMP(last_seen) AS seen FROM router_rec_state WHERE monitor_id = 2 ORDER BY rec_key")->fetchAll(PDO::FETCH_ASSOC);
$dg_week = date('o-\WW');
$dg_item = fn (string $key, string $sev, string $rule = 'disk_temp_warm'): array =>
    bk_rec_item($rule, $key, 'storage', $sev, ['kind' => 'disk'], ['name' => 'sda', 'disk' => 'SSD (sda)']);
$pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = 2")->execute();

// The blocks above leave the router in whatever state their own last case
// needed (one of them deliberately strips the disk list), so this block
// seeds what it measures: the fixture's radios and disks, one disk row and
// two days of its history.
$dg_seed = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
$dg_seed['agent_version'] = $omnia_fx['payload']['version'];
$dg_seed['agent_last_seen'] = time();
$dg_seed['wifi_radios'] = $omnia_fx['payload']['wifi_radios'];
$dg_seed['storage_disks'] = $omnia_fx['payload']['storage_disks'];
$dg_seed['storage_disks'][0]['key'] = 'digestdiskaaaaaa';
// The fixture payload carries no `filesystems` (the capture did not have
// one), so the mount this block needs is written out here.
$dg_seed['filesystems'] = [['mount' => '/srv', 'fstype' => 'ext4', 'total_kb' => 1048576,
    'used_pct' => 19.0, 'avail_kb' => 800000]];
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($dg_seed)]);
$pdo->prepare("DELETE FROM storage_disks WHERE monitor_id = 2")->execute();
$pdo->prepare(
    "INSERT INTO storage_disks (monitor_id, disk_key, name, transport, rotational, size_bytes, first_seen, last_seen)
     VALUES (2, 'digestdiskaaaaaa', 'sda', 'sata', 0, 120034123776, DATE_SUB(NOW(), INTERVAL 400 DAY), NOW())"
)->execute();
$dg_disk_id = (int)$pdo->lastInsertId();
$dg_day = $pdo->prepare(
    "INSERT INTO storage_disk_daily (disk_id, day, samples, temp_sum, temp_n, temp_max, runtime_bad_blocks)
     VALUES (?, DATE_SUB(CURDATE(), INTERVAL ? DAY), 24, ?, 24, 69, 3)"
);
$dg_day->execute([$dg_disk_id, 2, 24 * 67]);
$dg_day->execute([$dg_disk_id, 3, 24 * 66]);

// 1. The inputs batch: three queries for the whole chunk, the result keyed
//    by monitor id. Monitor 2 has the fixture's disks and a week of metrics.
$dg_in = bk_router_rec_inputs_batch($pdo, [2, 96], date('Y-m-d'));
check('Digest: dávka vstupů odpoví na každý router zvlášť', array_keys($dg_in), [2, 96]);
check('Digest: okno je sedm celých dní před dneškem', count($dg_in[2]['window']['days']), 7);
check('Digest: disky routeru se načtou i se svými dny',
    [count($dg_in[2]['disks']), count($dg_in[2]['disks']['digestdiskaaaaaa']['daily'] ?? [])], [1, 2]);
// A column the reading never filled has to come back NULL: the counter
// rules ask "did it grow", and a zero would be an answer nobody measured.
$dg_daily = $dg_in[2]['disks']['digestdiskaaaaaa']['daily'];
$dg_newest = $dg_daily[max(array_keys($dg_daily))] ?? [];
check('Digest: den bez záznamu zůstane nezměřený, ne nulový',
    [array_key_exists('media_errors', $dg_newest), $dg_newest['media_errors'], $dg_newest['runtime_bad_blocks']],
    [true, null, 3]);
check('Digest: prázdný stav je prázdné pole, ne null', $dg_in[96]['state'], []);

// 2. The snapshot: the first build of a week writes, a retry does not.
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:a', 'warning')], $dg_week, [], []);
$rows = $dg_state();
check('Digest: první sestavení týdne uloží položku jako novou',
    [count($rows), $rows[0]['active'], $rows[0]['severity'], $rows[0]['first_digest_week'], $rows[0]['raised_digest_week']],
    [1, 1, 'warning', $dg_week, null]);

// Back-date last_seen inside the SAME week: a retry between 08:00 and
// 12:00 must leave the row completely alone. The build's week, not a
// plain half hour: at 00:15 on a Monday that is last week, which
// re-stamps the row by design (the pinned block below runs that case).
$pdo->prepare("UPDATE router_rec_state SET last_seen = ? WHERE monitor_id = 2")
    ->execute([bk_test_back_in_week($dg_week, time(), 1800)]);
$before = $dg_state()[0]['seen'];
$state_now = [];
foreach ($dg_state() as $r) {
    $state_now[$r['rec_key']] = ['active' => (int)$r['active'], 'severity' => $r['severity'],
        'first_digest_week' => $r['first_digest_week'], 'last_seen' => date('Y-m-d H:i:s', (int)$r['seen'])];
}
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:a', 'warning')], $dg_week, [], $state_now);
check('Digest: opakované sestavení ve stejném týdnu nic nepřepíše', $dg_state()[0]['seen'], $before);

// 3. A severity that rose is the reason an old item is mailed in full again.
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:a', 'critical')], $dg_week, [], $state_now);
$rows = $dg_state();
check('Digest: zhoršení zapíše týden, kdy se zhoršilo',
    [$rows[0]['severity'], $rows[0]['raised_digest_week']], ['critical', $dg_week]);

// 4. What was evaluated and stopped firing is cleared. What could NOT be
//    evaluated keeps everything, or the next data would mail it as new.
$state_now = [
    'disk_temp_warm:d:a' => ['active' => 1, 'severity' => 'critical', 'first_digest_week' => $dg_week],
    'disk_temp_warm:d:b' => ['active' => 1, 'severity' => 'warning', 'first_digest_week' => '2026-W30'],
];
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:b', 'warning')], $dg_week, [], $state_now);
$rows = $dg_state();
check('Digest: vyhodnocená a už nehořící položka se zhasne',
    [$rows[0]['rec_key'], $rows[0]['active'], $rows[0]['severity'], $rows[0]['first_digest_week']],
    ['disk_temp_warm:d:a', 0, null, null]);
// R53: a closed item that opens again is open since now, not since its very
// first time ("trvá od" read the first_seen of an earlier episode).
$pdo->prepare("UPDATE router_rec_state SET first_seen = '2026-01-01 00:00:00' WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:a'")->execute();
$pdo->prepare("UPDATE router_rec_state SET active = 1, severity = 'warning' WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:a'")->execute();
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:b', 'warning')], $dg_week,
    [], ['disk_temp_warm:d:a' => ['active' => 1, 'severity' => 'warning', 'first_digest_week' => $dg_week]] + $state_now);
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:a', 'warning'), $dg_item('disk_temp_warm:d:b', 'warning')], $dg_week, [], []);
check_true('Digest: znovu otevřená položka trvá od teď, ne od prvního výskytu kdysi',
    (int)$pdo->query("SELECT UNIX_TIMESTAMP(first_seen) FROM router_rec_state WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:a'")->fetchColumn() > time() - 600);
$pdo->prepare("UPDATE router_rec_state SET active = 0, severity = NULL, first_digest_week = NULL WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:a'")->execute();

$pdo->prepare("UPDATE router_rec_state SET active = 1, severity = 'warning', first_digest_week = '2026-W30' WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:a'")->execute();
$state_now['disk_temp_warm:d:a'] = ['active' => 1, 'severity' => 'warning', 'first_digest_week' => '2026-W30'];
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:b', 'warning')], $dg_week, ['disk_temp_warm:d:a'], $state_now);
$rows = $dg_state();
check('Digest: nevyhodnocená položka si nechá všechno',
    [$rows[0]['active'], $rows[0]['severity'], $rows[0]['first_digest_week']], [1, 'warning', '2026-W30']);

// A mute survives the snapshot: it is the owner's decision, not a state.
$pdo->prepare("UPDATE router_rec_state SET muted_at = NOW(), muted_severity = 'warning', mute_reason = 'vím o tom' WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:b'")->execute();
bk_router_rec_state_save($pdo, 2, [$dg_item('disk_temp_warm:d:b', 'warning')], $dg_week, [], []);
check('Digest: ztlumení přežije zápis snímku',
    (int)$pdo->query("SELECT COUNT(*) FROM router_rec_state WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:b' AND muted_at IS NOT NULL")->fetchColumn(), 1);
$pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = 2")->execute();

// 5. The whole section, against the routers the suite really has.
$dg = bk_digest_routers($pdo);
$dg_by_id = [];
foreach ($dg['routers'] as $r) {
    $dg_by_id[(int)$r['id']] = $r;
}
check_true('Digest: sekce zná routery této databáze', isset($dg_by_id[2]));
check('Digest: náhled nic nezapíše',
    (int)$pdo->query("SELECT COUNT(*) FROM router_rec_state WHERE monitor_id = 2")->fetchColumn(), 0);
check_true('Digest: router s 0.1.7 se hodnotí', (bool)$dg_by_id[2]['applicable']);
check_true('Digest: fakta se staví jen pro vykreslené routery a nesou rádio i disk',
    count($dg_by_id[2]['facts']['radios'] ?? []) >= 1 && count($dg_by_id[2]['facts']['disks'] ?? []) >= 1);
check_false('Digest: v faktech není SSID',
    str_contains(json_encode($dg_by_id[2]['facts'], JSON_UNESCAPED_UNICODE), 'Domov'));
check('Digest: nejhorší závažnost řadí routery, nejvýš deset', count($dg['routers']) <= 10, true);
foreach ($dg['routers'] as $r) {
    check_true('Digest: každý router má jen položky bez page_only',
        !array_filter($r['items_full'], fn ($i) => !empty($i['page_only'])));
}

// A router the week has no advice for may be down now or over a limit, so the
// line promises nothing about it. The measured facts above it are left out
// here: that a disk's SMART is fine is one of them.
$dg_calm = ['routers' => [['applicable' => true, 'items_full' => [], 'items_open' => [], 'more' => 0, 'days_with_data' => 7, 'facts' => []] + $dg_by_id[2]]]
    + build_digest_data($pdo, 'weekly');
$dg_said = [];
foreach (['cs' => ['není co doporučit', 'v pořádku'], 'en' => ['Nothing to recommend', 'fine']] as $dg_lang => $dg_words) {
    [$dg_title, $dg_mail] = bk_with_email_lang($dg_lang, fn (): array => [t('digest_section_routers'), render_digest_html($dg_calm)]);
    $dg_part = explode('margin-bottom:26px', explode('>' . $dg_title . '<', $dg_mail)[1] ?? '')[0];
    $dg_said[$dg_lang] = array_map(fn (string $word): bool => str_contains($dg_part, $word), $dg_words);
}
check('Digest: router bez rad neslibuje, že je vše v pořádku', $dg_said, ['cs' => [true, false], 'en' => [true, false]]);

// A router whose agent is older than 0.1.7 says so instead of looking healthy.
$dg_old = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
$dg_keep = $dg_old['agent_version'] ?? null;
$dg_old['agent_version'] = '0.1.6';
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($dg_old)]);
$dg2 = bk_digest_routers($pdo);
foreach ($dg2['routers'] as $r) {
    if ((int)$r['id'] === 2) {
        check('Digest: starší agent se nehodnotí a řekne proč', [$r['applicable'], $r['reason']], [false, 'agent_old']);
        check('Digest: a jeho verze je v datech', $r['reason_params']['version'] ?? null, '0.1.6');
    }
}
$dg_old['agent_version'] = $dg_keep;
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($dg_old)]);

// 6. What was told is stored once the digest has reached somebody. The
//    fixture's filesystems are a fifth full, so the monitor's own threshold is
//    lowered to make a real rule fire through the real path.
$dg_thr = $pdo->query("SELECT hdd_threshold FROM monitors WHERE id = 2")->fetchColumn();
$pdo->prepare("UPDATE monitors SET hdd_threshold = 5 WHERE id = 2")->execute();
$dg3 = bk_digest_routers($pdo);
$dg_fired = [];
foreach ($dg3['routers'] as $r) {
    if ((int)$r['id'] === 2) {
        foreach (array_merge($r['items_full'], $r['items_open']) as $i) {
            $dg_fired[] = (string)$i['key'];
        }
    }
}
sort($dg_fired);
check_true('Digest: plný oddíl se do sekce dostane', count($dg_fired) >= 1);
$dg_saved = fn (): array => $pdo->query("SELECT rec_key FROM router_rec_state WHERE monitor_id = 2 AND active = 1 ORDER BY rec_key")->fetchAll(PDO::FETCH_COLUMN);
check('Digest: samotné sestavení nic neuloží', $dg_saved(), []);
bk_digest_remember($pdo, ['period' => 'weekly', 'routers_told' => $dg3['told'], 'snapshot' => []], false);
check('Digest: odeslaný uloží právě to, co hoří', $dg_saved(), $dg_fired);
check('Digest: a označí to za novinku tohoto týdne',
    $pdo->query("SELECT DISTINCT first_digest_week FROM router_rec_state WHERE monitor_id = 2 AND active = 1")->fetchAll(PDO::FETCH_COLUMN),
    [$dg_week]);
// The section is about a week, so the monthly digest has none and marks
// nothing as told. A critical item is wrong now in either of them.
$dg_both = array_map(fn (string $period): array => build_digest_data($pdo, $period), ['týdenní' => 'weekly', 'měsíční' => 'monthly']);
check('Digest: sekci Routery má jen týdenní', array_map(fn (array $d): array => [in_array(2, array_column($d['routers'], 'id')), $d['routers_told'] !== []], $dg_both),
    ['týdenní' => [true, true], 'měsíční' => [false, false]]);
check('Digest: co je kritické, vědí oba', array_map(fn (array $d): array => array_column($d['router_critical'], 'key'), $dg_both),
    array_fill_keys(['týdenní', 'měsíční'], array_column($dg3['critical'], 'key')));

// 7. And the same thing as HTML: the preview renders with the very
//    template the e-mail uses, so this is the only place where a fatal in
//    the section or a missing dictionary key would show up.
if (isset($cookie_jar)) {
    // site_url as the old label asked for it - the URL of the status page.
    // The link is built from its origin, so it cannot lose /status.
    $pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('site_url', 'https://bloodkings.eu/status') ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
    // A new server of the week the e-mail is of, so its link is in it too.
    $dg_first = (int)$pdo->query("SELECT UNIX_TIMESTAMP(MIN(created_at)) FROM monitors WHERE archived_at IS NULL AND type NOT IN ('node', 'probe')")->fetchColumn();
    $pdo->prepare("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at)
                VALUES (1, 'Nový server digestu', 'web', 'monitor_added', 'test', FROM_UNIXTIME(?))")->execute([bk_digest_span('weekly', $dg_first, time())['to'] - 1]);
    $ch = curl_init($base . '/api.php?action=digest_preview&period=weekly');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $cookie_jar,
        CURLOPT_COOKIEFILE => $cookie_jar, CURLOPT_TIMEOUT => 30]);
    $dg_html = (string)curl_exec($ch);
    $pdo->exec("DELETE FROM settings WHERE key_name = 'site_url'");
    $pdo->exec("DELETE FROM monitor_events WHERE monitor_name = 'Nový server digestu'");
    check_true('Digest: e-mail má sekci Routery', str_contains($dg_html, 'Routery'));
    // The pages are in /app (D1). The legacy index.php?expand=N goes away.
    check_true('Digest: a v ní jméno routeru i s odkazem na jeho stránku v /app',
        str_contains($dg_html, 'Router bez metrik')
        && str_contains($dg_html, 'href="https://bloodkings.eu/app/infrastructure/2"'));
    check_true('Digest: nový server odkazuje na svou stránku v /app',
        str_contains($dg_html, 'Nový server digestu') && str_contains($dg_html, 'href="https://bloodkings.eu/app/infrastructure/1"'));
    check_false('Digest: žádný odkaz nevede na starou index.php', str_contains($dg_html, 'index.php'));
    check_true('Digest: položka je vidět i s tím, co se naměřilo a co s tím',
        str_contains($dg_html, 'Plný oddíl') && str_contains($dg_html, 'Uvolněte místo'));
    check_true('Digest: fakta o disku jsou v e-mailu, ne poplach',
        str_contains($dg_html, 'vadné bloky za běhu: 3'));
    check_false('Digest: e-mail neobsahuje SSID', str_contains($dg_html, 'Domov'));
}
$pdo->prepare("UPDATE monitors SET hdd_threshold = ? WHERE id = 2")->execute([$dg_thr]);
$pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = 2")->execute();

// --- The SLA and digest fixtures just after midnight, on a pinned clock -------
//
// Quality Gate run 36354545459 started at 22:14 UTC on a Sunday, which is
// 00:14 on Monday in Prague, the application's zone. Two checks failed that
// pass the rest of the day: their fixtures reach 30 minutes back, and that was
// yesterday and last ISO week. Here that case does not wait for CI to hit it.
// The same fixtures and production functions run at fixed instants, with PHP's
// clock pinned by bk_test_load_pinned() and MySQL's by SET timestamp. They run
// on a scratch database, because the rollup writes every monitor it finds.
$clk_ns = bk_test_load_pinned($root . '/functions.php', ['bk_rollup_daily_uptime_time', 'bk_uptime_day_windows']);
$clk_rollup = $clk_ns . 'bk_rollup_daily_uptime_time';
$clk_windows = $clk_ns . 'bk_uptime_day_windows';
$clk_date = $clk_ns . 'date';
$clk_db = $db_name . '_clock';
$clk_tables = ['monitors', 'monitor_logs', 'uptime_daily', 'router_rec_state'];
$pdo->exec("DROP DATABASE IF EXISTS `{$clk_db}`");
$pdo->exec("CREATE DATABASE `{$clk_db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    foreach ($clk_tables as $clk_table) {
        $pdo->exec("CREATE TABLE `{$clk_db}`.`{$clk_table}` LIKE `{$db_name}`.`{$clk_table}`");
    }
    $clk = new PDO("mysql:host={$db_host};port={$db_port};dbname={$clk_db};charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $clk_seen = fn (): int => (int)$clk->query("SELECT UNIX_TIMESTAMP(last_seen) FROM router_rec_state")->fetchColumn();
    // The state the digest reads before it saves, as the suite builds it above.
    $clk_state = function () use ($clk): array {
        $out = [];
        foreach ($clk->query("SELECT rec_key, active, severity, first_digest_week, UNIX_TIMESTAMP(last_seen) AS seen FROM router_rec_state")->fetchAll() as $r) {
            $out[$r['rec_key']] = ['active' => (int)$r['active'], 'severity' => $r['severity'],
                'first_digest_week' => $r['first_digest_week'], 'last_seen' => date('Y-m-d H:i:s', (int)$r['seen'])];
        }
        return $out;
    };
    $clk_item = ['id' => 'disk_temp_warm', 'key' => 'disk_temp_warm:d:a', 'severity' => 'warning'];
    foreach ([
        // The failed run: a new day and a new ISO week in Prague, still Sunday in UTC.
        ['Po 00:15 v Praze = Ne 22:15 UTC', '2026-09-28 00:15:00', '2026-09-27 22:15:00', true],
        // An ordinary midnight: a new day in the same week.
        ['Út 00:15, jen nový den', '2026-09-29 00:15:00', '2026-09-28 22:15:00', false],
    ] as [$clk_label, $clk_at, $clk_utc, $clk_new_week]) {
        $clk_now = (int)strtotime($clk_at);
        $GLOBALS['bk_test_now'] = $clk_now;
        foreach ($clk_tables as $clk_table) {
            $clk->exec("DELETE FROM `{$clk_table}`");
        }
        // The offset AT the pinned instant, not today's: a run in winter would
        // read this summer instant an hour off.
        $clk->prepare('SET time_zone = ?')->execute([date('P', $clk_now)]);
        $clk->exec('SET timestamp = ' . $clk_now);
        $clk_sql = $clk->query('SELECT NOW() AS now, UTC_TIMESTAMP() AS utc')->fetch();
        check("{$clk_label}: PHP i MySQL stojí na připnutém čase",
            [$clk_date('Y-m-d H:i:s'), $clk_sql['now'], gmdate('Y-m-d H:i:s', $clk_now), $clk_sql['utc']],
            [$clk_at, $clk_at, $clk_utc, $clk_utc]);

        // Section 4: the seed, cron's rollup, the 7-day window. The 'down'
        // row stands for 150 s (2.5 one-minute intervals) and the up rows for
        // 540 s. Two days, because the outage is yesterday's.
        $clk->exec("INSERT INTO monitors (id, name, type, target, port, status, category)
                    VALUES (1, 'Testovací web', 'web', 'https://example.com', 443, 'up', 'Weby')");
        bk_test_seed_sla_logs($clk, 1);
        check("{$clk_label}: výpadek ze seedu je ještě včerejší",
            (int)$clk->query("SELECT COUNT(*) FROM monitor_logs WHERE status = 'down' AND checked_at < CURDATE()")->fetchColumn(), 1);
        $clk_rollup($clk, 2);
        $clk_w = $clk_windows($clk, [1], [7])[1][7] ?? [];
        check("{$clk_label}: SLA 7 dní drží včerejší výpadek",
            [$clk_w['down'] ?? null, $clk_w['up'] ?? null, $clk_w['days'] ?? null], [150, 540, 2]);
        check_true("{$clk_label}: a vyjde jako v sekci 4 (dostal " . json_encode($clk_w['pct'] ?? null) . ')',
            is_numeric($clk_w['pct'] ?? null) && $clk_w['pct'] > 75 && $clk_w['pct'] < 85);

        // The digest: a retry in the build's week leaves the row alone.
        $clk_week = $clk_date('o-\WW');
        bk_router_rec_state_save($clk, 2, [$clk_item], $clk_week, [], []);
        $clk->prepare("UPDATE router_rec_state SET last_seen = ?")->execute([bk_test_back_in_week($clk_week, $clk_now, 1800)]);
        $clk_before = $clk_seen();
        bk_router_rec_state_save($clk, 2, [$clk_item], $clk_week, [], $clk_state());
        check("{$clk_label}: digest - opakované sestavení ve stejném týdnu nic nepřepíše", $clk_seen(), $clk_before);
        // A row last seen 30 minutes ago is re-stamped exactly when that was
        // last week, which is why the fixture stays in the build's week.
        $clk->prepare("UPDATE router_rec_state SET last_seen = ?")->execute([date('Y-m-d H:i:s', $clk_now - 1800)]);
        bk_router_rec_state_save($clk, 2, [$clk_item], $clk_week, [], $clk_state());
        check("{$clk_label}: řádek z minulého týdne se přepíše, z tohoto ne", $clk_seen() === $clk_now, $clk_new_week);
    }
} finally {
    // The closures hold the connection too. All of it goes before the drop.
    unset($GLOBALS['bk_test_now'], $clk, $clk_seen, $clk_state);
    $pdo->exec("DROP DATABASE IF EXISTS `{$clk_db}`");
}


// --- The raw-minute scans of X13 read vps_metrics.checked_at ------------------
//
// Both scans once filtered on `created_at`, a column vps_metrics does not
// have: a router whose loaded month held a saturated core failed the whole
// page (500) and the digest with it. The conntrack scan looked for its peak
// under the column name, which metrics_daily never uses (`conntrack`), so it
// never ran at all and its rule could not fire.
$x13_days = bk_router_rec_window(date('Y-m-d'))['days'];
$x13_day = $x13_days[3];
$pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key IN ('cpu_core_max', 'conntrack')")->execute();
$x13_daily = $pdo->prepare("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples) VALUES (2, ?, ?, 1, 20, ?, 1440)");
$x13_daily->execute([$x13_day, 'cpu_core_max', 99]);
$x13_daily->execute([$x13_day, 'conntrack', 95]);
$x13_before = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM vps_metrics")->fetchColumn();
$x13_min = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, cpu_core_max, cpu_core_max_softirq, wan_rx_mbps, wan_tx_mbps, conntrack_pct, conntrack_drops, checked_at) VALUES (2, ?, ?, ?, ?, ?, ?, ?)");
foreach (['12:00:00', '12:01:00', '12:02:00'] as $x13_t) {
    $x13_min->execute([99.0, 90.0, 400.0, 20.0, null, null, "{$x13_day} {$x13_t}"]);
}
// Under the bar (softirq 50 %): the same minute shape, not counted.
$x13_min->execute([99.0, 50.0, 400.0, 20.0, null, null, "{$x13_day} 12:03:00"]);
$x13_min->execute([null, null, null, null, 95.0, 4, "{$x13_day} 13:00:00"]);
$x13_min->execute([null, null, null, null, 96.0, 3, "{$x13_day} 13:01:00"]);
$x13_in = bk_router_rec_inputs_batch($pdo, [2], date('Y-m-d'))[2] ?? [];
check('X13: minuty se saturovaným jádrem se spočítají podle checked_at', $x13_in['forwarding_minutes'] ?? null, 3);
check('X13: den s plnou tabulkou spojení nese zahozená spojení i špičku',
    $x13_in['conntrack_days'][$x13_day] ?? null, ['drops' => 7.0, 'pct' => 96.0]);
if ($logged_in) {
    [$x13_code] = api_get_auth($base, 'action=router_recommendations&monitor_id=2', $cookie_jar);
    check('X13: doporučení routeru se špičkou v měsíci odpoví 200, ne 500', $x13_code, 200);
}
$pdo->prepare("DELETE FROM vps_metrics WHERE monitor_id = 2 AND id > ?")->execute([$x13_before]);
$pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key IN ('cpu_core_max', 'conntrack')")->execute();


// --- The digest's week figures read only W ------------------------------------
//
// The facts line prints each radio's noise and airtime "this week". The batch
// loads thirty days, so a reading from twenty days ago must not move them.
$wk_days = bk_router_rec_window(date('Y-m-d'))['days'];
$wk_old = date('Y-m-d', (int)strtotime(date('Y-m-d') . ' -20 days'));
$wk_keep = (string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn();
$wk_details = json_decode($wk_keep, true) ?: [];
$wk_details['wifi_radios'] = [['radio' => 'phy0-ap0', 'mode' => 'ap', 'band' => '5GHz', 'channel' => 36]];
$wk_details['storage_disks'] = [['name' => 'sda', 'smart' => ['state' => 'stuck', 'passed' => true, 'exit_bits' => 0x10]]];
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($wk_details)]);
$pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key IN ('wifi_noise_5g', 'wifi_busy_5g')")->execute();
$wk_ins = $pdo->prepare("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples) VALUES (2, ?, ?, ?, ?, ?, 1440)");
$wk_ins->execute([$wk_days[2], 'wifi_noise_5g', -92, -92, -92]);
$wk_ins->execute([$wk_old, 'wifi_noise_5g', -60, -60, -60]);
$wk_ins->execute([$wk_days[2], 'wifi_busy_5g', 10, 10, 10]);
$wk_ins->execute([$wk_old, 'wifi_busy_5g', 90, 90, 90]);
$wk_facts = bk_digest_router_facts($pdo, [['id' => 2, 'applicable' => true]])[0]['facts'] ?? [];
$wk_radio = $wk_facts['radios'][0] ?? [];
check('Digest: disk, který selhával a přestal odpovídat, je v reportu dál jako vadný',
    [$wk_facts['disks'][0]['smart_state'] ?? null, $wk_facts['disks'][0]['smart_fails'] ?? null], ['stuck', true]);
check('Digest: šum a vytížení kanálu za týden jsou jen ze sedmi dní',
    [$wk_radio['noise_week'] ?? null, $wk_radio['busy_week'] ?? null], [-92.0, 10.0]);
$pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key IN ('wifi_noise_5g', 'wifi_busy_5g')")->execute();
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([$wk_keep]);


// --- The WAN port finding over the wire: measured cause and speed-test minutes --
//
// A router of its own (id 9500), so the seeded days cannot collide with what
// the blocks above left on monitor 2. The daily rows say what the week held.
// The raw minutes carry the speed-test flag (1 / 0 / NULL) the finding counts.
if ($logged_in) {
    $wp_id = 9500;
    $wp_win = bk_router_rec_window(date('Y-m-d'));
    $wp_days = $wp_win['days'];
    $wp_before = $wp_win['days30'][22];
    $pdo->prepare("DELETE FROM monitors WHERE id = ?")->execute([$wp_id]);
    $pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = ?")->execute([$wp_id]);
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, last_details) VALUES (?, 'WAN port router', 'openwrt', '10.9.5.1', 'up', 'Síť', ?)")
        ->execute([$wp_id, json_encode(['agent_version' => '0.1.13', 'agent_last_seen' => time(), 'wan_up' => true,
            'wan_link_dev' => 'eth2', 'wan_path' => ['sfp_phy_hwmon' => true, 'sfp_temp_mc' => 49000, 'sfp_temp_max_mc' => 70000]])]);
    $wp_daily = $pdo->prepare("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples) VALUES (?, ?, ?, 0, ?, ?, ?)");
    foreach ($wp_days as $wp_day) {
        $wp_daily->execute([$wp_id, $wp_day, 'cpu', 10, 20, 1440]);
    }
    foreach (array_slice($wp_days, 0, 3) as $wp_day) {
        $wp_daily->execute([$wp_id, $wp_day, 'wan_errors', 40 / 1440, 40, 1440]);
    }
    $wp_split = ['wan_crc_errors', 'wan_mac_rx_errors', 'wan_rx_overrun', 'wan_rx_discard', 'wan_refill_errors', 'wan_oversize'];
    foreach (array_merge([$wp_before], $wp_days) as $wp_day) {
        foreach ($wp_split as $wp_key) {
            $wp_total = ($wp_day === $wp_days[0] && $wp_key === 'wan_crc_errors') ? 30 : 0;
            $wp_daily->execute([$wp_id, $wp_day, $wp_key, $wp_total / 24, $wp_total, 24]);
        }
    }
    $wp_min = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, wan_errors, speedtest_active, checked_at) VALUES (?, ?, ?, ?)");
    $wp_min->execute([$wp_id, 20, 1, "{$wp_days[0]} 03:10:00"]);
    $wp_min->execute([$wp_id, 5, 0, "{$wp_days[1]} 12:00:00"]);
    $wp_min->execute([$wp_id, 7, null, "{$wp_days[2]} 12:00:00"]);
    $wp_min->execute([$wp_id, 0, 1, "{$wp_days[2]} 12:01:00"]);
    $wp_of = function () use ($base, $cookie_jar, $wp_id): ?array {
        [, $res] = api_get_auth($base, 'action=router_recommendations&lang=en&monitor_id=' . $wp_id, $cookie_jar);
        foreach ($res['items'] ?? [] as $item) {
            if (($item['id'] ?? '') === 'wan_port_errors') {
                return $item;
            }
        }
        return null;
    };
    $wp_item = $wp_of();
    check('port WAN: CRC nad prahem přijde pod klíčem závady linky, s počty z minut',
        [$wp_item['key'] ?? null, $wp_item['severity'] ?? null, $wp_item['params']['cause'] ?? null,
            $wp_item['params']['st_errors'] ?? null, $wp_item['params']['st_during'] ?? null, $wp_item['params']['st_unknown'] ?? null,
            $wp_item['params']['module'] ?? null, is_array($wp_item) && array_key_exists('command', $wp_item) ? $wp_item['command'] : 'chybí'],
        ['wan_port_errors:line', 'warning', 'physical', 32, 20, 7, 'copper', null]);
    check_true('port WAN: text jmenuje metalický modul a netvrdí optiku',
        str_contains((string)($wp_item['action'] ?? ''), 'copper (RJ45)') && !str_contains((string)($wp_item['action'] ?? ''), 'fibre')
        && str_contains((string)($wp_item['measured'] ?? ''), 'Of the 32 errors counted minute by minute, 20 fell in minutes with a speed test'));
    // Without the split the cause is unknown, and the command is the answer.
    $pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = ? AND metric_key LIKE 'wan\\_%' AND metric_key <> 'wan_errors'")->execute([$wp_id]);
    $wp_item = $wp_of();
    check('port WAN: bez vlastních počítadel neznámá příčina, varování a příkaz, který ji zjistí',
        [$wp_item['key'] ?? null, $wp_item['severity'] ?? null, $wp_item['params']['cause'] ?? null, $wp_item['command'] ?? null],
        ['wan_port_errors', 'warning', 'unknown', "ethtool -S eth2 | grep -E 'bad_crc_event|mac_receive_error|oversize_received|rx_overrun|rx_discard|refill_errors'"]);
    $pdo->prepare("DELETE FROM metrics_daily WHERE monitor_id = ?")->execute([$wp_id]);
    $pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = ?")->execute([$wp_id]);
    $pdo->prepare("DELETE FROM monitors WHERE id = ?")->execute([$wp_id]);
    check('port WAN: testovací router po sobě uklidí',
        (int)$pdo->query("SELECT COUNT(*) FROM vps_metrics WHERE monitor_id = {$wp_id}")->fetchColumn(), 0);
}


// --- Received packets per interface: the ring share and the per-million rate ----
//
// One query answers both: the ring branch divides by the router's packets over
// every interface, the error rate by the WAN port's own. A day's sum must stay
// what it was before the rows were kept per interface.
$rp_id = 9501;
$rp_days = bk_router_rec_window(date('Y-m-d'))['days'];
$pdo->prepare("DELETE FROM monitors WHERE id = ?")->execute([$rp_id]);
$pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, last_details) VALUES (?, 'Packets router', 'openwrt', '10.9.5.2', 'up', 'Síť', '{}')")
    ->execute([$rp_id]);
$rp_ins = $pdo->prepare("INSERT INTO monitor_interface_traffic (monitor_id, iface, date, rx_bytes_total, tx_bytes_total, rx_packets_total, tx_packets_total) VALUES (?, ?, ?, 0, 0, ?, 0)");
$rp_ins->execute([$rp_id, 'eth2', $rp_days[0], 1000]);
$rp_ins->execute([$rp_id, 'br-lan', $rp_days[0], 500]);
$rp_ins->execute([$rp_id, 'br-lan', $rp_days[1], 70]);
// The alert goes by the limit of the preset, the recommendation knew only the router's own.
$pdo->exec("INSERT INTO metric_presets (id, name, service_type, metrics, hdd_threshold) VALUES (9501, 'Router s malým diskem', 'openwrt', '[]', 80)");
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = ?")->execute([json_encode(['agent_last_seen' => time(), 'agent_version' => '0.1.7',
    'filesystems' => [['mount' => '/srv', 'fstype' => 'ext4', 'total_kb' => 2097152, 'used_pct' => 85.0, 'avail_kb' => 300000]]]), $rp_id]);
$rp_full = function () use ($pdo, $base, $cookie_jar, $rp_id): array {
    $about = fn (array $items, string $key): bool => array_filter($items, fn (array $i): bool => str_starts_with((string)($i[$key] ?? ''), 'fs_nearly_full')) !== [];
    $digest = array_values(array_filter(bk_digest_routers($pdo)['routers'], fn (array $r): bool => (int)$r['id'] === $rp_id))[0] ?? [];
    return [$about(api_get_auth($base, 'action=router_recommendations&monitor_id=' . $rp_id, $cookie_jar)[1]['items'] ?? [], 'key'),
        $about(array_filter(api_get_auth($base, 'action=findings&monitor_id=' . $rp_id, $cookie_jar)[1]['findings'] ?? [], fn (array $f): bool => $f['source'] === 'router'), 'kind'),
        str_contains((string)json_encode($digest), 'fs_nearly_full')];
};
check('plný disk routeru: bez předvolby platí jeho limit 90 % (stránka, nálezy, e-mail)', $rp_full(), [false, false, false]);
$pdo->exec("UPDATE monitors SET preset_id = 9501 WHERE id = {$rp_id}");
check('s předvolbou její, 80 %, jako u upozornění', $rp_full(), [true, true, true]);
$rp_told = fn (): bool => array_filter(api_get_auth($base, 'action=findings&limit=500', $cookie_jar)[1]['findings'] ?? [],
    fn (array $f): bool => $f['source'] === 'router' && $f['monitorId'] === $rp_id) !== [];
$rp_on = $rp_told();
$pdo->exec("UPDATE monitors SET status = 'paused' WHERE id = {$rp_id}");
check('v seznamu celé flotily to stojí, dokud router není pozastavený', [$rp_on, $rp_told()], [true, false]);
$pdo->exec("UPDATE monitors SET preset_id = NULL, last_details = '{}' WHERE id = {$rp_id}");
$pdo->exec('DELETE FROM metric_presets WHERE id = 9501');
$rp_in = bk_router_rec_inputs_batch($pdo, [$rp_id], date('Y-m-d'))[$rp_id] ?? [];
$rp_rx = $rp_in['rx_packets'] ?? [];
ksort($rp_rx);
$rp_ifaces = array_keys($rp_in['rx_packets_iface'] ?? []);
sort($rp_ifaces);
check('pakety: součet dne přes rozhraní zůstane, port WAN má své vlastní dny',
    [$rp_rx, $rp_in['rx_packets_iface']['eth2'] ?? null, $rp_ifaces],
    [[$rp_days[0] => 1500.0, $rp_days[1] => 70.0], [$rp_days[0] => 1000.0], ['br-lan', 'eth2']]);
$pdo->prepare("DELETE FROM monitors WHERE id = ?")->execute([$rp_id]);


// --- The five router endpoints (CORE 3.9, WAN 3.6, CORE 6.3 tests 7-9) -------
//
// They are read-only except the mute, and the mute is the only place where a
// client could otherwise decide how loud a finding has to get before it is
// heard again. That is what most of this block is about.
if ($logged_in) {
    $ra_id = 2;                                     // the suite's OpenWrt monitor
    $ra_web = 1;                                    // a web monitor: not a router
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = ?")->execute([
        json_encode(['agent_version' => '0.1.7', 'agent_last_seen' => time(), 'wan_up' => true,
            'agent_tools' => ['iw' => false, 'smartctl' => true],
            'filesystems' => [['mount' => '/srv', 'fstype' => 'ext4', 'total_kb' => 2097152,
                'used_pct' => 96.0, 'avail_kb' => 60000]]], JSON_UNESCAPED_UNICODE), $ra_id]);
    $pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = ?")->execute([$ra_id]);

    [$ra_code, $ra] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id, $cookie_jar);
    check('doporučení routeru: 200 a tvar odpovědi', [$ra_code, is_array($ra['items'] ?? null),
        is_array($ra['muted'] ?? null), $ra['monitorId'] ?? null, $ra['canMute'] ?? null],
        [200, true, true, $ra_id, true]);
    check_true('doporučení routeru: plný oddíl se opravdu najde',
        in_array('fs_nearly_full', array_map(fn (array $i): string => (string)$i['id'], $ra['items']), true));
    check_true('doporučení routeru: chybějící balíček je v missingPackages i mezi položkami',
        in_array('iw', $ra['missingPackages'] ?? [], true)
        && in_array('pkg_iw', array_map(fn (array $i): string => (string)$i['id'], $ra['items']), true));
    check('doporučení routeru: GET nezapíše žádný stav',
        (int)$pdo->query("SELECT COUNT(*) FROM router_rec_state WHERE monitor_id = " . (int)$ra_id)->fetchColumn(), 0);

    [$ra_code, $ra_web_res] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_web, $cookie_jar);
    check('doporučení routeru: web monitor není router',
        [$ra_code, $ra_web_res['applicable'] ?? null, $ra_web_res['reason'] ?? null], [200, false, 'not_router']);
    [$ra_code] = api_get($base, 'action=router_recommendations&monitor_id=' . $ra_id);
    check('doporučení routeru: bez přihlášení 401', $ra_code, 401);

    // The English answer must not leak Czech: the texts are rendered per call.
    [, $ra_en] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id . '&lang=en', $cookie_jar);
    $ra_en_text = '';
    foreach ($ra_en['items'] ?? [] as $ra_item) {
        $ra_en_text .= (string)($ra_item['title'] ?? '') . (string)($ra_item['measured'] ?? '')
            . (string)($ra_item['action'] ?? '');
    }
    check_true('doporučení routeru: anglická odpověď nemá českou diakritiku',
        $ra_en_text !== '' && preg_match('/[ěščřžýáíéůúňťď]/u', $ra_en_text) === 0);

    // A Wi-Fi item over the wire (CORE 3.7). The item is stored language-
    // neutral and rendered per request, so the SAME key must come back as
    // „2,4 GHz" in Czech and "2.4 GHz" in English - and its key must survive
    // the interface being renamed, which is what a mute is stored under.
    $ra_wifi_details = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = " . (int)$ra_id)->fetchColumn(), true);
    $ra_radio = ['radio' => 'phy3-ap0', 'phy' => 'phy3', 'ssid' => 'Domov', 'mode' => 'ap',
        'band' => '2.4GHz', 'frequency_mhz' => 2432, 'channel' => 5, 'htmode' => 'HT20',
        'htmodes_supported' => ['HT20', 'HT40'], 'encryption' => 'wpa2',
        'encryption_enterprise' => false, 'phy_has_6ghz' => false, 'clients' => 2];
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = ?")->execute([
        json_encode(array_merge($ra_wifi_details, ['wifi_radios' => [$ra_radio]]), JSON_UNESCAPED_UNICODE), $ra_id]);
    $ra_wifi_of = function (array $res): ?array {
        foreach ($res['items'] ?? [] as $item) {
            if ((string)($item['id'] ?? '') === 'wifi_wpa2_only') {
                return $item;
            }
        }
        return null;
    };
    // `lang=en` above stuck to the session (lang.php:11-21), so the Czech
    // call has to say `lang=cs` - exactly what the app's language switch does.
    [, $ra_w_cs] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id . '&lang=cs', $cookie_jar);
    [, $ra_w_en] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id . '&lang=en', $cookie_jar);
    $ra_item_cs = $ra_wifi_of($ra_w_cs);
    $ra_item_en = $ra_wifi_of($ra_w_en);
    check('doporučení Wi-Fi: pásmo se vykreslí v jazyce požadavku, klíč je jeden',
        [(string)($ra_item_cs['title'] ?? ''), (string)($ra_item_en['title'] ?? ''),
            (string)($ra_item_cs['key'] ?? '') === (string)($ra_item_en['key'] ?? '')],
        ['Jen WPA2 na 2,4 GHz, kanál 5', 'WPA2 only on 2.4 GHz, channel 5', true]);
    check_true('doporučení Wi-Fi: měření nese naměřenou hodnotu, ne holý pokyn',
        str_contains((string)($ra_item_cs['measured'] ?? ''), '2,4 GHz, kanál 5'));
    // The key is keyed on band + SSID, never on the interface name.
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = ?")->execute([
        json_encode(array_merge($ra_wifi_details, ['wifi_radios' => [array_merge($ra_radio, ['radio' => 'phy1-ap0', 'phy' => 'phy1'])]]), JSON_UNESCAPED_UNICODE), $ra_id]);
    [, $ra_w_renamed] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id . '&lang=cs', $cookie_jar);
    check('doporučení Wi-Fi: přejmenované rozhraní klíč nezmění',
        (string)($ra_wifi_of($ra_w_renamed)['key'] ?? ''), (string)($ra_item_cs['key'] ?? ''));
    // And the mute accepts that key, which is what V5 needs.
    [$ra_wm_code, $ra_wm] = api_post($base, 'action=router_recommendation_mute',
        ['monitor_id' => $ra_id, 'key' => (string)($ra_item_cs['key'] ?? ''), 'muted' => true,
            'reason' => 'stará tiskárna WPA3 neumí'], $cookie_jar);
    check('doporučení Wi-Fi: klíč rádia lze ztlumit', [$ra_wm_code, $ra_wm['ok'] ?? null], [200, true]);
    [, $ra_w_muted] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id, $cookie_jar);
    check('doporučení Wi-Fi: ztlumená položka je mezi ztlumenými, ne v seznamu',
        [$ra_wifi_of($ra_w_muted) === null,
            in_array('wifi_wpa2_only', array_map(fn (array $i): string => (string)$i['id'], $ra_w_muted['muted'] ?? []), true)],
        [true, true]);
    $pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = ?")->execute([$ra_id]);
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = ?")->execute([
        json_encode($ra_wifi_details, JSON_UNESCAPED_UNICODE), $ra_id]);

    // The mute. GET is refused, a missing token is refused, a non-admin is
    // refused, an unknown rule id is refused - and only then does it work.
    [$ra_code] = api_get_auth($base, 'action=router_recommendation_mute&monitor_id=' . $ra_id, $cookie_jar);
    check('ztlumení: GET je 405', $ra_code, 405);
    [$ra_code] = api_post($base, 'action=router_recommendation_mute',
        ['monitor_id' => $ra_id, 'key' => 'fs_nearly_full:m:x', 'muted' => true], $cookie_jar, '');
    check('ztlumení: bez CSRF tokenu 403', $ra_code, 403);
    [$ra_code] = api_post($base, 'action=router_recommendation_mute',
        ['monitor_id' => $ra_id, 'key' => 'nesmysl', 'muted' => true], $cookie_jar);
    check('ztlumení: neznámé id pravidla je 400', $ra_code, 400);

    $ra_key = (string)($ra['items'][0]['key'] ?? '');
    $ra_audit_before = (int)$pdo->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
    [$ra_code, $ra_mute] = api_post($base, 'action=router_recommendation_mute',
        ['monitor_id' => $ra_id, 'key' => $ra_key, 'muted' => true, 'reason' => 'Vím o tom'], $cookie_jar);
    check('ztlumení: uloží se', [$ra_code, $ra_mute['ok'] ?? null, $ra_mute['muted'] ?? null], [200, true, true]);
    check_true('ztlumení: vznikne řádek v auditu',
        (int)$pdo->query("SELECT COUNT(*) FROM audit_log")->fetchColumn() > $ra_audit_before);
    [, $ra_after] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id, $cookie_jar);
    $ra_muted_keys = array_map(fn (array $i): string => (string)$i['key'], $ra_after['muted'] ?? []);
    check_true('ztlumení: položka se přesune do muted i s důvodem',
        in_array($ra_key, $ra_muted_keys, true)
        && !in_array($ra_key, array_map(fn (array $i): string => (string)$i['key'], $ra_after['items']), true)
        && ($ra_after['muted'][0]['mute']['reason'] ?? null) === 'Vím o tom'
        && ($ra_after['muted'][0]['mute']['by'] ?? '') !== ''
        && ($ra_after['muted'][0]['mute']['at'] ?? null) !== null);
    [$ra_code] = api_post($base, 'action=router_recommendation_mute',
        ['monitor_id' => $ra_id, 'key' => $ra_key, 'muted' => false], $cookie_jar);
    [, $ra_back] = api_get_auth($base, 'action=router_recommendations&monitor_id=' . $ra_id, $cookie_jar);
    check('ztlumení: zrušení vrátí položku mezi items',
        [$ra_code, in_array($ra_key, array_map(fn (array $i): string => (string)$i['key'], $ra_back['items']), true)],
        [200, true]);

    // storage_history: shape, nulls kept, days clamped.
    [$ra_code, $ra_hist] = api_get_auth($base, 'action=storage_history&monitor_id=' . $ra_id . '&days=99999', $cookie_jar);
    check('historie disků: 200, tvar a ořezaný počet dní',
        [$ra_code, $ra_hist['monitorId'] ?? null, $ra_hist['days'] ?? null, is_array($ra_hist['disks'] ?? null)],
        [200, $ra_id, 400, true]);

    // wan_bottleneck + wan_settings_save.
    [$ra_code, $ra_wan] = api_get_auth($base, 'action=wan_bottleneck&monitor_id=' . $ra_id, $cookie_jar);
    check('rozbor WAN: 200 a oba směry mají verdikt',
        [$ra_code, $ra_wan['verdict']['dl']['class'] ?? null, $ra_wan['verdict']['ul']['reason'] ?? null],
        [200, 'inconclusive', 'not_enough_tests']);
    [$ra_code] = api_get($base, 'action=wan_bottleneck&monitor_id=' . $ra_id);
    check('rozbor WAN: bez přihlášení 401', $ra_code, 401);
    [$ra_code] = api_post($base, 'action=wan_settings_save',
        ['monitor_id' => $ra_id, 'plan_down_mbit' => 2000, 'plan_up_mbit' => 1000], $cookie_jar, '');
    check('tarif WAN: bez CSRF tokenu 403', $ra_code, 403);
    [$ra_code] = api_post($base, 'action=wan_settings_save',
        ['monitor_id' => $ra_id, 'plan_down_mbit' => 0], $cookie_jar);
    check('tarif WAN: hodnota mimo rozsah je 400, ne oříznutí', $ra_code, 400);
    [$ra_code, $ra_save] = api_post($base, 'action=wan_settings_save',
        ['monitor_id' => $ra_id, 'plan_down_mbit' => 2000, 'plan_up_mbit' => 1000, 'plan_ok_pct' => 60], $cookie_jar);
    check('tarif WAN: uloží se a vrátí se zpátky',
        [$ra_code, $ra_save['plan']['downMbit'] ?? null, $ra_save['plan']['okPct'] ?? null], [200, 2000, 60]);
    check('tarif WAN: chybějící probe_enabled nechá souhlas být',
        (int)$pdo->query("SELECT wan_probe_enabled FROM monitors WHERE id = " . (int)$ra_id)->fetchColumn(), 0);
    [$ra_code, $ra_clear] = api_post($base, 'action=wan_settings_save',
        ['monitor_id' => $ra_id, 'plan_down_mbit' => null, 'plan_up_mbit' => null, 'plan_ok_pct' => null], $cookie_jar);
    // `?? ` would read a real null as "missing", and the difference between
    // "no plan" and "a plan of zero" is the whole point of WAN 3.0.
    check('tarif WAN: prázdná hodnota tarif smaže, nenastaví nulu',
        [$ra_code, array_key_exists('downMbit', $ra_clear['plan'] ?? []), $ra_clear['plan']['downMbit']],
        [200, true, null]);
    $pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = ?")->execute([$ra_id]);
}

// --- What the digest costs at 120 routers (X13) -------------------------------
//
// The build runs on every cron minute from 08:00 to 12:00 until a send
// succeeds, on shared hosting. The bound is therefore a number and not a
// hope: at most 7 queries per chunk of 50 routers, and a router without a
// spike costs nothing extra. Measured with the server's own SELECT counter,
// so a rule that starts querying per router shows up here and not in
// production.
$selects = function () use ($pdo): int {
    $row = $pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_ASSOC);
    return (int)($row['Value'] ?? 0);
};
$cost_ins = $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, last_details) VALUES (?, ?, 'openwrt', '10.9.0.1', 'up', 'Síť', ?)");
$cost_details = json_encode(['agent_version' => '0.1.7', 'agent_last_seen' => time(),
    'filesystems' => [['mount' => '/srv', 'fstype' => 'ext4', 'total_kb' => 1048576, 'used_pct' => 19.0, 'avail_kb' => 800000]]]);
for ($i = 0; $i < 120; $i++) {
    $cost_ins->execute([9000 + $i, 'Cost router ' . $i, $cost_details]);
}
// The counter also sees the two SHOW statements themselves. They are not
// SELECTs, so nothing has to be subtracted.
$cost_before = $selects();
$cost_data = bk_digest_routers($pdo);
$cost_used = $selects() - $cost_before;
check_true('Cena digestu: 120 routerů se sestaví ve třech dávkách', count($cost_data['routers']) === 10 && $cost_data['more'] >= 110);
// 1 list + 3 chunks x at most 7 (X13) + the second fetch of facts, which
// is one more batch of at most 7 plus its own details query. The bound is
// per CHUNK, so it does not move when a router is added. A chunk that
// holds speed tests adds two outage queries. These routers have none.
check_true('Cena digestu: nejvýše 7 dotazů na dávku po 50 routerech (' . $cost_used . ' celkem)', $cost_used <= 1 + 4 * 7 + 1);
check_true('Cena digestu: routery bez špiček žádný dotaz navíc', $cost_used < 120);
$pdo->exec("DELETE FROM monitors WHERE id >= 9000 AND id < 9120");
check('Cena digestu: testovací routery po sobě uklidí',
    (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE id >= 9000 AND id < 9120")->fetchColumn(), 0);

// --- Retention of the router tables (X7) -------------------------------------
//
// Disk history, recommendation state and speed tests are the three tables of
// this release that nothing else ever deletes from. The boundaries are tested
// against a real database because every one of them is a day apart from a
// deletion that cannot be undone, and because the mute exception ("a muted
// item is never pruned") only exists in the WHERE clause.
$pr_count = fn (string $sql): int => (int)$pdo->query($sql)->fetchColumn();
$pr_disks = "SELECT COUNT(*) FROM storage_disks WHERE monitor_id = 2";
$pr_days = "SELECT COUNT(*) FROM storage_disk_daily d JOIN storage_disks s ON s.id = d.disk_id WHERE s.monitor_id = 2";
$pr_state = "SELECT COUNT(*) FROM router_rec_state WHERE monitor_id = 2";
$pr_speed = "SELECT COUNT(*) FROM speedtest_results WHERE monitor_id = 2";

// A disk seen yesterday with one daily row just inside the window and one just
// outside it, and a second disk that has not been seen for two years.
$pdo->prepare("DELETE FROM storage_disks WHERE monitor_id = 2")->execute();
$pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = 2")->execute();
$pdo->prepare("DELETE FROM speedtest_results WHERE monitor_id = 2")->execute();
$pr_add_disk = function (string $key, int $seen_days_ago) use ($pdo): int {
    $st = $pdo->prepare(
        "INSERT INTO storage_disks (monitor_id, disk_key, name, transport, first_seen, last_seen)
         VALUES (2, ?, 'sda', 'sata', DATE_SUB(NOW(), INTERVAL 900 DAY), DATE_SUB(NOW(), INTERVAL ? DAY))"
    );
    $st->execute([$key, $seen_days_ago]);
    return (int)$pdo->lastInsertId();
};
$pr_add_day = function (int $disk_id, int $days_ago) use ($pdo): void {
    $st = $pdo->prepare(
        "INSERT INTO storage_disk_daily (disk_id, day, samples, temp_max)
         VALUES (?, DATE_SUB(CURDATE(), INTERVAL ? DAY), 1, 40)"
    );
    $st->execute([$disk_id, $days_ago]);
};
$pr_live = $pr_add_disk('pruneliveaaaaaaa', 1);
$pr_gone = $pr_add_disk('prunegoneaaaaaaa', 731);
$pr_add_day($pr_live, 729);
$pr_add_day($pr_live, 731);
$pr_add_day($pr_gone, 3);

// Recommendation state: a live item, an unmuted one just inside 90 days, an
// unmuted one past it and a muted one that is years old.
$pr_add_state = function (string $key, ?int $seen_days_ago, bool $muted) use ($pdo): void {
    $st = $pdo->prepare(
        "INSERT INTO router_rec_state (monitor_id, rec_key, rule_id, active, severity, first_seen, last_seen, muted_at)
         VALUES (2, ?, 'disk_temp_warm', 1, 'warning', DATE_SUB(NOW(), INTERVAL 400 DAY),
                 " . ($seen_days_ago === null ? "NULL" : "DATE_SUB(NOW(), INTERVAL ? DAY)") . ",
                 " . ($muted ? "NOW()" : "NULL") . ")"
    );
    $st->execute($seen_days_ago === null ? [$key] : [$key, $seen_days_ago]);
};
$pr_add_state('disk_temp_warm:d:live', 1, false);
$pr_add_state('disk_temp_warm:d:edge', 89, false);
$pr_add_state('disk_temp_warm:d:old', 91, false);
$pr_add_state('disk_temp_warm:d:muted', 400, true);
$pr_add_state('disk_temp_warm:d:never', null, false);

$pr_before = [$pr_count($pr_disks), $pr_count($pr_days), $pr_count($pr_state)];
$pr_r = bk_prune_router_health($pdo);
$pr_after = [$pr_count($pr_disks), $pr_count($pr_days), $pr_count($pr_state)];

check('Retence: denní řádek disku z -731 dní zmizí, z -729 zůstane',
    $pdo->query("SELECT DATEDIFF(CURDATE(), day) FROM storage_disk_daily d JOIN storage_disks s ON s.id = d.disk_id WHERE s.monitor_id = 2 ORDER BY day")->fetchAll(PDO::FETCH_COLUMN),
    [729]);
check('Retence: disk neviděný dva roky zmizí i se svými dny (kaskáda)',
    (int)$pdo->query("SELECT COUNT(*) FROM storage_disks WHERE monitor_id = 2 AND disk_key = 'prunegoneaaaaaaa'")->fetchColumn(), 0);
// The counts are what the three statements deleted THEMSELVES: the day row of
// the two-year-old disk disappears as well, but through the FK cascade, so it
// is in the table difference (3 -> 1) and not in `disk_daily` (1).
check('Retence: vrácené počty sedí na to, co opravdu zmizelo',
    [$pr_r['disk_daily'], $pr_r['disks'], $pr_r['rec_state'], $pr_before[1] - $pr_after[1]],
    [1, $pr_before[0] - $pr_after[0], $pr_before[2] - $pr_after[2], 2]);
check('Retence: ze stavů doporučení zůstane živý, hraničních 89 dní a ztlumený',
    $pdo->query("SELECT rec_key FROM router_rec_state WHERE monitor_id = 2 ORDER BY rec_key")->fetchAll(PDO::FETCH_COLUMN),
    ['disk_temp_warm:d:edge', 'disk_temp_warm:d:live', 'disk_temp_warm:d:muted']);
check('Retence: ztlumený stav se nemaže ani po 400 dnech',
    (int)$pdo->query("SELECT COUNT(*) FROM router_rec_state WHERE monitor_id = 2 AND rec_key = 'disk_temp_warm:d:muted'")->fetchColumn(), 1);
check('Retence: druhé volání už nemá co mazat', bk_prune_router_health($pdo), ['disk_daily' => 0, 'disks' => 0, 'rec_state' => 0]);

// Speed tests: the row lives 400 days, the per-test diagnostics 90.
$pr_add_speed = function (int $days_ago, ?string $diag) use ($pdo): void {
    $st = $pdo->prepare(
        "INSERT INTO speedtest_results (monitor_id, measured_at, download_mbps, upload_mbps, source, diagnostics)
         VALUES (2, DATE_SUB(NOW(), INTERVAL ? DAY), 300.0, 30.0, 'turris', ?)"
    );
    $st->execute([$days_ago, $diag]);
};
$pr_add_speed(401, '{"cpu_max_pct":42}');
$pr_add_speed(399, '{"cpu_max_pct":43}');
$pr_add_speed(91, '{"cpu_max_pct":44}');
$pr_add_speed(89, '{"cpu_max_pct":45}');
$pr_w = bk_prune_wan_data($pdo);
check('Retence WAN: test starší 400 dní zmizí, mladší zůstane',
    $pdo->query("SELECT DATEDIFF(NOW(), measured_at) FROM speedtest_results WHERE monitor_id = 2 ORDER BY measured_at")->fetchAll(PDO::FETCH_COLUMN),
    [399, 91, 89]);
check('Retence WAN: diagnostika se po 90 dnech vymaže, měření zůstane',
    $pdo->query("SELECT DATEDIFF(NOW(), measured_at) FROM speedtest_results WHERE monitor_id = 2 AND diagnostics IS NULL")->fetchAll(PDO::FETCH_COLUMN),
    [399, 91]);
check('Retence WAN: diagnostika mladší 90 dní zůstane',
    (int)$pdo->query("SELECT COUNT(*) FROM speedtest_results WHERE monitor_id = 2 AND diagnostics IS NOT NULL")->fetchColumn(), 1);
check('Retence WAN: vrácené počty', [$pr_w['speedtests'], $pr_w['diagnostics']], [1, 2]);
check('Retence WAN: druhé volání už nemá co mazat', bk_prune_wan_data($pdo), ['speedtests' => 0, 'diagnostics' => 0]);
$pdo->prepare("DELETE FROM storage_disks WHERE monitor_id = 2")->execute();
$pdo->prepare("DELETE FROM router_rec_state WHERE monitor_id = 2")->execute();
$pdo->prepare("DELETE FROM speedtest_results WHERE monitor_id = 2")->execute();

// --- A report the server cannot read --------------------------------------
// One invalid value used to void the whole minute: a bare 400 before the
// monitor was even known, nothing logged, and the router looked switched off.
$ru_post = function (string $body) use ($base): int {
    $ch = curl_init($base . '/agent_api.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 20,
    ]);
    curl_exec($ch);
    return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
};
$ru_details = function () use ($pdo): array {
    $d = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true);
    return is_array($d) ? $d : [];
};
$ru_issues = function () use ($pdo, $ru_details): array {
    $row = $pdo->query("SELECT * FROM monitors WHERE id = 2")->fetch();
    return array_column(bk_get_collection_issues($row, $ru_details()), null, 'type');
};
$ru_json = (string)json_encode($agent_payload + ['hostname' => 'kavarna-@@'], JSON_UNESCAPED_UNICODE);
check('hlášení s bajtem v Latin-1 server přijme', $ru_post(str_replace('@@', "caf\xE9", $ru_json)), 200);
check('a bajt uloží jako U+FFFD', $ru_details()['hostname'] ?? null, "kavarna-caf\u{FFFD}");

check('nečitelné hlášení dostane dál 400', $ru_post(substr($ru_json, 0, -1)), 400);
$ru_first = $ru_details()['report_unreadable'] ?? [];
check('a monitor si důvod zapíše', [$ru_first['reason'] ?? null, $ru_first['bytes'] ?? null],
    ['Syntax error', strlen($ru_json) - 1]);
check_true('hlásí se jako problém se sběrem dat, se stejným důvodem',
    str_contains((string)($ru_issues()['report_unreadable']['message'] ?? ''), 'Syntax error'));
// The streak keeps its start and does not log again within the hour.
$pdo->prepare("UPDATE monitors SET last_details = JSON_SET(last_details,
    '$.report_unreadable.since', ?, '$.report_unreadable.logged_at', ?) WHERE id = 2")
    ->execute([(int)$ru_first['at'] - 300, (int)$ru_first['at'] - 60]);
$ru_post('{"agent_key": "' . $agent_key . '", "cpu": 007}');
$ru_next = $ru_details()['report_unreadable'] ?? [];
check('další nečitelné hlášení drží začátek i hodinový log',
    [$ru_next['since'] ?? null, $ru_next['logged_at'] ?? null], [(int)$ru_first['at'] - 300, (int)$ru_first['at'] - 60]);

check('první čitelné hlášení projde', $ru_post((string)json_encode($agent_payload, JSON_UNESCAPED_UNICODE)), 200);
check_false('a problém se sběrem zmizí', isset($ru_issues()['report_unreadable']));
check_false('i záznam v last_details', isset($ru_details()['report_unreadable']));
$ru_marked = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE last_details LIKE '%report_unreadable%'")->fetchColumn();
check('nečitelné hlášení bez známého klíče dostane 400', $ru_post('{"agent_key": "' . str_repeat('f', 32) . '", "cpu": }'), 400);
check('a nezapíše se k žádnému monitoru', $ru_marked(), 0);

// --- A heartbeat after a refused report (agent 0.1.15) ---------------------
// The router is up and the server reachable, yet a refused minute ended in
// agent_offline, DOWN and "agent silent". The heartbeat keeps it alive and
// says why. It is no report, so it stores no metrics and moves nothing else.
$hb_body = fn (array $extra = []): string => (string)json_encode(array_merge([
    'agent_key' => $agent_key, 'agent_type' => 'openwrt', 'version' => '0.1.15', 'uptime' => 86400,
    'payload_rejected' => true, 'rejected_http' => 400, 'payload_len' => 14000, 'suspect_keys' => ['sqm_enabled'],
], $extra));
$hb_rows = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM vps_metrics WHERE monitor_id = 2")->fetchColumn();
$hb_state = fn (): array => [
    $hb_rows(),
    $pdo->query("SELECT status, last_checked, last_status_change FROM monitors WHERE id = 2")->fetch(),
    $ru_details()['agent_last_seen'] ?? null,
];

check('nečitelné hlášení před signálem dostane 400', $ru_post(substr($ru_json, 0, -1)), 400);
$hb_refused = $ru_details()['report_unreadable'] ?? [];
$hb_before = $hb_state();
[$hb_code, , $hb_answer] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], $hb_body());
check('životní signál server přijme a nic dalšího v odpovědi nenese', [$hb_code, json_decode($hb_answer, true)], [200, ['success' => true]]);
$hb_entry = $ru_details()['report_unreadable'] ?? [];
check('záznam drží důvod, začátek, velikost i hodinový log od serveru',
    [$hb_entry['reason'] ?? null, $hb_entry['since'] ?? null, $hb_entry['bytes'] ?? null, $hb_entry['logged_at'] ?? null],
    ['Syntax error', $hb_refused['since'] ?? 'chybí', strlen($ru_json) - 1, $hb_refused['logged_at'] ?? 'chybí']);
check('a přibude, co hlásí agent',
    [$hb_entry['agent_http'] ?? null, $hb_entry['suspect_keys'] ?? null, $hb_entry['agent_version'] ?? null,
        $hb_entry['uptime'] ?? null, $hb_entry['payload_len'] ?? null],
    [400, ['sqm_enabled'], '0.1.15', 86400, 14000]);
check_true('i čas signálu', is_int($hb_entry['heartbeat_at'] ?? null) && abs($hb_entry['heartbeat_at'] - time()) <= 5);
check('signál nepřidá metriky a nezmění stav, kontrolu ani poslední hlášení', $hb_state(), $hb_before);
check_true('problém se sběrem se hlásí dál a jmenuje podezřelý klíč',
    str_contains((string)($ru_issues()['report_unreadable']['message'] ?? ''), 'sqm_enabled'));
// A 413 later in the same streak never reached PHP: the server's reading of
// the earlier body no longer describes the latest refusal.
check('signál po 413 v téže sérii server přijme', $ru_post($hb_body(['rejected_http' => 413, 'suspect_keys' => []])), 200);
$hb_then_413 = $ru_details()['report_unreadable'] ?? [];
check('důvod je od agenta, velikost přečtená serverem zmizí a začátek série zůstane',
    [$hb_then_413['reason'] ?? null, array_key_exists('bytes', $hb_then_413), $hb_then_413['since'] ?? null],
    ['HTTP 413 (agent)', false, $hb_refused['since'] ?? 'chybí']);
check('a problém se sběrem už netvrdí, že JSON byl neplatný', $ru_issues()['report_unreadable']['message'] ?? null,
    sprintf(t('collection_issue_report_refused'), '413'));

check('další čitelné hlášení projde', $ru_post((string)json_encode($agent_payload, JSON_UNESCAPED_UNICODE)), 200);
check_false('a smaže záznam i se signálem', isset($ru_details()['report_unreadable']));

// A 413 never reaches PHP: the heartbeat is the first the server hears of it.
check('signál po 413 bez nečitelného hlášení server přijme', $ru_post($hb_body(['rejected_http' => 413, 'suspect_keys' => []])), 200);
$hb_413 = $ru_details()['report_unreadable'] ?? [];
check('založí záznam s důvodem od agenta a začátkem teď',
    [$hb_413['reason'] ?? null, ($hb_413['since'] ?? 0) === ($hb_413['at'] ?? -1), $hb_413['agent_http'] ?? null,
        $hb_413['suspect_keys'] ?? null, array_key_exists('bytes', $hb_413)],
    ['HTTP 413 (agent)', true, 413, [], false]);
check('a problém se sběrem netvrdí, že JSON byl neplatný', $ru_issues()['report_unreadable']['message'] ?? null,
    sprintf(t('collection_issue_report_refused'), '413'));

// Names only, of the shape of a key, each once, at most ten.
$hb_junk = array_merge(['wan_rx', 7, null, ['nested'], str_repeat('a', 65), str_repeat('b', 64), 'Upper', 'with-dash', "nl\n", 'wan_rx'],
    array_map(fn (int $i): string => 'k' . $i, range(1, 12)));
check('signál s nesmysly server přijme', $ru_post($hb_body([
    'suspect_keys' => $hb_junk, 'rejected_http' => 200, 'payload_len' => -1, 'uptime' => 'dlouho', 'version' => str_repeat('9', 40),
])), 200);
$hb_clean = $ru_details()['report_unreadable'] ?? [];
check('z podezřelých klíčů zůstanou jen jména tvaru klíče, každé jednou, nejvýš deset', $hb_clean['suspect_keys'] ?? null,
    ['wan_rx', str_repeat('b', 64), 'k1', 'k2', 'k3', 'k4', 'k5', 'k6', 'k7', 'k8']);
check('kód mimo 400-599, záporná délka i text místo čísla jsou null',
    array_map(fn (string $k) => array_key_exists($k, $hb_clean) ? $hb_clean[$k] : 'chybí', ['agent_http', 'payload_len', 'uptime']),
    [null, null, null]);
check('verze se zkrátí na 32 znaků a v sérii zůstane důvod i začátek',
    [$hb_clean['agent_version'] ?? null, $hb_clean['reason'] ?? null, $hb_clean['since'] ?? null],
    [str_repeat('9', 32), 'HTTP 413 (agent)', $hb_413['since'] ?? 'chybí']);

check('signál s neznámým klíčem dostane 401', $ru_post($hb_body(['agent_key' => str_repeat('f', 32)])), 401);
check('signál bez klíče dostane 400', $ru_post($hb_body(['agent_key' => ''])), 400);
check('a ani jeden nic nezapíše', $ru_marked(), 1);
$pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = 2");
$hb_archived_before = $ru_details();
[$hb_archived_code, , $hb_archived_answer] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], $hb_body());
$hb_archived_after = $ru_details();
$pdo->exec("UPDATE monitors SET archived_at = NULL WHERE id = 2");
check('signál archivovaného monitoru se odmítne', [$hb_archived_code, json_decode($hb_archived_answer, true)['archived'] ?? null], [403, true]);
check('a nic nezapíše', $hb_archived_after, $hb_archived_before);

// With measurements in it, it is a report like any other.
$hb_rows_before = $hb_rows();
check('signál s cpu jde cestou hlášení', $ru_post($hb_body(['cpu' => 12.5])), 200);
check_true('uloží metriky', $hb_rows() > $hb_rows_before);
check('a sérii ukončí', [isset($ru_details()['report_unreadable']), ($ru_details()['agent_last_seen'] ?? 0) >= time() - 5], [false, true]);
check('klíče signálu do detailů neuloží, nic by je pak nesmazalo',
    array_keys(array_intersect_key($ru_details(), array_flip(['payload_rejected', 'rejected_http', 'payload_len', 'suspect_keys']))), []);

// What cron and the banner decide: an hour after the last report and a
// minute after the last heartbeat, the router is up. cron.php itself runs in
// no suite. run_pipeline_tests.php checks it asks bk_agent_alive_at().
$hb_t = time();
$hb_live = $ru_details();
$hb_live['agent_last_seen'] = $hb_t - 3600;
$hb_live['report_unreadable'] = ['at' => $hb_t - 60, 'since' => $hb_t - 3540, 'reason' => 'Syntax error', 'bytes' => 14000,
    'logged_at' => $hb_t - 3540, 'heartbeat_at' => $hb_t - 60, 'agent_http' => 400, 'suspect_keys' => []];
$hb_put = fn (array $d) => $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode($d, JSON_UNESCAPED_UNICODE)]);
$hb_put($hb_live);
check('hodinu po hlášení a minutu po signálu je router naživu', bk_agent_alive_at($ru_details()), $hb_t - 60);
$hb_issues = $ru_issues();
check('agent nemlčí a odmítnuté hlášení se hlásí dál',
    [isset($hb_issues['agent_silent']), isset($hb_issues['report_unreadable'])], [false, true]);
check('další signál sérii prodlouží', $ru_post($hb_body()), 200);
$hb_next = $ru_details()['report_unreadable'] ?? [];
check_true('se začátkem série a čerstvým časem signálu',
    ($hb_next['since'] ?? null) === $hb_t - 3540 && bk_agent_alive_at($ru_details()) >= $hb_t);
unset($hb_live['report_unreadable']['heartbeat_at']);
$hb_put($hb_live);
check_true('bez signálu by tentýž router mlčel', isset($ru_issues()['agent_silent']));
check('čitelné hlášení vše vrátí', [$ru_post((string)json_encode($agent_payload, JSON_UNESCAPED_UNICODE)),
    isset($ru_details()['report_unreadable']), isset($ru_issues()['agent_silent'])], [200, false, false]);

// --- Collectors the agent gave up on (collect_errors, agent 0.1.15) --------
// A tool held in the kernel used to hold the whole run. The agent now names
// what it abandoned. Only the agreed tokens are stored - the pass-through
// must never keep the raw list - and every full report replaces them.
$ce_mixed = [
    'stuck:wifi:phy0-ap0', 'timeout:df_root', 'timeout:df_root', 'skipped:wifi:wlan0', 'budget:wifi:wlan0',
    'error:ubus_dump', 'boom:df_root', 'timeout:DF_ROOT', 'timeout:wifi:phy0/ap0', 42, ['stuck:nft'],
];
$ce_raw = fn (): string => (string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn();
check('hlášení se seznamem selhaných sběrů server přijme', $post_agent(['collect_errors' => $ce_mixed]), 200);
check('uloží se jen platné tokeny, každý jednou', $ru_details()['collect_errors'] ?? null,
    ['stuck:wifi:phy0-ap0', 'timeout:df_root', 'skipped:wifi:wlan0', 'budget:wifi:wlan0', 'error:ubus_dump']);
check('neplatné tokeny nejsou nikde v last_details', [str_contains($ce_raw(), 'boom:'), str_contains($ce_raw(), 'DF_ROOT')], [false, false]);
$ce_issues = $ru_issues();
check('zaseknuté volání je problém se sběrem a jmenuje rádio', $ce_issues['collector_stuck']['message'] ?? null,
    sprintf(t('collection_issue_collector_stuck'), 'wifi (phy0-ap0)'));
check('vypršení a vynechání jsou druhý problém a jmenují tagy', $ce_issues['collector_timeout']['message'] ?? null,
    sprintf(t('collection_issue_collector_timeout'), 'df_root, wifi (wlan0)'));

// X15: a reduced run skipped most collectors on purpose. Its empty list is
// no evidence that the stuck call is over.
check('zkrácené hlášení s prázdným seznamem agent přijme', $post_agent(['reduced' => 'wan_probe', 'collect_errors' => []]), 200);
check('a seznam z plného hlášení nesmaže', count($ru_details()['collect_errors'] ?? []), 5);
check_true('zaseknutí se dál hlásí', isset($ru_issues()['collector_stuck']));
// ...and what the reduced run did name is added, not dropped.
check('zkrácené hlášení se zaseknutím agent přijme', $post_agent(['reduced' => 'wan_probe', 'collect_errors' => ['stuck:nft', 'timeout:df_root']]), 200);
check('jeho token přibude k seznamu, nic se nezdvojí', $ru_details()['collect_errors'] ?? null,
    ['stuck:nft', 'timeout:df_root', 'stuck:wifi:phy0-ap0', 'skipped:wifi:wlan0', 'budget:wifi:wlan0', 'error:ubus_dump']);

check('plné hlášení bez selhání seznam vyprázdní', [$post_agent(['collect_errors' => []]), $ru_details()['collect_errors'] ?? 'chybí'], [200, []]);
check('a oba problémy zmizí', array_values(array_intersect(array_keys($ru_issues()), ['collector_stuck', 'collector_timeout'])), []);

// Accepted reports merge onto the old details, so the key is written by
// every report: one without it (an older agent) stores null, not the list.
check('znovu se selháním', [$post_agent(['collect_errors' => ['stuck:df_fs']]), $ru_details()['collect_errors'] ?? null], [200, ['stuck:df_fs']]);
check('hlášení bez klíče agent přijme', $post_agent([]), 200);
$ce_after = $ru_details();
check('a seznam nepodrží: klíč zůstane, ale null', [array_key_exists('collect_errors', $ce_after), $ce_after['collect_errors'] ?? null], [true, null]);
check_false('a zaseknutí se už nehlásí', isset($ru_issues()['collector_stuck']));

// --- Time zone of the database session -------------------------------------
// db.php puts the SESSION on PHP's clock. Without that, every comparison of
// SQL NOW() / CURDATE() with a time formatted in PHP silently depends on the
// database running in PHP's zone: a UTC container with TIMEZONE =
// 'Europe/Prague' reported "checks have not run for 120 minutes" for EVERY
// monitor, a two-hour shift and not one error anywhere. The probe runs as a
// separate process because it measures what db.php does on connect (the
// suite opens its own PDO, which db.php never sees).
$tz_probe_file = sys_get_temp_dir() . '/bk_tz_probe_' . getmypid() . '.php';
file_put_contents($tz_probe_file, <<<'PROBE'
<?php
require getenv('BK_TZ_DB');
$fixed = $pdo->query("SELECT @@session.time_zone AS tz, NOW() AS now")->fetch();
$clock = bk_db_clock($pdo);
// Druhé spojení BEZ opravy: ukazuje, o kolik se obě strany rozcházely.
$raw_port = defined('DB_PORT') ? (int)DB_PORT : 3306;
$raw = new PDO("mysql:host=" . DB_HOST . ";port={$raw_port};dbname=" . DB_NAME . ";charset=utf8mb4",
    DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$plain = $raw->query("SELECT NOW() AS now, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS srv_offset")->fetch();
echo '<<TZ>>' . json_encode([
    'tz'            => $fixed['tz'],
    'agrees'        => $clock['agrees'],
    'php_offset'    => (int)date('Z'),
    'skew'          => strtotime($fixed['now']) - time(),
    'raw_skew'      => strtotime($plain['now']) - time(),
    'server_offset' => (int)$plain['srv_offset'],
]);
PROBE
);
$tz_out = (string)shell_exec('BK_TZ_DB=' . escapeshellarg($root . '/db.php')
    . ' php ' . escapeshellarg($tz_probe_file) . ' 2>&1');
@unlink($tz_probe_file);
$tz = preg_match('/<<TZ>>(\{.*\})/s', $tz_out, $tz_m) ? (json_decode($tz_m[1], true) ?: []) : [];

// Not "the session runs on today's offset": that one read every summer
// TIMESTAMP an hour off after the October switch. What counts is that a
// winter and a summer time convert to the same instants as in PHP.
check('zimní i letní čas převede relace stejně jako PHP',
    [$tz['tz'] ?? trim($tz_out), $tz['agrees'] ?? null], [$tz['tz'] ?? trim($tz_out), true]);
check_true('NOW() z databáze je stejný okamžik jako time() v PHP',
    isset($tz['skew']) && abs($tz['skew']) <= 2);
// Identita, která platí všude a pojmenuje chybu: neopravené spojení se míjí
// přesně o rozdíl zón databáze a PHP (v UTC kontejneru s Prahou o -7200 s).
check_true('bez nastavení zóny se NOW() míjí přesně o rozdíl zón',
    isset($tz['raw_skew'], $tz['server_offset'], $tz['php_offset'])
        && abs($tz['raw_skew'] - ($tz['server_offset'] - $tz['php_offset'])) <= 2);

// Each branch of bk_db_clock_sync, from a session that disagrees with PHP.
// The last resort has to be exactly today's offset: never worse than before.
$tzc = new PDO("mysql:host={$db_host};port={$db_port};charset=utf8mb4", $db_user, $db_pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$tzc->exec("SET time_zone = '+05:00'");
check('zónu, kterou databáze nezná, nahradí dnešní posun',
    [bk_db_clock_sync($tzc, 'Bk/Nowhere'), $tzc->query('SELECT @@session.time_zone')->fetchColumn()], [date('P'), date('P')]);
$tzc->exec("SET time_zone = '+05:00'");
check('zónu PHP, kterou databáze zná, nastaví jménem', bk_db_clock_sync($tzc, 'Europe/Prague'), 'Europe/Prague');
check_true('a s ní sedí zimní i letní čas', bk_db_clock($tzc)['agrees']);
// A name the server knows but converts differently from PHP (stale time-zone
// tables do that, UTC stands in for them here) is not kept either.
$tzc->exec("SET time_zone = '+05:00'");
check('zónu, kterou databáze zná, ale převádí jinak než PHP, nahradí dnešní posun',
    [bk_db_clock_sync($tzc, 'UTC'), $tzc->query('SELECT @@session.time_zone')->fetchColumn()], [date('P'), date('P')]);
$tzc->exec("SET time_zone = 'Europe/Prague'");
check('zóna, která s PHP už souhlasí, zůstane', bk_db_clock_sync($tzc, 'Bk/Nowhere'), 'Europe/Prague');
$tzc = null;

// --- Router release migration (schema 20260920) ---------------------------
// The schema lint compares migrations.php with schema.sql as TEXT. Only a real run on
// an older database shows that the block at the end of the migrations works:
// that the speedtest columns arrive although their table is created late, and
// that the repair UPDATEs run after the column they filter on exists.
// Keep this block at the END of the suite: it drops and re-creates the router
// tables, so rows an earlier test stored in them are gone afterwards.
$column_exists = function (string $table, string $column) use ($pdo, $db_name): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $st->execute([$db_name, $table, $column]);
    return (int)$st->fetchColumn() === 1;
};
$table_exists = function (string $table) use ($pdo, $db_name): bool {
    $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?");
    $st->execute([$db_name, $table]);
    return (int)$st->fetchColumn() === 1;
};
$speedtest_row = function (string $measured_at) use ($pdo): array {
    $st = $pdo->prepare("SELECT download_mbps, upload_mbps, source FROM speedtest_results WHERE monitor_id = 2 AND measured_at = ?");
    $st->execute([$measured_at]);
    $row = $st->fetch() ?: [];
    foreach (['download_mbps', 'upload_mbps'] as $k) {
        $row[$k] = isset($row[$k]) ? round((float)$row[$k], 4) : null;
    }
    return $row;
};

// Back to the shape of 20260916: no router tables, none of the new columns.
foreach (['storage_disk_daily', 'storage_disks', 'router_rec_state'] as $old_missing) {
    $pdo->exec("DROP TABLE IF EXISTS `{$old_missing}`");
}
$pdo->exec("ALTER TABLE vps_metrics DROP COLUMN wifi_busy_5g, DROP COLUMN wan_link_flaps, DROP COLUMN clock_skew_s");
$pdo->exec("ALTER TABLE monitors DROP COLUMN wan_plan_ok_pct, DROP COLUMN wan_probe_enabled");
$pdo->exec("ALTER TABLE speedtest_results DROP COLUMN bytes_received, DROP COLUMN diagnostics");
$pdo->exec("DELETE FROM speedtest_results WHERE monitor_id = 2");
// What agents before 0.1.7 stored: a line of 1000 Mbit/s and more divided once
// too often (0.0148), next to honest results.
$old_speedtest = $pdo->prepare("INSERT INTO speedtest_results (monitor_id, measured_at, download_mbps, upload_mbps, source) VALUES (2, ?, ?, ?, ?)");
$old_speedtest->execute(['2026-09-01 05:00:00', 0.0148, 0.0087, 'librespeed']);
$old_speedtest->execute(['2026-09-02 05:00:00', 0.5, 0.0121, 'librespeed']);
$old_speedtest->execute(['2026-09-03 05:00:00', 940.25, 48.5, 'librespeed']);

// Those rows are older than both speed test fixes.
$forget_data_fix('speedtest-source-turris');
$forget_data_fix('speedtest-below-0.1-mbps');
// A fresh install from the older schema.sql held the checked_at index and the
// asset_id foreign key twice, an unnamed copy next to the migration's (R215).
$r215_keys = function () use ($pdo, $db_name): array {
    $ix = $pdo->prepare("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'monitor_logs'
        GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'checked_at' ORDER BY INDEX_NAME");
    $ix->execute([$db_name]);
    $fk = $pdo->prepare("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'monitors'
        AND COLUMN_NAME = 'asset_id' AND REFERENCED_TABLE_NAME = 'assets' ORDER BY CONSTRAINT_NAME");
    $fk->execute([$db_name]);
    return [$ix->fetchAll(PDO::FETCH_COLUMN), $fk->fetchAll(PDO::FETCH_COLUMN)];
};
if (!in_array('checked_at', $r215_keys()[0], true)) {
    $pdo->exec("CREATE INDEX `checked_at` ON monitor_logs (checked_at)");
}
$pdo->exec("ALTER TABLE monitors ADD CONSTRAINT `monitors_ibfk_r215` FOREIGN KEY (asset_id) REFERENCES assets(id) ON DELETE SET NULL");
$force_schema_bump();
api_get($base, 'action=public_status');
check_true('migrace routerového vydání doběhla', $pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn() !== 'test-old');
check('migrace nechá jen pojmenovaný index checked_at a cizí klíč asset_id', $r215_keys(), [['idx_logs_checked_at'], ['fk_monitors_asset_id']]);
check('migrace doplní starší databázi sloupce metrik, monitoru i měření rychlosti', [
    $column_exists('vps_metrics', 'wifi_busy_5g'), $column_exists('vps_metrics', 'wan_link_flaps'), $column_exists('vps_metrics', 'clock_skew_s'),
    $column_exists('monitors', 'wan_plan_ok_pct'), $column_exists('monitors', 'wan_probe_enabled'),
    $column_exists('speedtest_results', 'bytes_received'), $column_exists('speedtest_results', 'diagnostics'),
], [true, true, true, true, true, true, true]);
check('migrace založí tabulky disků a stavu doporučení', [
    $table_exists('storage_disks'), $table_exists('storage_disk_daily'), $table_exists('router_rec_state'),
], [true, true, true]);
check_false('tabulka grantů vlastního měření do téhle vlny nepatří', $table_exists('wan_probe_grants'));
check('souhlas s vlastním měřením je po migraci vypnutý', (int)$pdo->query("SELECT wan_probe_enabled FROM monitors WHERE id = 2")->fetchColumn(), 0);
check('migrace udělá z poškozené rychlosti 0.0148 neznámou a zdroj přepíše na turris', $speedtest_row('2026-09-01 05:00:00'), ['download_mbps' => null, 'upload_mbps' => null, 'source' => 'turris']);
check('migrace nechá 0.5 být a maže jen poškozený sloupec', $speedtest_row('2026-09-02 05:00:00'), ['download_mbps' => 0.5, 'upload_mbps' => null, 'source' => 'turris']);
check('zdravé měření migrace nezmění', $speedtest_row('2026-09-03 05:00:00'), ['download_mbps' => 940.25, 'upload_mbps' => 48.5, 'source' => 'turris']);

// R100: the profile's SMS switch became the account's master switch, and the
// value it stored was never read. The fix turns it on only where SMS already
// go: an administrator with a phone and a monitor that sends them, a user with
// a phone, a subscription that sends them and access. No access, no phone,
// the subscription's own "no", or only an archived monitor: as stored.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, sms_notifications) VALUES (9100, 'R100', 'web', 'https://r100.example.test', 'up', 1)");
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, sms_notifications, archived_at) VALUES (9101, 'R100 archiv', 'web', 'https://r100a.example.test', 'up', 1, NOW())");
$r100_users = [];
foreach ([
    'admin' => ['admin', '+420000000101', null],
    'sub' => ['user', '+420000000102', [9100, null, true]],
    'noaccess' => ['user', '+420000000103', [9100, 1, false]],
    'nophone' => ['user', null, [9100, 1, true]],
    'rowno' => ['user', '+420000000104', [9100, 0, true]],
    'archived' => ['user', '+420000000105', [9101, 1, true]],
] as $r100_key => [$r100_role, $r100_phone, $r100_sub]) {
    $pdo->prepare("INSERT INTO users (username, email, password_hash, role, phone, sms_notifications) VALUES (?, ?, 'x', ?, ?, 0)")
        ->execute(["r100_{$r100_key}", "r100_{$r100_key}@example.com", $r100_role, $r100_phone]);
    $r100_users[$r100_key] = (int)$pdo->lastInsertId();
    if ($r100_sub !== null) {
        [$r100_mid, $r100_sms, $r100_access] = $r100_sub;
        $pdo->prepare("INSERT INTO user_subscriptions (user_id, monitor_id, sms_notifications) VALUES (?, ?, ?)")
            ->execute([$r100_users[$r100_key], $r100_mid, $r100_sms]);
        if ($r100_access) {
            $pdo->prepare("INSERT INTO monitor_users (monitor_id, user_id) VALUES (?, ?)")->execute([$r100_mid, $r100_users[$r100_key]]);
        }
    }
}
$r100_switches = function () use ($pdo, $r100_users): array {
    $st = $pdo->prepare("SELECT sms_notifications FROM users WHERE id = ?");
    return array_map(function (int $uid) use ($st): int {
        $st->execute([$uid]);
        return (int)$st->fetchColumn();
    }, $r100_users);
};
// The archived one is a router too, and will not report again.
$pdo->exec("UPDATE monitors SET last_details = '{\"lte_cell_id\":\"1234567\",\"lte_band\":\"B20\"}' WHERE id = 9101");
$forget_data_fix('lte-cell-id-forgotten');
$forget_data_fix('sms-profile-switch-keeps-delivery');
$force_schema_bump();
api_get($base, 'action=public_status');
check('R100: migrace zapne přepínač SMS jen účtům, kterým SMS opravdu chodí', $r100_switches(),
    ['admin' => 1, 'sub' => 1, 'noaccess' => 0, 'nophone' => 0, 'rowno' => 0, 'archived' => 0]);
check('a z posledního hlášení routeru, který už nic nepošle, zmizí číslo buňky LTE', $pdo->query('SELECT last_details FROM monitors WHERE id = 9101')->fetchColumn(), '{"lte_band":"B20"}');
$pdo->exec("UPDATE users SET sms_notifications = 0 WHERE id = {$r100_users['admin']}");
$force_schema_bump();
api_get($base, 'action=public_status');
check('R100: další migrace přepínač, který někdo vypnul, znovu nezapne', $r100_switches()['admin'], 0);
$pdo->exec("DELETE FROM user_subscriptions WHERE monitor_id IN (9100, 9101)");
$pdo->exec("DELETE FROM monitor_users WHERE monitor_id IN (9100, 9101)");
$pdo->exec("DELETE FROM users WHERE username LIKE 'r100\\_%'");
$pdo->exec("DELETE FROM monitors WHERE id IN (9100, 9101)");

// Who wrote a check row (20261101r024): an older database gains the column
// on the next bump, and its rows stay without a source (they count as before).
$pdo->exec("ALTER TABLE monitor_logs DROP COLUMN source");
$force_schema_bump();
api_get($base, 'action=public_status');
check('migrace doplní monitor_logs.source a staré řádky nechá bez zdroje',
    [$column_exists('monitor_logs', 'source'), (int)$pdo->query("SELECT COUNT(*) FROM monitor_logs WHERE source IS NOT NULL")->fetchColumn()], [true, 0]);

// Agent 0.1.9: a database from before the release gains the CPU column on the
// next schema bump. Without it every report's metrics INSERT would fail.
$pdo->exec("ALTER TABLE vps_metrics DROP COLUMN agent_prev_cpu_ms");
$force_schema_bump();
api_get($base, 'action=public_status');
check('migrace doplní starší databázi sloupec CPU času agenta (0.1.9)', $column_exists('vps_metrics', 'agent_prev_cpu_ms'), true);

// metric_annotations was only ever in schema.sql: production, set up before
// it, lacked the table and every annotations request failed with 1146. The
// migration creates it with the very definition schema.sql gives (the test
// database was imported from schema.sql), and a second bump leaves it alone.
$ann_create_sql = function () use ($pdo, $table_exists): string {
    if (!$table_exists('metric_annotations')) {
        return '';
    }
    $row = $pdo->query("SHOW CREATE TABLE metric_annotations")->fetch(PDO::FETCH_NUM);
    return (string)preg_replace('/ AUTO_INCREMENT=\d+/', '', (string)($row[1] ?? ''));
};
$ann_from_schema = $ann_create_sql();
$pdo->exec("DROP TABLE metric_annotations");
check_false('tabulka poznámek ke grafům před migrací chybí', $table_exists('metric_annotations'));
$force_schema_bump();
api_get($base, 'action=public_status');
check('migrace založí chybějící tabulku poznámek ke grafům jako schema.sql', [$table_exists('metric_annotations'),
    $ann_from_schema !== '' && $ann_create_sql() === $ann_from_schema], [true, true]);
if ($table_exists('metric_annotations')) {
    $pdo->exec("INSERT INTO metric_annotations (monitor_id, metric_key, timestamp, note) VALUES (2, 'cpu', NOW(), 'po migraci')");
    $force_schema_bump();
    api_get($base, 'action=public_status');
    check('opakovaná migrace tabulku poznámek nechá i s řádky', (int)$pdo->query("SELECT COUNT(*) FROM metric_annotations WHERE note = 'po migraci'")->fetchColumn(), 1);
    $pdo->exec("DELETE FROM metric_annotations WHERE note = 'po migraci'");
}

// A later schema bump does not run the fixes again: a result that a 0.1.7
// agent really measured (it carries bytes_received) stays, however small,
// and so do the rows the fixes repaired.
$pdo->exec("INSERT INTO speedtest_results (monitor_id, measured_at, download_mbps, upload_mbps, source, bytes_received) VALUES (2, '2026-09-04 05:00:00', 0.05, 0.04, 'agent', 93750)");
$force_schema_bump();
api_get($base, 'action=public_status');
check_true('obě opravy rychlostí jsou zase v záznamu',
    !array_diff(['speedtest-source-turris', 'speedtest-below-0.1-mbps'], $data_fixes_applied()));
check('opakovaná migrace nesmaže malou hodnotu, kterou agent 0.1.7 opravdu naměřil', $speedtest_row('2026-09-04 05:00:00'), ['download_mbps' => 0.05, 'upload_mbps' => 0.04, 'source' => 'agent']);
check('opakovaná migrace nechá dřív opravené řádky být', $speedtest_row('2026-09-02 05:00:00'), ['download_mbps' => 0.5, 'upload_mbps' => null, 'source' => 'turris']);
$pdo->exec("DELETE FROM speedtest_results WHERE monitor_id = 2");

// --- The monitor type cpanel is retired (D7, M28) --------------------------
// A database from before the data fix still holds a cpanel monitor. The fix
// makes it a web check of its host with the exporter's address as
// cpanel_stats_url, records its id and never runs again: a cpanel row that
// turns up later stays as it is. Nothing makes one: save_monitor maps an
// older client's cpanel the same way and refuses a target without a host.
$cp_row = fn (int $id): array => $pdo->query("SELECT type, target, cpanel_stats_url FROM monitors WHERE id = {$id}")->fetch(PDO::FETCH_NUM) ?: [];
$cp_saved_id = 0;
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES
            (264, 'D7 hosting', 'cpanel', 'https://hosting.example.test/cpanel_stats.php?key=d7-test', 'unknown', 'Test')");
try {
    $forget_data_fix('cpanel-monitors-to-web');
    $force_schema_bump();
    api_get($base, 'action=public_status');
    check('oprava dat převede monitor cpanel na web hostitele s adresou exportéru', [
        $pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn() !== 'test-old', $cp_row(264),
        in_array('cpanel-monitors-to-web', $data_fixes_applied(), true),
    ], [true, ['web', 'https://hosting.example.test', 'https://hosting.example.test/cpanel_stats.php?key=d7-test'], true]);
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES
                (265, 'D7 pozdě', 'cpanel', 'https://late.example.test/cpanel_stats.php', 'unknown', 'Test')");
    $force_schema_bump();
    api_get($base, 'action=public_status');
    check('další bump ji nespustí: převod proběhne jen jednou', [
        $pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn() !== 'test-old', $cp_row(265)[0] ?? null,
    ], [true, 'cpanel']);

    [$cp_code, $cp_saved] = api_post($base, 'action=save_monitor', [
        'id' => 0, 'name' => 'D7 klient', 'type' => 'cpanel', 'target' => 'https://client.example.test/cpanel_stats.php?key=d7',
    ], $cookie_jar);
    $cp_saved_id = (int)($cp_saved['id'] ?? 0);
    check('save_monitor: typ cpanel staršího klienta uloží web hostitele s adresou exportéru', [$cp_code, $cp_row($cp_saved_id)],
        [200, ['web', 'https://client.example.test', 'https://client.example.test/cpanel_stats.php?key=d7']]);
    [$cp_bad_code, $cp_bad] = api_post($base, 'action=save_monitor', ['id' => 0, 'name' => 'D7 bez hostitele', 'type' => 'cpanel', 'target' => 'cpanel_stats.php'], $cookie_jar);
    check('save_monitor: typ cpanel bez hostitele je 400 a nic neuloží', [
        $cp_bad_code, str_contains((string)($cp_bad['error'] ?? ''), 'cpanel_stats_url'),
        (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE name = 'D7 bez hostitele'")->fetchColumn(),
    ], [400, true, 0]);
} finally {
    $cp_asset = $pdo->query("SELECT asset_id FROM monitors WHERE id = {$cp_saved_id}")->fetchColumn();
    $pdo->exec("DELETE FROM monitors WHERE id IN (264, 265, {$cp_saved_id})");
    if ($cp_asset) {
        $pdo->exec("DELETE FROM assets WHERE id = " . (int)$cp_asset);
    }
}
