<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * cron's check loop, what it stores about a monitor, and its advice.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// --- cron's check loop, one monitor at a time (bk_cron_check_monitor) -----
//
// Nothing in a suite ran cron.php, so these used to be regexes over its
// text: a rename broke them and wrong behaviour with the same text passed.
// The loop body is a function now and runs here on the real database, with
// the check and the sender replaced: $cm_check answers per attempt and
// counts the attempts, $cm_notes records what would have been sent.
require_once $root . '/lang.php';
require_once $root . '/cron_check.php';
$cm_ids = '950, 951, 952, 953, 954, 955, 956, 957, 958, 959, 961, 962, 963, 964, 965, 966, 967, 968';
$cm_cleanup = function () use ($pdo, $cm_ids): void {
    $pdo->exec("DELETE FROM incident_updates WHERE incident_id IN (SELECT id FROM incidents WHERE monitor_id IN ({$cm_ids}))");
    foreach (['incidents', 'notification_log', 'monitor_logs', 'monitor_events', 'vps_metrics'] as $cm_table) {
        $pdo->exec("DELETE FROM {$cm_table} WHERE monitor_id IN ({$cm_ids})");
    }
    $pdo->exec("DELETE FROM monitors WHERE id IN ({$cm_ids})");
    $pdo->exec("DELETE FROM assets WHERE id = 961");
};
$cm_cleanup();
$cm_location = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'cron_location'")->fetchColumn();
bk_setting_set($pdo, 'cron_location', 'Testovací cron');
$cm_notes = [];
$cm_notify = function (PDO $p, array $m, string $status, $message = '') use (&$cm_notes): void {
    $cm_notes[] = [(int)$m['id'], $status];
};
$cm_calls = 0;
/** A check that answers $answers[attempt]. It never touches the network. */
$cm_check = function (array $answers) use (&$cm_calls): callable {
    return function (array $m, int $attempt) use ($answers, &$cm_calls): ?array {
        $cm_calls++;
        return $answers[$attempt] ?? null;
    };
};
$cm_run = function (int $id, ?callable $check, ?array $row = null, ?callable $notify = null) use ($pdo, $cm_notify, &$cm_notes, &$cm_calls): string {
    $cm_notes = [];
    $cm_calls = 0;
    $row ??= $pdo->query("SELECT * FROM monitors WHERE id = {$id}")->fetch();
    ob_start();
    try {
        bk_cron_check_monitor($pdo, $row, $check, $notify ?? $cm_notify);
    } finally {
        $out = (string)ob_get_clean();
    }
    return $out;
};
/** last_details as the agent writes them. Null clears them. */
$cm_set_details = function (int $id, ?array $details) use ($pdo): void {
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = ?")
        ->execute([$details === null ? null : json_encode($details, JSON_UNESCAPED_UNICODE), $id]);
};
$cm_details = fn (int $id): array => json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = {$id}")->fetchColumn(), true) ?: [];
$cm_status = fn (int $id): string => (string)$pdo->query("SELECT status FROM monitors WHERE id = {$id}")->fetchColumn();
$cm_last_log = fn (int $id) => $pdo->query("SELECT status, response_time, error_message, checked_from, check_stages FROM monitor_logs WHERE monitor_id = {$id} ORDER BY id DESC LIMIT 1")->fetch();
$cm_up = fn (?float $ms, array $extra = []): array => ['status' => 'up', 'response_time' => $ms, 'error' => null] + $extra;
$cm_down = fn (string $error): array => ['status' => 'down', 'response_time' => null, 'error' => $error];
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, category) VALUES
        (950, 'Cron port', 'port', 'cron-port.test', 8080, 'down', 'Test'),
        (951, 'Cron hra', 'minecraft', 'cron-mc.test', 25565, 'up', 'Test'),
        (952, 'Cron web', 'web', 'https://cron-web.test', 443, 'up', 'Test'),
        (953, 'Cron hosting', 'web', 'https://cron-hosting.test', NULL, 'up', 'Test'),
        (954, 'Cron DNS', 'dns', 'cron-dns.test', 53, 'up', 'Test')");

    // The measured time reaches monitor_logs as whole ms, at least 1 (bk_response_ms).
    $out = $cm_run(950, $cm_check([1 => $cm_up(0.4)]));
    check('cron: odezva pod 1 ms se zapíše jako 1 ms, s místem cronu', $cm_last_log(950),
        ['status' => 'up', 'response_time' => 1, 'error_message' => null, 'checked_from' => 'Testovací cron', 'check_stages' => null]);
    check('cron: změna down -> up se ohlásí a stav se zapíše', [$cm_notes, $cm_status(950)], [[[950, 'up']], 'up']);
    check_true('cron: a vypíše změnu do svého logu', str_contains($out, 'ZMĚNA STAVU -> UP'));
    $cm_run(950, $cm_check([1 => $cm_up(null)]));
    check('cron: neměřená odezva zůstane NULL', array_key_exists('response_time', $cm_last_log(950) ?: []) ? $cm_last_log(950)['response_time'] : 'chybí', null);
    check('cron: řádek kontroly nese zdroj cron', $pdo->query("SELECT source FROM monitor_logs WHERE monitor_id = 950 ORDER BY id DESC LIMIT 1")->fetchColumn(), 'cron');
    check('cron: beze změny stavu se nic neposílá', $cm_notes, []);

    // One failed attempt is retried at once. A blip that passes the retry is up.
    $cm_run(950, $cm_check([1 => $cm_down('Spojení odmítnuto'), 2 => $cm_up(12.0)]));
    check('cron: neúspěch se hned zopakuje a druhý pokus platí', [$cm_calls, $cm_status(950), $cm_notes, $cm_last_log(950)['status'] ?? null],
        [2, 'up', [], 'up']);
    $cm_run(950, $cm_check([1 => $cm_down('Spojení odmítnuto'), 2 => $cm_down('Spojení odmítnuto')]));
    check('cron: dva neúspěchy za sebou jsou výpadek', [$cm_calls, $cm_status(950), $cm_notes], [2, 'down', [[950, 'down']]]);
    check('cron: v historii je chyba kontroly', $cm_last_log(950)['error_message'] ?? null, 'Spojení odmítnuto');

    // The three fresh reads of last_details. First: the list cron read at
    // the start of the run is minutes old, and an agent report since then
    // says the agent is alive - no silence alert from the stale copy.
    $pdo->exec("UPDATE monitors SET status = 'up', agent_key = 'cron-latch-key' WHERE id = 950");
    $cm_set_details(950, ['agent_last_seen' => time() - 7200]);
    $cm_stale = $pdo->query("SELECT * FROM monitors WHERE id = 950")->fetch();
    $cm_set_details(950, ['agent_last_seen' => time() - 30, 'agent_note' => 'z hlášení']);
    $cm_run(950, $cm_check([1 => $cm_up(5.0)]), $cm_stale);
    check('cron: zastaralý seznam monitorů nehlásí mlčení agenta, který se mezitím ozval', $cm_notes, []);
    check('cron: a nepřepíše novější detaily', $cm_details(950)['agent_note'] ?? null, 'z hlášení');

    // The same with everything else in the list: a run with dead monitors takes most of its minute.
    $cm_minutes = fn (int $minutes): string => date('Y-m-d H:i:s', time() + $minutes * 60);
    /** What cron does with a row read before $since happened: calls of the check, notices, status, the end of the maintenance. */
    $cm_since = function (int $id, string $before, string $since, ?callable $check = null) use ($pdo, $cm_run, $cm_check, $cm_down, &$cm_notes, &$cm_calls): array {
        $pdo->exec("UPDATE monitors SET {$before} WHERE id = {$id}");
        $was = $pdo->query("SELECT * FROM monitors WHERE id = {$id}")->fetch();
        $pdo->exec("UPDATE monitors SET {$since} WHERE id = {$id}");
        $cm_run($id, $check ?? $cm_check([1 => $cm_down('HTTP 502'), 2 => $cm_down('HTTP 502')]), $was);
        $now = $pdo->query("SELECT status, maintenance, maintenance_end FROM monitors WHERE id = {$id}")->fetch();
        return [$cm_calls, $cm_notes, $now['status'], (int)$now['maintenance'], $now['maintenance_end']];
    };
    check('cron: údržba zapnutá během běhu platí hned, výpadek se neohlásí', $cm_since(952, "status = 'up'", 'maintenance = 1'), [0, [[952, 'maintenance']], 'maintenance', 1, null]);
    [$cm_past, $cm_longer] = [$cm_minutes(-1), $cm_minutes(120)];
    check('cron: údržba, kterou někdo během běhu prodloužil, trvá dál',
        $cm_since(952, "maintenance = 1, maintenance_end = '{$cm_past}'", "maintenance_end = '{$cm_longer}'"), [0, [], 'maintenance', 1, $cm_longer]);
    check('cron: a ta, které konec prošel, skončí', array_slice($cm_since(952, "maintenance = 1, maintenance_end = '{$cm_past}'", 'maintenance = 1'), 2), ['down', 0, null]);
    $cm_rows_before = (int)$pdo->query('SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = 952')->fetchColumn();
    check('cron: monitor mezitím odložený do archivu se nekontroluje', $cm_since(952, "status = 'up'", 'archived_at = NOW()'), [0, [], 'up', 0, null]);
    check('cron: ani se mu nepíše historie', (int)$pdo->query('SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = 952')->fetchColumn(), $cm_rows_before);
    $pdo->exec("UPDATE monitors SET archived_at = NULL, status = 'up' WHERE id = 952");
    $pdo->exec("UPDATE monitors SET type = 'heartbeat', heartbeat_interval = 3600, heartbeat_grace = 300 WHERE id = 954");
    check('cron: úloha, která se ozvala až během běhu, není zmeškaná',
        array_slice($cm_since(954, "status = 'up', last_heartbeat = '{$cm_minutes(-90)}'", "last_heartbeat = '{$cm_minutes(0)}'"), 1, 2), [[], 'up']);
    $pdo->exec("UPDATE monitors SET type = 'dns', status = 'up', heartbeat_interval = NULL, heartbeat_grace = NULL, last_heartbeat = NULL WHERE id = 954");
    foreach (['incidents', 'monitor_logs', 'monitor_events'] as $cm_table) {
        $pdo->exec("DELETE FROM {$cm_table} WHERE monitor_id IN (952, 954)");
    }

    // The agent-silence latch is written once and survives the rest of the
    // run: a stale copy written back re-sent the alert every minute.
    $cm_set_details(950, ['agent_last_seen' => time() - 7200]);
    $cm_run(950, $cm_check([1 => $cm_up(5.0)]));
    check('cron: mlčící agent se ohlásí', $cm_notes, [[950, 'agent_offline']]);
    $cm_run(950, $cm_check([1 => $cm_up(5.0)]));
    check('cron: a podruhé už ne (pojistka přežila zápis detailů)', [$cm_notes, !empty($cm_details(950)['agent_alert_sent'])], [[], true]);
    check('cron: událost odpojení je jedna', (int)$pdo->query("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 950 AND event_type = 'agent_disconnected'")->fetchColumn(), 1);
    // R161: a machine switched off for maintenance is silent on purpose. If it
    // still is when the window ends, that is news.
    $pdo->exec("UPDATE monitors SET maintenance = 1 WHERE id = 950");
    $cm_set_details(950, ['agent_last_seen' => time() - 7200, 'agent_alert_sent' => false]);
    $cm_run(950, $cm_check([1 => $cm_up(5.0)]));
    check_false('cron: mlčení agenta v údržbě nikoho nebudí', in_array('agent_offline', array_column($cm_notes, 1), true));
    $pdo->exec("UPDATE monitors SET maintenance = 0 WHERE id = 950");
    $cm_run(950, $cm_check([1 => $cm_up(5.0)]));
    check_true('cron: mlčí-li i po údržbě, ohlásí se', in_array('agent_offline', array_column($cm_notes, 1), true));

    // The whole machine goes off: the service fails first, the agent is
    // silent for long enough only an hour later. That is one outage, told
    // once, and the word about the agent waits for the service to come back.
    $cm_changed = fn (int $minutes) => $pdo->exec("UPDATE monitors SET last_status_change = NOW() - INTERVAL {$minutes} MINUTE WHERE id = 950");
    $cm_gone = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 950 AND event_type = 'agent_disconnected'")->fetchColumn();
    $cm_minute = function (string $says) use ($cm_run, $cm_check, $cm_up, $cm_down, &$cm_notes): array {
        $cm_run(950, $cm_check($says === 'up' ? [1 => $cm_up(5.0)] : [1 => $cm_down('Spojení odmítnuto'), 2 => $cm_down('Spojení odmítnuto')]));
        return array_column($cm_notes, 1);
    };
    $cm_told = "SELECT error_message FROM monitor_logs WHERE monitor_id = 950 ORDER BY id DESC LIMIT 1";
    $cm_quiet = fn (int $at): string => 'Spojení odmítnuto | Mlčí i agent na stejném stroji, naposledy se ozval ' . date('d.m.Y H:i', $at) . '.';
    $cm_minute('up');
    foreach ([['agent právě hlásil', 60, false, 'Spojení odmítnuto'], ['agent mlčí déle než mezi dvěma hlášeními', 720, false, null],
        ['mlčení agenta už mělo svoji zprávu', 7200, true, 'Spojení odmítnuto']] as [$cm_label, $cm_ago, $cm_latch, $cm_reason]) {
        $cm_seen = time() - $cm_ago;
        $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 950");
        $cm_set_details(950, ['agent_last_seen' => $cm_seen, 'agent_alert_sent' => $cm_latch]);
        check("cron: důvod výpadku, {$cm_label}", [$cm_minute('down'), $pdo->query($cm_told)->fetchColumn()], [['down'], $cm_reason ?? $cm_quiet($cm_seen)]);
    }
    // TeamSpeak's error ends with a tip about the firewall. That helps when
    // only the port does not answer, not when the machine is off.
    $cm_ts = check_teamspeak('127.0.0.1', 1, 1);
    foreach (['agent hlásí, rada zůstane' => 60, 'mlčí i agent, rada by mátla' => 720] as $cm_label => $cm_ago) {
        $cm_seen = time() - $cm_ago;
        $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 950");
        $cm_set_details(950, ['agent_last_seen' => $cm_seen]);
        $cm_run(950, $cm_check([1 => $cm_ts, 2 => $cm_ts]));
        check("cron: důvod výpadku TeamSpeaku, {$cm_label}", $pdo->query($cm_told)->fetchColumn(),
            $cm_ago === 60 ? $cm_ts['error'] : str_replace('Spojení odmítnuto', (string)strstr($cm_ts['error'], '. Tip: ', true), $cm_quiet($cm_seen)));
    }
    $cm_events = $cm_gone();
    $cm_seen = time() - 7200;
    $cm_set_details(950, ['agent_last_seen' => $cm_seen]);
    $cm_changed(110);
    check('cron: vypnutý stroj, služba už ohlášená: mlčení agenta další zprávu neposílá', [$cm_minute('down'), $cm_minute('down'), $cm_gone() - $cm_events], [[], [], 1]);
    check('cron: a důvod o něm mluví dál', $pdo->query($cm_told)->fetchColumn(), $cm_quiet($cm_seen));
    $pdo->exec("UPDATE monitors SET maintenance = 1 WHERE id = 950");
    $cm_minute('down');
    $pdo->exec("UPDATE monitors SET maintenance = 0 WHERE id = 950");
    $cm_changed(30);
    check('cron: ani po údržbě uprostřed výpadku', $cm_minute('down'), ['down']);
    check('cron: služba je zpět, agent má čas se ozvat', [$cm_minute('up'), $cm_minute('up')], [['up'], []]);
    $cm_changed(10);
    check('cron: ani po deseti minutách zpátky se na něj neupozorní', $cm_minute('up'), []);
    $cm_changed(12);
    check('cron: neozval se: teď je to zpráva, jednou, a událost už v historii je', [$cm_minute('up'), $cm_minute('up'), $cm_gone() - $cm_events], [['agent_offline'], [], 1]);
    // The service was down while the agent still reported. Its silence later
    // is about the machine, and nobody has heard about that.
    $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 950");
    $cm_set_details(950, ['agent_last_seen' => time() - 7200]);
    $cm_changed(180);
    check('cron: služba spadla ještě za života agenta: jeho mlčení se ohlásí', $cm_minute('down'), ['agent_offline']);
    $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 950");
    $pdo->exec("UPDATE monitors SET agent_key = NULL, last_details = NULL WHERE id = 950");

    // Second: a report lands while the check runs. Merged into, not undone.
    $cm_mid_report = function (array $m, int $attempt) use ($cm_set_details, $cm_up): array {
        $cm_set_details(951, ['agent_note' => 'během kontroly', 'ts3_clients_online' => 3]);
        return $cm_up(20.0, ['players_online' => 4, 'players_max' => 20, 'version' => '1.21']);
    };
    $cm_run(951, $cm_mid_report);
    $cm_d = $cm_details(951);
    check('cron: hlášení agenta během kontroly zůstane ve sloučených detailech',
        [$cm_d['agent_note'] ?? null, $cm_d['players_online'] ?? null, $cm_d['players_max'] ?? null], ['během kontroly', 4, 20]);
    check_true('cron: a detaily nesou otisk verze cronu', isset($cm_d['cron_version']));
    check('cron: počet hráčů jde do historie', (int)$pdo->query("SELECT ts_clients_online FROM vps_metrics WHERE monitor_id = 951 ORDER BY id DESC LIMIT 1")->fetchColumn(), 4);
    // Third: the latency alert takes seconds to send and a report can land
    // meanwhile. Only the latency latch goes onto a fresh read.
    $pdo->exec("UPDATE monitors SET latency_threshold_ms = 100, latency_threshold_mins = 5, last_details = NULL WHERE id = 950");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 950");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES
        (950, 'up', 500, DATE_SUB(NOW(), INTERVAL 4 MINUTE)), (950, 'up', 450, DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
    $cm_slow_notify = function (PDO $p, array $m, string $status, $message = '') use ($cm_set_details, $cm_notify): void {
        $cm_notify($p, $m, $status, $message);
        if ($status === 'latency_degraded') {
            $cm_set_details(950, ['agent_note' => 'během alertu']);
        }
    };
    $out = $cm_run(950, $cm_check([1 => $cm_up(480.0)]), null, $cm_slow_notify);
    check('cron: trvale pomalá odezva se ohlásí', $cm_notes, [[950, 'latency_degraded']]);
    check('cron: pojistka latence se zapíše na čerstvé detaily', [$cm_details(950)['agent_note'] ?? null, $cm_details(950)['latency_alert_sent'] ?? null],
        ['během alertu', true]);
    check_true('cron: a vypíše to', str_contains($out, 'ODEZVA -> DEGRADED'));
    $cm_said = fn (): string => str_replace((string)$pdo->query('SELECT name FROM monitors WHERE id = 950')->fetchColumn(), 'X',
        (string)$pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 950 AND event_type LIKE 'latency%' ORDER BY id DESC LIMIT 1")->fetchColumn());
    check('cron: a řekne, jak je pomalá', $cm_said(),
        "Odezva 'X' je 477 ms a drží se nad limitem 100 ms už 5 min (kontrol: 3). Služba odpovídá, ale výrazně pomaleji než obvykle.");
    $cm_run(950, $cm_check([1 => $cm_up(480.0)]));
    check('cron: zpomalení se neohlašuje znovu', $cm_notes, []);
    $cm_run(950, $cm_check([1 => $cm_up(80.0)]));
    check('cron: jedna rychlá odpověď mezi pomalými ještě není návrat', $cm_notes, []);
    $pdo->exec("UPDATE monitor_logs SET response_time = 100 WHERE monitor_id = 950 AND response_time > 100");
    $cm_run(950, $cm_check([1 => $cm_up(80.0)]));
    check('cron: návrat je, když se do limitu vejdou všechny, a řekne, kolik to teď dělá', [$cm_notes, $cm_said()],
        [[[950, 'latency_recovered']], "Odezva 'X' je zpět pod limitem 100 ms, za posledních 5 min v průměru 93 ms."]);
    // Taken out while the alert is on: nothing to say, and under a new limit it is judged afresh.
    $cm_set_details(950, ['latency_alert_sent' => true]);
    $pdo->exec("UPDATE monitors SET latency_threshold_ms = NULL WHERE id = 950");
    $out = $cm_run(950, $cm_check([1 => $cm_up(480.0)]));
    check('cron: kdo limit zruší, nedostane nic a pojistka je pryč', [$cm_notes, $cm_details(950)['latency_alert_sent'] ?? null, str_contains($out, 'ODEZVA -> BEZ LIMITU')], [[], false, true]);
    $pdo->exec("UPDATE monitors SET latency_threshold_ms = 100 WHERE id = 950");

    // The rule itself: checks as [seconds ago, ms], from the oldest. 100 ms, 5 min.
    $cm_judge = function (array $checks, bool $on = false, array $with = []) use ($pdo): array {
        $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 950");
        $insert = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, source) VALUES (950, ?, ?, NOW() - INTERVAL ? SECOND, 'cron')");
        foreach ($checks as [$ago, $ms]) {
            $insert->execute([$ms === null ? 'down' : 'up', $ms, $ago]);
        }
        $said = bk_evaluate_latency($pdo, $with + ['id' => 950, 'type' => 'web', 'latency_threshold_ms' => 100, 'latency_threshold_mins' => 5], $on);
        return [$said['state'], $said['minutes'], $said['checks']];
    };
    /** Checks a step apart up to now, one after another out of $ms. */
    $cm_every = fn (int $step, int $count, array $ms): array => array_map(fn (int $i): array => [($count - 1 - $i) * $step, $ms[$i % count($ms)]], range(0, $count - 1));
    foreach ([
        'pět minut pomalá' => [[$cm_every(60, 5, [480])], 'degraded', 5, 5],
        'čtyři kontroly, mezi kterými cron vynechal' => [[[[245, 480], [120, 480], [60, 480], [0, 480]]], 'degraded', 5, 4],
        'dvě pomalé po výpadku' => [[[[240, null], [180, null], [120, null], [60, 480], [0, 480]]], 'ok', 5, 2],
        'dvě pomalé po noci bez kontrol' => [[[[30000, 480], [60, 480], [0, 480]]], 'ok', 5, 2],
        'jedna dobrá mezi pomalými' => [[$cm_every(60, 5, [480, 480, 90])], 'ok', 5, 5],
        'přesně na limitu' => [[$cm_every(60, 5, [100])], 'ok', 5, 5],
        'na limitu už je to návrat' => [[$cm_every(60, 5, [100]), true], 'recovered', 5, 5],
        'střídá se kolem limitu, dokud je upozornění zapnuté' => [[$cm_every(60, 5, [90, 110]), true], 'ok', 5, 5],
        'střídá se kolem limitu, dokud je vypnuté' => [[$cm_every(60, 5, [110, 90])], 'ok', 5, 5],
        'pomalá odezva po celou hodinu' => [[$cm_every(60, 60, [480]), false, ['latency_threshold_mins' => 60]], 'degraded', 60, 60],
        'hodina ještě neuplynula' => [[$cm_every(60, 50, [480]), false, ['latency_threshold_mins' => 60]], 'ok', 60, 50],
        'limit na jednu minutu chce dvě kontroly' => [[$cm_every(60, 2, [480]), false, ['latency_threshold_mins' => 1]], 'degraded', 1, 2],
        'bez limitu' => [[$cm_every(60, 5, [480]), false, ['latency_threshold_ms' => null]], 'ok', 5, 0],
        'bez limitu, ale upozornění bylo zapnuté' => [[$cm_every(60, 5, [480]), true, ['latency_threshold_ms' => null]], 'unset', 5, 0],
    ] as $cm_label => [$cm_what, $cm_state, $cm_mins, $cm_count]) {
        check("pomalá odezva: {$cm_label}", $cm_judge(...$cm_what), [$cm_state, $cm_mins, $cm_count]);
    }
    // A cron that runs every five minutes, learned by the self-check. The agent of a router measures once a minute whatever cron does.
    $cm_rhythm = $GLOBALS['system_settings']['collection_rhythm'] ?? null;
    $GLOBALS['system_settings']['collection_rhythm'] = json_encode(['at' => time(), 'step' => 300, 'standstills' => []]);
    try {
        check('pomalá odezva: s cronem po pěti minutách se soudí ze dvou kontrol za sebou a zpráva řekne, kolik minut mezi nimi bylo',
            [$cm_judge([[660, 90], [300, 480], [0, 480]]), $cm_judge([[570, 480], [300, 480], [0, 480]]), $cm_judge([[0, 480]]), $cm_judge([[570, 480], [300, 90], [0, 480]])],
            [['degraded', 5, 2], ['degraded', 10, 3], ['ok', 5, 1], ['ok', 10, 3]]);
        check('pomalá odezva: router hlásí po minutě dál', [$cm_judge([[270, 480], [0, 480]], false, ['type' => 'openwrt'])[0], $cm_judge([[120, 480], [60, 480], [0, 480]], false, ['type' => 'openwrt'])[0]], ['degraded', 'ok']);
    } finally {
        if ($cm_rhythm === null) {
            unset($GLOBALS['system_settings']['collection_rhythm']);
        } else {
            $GLOBALS['system_settings']['collection_rhythm'] = $cm_rhythm;
        }
    }
    // A remote probe's times are measured from elsewhere: they are not the
    // window. Above, the rows without a source counted, as they always did.
    $cm_set_details(950, null);
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 950");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, source) VALUES
        (950, 'up', 500, DATE_SUB(NOW(), INTERVAL 2 MINUTE), 'probe'), (950, 'up', 450, DATE_SUB(NOW(), INTERVAL 1 MINUTE), 'probe')");
    $cm_run(950, $cm_check([1 => $cm_up(480.0)]));
    check('cron: pomalé odezvy sondy do okna latence nepatří (jediná kontrola cronu nestačí)', $cm_notes, []);
    $pdo->exec("UPDATE monitors SET latency_threshold_ms = NULL WHERE id = 950");

    // alert_confirm_failures = 2: a probe's 'down' is no check of cron's and
    // does not start the streak. An old row without a source still does.
    $cm_confirm = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'alert_confirm_failures'")->fetchColumn();
    bk_setting_set($pdo, 'alert_confirm_failures', '2');
    try {
        $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 950");
        $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 950");
        $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, source) VALUES (950, 'down', 'Timeout ze sondy', 'probe')");
        $out = $cm_run(950, $cm_check([1 => $cm_down('Spojení odmítnuto'), 2 => $cm_down('Spojení odmítnuto')]));
        check('cron: down sondy výpadek nepotvrdí', [$cm_status(950), $cm_notes, str_contains($out, 'výpadek nepotvrzen (1/2)')], ['up', [], true]);
        $cm_run(950, $cm_check([1 => $cm_down('Spojení odmítnuto'), 2 => $cm_down('Spojení odmítnuto')]));
        check('cron: druhý neúspěch cronu ano', [$cm_status(950), $cm_notes], ['down', [[950, 'down']]]);
        $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 950");
        $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 950");
        $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message) VALUES (950, 'down', 'Starý řádek')");
        $cm_run(950, $cm_check([1 => $cm_down('Spojení odmítnuto'), 2 => $cm_down('Spojení odmítnuto')]));
        check('cron: starý řádek bez zdroje se do řady počítá jako dřív', [$cm_status(950), $cm_notes], ['down', [[950, 'down']]]);
    } finally {
        if ($cm_confirm === false) {
            $pdo->exec("DELETE FROM settings WHERE key_name = 'alert_confirm_failures'");
            unset($GLOBALS['system_settings']['alert_confirm_failures']);
        } else {
            bk_setting_set($pdo, 'alert_confirm_failures', (string)$cm_confirm);
        }
    }

    // alert_confirm_recoveries = 2: one passing check does not end an outage,
    // the second does. A probe's row neither counts nor breaks the streak,
    // and a failure in between starts it again.
    $cm_recover = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'alert_confirm_recoveries'")->fetchColumn();
    bk_setting_set($pdo, 'alert_confirm_recoveries', '2');
    try {
        $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 950");
        $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 950");
        $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, source) VALUES
            (950, 'down', 'Spojení odmítnuto', 'cron'), (950, 'up', NULL, 'probe')");
        $out = $cm_run(950, $cm_check([1 => $cm_up(120.0)]));
        check('cron: jedna úspěšná kontrola výpadek neukončí, ani se sondou před ní',
            [$cm_status(950), $cm_notes, str_contains($out, 'obnovení nepotvrzeno (1/2)'), $cm_last_log(950)['status']],
            ['down', [], true, 'up']);
        $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, source) VALUES (950, 'down', 'Timeout ze sondy', 'probe')");
        $cm_run(950, $cm_check([1 => $cm_up(120.0)]));
        check('cron: druhá ano, down sondy mezi nimi řadu nepřeruší', [$cm_status(950), $cm_notes], ['up', [[950, 'up']]]);
        $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 950");
        $cm_run(950, $cm_check([1 => $cm_down('Spojení odmítnuto'), 2 => $cm_down('Spojení odmítnuto')]));
        $out = $cm_run(950, $cm_check([1 => $cm_up(120.0)]));
        check('cron: neúspěch mezi nimi počítá znovu od jedné',
            [$cm_status(950), $cm_notes, str_contains($out, 'obnovení nepotvrzeno (1/2)')], ['down', [], true]);
    } finally {
        if ($cm_recover === false) {
            $pdo->exec("DELETE FROM settings WHERE key_name = 'alert_confirm_recoveries'");
            unset($GLOBALS['system_settings']['alert_confirm_recoveries']);
        } else {
            bk_setting_set($pdo, 'alert_confirm_recoveries', (string)$cm_recover);
        }
    }

    // Every other row the loop writes names its writer too: the maintenance
    // window, a silent agent_service and a silent VPS agent are cron's, a
    // heartbeat monitor's row is 'heartbeat'. Ids of their own, outside
    // $cm_ids and cleared here, so 955-958 stay free for later cases.
    $cm_src_ids = '964, 965, 966, 967';
    $cm_src_clean = function () use ($pdo, $cm_src_ids): void {
        foreach (['incidents', 'notification_log', 'monitor_logs', 'monitor_events'] as $cm_table) {
            $pdo->exec("DELETE FROM {$cm_table} WHERE monitor_id IN ({$cm_src_ids})");
        }
        $pdo->exec("DELETE FROM monitors WHERE id IN ({$cm_src_ids})");
    };
    $cm_src_clean();
    $cm_offline = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'agent_offline_timeout'")->fetchColumn();
    bk_setting_set($pdo, 'agent_offline_timeout', '10');
    try {
        $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, maintenance, created_at, last_checked, heartbeat_interval, last_heartbeat) VALUES
            (964, 'Cron údržba', 'web', 'https://cron-maint.test', 'up', 'Test', 1, NOW(), NULL, NULL, NULL),
            (965, 'Cron služba agenta', 'agent_service', 'cron-svc.test', 'up', 'Test', 0, DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), NULL, NULL),
            (966, 'Cron heartbeat', 'heartbeat', '', 'up', 'Test', 0, DATE_SUB(NOW(), INTERVAL 2 DAY), NULL, 60, DATE_SUB(NOW(), INTERVAL 2 HOUR)),
            (967, 'Cron VPS', 'vps', 'cron-vps.test', 'up', 'Test', 0, DATE_SUB(NOW(), INTERVAL 2 DAY), DATE_SUB(NOW(), INTERVAL 2 DAY), NULL, NULL)");
        $cm_set_details(967, ['agent_last_seen' => time() - 2 * 86400]);
        foreach ([964, 965, 966, 967] as $cm_src_id) {
            $cm_run($cm_src_id, $cm_check([]));
        }
        $cm_src_last = (int)$pdo->query('SELECT MAX(id) FROM monitor_logs')->fetchColumn();
        // With the detection of silent agents off only a report of the agent ended the state of a window.
        // One that was over for weeks said "maintenance" on the public page as well.
        bk_setting_set($pdo, 'agent_offline_timeout', '0');
        $cm_over = function (int $id, int $minutes, string $since = 'id = id') use ($pdo, $cm_since, $cm_minutes): array {
            [$calls, $notes, $status] = $cm_since($id, "status = 'maintenance', maintenance = 0, last_checked = '{$cm_minutes(-$minutes)}'", $since);
            return [$calls, $notes, $status];
        };
        $cm_logged = (int)$pdo->query('SELECT COUNT(*) FROM monitor_logs WHERE monitor_id IN (965, 967)')->fetchColumn();
        check('cron: po údržbě se na hlášení agenta chvíli čeká, potom se stav neví', [$cm_over(967, 5), $cm_over(967, 12), $cm_over(965, 5), $cm_over(965, 12)],
            [[0, [], 'maintenance'], [0, [], 'unknown'], [0, [], 'maintenance'], [0, [], 'unknown']]);
        check('cron: v historii je to jednou, i s důvodem', [$cm_run(967, $cm_check([])) !== '', (int)$pdo->query('SELECT COUNT(*) FROM monitor_logs WHERE monitor_id IN (965, 967)')->fetchColumn() - $cm_logged,
            $pdo->query('SELECT error_message FROM monitor_logs WHERE monitor_id = 967 ORDER BY id DESC LIMIT 1')->fetchColumn()], [true, 2, bk_agent_label('vps') . ' se po údržbě zatím neohlásil.']);
        check('cron: agent, který se mezitím ozval, platí, a kdo mlčel už před údržbou, zůstává', [$cm_over(967, 12, "status = 'up', last_checked = NOW()"),
            $cm_since(967, "status = 'up', last_checked = '{$cm_minutes(-600)}'", 'id = id')[2]], [[0, [], 'up'], 'up']);
        bk_setting_set($pdo, 'agent_offline_timeout', '10');
        $pdo->exec('DELETE FROM monitor_logs WHERE monitor_id IN (965, 967) AND id > ' . $cm_src_last);
        check('cron: údržba, mlčící služba agenta, heartbeat a mlčící VPS nesou svůj zdroj',
            $pdo->query("SELECT monitor_id, CONCAT(status, ' ', source) FROM monitor_logs WHERE monitor_id IN (964, 965, 966, 967) ORDER BY monitor_id")->fetchAll(PDO::FETCH_KEY_PAIR),
            [964 => 'maintenance cron', 965 => 'unknown cron', 966 => 'down heartbeat', 967 => 'down cron']);
    } finally {
        $cm_src_clean();
        if ($cm_offline === false) {
            $pdo->exec("DELETE FROM settings WHERE key_name = 'agent_offline_timeout'");
            unset($GLOBALS['system_settings']['agent_offline_timeout']);
        } else {
            bk_setting_set($pdo, 'agent_offline_timeout', (string)$cm_offline);
        }
    }

    // The last 24 hours of a certificate are a warning, and it has not expired yet.
    $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 952");
    $cm_cert = function (int $days) use ($pdo, $cm_run, $cm_check, $cm_up, $cm_set_details): array {
        $cm_set_details(952, null);
        $pdo->exec('DELETE FROM monitor_events WHERE monitor_id = 952');
        $said = [];
        $cm_run(952, $cm_check([1 => $cm_up(40.0, ['check_stages' => ['tls' => ['ok' => true, 'cert' => ['days_remaining' => $days, 'issuer' => 'Test', 'valid_to' => '2026-12-31']]]])]), null,
            function (PDO $p, array $m, string $status, $message = '') use (&$said): void { $said[] = $message; });
        return [$said, $pdo->query("SELECT description FROM monitor_events WHERE monitor_id = 952 AND event_type = 'ssl_warning'")->fetchAll(PDO::FETCH_COLUMN)];
    };
    check('cron: certifikát se den předem ohlásí slovy, která platí', [$cm_cert(3), $cm_cert(0), $cm_cert(-1)], [
        [["SSL certifikát pro 'Cron web' brzy vyprší, zbývá dní: 3."], ['SSL certifikát brzy vyprší, zbývá dní: 3']],
        [["SSL certifikát pro 'Cron web' vyprší do 24 hodin."], ['SSL certifikát vyprší do 24 hodin']], [[], []]]);
    $cm_set_details(952, null);

    // The agent fallback: a game server the hosting cannot reach is up when
    // the agent on the same machine saw its port a few minutes ago.
    $cm_set_details(951, ['agent_last_seen' => time() - 60, 'ports' => [22, 25565],
        'ts3_clients_online' => 3, 'players_online' => 7, 'players_max' => 20, 'players_list' => ['Anna'], 'version' => '1.21', 'tps_1m' => 20.0]);
    $cm_run(951, $cm_check([1 => $cm_down('Timeout'), 2 => $cm_down('Timeout')]));
    $cm_d = $cm_details(951);
    check('cron: záloha přes agenta drží hru nahoře a říká proč',
        [$cm_status(951), $cm_last_log(951)['error_message'] ?? null, $cm_d['api_fallback'] ?? null, $cm_d['last_error'] ?? null, $cm_d['ports'] ?? null],
        ['up', 'Kontrola selhala (Timeout), službu ale potvrdil agent na stejném stroji', true, 'Timeout', [22, 25565]]);
    check('cron: kolik lidí tam teď je, nikdo neví, verze a místa zůstávají',
        array_map(fn (string $key): mixed => array_key_exists($key, $cm_d) ? $cm_d[$key] : 'chybí', ['players_online', 'players_list', 'tps_1m', 'players_max', 'version']),
        [null, [], null, 20, '1.21']);
    $pdo->exec("UPDATE monitors SET type = 'teamspeak' WHERE id = 951");
    $cm_voice = function (array $said) use ($cm_set_details, $cm_run, $cm_check, $cm_down, $cm_details): array {
        $cm_set_details(951, $said + ['agent_last_seen' => time() - 60, 'ports' => [9987, 25565], 'processes_running' => ['ts3server'], 'clients_online' => 12, 'clients_max' => 32]);
        $cm_run(951, $cm_check([1 => $cm_down('Timeout'), 2 => $cm_down('Timeout')]));
        $d = $cm_details(951);
        return [$d['api_fallback'] ?? null, $d['clients_online'] ?? null, $d['clients_max'] ?? null];
    };
    check('cron: u TeamSpeaku platí, co vidí agent, a když nevidí nic, tak nic',
        [$cm_voice(['ts3_clients_online' => 3, 'ts3_clients_max' => 32]), $cm_voice(['ts3_clients_online' => null])], [[true, 3, 32], [true, null, 32]]);
    $pdo->exec("UPDATE monitors SET type = 'minecraft' WHERE id = 951");
    // The next check that passes by itself takes the mark off again. Left on,
    // the device would look troubled for good (bk_hosting_device_state).
    $cm_run(951, $cm_check([1 => $cm_up(40.0)]));
    check('cron: kontrola, která projde sama, značku zálohy sundá', [$cm_status(951), $cm_details(951)['api_fallback'] ?? null], ['up', false]);
    // The number of players and the load the agent on that machine measured go into one row (the lists read
    // the newest one). A silent agent's load does not.
    $cm_players = $cm_check([1 => $cm_up(40.0, ['players_online' => 3, 'players_max' => 20])]);
    $cm_load = fn (): array => array_map(fn ($v) => $v === null ? null : (float)$v,
        $pdo->query("SELECT cpu_usage, ram_usage, hdd_usage, ts_clients_online FROM vps_metrics WHERE monitor_id = 951 ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM) ?: []);
    $cm_set_details(951, ['agent_last_seen' => time() - 60, 'cpu' => 21, 'ram' => 32, 'hdd' => 43]);
    $cm_run(951, $cm_players);
    check('cron: hráči Minecraftu a zátěž stroje jsou v jednom řádku', $cm_load(), [21.0, 32.0, 43.0, 3.0]);
    $cm_set_details(951, ['agent_last_seen' => time() - 7200, 'cpu' => 21, 'ram' => 32, 'hdd' => 43]);
    $cm_run(951, $cm_players);
    check('cron: zátěž agenta, který zmlkl, se neopisuje', $cm_load(), [null, null, null, 3.0]);
    // ...never for a web: a site that serves no pages is down for visitors.
    $cm_set_details(952, ['agent_last_seen' => time() - 60, 'ports' => [80, 443]]);
    $cm_run(952, $cm_check([1 => $cm_down('HTTP 502'), 2 => $cm_down('HTTP 502')]));
    check('cron: web záloha přes agenta nezachrání', [$cm_status(952), $cm_notes], ['down', [[952, 'down']]]);

    // Discord takes no more questions from this address (429, shared with the others on the hosting).
    // Nobody looked, so nothing is said about the server: it used to fall and come back all day.
    $pdo->exec("UPDATE monitors SET type = 'discord', status = 'up', last_checked = NOW() - INTERVAL 20 MINUTE WHERE id = 951");
    $cm_set_details(951, ['presence_count' => 7]);
    $cm_refused_rows = "SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = 951";
    $cm_refused_before = (int)$pdo->query($cm_refused_rows)->fetchColumn();
    $out = $cm_run(951, $cm_check([1 => bk_discord_widget_result(429, '{"message":"You are being rate limited."}', 90)]));
    check('cron: odmítnutá otázka nic nezmění, nezapíše a hned se neopakuje', [$cm_calls, $cm_notes, $cm_status(951), (int)$pdo->query($cm_refused_rows)->fetchColumn() - $cm_refused_before,
        $cm_details(951)['presence_count'] ?? null, str_contains($out, 'NEZMĚŘENO') && str_contains($out, '429')], [1, [], 'up', 0, 7, true]);
    $cm_refused = $pdo->query('SELECT * FROM monitors WHERE id = 951')->fetch();
    check('cron: a aplikace řekne, proč je stav starý', array_column(bk_get_collection_issues($cm_refused, bk_monitor_details($cm_refused)), 'message'), [t('collection_issue_checks_refused')]);
    $cm_run(951, $cm_check([1 => bk_discord_widget_result(502, '', 90), 2 => bk_discord_widget_result(502, '', 90)]));
    check('cron: chyba Discordu výpadek je', [$cm_status(951), $cm_last_log(951)['error_message']], ['down', 'Discord API vrátilo chybu (kód 502).']);

    // Measured values that cannot be stored (here a column is missing) must not take the check with
    // them. A TeamSpeak that came back stayed down, for the state is written after them.
    $pdo->exec('ALTER TABLE vps_metrics RENAME COLUMN ts_clients_online TO ts_clients_away');
    try {
        $cm_lost = [];
        foreach (['minecraft' => 'players_online', 'teamspeak' => 'clients_online', 'discord' => 'presence_count'] as $cm_type => $cm_people) {
            $pdo->prepare("UPDATE monitors SET type = ?, status = 'down' WHERE id = 951")->execute([$cm_type]);
            $cm_set_details(951, null);
            $cm_run(951, $cm_check([1 => $cm_up(40.0, [$cm_people => 3])]));
            $cm_lost[$cm_type] = [$cm_status(951), $cm_details(951)[$cm_people] ?? null, array_column(bk_get_collection_issues(['status' => 'up', 'last_checked' => null], $cm_details(951)), 'type')];
        }
    } finally {
        $pdo->exec('ALTER TABLE vps_metrics RENAME COLUMN ts_clients_away TO ts_clients_online');
    }
    check('cron: hodnoty se neuložily, stav ano, a aplikace to řekne', $cm_lost, array_fill_keys(['minecraft', 'teamspeak', 'discord'], ['up', 3, ['metrics_unstored']]));
    $cm_run(951, $cm_check([1 => $cm_up(40.0, ['presence_count' => 4])]));
    check('cron: jakmile se uloží, hlášení zmizí', [isset($cm_details(951)['metrics_lost_at']), (int)$pdo->query("SELECT ts_clients_online FROM vps_metrics WHERE monitor_id = 951 ORDER BY id DESC LIMIT 1")->fetchColumn()], [false, 4]);

    // A TeamSpeak that takes the connection and says nothing: how long the connection took is no response of the service.
    $cm_mute = stream_socket_server('tcp://127.0.0.1:0');
    $cm_said = check_teamspeak('127.0.0.1', (int)substr((string)strrchr((string)stream_socket_get_name($cm_mute, false), ':'), 1), 1);
    check('TeamSpeak, který nic neřekl, nemá odezvu', [$cm_said['status'], $cm_said['response_time'], str_starts_with($cm_said['error'], 'Chyba komunikace s TS3 ServerQuery')], ['down', null, true]);
    fclose($cm_mute);

    // The history of a website's settings (detect_config_changes) has only what the whole check says.
    // One lookup without an answer left "DNS stopped" and "DNS answers again" at a site that never fell.
    $cm_changes = function (array $attempts) use ($pdo, $cm_run, $cm_check): array {
        $cm_run(952, $cm_check($attempts));
        return $pdo->query("SELECT event_type FROM monitor_events WHERE monitor_id = 952 AND event_type LIKE 'dns%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    };
    $cm_resolved = $cm_up(40.0, ['scheme' => 'HTTP', 'check_stages' => ['dns' => ['ok' => true], 'http' => ['ok' => true, 'status_code' => 200]]]);
    $cm_lookup = $cm_down('cURL chyba: Could not resolve host') + ['scheme' => 'HTTP', 'check_stages' => ['dns' => ['ok' => false]]];
    $pdo->exec("UPDATE monitors SET config_snapshot = NULL WHERE id = 952");
    check('cron: DNS, které neodpovědělo jen napoprvé, v historii není, výpadek DNS a návrat ano',
        [$cm_changes([1 => $cm_resolved]), $cm_changes([1 => $cm_lookup, 2 => $cm_resolved]), $cm_changes([1 => $cm_lookup, 2 => $cm_lookup]), $cm_changes([1 => $cm_resolved])],
        [[], [], ['dns_lost'], ['dns_lost', 'dns_recovered']]);

    // What a check stores leaves with it when the monitor gets another type, what the agent stores stays.
    $cm_agent_was = ['agent_last_seen' => time() - 60, 'cpu' => 5];
    foreach (['minecraft' => [], 'teamspeak' => ['name' => 'TS'], 'discord' => ['presence_count' => 2], 'heartbeat' => null, 'web' => ['check_stages' => ['tls' => [
        'state' => 'expired', 'host' => 'cron-web.test', 'cert' => ['days_remaining' => 3, 'issuer' => 'Test', 'valid_to' => '2026-12-31']]]]] as $cm_type => $cm_extra) {
        $pdo->prepare('UPDATE monitors SET type = ?, heartbeat_interval = 3600, last_heartbeat = NOW() WHERE id = 951')->execute([$cm_type]);
        $cm_set_details(951, $cm_agent_was);
        $cm_run(951, $cm_extra === null ? null : $cm_check([1 => $cm_up(40.0, $cm_extra)]));
        $cm_stored = count($cm_details(951));
        bk_monitor_type_changed($pdo, 951);
        check("cron: po změně typu nezůstane nic z kontroly {$cm_type}", [$cm_stored > 2, $cm_details(951), $cm_status(951)], [true, $cm_agent_was, 'unknown']);
    }
    $pdo->exec("UPDATE monitors SET type = 'minecraft', status = 'up', heartbeat_interval = NULL, last_heartbeat = NULL WHERE id = 951");

    // cPanel: a web monitor's cpanel_stats_url gives the exporter's figures,
    // kept under cpanel_stats and as one metrics row. The web branch reaches
    // the exporter over the network, so its two helpers get an answer here.
    $cm_cp = ['status' => 'up', 'disk' => ['percent' => 41.5], 'memory' => ['percent' => 63.0], 'processes' => 12];
    check('cron: cPanel detaily mají sedm klíčů exportéru', bk_cpanel_stats_details($cm_cp),
        ['disk' => ['percent' => 41.5], 'memory' => ['percent' => 63.0], 'processes' => 12, 'database' => null, 'bandwidth' => null,
            'postgresql' => null, 'cpu' => null]);
    // An exporter that stopped answering left its last figures there for good,
    // as the present ones, and its error stayed when the address was taken out.
    $cm_cp_at = 1790000000;
    $cm_cp_no = fn (int $code): array => ['status' => 'down', 'http_code' => $code, 'error' => "HTTP status kód: {$code}"];
    $cm_cp_good = bk_cpanel_details($cm_cp, ['cpanel_stats_error' => ['error' => 'x', 'since' => 'dřív']], $cm_cp_at);
    check('cPanel: odpověď uloží hodnoty, jejich čas a chybu smaže', [$cm_cp_good['cpanel_stats']['processes'], $cm_cp_good['cpanel_stats_at'], $cm_cp_good['cpanel_stats_error']], [12, $cm_cp_at, null]);
    $cm_cp_first = bk_cpanel_details($cm_cp_no(403), $cm_cp_good, $cm_cp_at + 60);
    check('cPanel: odmítnutí uloží důvod, radu a začátek a čerstvé hodnoty nechá', $cm_cp_first,
        ['cpanel_stats_error' => ['error' => 'HTTP status kód: 403', 'hint' => t('cpanel_hint_403'), 'since' => date('c', $cm_cp_at + 60)]]);
    $cm_cp_limit = bk_agent_figures_max_age();
    check('cPanel: začátek drží přes další pokusy a hodnoty mizí, až když jsou staré jako u mlčícího stroje', array_map(function (int $age) use ($cm_cp_no, $cm_cp_first, $cm_cp_good, $cm_cp_at): array {
        $kept = bk_cpanel_details($cm_cp_no(404), $cm_cp_first + $cm_cp_good, $cm_cp_at + $age);
        return [$kept['cpanel_stats_error']['since'], $kept['cpanel_stats_error']['hint'], array_key_exists('cpanel_stats', $kept)];
    }, [$cm_cp_limit, $cm_cp_limit + 1]), [[date('c', $cm_cp_at + 60), t('cpanel_hint_404'), false], [date('c', $cm_cp_at + 60), t('cpanel_hint_404'), true]]);
    check('cPanel: hodnoty, u kterých se neví, z kdy jsou, nejsou současné', array_intersect_key(bk_cpanel_details($cm_cp_no(0), ['cpanel_stats' => ['disk' => 1]], $cm_cp_at), ['cpanel_stats' => 0]), ['cpanel_stats' => null]);
    check('cPanel: bez adresy nezůstane nic, ani chyba', [bk_cpanel_details(null, $cm_cp_first + $cm_cp_good + ['scheme' => 'HTTPS'], $cm_cp_at), bk_cpanel_details(null, ['scheme' => 'HTTPS'], $cm_cp_at)],
        [['cpanel_stats_error' => null, 'cpanel_stats' => null, 'cpanel_stats_at' => null], []]);
    bk_cpanel_metrics_insert($pdo, 953, $cm_cp);
    check('cron: a neměřené CPU je v historii NULL, ne nula',
        array_map(fn ($v) => $v === null ? null : (float)$v,
            $pdo->query("SELECT cpu_usage, ram_usage, hdd_usage FROM vps_metrics WHERE monitor_id = 953 ORDER BY id DESC LIMIT 1")->fetch()),
        ['cpu_usage' => null, 'ram_usage' => 63.0, 'hdd_usage' => 41.5]);
    // The whole shared server's load is not the website's CPU (R78), nor its
    // RAM: the exporter's fallbacks stay in the details, labelled, not here.
    bk_cpanel_metrics_insert($pdo, 953, ['disk' => ['percent' => 41.5], 'memory' => ['percent' => 70.0, 'source' => 'meminfo'],
        'cpu' => ['percent' => 310.0, 'source' => 'loadavg']]);
    check('cron: zátěž a RAM celého serveru nejsou v historii webu',
        array_map(fn ($v) => $v === null ? null : (float)$v,
            $pdo->query("SELECT cpu_usage, ram_usage, hdd_usage FROM vps_metrics WHERE monitor_id = 953 ORDER BY id DESC LIMIT 1")->fetch()),
        ['cpu_usage' => null, 'ram_usage' => null, 'hdd_usage' => 41.5]);

    // A type without an active check writes nothing to the history.
    $out = $cm_run(954, null);
    check('cron: typ bez aktivní kontroly nic nezapíše do historie', [(int)$pdo->query("SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = 954")->fetchColumn(),
        str_contains($out, "SKIP (typ 'dns'")], [0, true]);

    // Both attempts of a web check carry the keyword: one function runs them.
    $cm_web = ['type' => 'web', 'target' => $base . '/api.php?action=public_status', 'port' => null, 'timeout' => 5];
    $cm_kw_missing = bk_cron_active_check($cm_web + ['body_keyword' => 'bk-slovo-ktere-tam-neni']);
    check_true('cron: kontrola webu dostane klíčové slovo (chybí -> down)',
        ($cm_kw_missing['status'] ?? null) === 'down' && str_contains((string)($cm_kw_missing['error'] ?? ''), 'bk-slovo-ktere-tam-neni'));
    check('cron: a se slovem, které na stránce je, je web nahoře',
        bk_cron_active_check($cm_web + ['body_keyword' => 'status'])['status'] ?? null, 'up');
    check('cron: a dostane i nežádoucí text', array_map(fn (string $text): ?string => bk_cron_active_check($cm_web + ['body_forbidden' => $text])['status'] ?? null, ['status', 'bk-slovo-ktere-tam-neni']), ['down', 'up']);
    // --- One writer of a check result (bk_apply_check_result) ---------------
    // Every writer below goes through it: cron's active check, the window,
    // the heartbeat, a silent agent, agent_service and an agent's report.
    // The owner's rules of 30 Oct: unknown -> up and maintenance -> up are
    // silent unless an incident is open. alert_confirm_failures holds active
    // checks and agent_service, not a heartbeat or a silent agent. A router
    // that goes quiet is one event, its monitor's 'down'.
    $cm_confirm = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'alert_confirm_failures'")->fetchColumn();
    $cm_incident = fn (int $id) => bk_incident_lifecycle($pdo, ['id' => $id, 'name' => "monitor {$id}"], 'down');
    $cm_incidents = fn (int $id): array => $pdo->query("SELECT status FROM incidents WHERE monitor_id = {$id} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $cm_sent = fn (int $id): int => (int)$pdo->query("SELECT COUNT(*) FROM notification_log WHERE monitor_id = {$id}")->fetchColumn();
    $cm_row = fn (int $id): array => $pdo->query("SELECT status, response_time, error_message, checked_from, source FROM monitor_logs WHERE monitor_id = {$id} ORDER BY id DESC LIMIT 1")->fetch() ?: [];
    $cm_rows = fn (int $id): int => (int)$pdo->query("SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = {$id}")->fetchColumn();
    $cm_checked = fn (int $id): ?string => $pdo->query("SELECT last_checked FROM monitors WHERE id = {$id}")->fetchColumn() ?: null;
    $cm_report = function (string $key, array $extra = []) use ($base): int {
        [$code] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'],
            (string)json_encode($extra + ['agent_key' => $key, 'cpu' => 5.0, 'ram' => 30.0, 'hdd' => 40.0]));
        return $code;
    };
    $cm_service = function (bool $running) use ($base): array {
        [$code, , $body] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode([
            'agent_key' => 'cm-router-key', 'service_check_results' => [['monitor_id' => 962, 'running' => $running,
                'detail' => $running ? '' : "Agent nehlásí proces 'kresd'."]]]));
        return [$code, json_decode((string)$body, true)['applied'] ?? null];
    };
    $pdo->exec("INSERT INTO assets (id, name) VALUES (961, 'Router se službou')");
    $pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, category, asset_id, agent_key) VALUES
        (955, 'Nový port', 'port', 'cron-new.test', 8081, 'unknown', 'Test', NULL, NULL),
        (956, 'Záloha', 'heartbeat', '', NULL, 'unknown', 'Test', NULL, NULL),
        (957, 'Server, který zmlkl', 'vps', 'cron-vps.test', NULL, 'up', 'Test', NULL, 'cm-vps-key'),
        (958, 'Port do údržby', 'port', 'cron-maint.test', 8082, 'maintenance', 'Test', NULL, NULL),
        (959, 'Služba bez agenta', 'agent_service', 'mosquitto', 1883, 'up', 'Test', NULL, NULL),
        (961, 'Router', 'openwrt', 'cm-router.test', NULL, 'up', 'Test', 961, 'cm-router-key'),
        (962, 'Resolver', 'agent_service', 'kresd', 53, 'up', 'Test', 961, NULL),
        (963, 'Server s procesy', 'vps', 'cm-server.test', NULL, 'unknown', 'Test', NULL, 'cm-server-key')");
    try {
        // unknown -> up: a new monitor's first check is no recovery (R160).
        $out = $cm_run(955, $cm_check([1 => $cm_up(15.0)]));
        check('zapisovatel: první kontrola nového monitoru je tichá', [$cm_status(955), $cm_notes, str_contains($out, 'bez notifikace')],
            ['up', [], true]);
        $pdo->exec("UPDATE monitors SET status = 'unknown' WHERE id = 955");
        $cm_incident(955);
        $cm_run(955, $cm_check([1 => $cm_up(15.0)]));
        check('zapisovatel: s otevřeným incidentem je unknown -> up obnova a ohlásí se', $cm_notes, [[955, 'up']]);
        // maintenance -> up: the end of a window is no recovery either.
        $cm_run(958, $cm_check([1 => $cm_up(9.0)]));
        check('zapisovatel: konec údržby bez incidentu je tichý', [$cm_status(958), $cm_notes], ['up', []]);
        $pdo->exec("UPDATE monitors SET status = 'maintenance' WHERE id = 958");
        $cm_incident(958);
        $cm_run(958, $cm_check([1 => $cm_up(9.0)]));
        check('zapisovatel: s incidentem otevřeným před oknem se konec údržby ohlásí', $cm_notes, [[958, 'up']]);

        // Entering a window: cron's row, the switch, one notice, and the
        // alert latches survive (last_details used to be set to NULL: R212).
        $pdo->exec("UPDATE monitors SET status = 'up', maintenance = 1, maintenance_description = 'Výměna disku' WHERE id = 958");
        $cm_set_details(958, ['wan_alert_sent' => true, 'latency_alert_sent' => true]);
        $cm_run(958, $cm_check([1 => $cm_up(9.0)]));
        check('zapisovatel: vstup do údržby se ohlásí jednou, bez kontroly', [$cm_status(958), $cm_notes, $cm_calls],
            ['maintenance', [[958, 'maintenance']], 0]);
        check('zapisovatel: řádek okna je cronu, bez odezvy', [$cm_row(958)['status'] ?? null, array_key_exists('response_time', $cm_row(958)) ? $cm_row(958)['response_time'] : 'chybí',
            $cm_row(958)['error_message'] ?? null, $cm_row(958)['source'] ?? null], ['maintenance', null, 'Výměna disku', 'cron']);
        check('zapisovatel: pojistky alertů vstup do údržby přežijí (R212)', $cm_details(958), ['wan_alert_sent' => true, 'latency_alert_sent' => true]);
        $cm_run(958, $cm_check([1 => $cm_up(9.0)]));
        check('zapisovatel: další minuta okna jen zapíše řádek', [$cm_notes, $cm_rows(958) >= 2], [[], true]);
        $pdo->exec("UPDATE monitors SET maintenance = 0 WHERE id = 958");

        bk_setting_set($pdo, 'alert_confirm_failures', '2');
        // A heartbeat's grace is its tolerance: no confirmation on top, and
        // its first signal is no recovery.
        $pdo->prepare("UPDATE monitors SET heartbeat_interval = 3600, heartbeat_grace = 300, last_heartbeat = ? WHERE id = 956")
            ->execute([date('Y-m-d H:i:s', time() - 60)]);
        $cm_run(956, null);
        check('heartbeat: první signál je tichý a řádek nese zdroj heartbeat',
            [$cm_status(956), $cm_notes, $cm_row(956)['source'] ?? null, $cm_row(956)['checked_from'] ?? null], ['up', [], 'heartbeat', 'Heartbeat']);
        $pdo->prepare("UPDATE monitors SET last_heartbeat = ? WHERE id = 956")->execute([date('Y-m-d H:i:s', time() - 7200)]);
        $cm_run(956, null);
        check('heartbeat: zmeškaný signál je výpadek hned, bez potvrzování', [$cm_status(956), $cm_notes], ['down', [[956, 'down']]]);
        // The job was to report an hour ago, in the middle of planned work. The
        // window is forgotten when it ends, the rows cron wrote in it say when it was.
        $pdo->exec('INSERT INTO monitor_logs (monitor_id, status, checked_at, source) VALUES '
            . implode(', ', array_map(fn (int $ago): string => "(956, 'maintenance', NOW() - INTERVAL {$ago} MINUTE, 'cron')", range(100, 20, 2))));
        $pdo->exec("UPDATE monitors SET status = 'maintenance' WHERE id = 956");
        $cm_silent = fn (): bool => in_array(956, array_column(bk_daily_reminder_collect($pdo)['silent'], 'id'), true);
        $cm_run(956, null);
        [, $cm_hb] = api_get_auth($base, 'action=heartbeat_info&monitor_id=956', $cookie_jar);
        check('heartbeat: běh vynechaný kvůli údržbě není výpadek a nikdo o něm nic nedostane',
            [$cm_status(956), $cm_notes, $cm_hb['state'] ?? null, str_contains((string)($cm_hb['stateReason'] ?? ''), 'probíhala na monitoru údržba'), $cm_silent()],
            ['unknown', [], 'unknown', true, false]);
        $pdo->prepare("UPDATE monitors SET last_heartbeat = ? WHERE id = 956")->execute([date('Y-m-d H:i:s', time() - 7800)]);
        check('heartbeat: denní připomínka řekne až to, že chybí i další', $cm_silent(), true);
        $cm_run(956, null);
        check('heartbeat: když nepřijde ani další, výpadek to je', [$cm_status(956), $cm_notes], ['down', [[956, 'down']]]);

        // A router or server that goes quiet is one event: its monitor's
        // 'down', with no agent_offline beside it (R211) and no confirmation.
        $pdo->exec("UPDATE monitors SET last_checked = '2026-10-01 12:00:00' WHERE id = 957");
        $cm_set_details(957, ['agent_last_seen' => time() - 7200]);
        $cm_run(957, null);
        check('mlčící server: jedno oznámení (down), žádné agent_offline vedle', [$cm_status(957), $cm_notes], ['down', [[957, 'down']]]);
        check('mlčící server: událost odpojení i pojistka zůstávají',
            [(int)$pdo->query("SELECT COUNT(*) FROM monitor_events WHERE monitor_id = 957 AND event_type = 'agent_disconnected'")->fetchColumn(),
                $cm_details(957)['agent_alert_sent'] ?? null], [1, true]);
        check('mlčící server: řádek cronu a čas kontroly zůstane z posledního hlášení',
            [$cm_row(957)['status'] ?? null, $cm_row(957)['source'] ?? null, $cm_checked(957)], ['down', 'cron', '2026-10-01 12:00:00']);
        $cm_run(957, null);
        check('mlčící server: a podruhé nic', $cm_notes, []);
        // Down already (a missing process) when its agent goes quiet: the
        // silence takes nothing down, so agent_offline is its one notice.
        $cm_set_details(957, ['agent_last_seen' => time() - 7200]);
        $cm_run(957, null);
        check('server už dole: zmlknutí agenta se ohlásí jako agent_offline, bez druhého down', [$cm_status(957), $cm_notes],
            ['down', [[957, 'agent_offline']]]);
        // Quiet in a window: no agent_offline either, as the 'down' it
        // stands for waits for the window's end and is the one notice then.
        $pdo->exec("UPDATE monitors SET status = 'maintenance', maintenance = 1 WHERE id = 957");
        $cm_set_details(957, ['agent_last_seen' => time() - 7200]);
        $cm_run(957, null);
        check('mlčící server v údržbě: nic se neohlásí, pojistka se nenastaví', [$cm_status(957), $cm_notes, $cm_details(957)['agent_alert_sent'] ?? null],
            ['maintenance', [], null]);
        $pdo->exec("UPDATE monitors SET maintenance = 0 WHERE id = 957");
        $cm_run(957, null);
        check('mlčící server po údržbě: jedno oznámení (down), žádné agent_offline', [$cm_status(957), $cm_notes], ['down', [[957, 'down']]]);
        // Reports the server refuses say nothing about the load, but a heartbeat next to them says the machine is up.
        $cm_refused = ['agent_last_seen' => time() - 7200, 'report_unreadable' => ['at' => time() - 60, 'since' => time() - 7140, 'reason' => 'Syntax error', 'heartbeat_at' => time() - 60]];
        $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 957");
        $cm_set_details(957, $cm_refused);
        $cm_run(957, null);
        check('odmítaná hlášení se signálem života nejsou výpadek', [$cm_status(957), $cm_notes], ['up', []]);
        $cm_set_details(957, array_replace_recursive($cm_refused, ['report_unreadable' => ['heartbeat_at' => time() - 3600]]));
        $cm_run(957, null);
        check('bez něj ano a text jmenuje poslední uložené hlášení', [$cm_status(957), $cm_notes,
            str_contains((string)($cm_row(957)['error_message'] ?? ''), date('d.m.Y H:i', $cm_refused['agent_last_seen']))], ['down', [[957, 'down']], true]);

        // A server nobody has installed the agent on is not down: it used to fall, and to tell everybody,
        // ten minutes after it was added. It waits, as a heartbeat does, also after a window.
        $pdo->exec("UPDATE monitors SET status = 'unknown', created_at = NOW() - INTERVAL 3 DAY, last_checked = NULL WHERE id = 963");
        $cm_set_details(963, null);
        $cm_first = $cm_rows(963);
        $out = $cm_run(963, null);
        check('server, jehož agent se ještě neohlásil, čeká a nic se nezapíše ani neposílá',
            [$cm_status(963), $cm_notes, $cm_rows(963) - $cm_first, str_contains($out, 'ČEKÁ')], ['unknown', [], 0, true]);
        $pdo->exec("UPDATE monitors SET status = 'maintenance' WHERE id = 963");
        $cm_run(963, null);
        check('po údržbě čeká dál, ne v údržbě', [$cm_status(963), $cm_notes, $cm_row(963)['source'] ?? null, $cm_checked(963)], ['unknown', [], 'cron', null]);

        // An agent-side service with no fresh result is unknown: nobody is
        // woken, and last_checked keeps the agent's last result.
        $pdo->exec("UPDATE monitors SET last_checked = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE id = 959");
        $cm_959_checked = $cm_checked(959);
        $cm_run(959, null);
        check('služba bez výsledků: unknown potichu, řádek cronu, čas kontroly beze změny',
            [$cm_status(959), $cm_notes, $cm_row(959)['source'] ?? null, $cm_row(959)['checked_from'] ?? null, $cm_checked(959)],
            ['unknown', [], 'cron', 'Agent', $cm_959_checked]);

        // agent_service results over the wire: alert_confirm_failures holds
        // them too, and a notice really goes out and closes the incident.
        check('agent_service: první neúspěch se zapíše, stav čeká na potvrzení', [$cm_service(false), $cm_status(962), $cm_row(962)['status'] ?? null,
            $cm_row(962)['source'] ?? null, $cm_incidents(962)], [[200, 1], 'up', 'down', 'agent', []]);
        $cm_service(false);
        check('agent_service: druhý potvrdí výpadek a otevře incident', [$cm_status(962), $cm_incidents(962)], ['down', ['investigating']]);
        // The agent went quiet meanwhile and cron set 'unknown' (R162): the
        // service's return still closes the open incident.
        $pdo->exec("UPDATE monitors SET status = 'unknown' WHERE id = 962");
        $cm_service(true);
        check('agent_service: návrat z unknown s otevřeným incidentem ho uzavře (R162)', [$cm_status(962), $cm_incidents(962)], ['up', ['resolved']]);
        $pdo->exec("UPDATE monitors SET status = 'unknown' WHERE id = 962");
        $cm_962_sent = $cm_sent(962);
        $cm_service(true);
        check('agent_service: bez incidentu je návrat z unknown tichý', [$cm_status(962), $cm_sent(962) - $cm_962_sent], ['up', 0]);

        // Two services of one router fail in the same request. Nothing waits
        // for cron: the one message about both leaves with the request.
        $pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, category, asset_id) VALUES (964, 'Broker', 'agent_service', 'mosquitto', 1883, 'up', 'Test', 961)");
        $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 962");
        $cm_last = (int)$pdo->query('SELECT MAX(id) FROM notification_log')->fetchColumn();
        foreach ([1, 2] as $_) {
            bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode(['agent_key' => 'cm-router-key',
                'service_check_results' => [['monitor_id' => 962, 'running' => false, 'detail' => 'kresd'], ['monitor_id' => 964, 'running' => false, 'detail' => 'mosquitto']]]));
        }
        check('agent_service: dvě služby jednoho routeru jsou jedna zpráva, odeslaná hned', [
            $pdo->query("SELECT DISTINCT monitor_id, channel, (SELECT GROUP_CONCAT(g.monitor_id ORDER BY g.monitor_id) FROM notification_log_monitors g WHERE g.log_id = n.id)
                FROM notification_log n WHERE id > {$cm_last}")->fetchAll(PDO::FETCH_NUM),
            (int)$pdo->query('SELECT COUNT(*) FROM alert_queue')->fetchColumn()], [[[null, 'email', '962,964']], 0]);

        // An agent's report: its row says 'agent', its first 'up' is silent
        // (R160), and a missing process is down at once, as it always was.
        $cm_963_sent = $cm_sent(963);
        check('hlášení agenta: první up je tiché a řádek nese zdroj agent', [$cm_report('cm-server-key'), $cm_status(963), $cm_row(963)['source'] ?? null,
            $cm_sent(963) - $cm_963_sent, $cm_incidents(963)], [200, 'up', 'agent', 0, []]);
        $pdo->exec("UPDATE monitors SET monitored_processes = 'nginx' WHERE id = 963");
        $cm_report('cm-server-key', ['processes' => ['sshd']]);
        check('hlášení agenta: chybějící proces je výpadek hned (bez potvrzování) a otevře incident',
            [$cm_status(963), $cm_incidents(963)], ['down', ['investigating']]);
        $pdo->exec("UPDATE monitors SET status = 'unknown' WHERE id = 963");
        $cm_report('cm-server-key', ['processes' => ['sshd', 'nginx']]);
        check('hlášení agenta: návrat z unknown s otevřeným incidentem ho uzavře', [$cm_status(963), $cm_incidents(963)], ['up', ['resolved']]);
        // In a window the report's verdict is dropped and only its metrics
        // are kept. Cron announces the window, whoever comes first (R110).
        $pdo->exec("UPDATE monitors SET maintenance = 1 WHERE id = 963");
        $cm_963_rows = $cm_rows(963);
        $cm_report('cm-server-key', ['cpu' => 42.0, 'processes' => ['sshd']]);
        check('hlášení agenta v údržbě: stav ani historie se nemění, metriky ano',
            [$cm_status(963), $cm_rows(963) - $cm_963_rows, $cm_details(963)['cpu'] ?? null, $cm_incidents(963)], ['up', 0, 42, ['resolved']]);
        $cm_run(963, null);
        check('hlášení agenta v údržbě: údržbu ohlásí cron, jednou', [$cm_status(963), $cm_notes], ['maintenance', [[963, 'maintenance']]]);
    } finally {
        if ($cm_confirm === false) {
            $pdo->exec("DELETE FROM settings WHERE key_name = 'alert_confirm_failures'");
            unset($GLOBALS['system_settings']['alert_confirm_failures']);
        } else {
            bk_setting_set($pdo, 'alert_confirm_failures', (string)$cm_confirm);
        }
    }

    // One monitor's failure stays its own (bk_cron_check_all). An uncaught
    // exception used to end the whole script: nothing after it was checked,
    // no later step ran and the run looked like a dead cron.
    $pdo->exec("UPDATE monitors SET agent_key = NULL, status = 'down', last_details = NULL, last_checked = NULL WHERE id IN (950, 952, 953)");
    $ca_rows = fn (): array => $pdo->query("SELECT * FROM monitors WHERE id IN (950, 952, 953) ORDER BY id")->fetchAll();
    $ca_up = $cm_up(5.0);
    $ca_log = tempnam(sys_get_temp_dir(), 'bk_test_cron_log');
    $ca_log_was = ini_set('error_log', $ca_log);
    try {
        // The monitor in the middle fails with its transaction still open.
        $cm_notes = [];
        ob_start();
        $ca_failed = bk_cron_check_all($pdo, $ca_rows(), function (array $m) use ($pdo, $ca_up): array {
            if ((int)$m['id'] === 952) {
                $pdo->beginTransaction();
                $pdo->exec("UPDATE monitors SET name = 'nedokončený zápis' WHERE id = 952");
                throw new RuntimeException('neočekávaná chyba kontroly');
            }
            return $ca_up;
        }, $cm_notify);
        $ca_out = (string)ob_get_clean();
        check('cron: selhání jednoho monitoru vrátí jeho id', $ca_failed, [952]);
        check('cron: monitory kolem něj se zkontrolují', [$cm_status(950), $cm_status(953), $cm_notes], ['up', 'up', [[950, 'up'], [953, 'up']]]);
        $ca_stuck = $pdo->query("SELECT name, status, last_checked FROM monitors WHERE id = 952")->fetch();
        check('cron: jeho nedokončený zápis se vrátí a kontrola se nepřipíše', $ca_stuck, ['name' => 'Cron web', 'status' => 'down', 'last_checked' => null]);
        check('cron: další monitor nepíše do jeho transakce', $pdo->inTransaction(), false);
        check_true('cron: výstup běhu selhání jmenuje', str_contains($ca_out, 'kontrola monitoru #952 selhala'));
        $ca_logged = (string)file_get_contents($ca_log);
        check_true('cron: do logu jde důvod', str_contains($ca_logged, 'Kontrola monitoru 952 selhala: RuntimeException: neočekávaná chyba kontroly'));

        // A programming error is no Exception, and it must not end the run either.
        ob_start();
        $ca_failed = bk_cron_check_all($pdo, $ca_rows(), function (array $m): array {
            throw new TypeError('špatný typ');
        }, $cm_notify);
        ob_end_clean();
        check('cron: ani chyba programu běh neukončí, selžou jen zasažené', $ca_failed, [950, 952, 953]);
    } finally {
        ini_set('error_log', $ca_log_was === false ? '' : $ca_log_was);
        @unlink($ca_log);
    }
    // Back from the archive. Reports and signals were refused there, so the
    // silence says nothing yet: a restored monitor fell in the next run of
    // cron and everybody was told about an outage.
    $cm_ago = date('Y-m-d H:i:s', time() - 90 * 86400);
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, archived_at, agent_key, heartbeat_interval, heartbeat_grace, last_heartbeat, heartbeat_last_result) VALUES
        (965, 'Cron router z archivu', 'openwrt', 'cron-archiv.test', 'up', 'Test', '{$cm_ago}', 'cm-archive-key', NULL, NULL, NULL, NULL),
        (966, 'Cron úloha z archivu', 'heartbeat', '', 'down', 'Test', '{$cm_ago}', NULL, 3600, 300, '{$cm_ago}', 'fail')");
    $cm_set_details(965, ['agent_type' => 'openwrt', 'agent_last_seen' => time() - 90 * 86400, 'cpu' => 5]);
    api_post($base, 'action=unarchive_monitor', ['id' => 965], $cookie_jar);
    api_post($base, 'action=unarchive_monitor', ['id' => 966], $cookie_jar);
    check('obnovení z archivu zapíše, kdy k němu došlo, a co monitor věděl, nechá',
        [abs(time() - ($cm_details(965)['restored_at'] ?? 0)) < 60, $cm_details(965)['cpu'] ?? null, abs(time() - ($cm_details(966)['restored_at'] ?? 0)) < 60], [true, 5, true]);
    /** Both statuses and everything that was sent, so many minutes after the return. */
    $cm_after = function (int $minutes) use ($cm_set_details, $cm_details, $cm_run, $cm_status, &$cm_notes): array {
        $said = [];
        foreach ([965, 966] as $id) {
            $cm_set_details($id, ['restored_at' => time() - $minutes * 60] + $cm_details($id));
            $cm_run($id, null);
            $said = array_merge($said, $cm_notes);
        }
        return [$cm_status(965), $cm_status(966), $said];
    };
    check('cron: monitor obnovený z archivu hned nespadne a nic se neposílá', $cm_after(1), ['unknown', 'unknown', []]);
    [, $cm_hb] = api_get_auth($base, 'action=heartbeat_info&monitor_id=966', $cookie_jar);
    check('a údaje úlohy říkají totéž', [$cm_hb['state'] ?? null, str_contains((string)($cm_hb['stateReason'] ?? ''), 'v archivu')], ['unknown', true]);
    bk_update_reports_24h($pdo);
    check_true('router z archivu dluží hlášení jen od návratu, ne za celý den', ($cm_details(965)['reports_24h']['expected'] ?? 1440) <= 2);
    check('cron: když se nikdo neozve ani pak, je to výpadek', $cm_after(70), ['down', 'down', [[965, 'down'], [966, 'down']]]);
    bk_monitor_type_changed($pdo, 966);
    check('ani změna typu nezapomene, kdy byl monitor v archivu', count($cm_details(966)['unwatched'] ?? []), 1);

    // The statistics as well. From the return on, the time in the archive was
    // an outage of a server or a router, three days of it for this one. The
    // rows of finished days are written while it is still in there. The other
    // one was away for longer than any reading is kept.
    [$cm_left, $cm_long] = [time() - 3 * 86400, time() - 40 * 86400];
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, agent_key, created_at, archived_at) VALUES
        (967, 'Cron server z archivu', 'vps', 'cron-statistika.test', 'up', 'Test', 'cm-stat-key', FROM_UNIXTIME({$cm_long}), FROM_UNIXTIME({$cm_left})),
        (968, 'Cron router po letech', 'openwrt', 'cron-statistika.test', 'up', 'Test', NULL, FROM_UNIXTIME({$cm_long} - 86400), FROM_UNIXTIME({$cm_long}))");
    $cm_set_details(967, ['agent_type' => 'linux', 'agent_last_seen' => $cm_left]);
    $cm_set_details(968, ['agent_type' => 'openwrt', 'agent_last_seen' => $cm_long]);
    $pdo->exec('INSERT INTO monitor_logs (monitor_id, status, source, checked_at) VALUES '
        . implode(', ', array_map(fn (int $at): string => "(967, 'up', 'agent', FROM_UNIXTIME({$at}))", range($cm_left - 2 * 86400, $cm_left - 300, 300))));
    /** Whole hours of each kind in so many last days, now. */
    $cm_hours = function (int $id, int $days) use ($pdo): array {
        $seen = bk_uptime_segments_for($pdo, time() - $days * 86400, time(), [$id])[$id];
        $sum = bk_uptime_summary($seen['segments'], $seen['from'], $seen['to']);
        return array_map(fn (string $kind): int => (int)round($sum[$kind] / 3600), ['up' => 'up', 'silent' => 'silent', 'unmeasured' => 'unmeasured']);
    };
    /** The same from the rows of the days before today, once cron has written them over these. */
    $cm_day_hours = function (array $rows) use ($pdo): array {
        $pdo->beginTransaction();
        try {
            foreach ($rows as $row) {
                $pdo->prepare('INSERT INTO uptime_daily (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
            }
            bk_rollup_daily_uptime_time($pdo);
            $rows = $pdo->query('SELECT * FROM uptime_daily WHERE monitor_id = 967 AND day < CURDATE()')->fetchAll();
        } finally {
            $pdo->rollBack();
        }
        return [$rows, (int)round(array_sum(array_column($rows, 'secs_up')) / 3600), (int)round(array_sum(array_column($rows, 'secs_silent')) / 3600)];
    };
    check('v archivu: měřilo se do odchodu', $cm_hours(967, 5), ['up' => 48, 'silent' => 0, 'unmeasured' => 0]);
    [$cm_day_rows, $cm_day_up, $cm_day_silent] = $cm_day_hours([]);
    check('a dny do odchodu jsou zapsané', [$cm_day_up, $cm_day_silent], [48, 0]);
    api_post($base, 'action=unarchive_monitor', ['id' => 967], $cookie_jar);
    api_post($base, 'action=unarchive_monitor', ['id' => 968], $cookie_jar);
    check('po návratu: čas v archivu nikdo neměřil a výpadek to není', $cm_hours(967, 5), ['up' => 48, 'silent' => 0, 'unmeasured' => 72]);
    check('ani v zapsaných dnech', array_slice($cm_day_hours($cm_day_rows), 1), [48, 0]);
    check('ani když v něm byl déle, než se měření drží', $cm_hours(968, 29), ['up' => 0, 'silent' => 0, 'unmeasured' => 29 * 24]);
    // What the agent itself says about it does not count, and a report leaves the note alone.
    [$cm_code] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'],
        (string)json_encode(['agent_key' => 'cm-stat-key', 'agent_type' => 'linux', 'cpu' => 5, 'unwatched' => 5, 'restored_at' => 5]));
    check('hlášení agenta na tom nic nezmění', [$cm_code, count((array)($cm_details(967)['unwatched'] ?? []), COUNT_RECURSIVE), $cm_details(967)['restored_at'] > $cm_left],
        [200, 3, true]);
    $cm_set_details(968, ['restored_at' => time() - 5 * 3600, 'unwatched' => [[$cm_long, time() - 5 * 3600]]] + $cm_details(968));
    check('kdo se neozval ani pět hodin po návratu, má pět hodin výpadku', $cm_hours(968, 1), ['up' => 0, 'silent' => 5, 'unmeasured' => 19]);

    // After a pause of cron the days without it are counted, five days in any case.
    $cm_rolled = 1790000000;
    check('kolik dní zpátky se počítají denní hodnoty', array_map(fn (int|float $ago): int => bk_rollup_days(date('Y-m-d H:i:s', $cm_rolled - (int)($ago * 86400)), $cm_rolled), [0, 4, 5, 5.5, 12, 40]), [5, 5, 5, 6, 12, 29]);
    check('a když se to ještě nestalo, všechny celé', bk_rollup_days('', $cm_rolled), 29);

    // Whether the run may tell the watchdog that data is being collected.
    check('cron: otisk běhu se píše, když prošel aspoň jeden monitor, a v prázdné instalaci', [
        bk_cron_run_collected(3, 0), bk_cron_run_collected(3, 2), bk_cron_run_collected(0, 0),
    ], [true, true, true]);
    check('cron: běh, ve kterém neprošel žádný, se za běh nepočítá', bk_cron_run_collected(3, 3), false);
} finally {
    if ($cm_location === false) {
        $pdo->exec("DELETE FROM settings WHERE key_name = 'cron_location'");
        unset($GLOBALS['system_settings']['cron_location']);
    } else {
        bk_setting_set($pdo, 'cron_location', (string)$cm_location);
    }
    $cm_cleanup();
}

// --- last_details is a 64 KB TEXT column ----------------------------------
//
// Twelve pass-through lists of ~6.6 KB each (every one under the 8 KB
// per-key cap) add up to ~80 KB. That used to fail the UPDATE and, because
// the next report merged onto the same blob, every report after it.
$fat = [];
for ($i = 0; $i < 12; $i++) {
    $fat["bulk_list_$i"] = array_fill(0, 200, str_repeat('x', 30));
}
check('tlusté hlášení agent přijme', $post_agent($fat), 200);
$raw = (string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn();
check_true('details zůstaly validní JSON', json_decode($raw, true) !== null);
check_true('details se vešly do sloupce (<= 60 000 B)', strlen($raw) <= 60000 && strlen($raw) > 0);
$d = $lte_details();
check_true('skalární hodnoty přežily ořez (cpu z hlášení)', isset($d['cpu']));
check('a další hlášení po něm projde', $post_agent($wan_ok), 200);
// The lists are ballast of this case only. Left in place, the ~50 KB that
// survived the trim would decide what a much later report of the same router
// has to shed, so a later "nothing was dropped" check would test them.
$fat_d = json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode(array_diff_key($fat_d, $fat))]);

// The listening ports end up in last_details, so only port numbers may get
// there. A list with markup in it used to be stored as sent.
check('hlášení s nesmysly mezi porty agent přijme', $post_agent(['ports' => [443, '<img src=x onerror=alert(1)>', '22', 0, 70000, 443]]), 200);
check('uloží se jen čísla portů 1-65535, každé jednou', $lte_details()['ports'] ?? null, [22, 443]);
$post_agent(['ports' => null]);
check('seznam portů, který agent nepřečetl, se uloží jako neznámý, ne jako prázdný', [array_key_exists('ports', $lte_details()), $lte_details()['ports']], [true, null]);

$ch_agent = curl_init($base . '/agent_api.php');
curl_setopt_array($ch_agent, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($agent_payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_TIMEOUT => 20,
]);
$agent_body = (string)curl_exec($ch_agent);
$agent_code = (int)curl_getinfo($ch_agent, CURLINFO_RESPONSE_CODE);
check('hlášení agenta je přijato', $agent_code, 200);

$saved = $pdo->query("SELECT * FROM vps_metrics WHERE monitor_id = 2 ORDER BY id DESC LIMIT 1")->fetch();
check_true('vznikl řádek s metrikami', $saved !== false);
if ($saved) {
    check('latence WAN se uložila', round((float)$saved['wan_latency_ms'], 1), 18.4);
    check('latence DNS se uložila', round((float)$saved['dns_latency_ms'], 1), 7.2);
    check('záporná hodnota signálu se uložila', round((float)$saved['lte_rsrq'], 1), -11.5);
    check('baterie UPS se uložila', (int)round((float)$saved['ups_battery_pct']), 97);
    check('conntrack se uložil', (int)$saved['conntrack_count'], 1234);
    check('obsazená paměť se uložila', round((float)$saved['ram_used_mb'], 1), 812.5);
    check('počítadlo TCP retransmisí se uložilo', (int)$saved['tcp_retrans'], 500);

    // The core rule: what the agent did not send is NULL. A zero would claim
    // measured zero entropy, which is something else entirely.
    check_true('neposlaná entropie je NULL', $saved['entropy_avail'] === null);
    check_true('řetězec "null" od agenta je taky NULL', $saved['oom_kills'] === null);
    check_true('nezmíněná metrika je NULL', $saved['sqm_dropped'] === null);
}

// --- Counters draw as deltas in the chart --------------------------------
//
// A cumulative kernel value would only give a rising ramp.
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
foreach ([[100, 5], [150, 4], [220, 3], [60, 2], [90, 1]] as [$val, $mins_ago]) {
    $pdo->exec("INSERT INTO vps_metrics (monitor_id, tcp_retrans, checked_at)
                VALUES (2, {$val}, DATE_SUB(NOW(), INTERVAL {$mins_ago} MINUTE))");
}

[, $ctr] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=tcp_retrans&period=24h', $cookie_jar);
$ctr_values = array_map(fn($p) => $p[1], $ctr['points'] ?? []);
// 100→150→220 gives deltas of 50 and 70. Then the value drops to 60 (counter
// reset after a reboot) - that point is skipped rather than producing a negative
// spike or a false zero. Then 60→90, i.e. 30.
// JSON returns whole numbers as int, not float - hence integer expectations.
check('počítadlo se kreslí jako přírůstek', $ctr_values, [50, 70, 30]);
check_true('popisek přizná, že jde o přírůstek', str_contains((string)($ctr['label'] ?? ''), 'přírůstek'));

// An instantaneous metric must not be converted to deltas.
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (2, 30, DATE_SUB(NOW(), INTERVAL 2 MINUTE))");
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (2, 80, DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
[, $gauge] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=24h', $cookie_jar);
check('okamžitá metrika se kreslí tak, jak byla naměřena', array_map(fn($p) => $p[1], $gauge['points'] ?? []), [30, 80]);

// --- Data collection health ----------------------------------------------
//
// An external watchdog polls the endpoint, so it must be reachable without
// login and must not claim all is well when cron never ran.
[$code, $health] = api_get($base, 'action=collection_health');
check('collection_health je veřejný a vrací 200', $code, 200);
check_true('obsahuje příznak stale', array_key_exists('stale', $health ?? []));
check_true('bez běhu cronu je lastRunAt null', array_key_exists('lastRunAt', $health ?? []) && $health['lastRunAt'] === null);
check('bez běhu cronu je stale true, ne false', $health['stale'] ?? null, true);
check_true('bez běhu cronu se nehlásí stáří', array_key_exists('ageSecs', $health ?? []) && $health['ageSecs'] === null);

// --- Metric detail (Level 3) --------------------------------------------
//
// The period window used to be computed by two identical ternary expressions
// and two of the values came out wrong: `15m` returned an hour and `6h`
// returned twenty-four. The label in the UI therefore claimed something other
// than the chart showed. This is tested against real data, because no
// response-shape check can catch that kind of bug.
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
foreach ([5, 30, 200, 2000] as $ago) {
    $pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at)
                VALUES (2, 50, DATE_SUB(NOW(), INTERVAL {$ago} MINUTE))");
}

[, $m15] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=15m', $cookie_jar);
check('15m vrátí jen měření za posledních 15 minut', count($m15['points'] ?? []), 1);

[, $m6h] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=6h', $cookie_jar);
check('6h vrátí měření za šest hodin, ne za den', count($m6h['points'] ?? []), 3);

// The oldest point is 2000 minutes back, i.e. more than a day - it does not
// belong in the 24h window but does in the weekly one. That is what proves the
// window actually moves.
[, $m24h] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=24h', $cookie_jar);
check('24h nechá venku měření starší než den', count($m24h['points'] ?? []), 3);

[, $m7d] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=7d', $cookie_jar);
check('7d vrátí i to nejstarší', count($m7d['points'] ?? []), 4);

// The comparison curve in the chart is the same window shifted one period
// back, so `previous=1` must return exactly the points the current window
// leaves out. If the two shared even one point, the overlaid curves would
// claim two different measurements happened at the same moment.
[, $prev24] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=24h&previous=1', $cookie_jar);
check('previous=1 vrátí předchozí okno (jen měření staré 2000 minut)', count($prev24['points'] ?? []), 1);
check_true(
    'a nesdílí s aktuálním oknem ani jeden bod',
    empty(array_intersect(array_column($m24h['points'] ?? [], 0), array_column($prev24['points'] ?? [], 0)))
);
// All four measurements fall inside the week, so the week before it is empty.
// That is what proves the offset really is one whole period.
[, $prev7d] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=7d&previous=1', $cookie_jar);
check('previous=1 pro týden sahá do předminulého týdne', count($prev7d['points'] ?? []), 0);

// Context for the metric detail page.
[$code, $detail] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=cpu', $cookie_jar);
check('metric_detail vrací 200', $code, 200);
check('a ví, o který monitor jde', $detail['monitor']['name'] ?? null, 'Router bez metrik');
check('a jak se metrika jmenuje', isset($detail['metric']['label']), true);
check_true('prahy jsou v odpovědi vždy', array_key_exists('thresholds', $detail ?? []));
// The schema gives a monitor a default cpu_threshold of 90, so a band SHOULD
// be drawn. The warning zone sits 15 points below critical - as in the legacy page.
check('kritická mez jde z prahu monitoru', $detail['thresholds']['critical'], 90);
check('varovné pásmo je 15 bodů pod ní', $detail['thresholds']['warning'], 75);

// A metric with no configurable threshold gets no band - a coloured zone would
// pretend a limit nobody ever defined.
// Beware `?? 'missing'`: null would fall through it and the test would report
// success even if the field were absent entirely. Hence array_key_exists and
// direct access.
[, $no_thr] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=load1', $cookie_jar);
check_true('metrika bez prahu má pole thresholds', array_key_exists('critical', $no_thr['thresholds'] ?? []));
check('a pásmo nekreslí', $no_thr['thresholds']['critical'], null);

// Related metrics only where the monitor actually reports them. Monitor 2 has
// only cpu_usage filled in, so the list must be empty (cpu is the one shown).
check('nenabízí proklik do metrik bez dat', $detail['related'] ?? null, []);

[$code] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=neexistujici', $cookie_jar);
check('neznámá metrika vrací 404, ne prázdnou stránku', $code, 404);

[$code] = api_get_auth($base, 'action=metric_detail&monitor_id=99999&metric=cpu', $cookie_jar);
check('neznámý monitor vrací 404', $code, 404);

// --- Process history: what was running when the metric spiked -----------
//
// The agents have sent these rankings every minute for a long time, but they
// only ever landed in last_details where the next report overwrote them. The
// chart could show that CPU hit 90 % at 19:40 and never what caused it.
$pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb)
            VALUES (2, DATE_SUB(NOW(), INTERVAL 3 MINUTE), 'cpu', 'hostapd', 1234, 87.5, 12.5)");
$pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb)
            VALUES (2, DATE_SUB(NOW(), INTERVAL 3 MINUTE), 'cpu', 'kresd', 2345, 12.0, NULL)");
// Outside the window - must not appear in the answer.
$pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb)
            VALUES (2, DATE_SUB(NOW(), INTERVAL 5 HOUR), 'cpu', 'davno-pryc', 999, 99.0, 1.0)");

$now_ts = time();
[$code, $ph] = api_get_auth($base, 'action=process_history&monitor_id=2&kind=cpu&at=' . $now_ts . '&radius=10', $cookie_jar);
check('process_history vrací 200', $code, 200);
// Process names and PIDs are for signed-in accounts only (owner's decision).
[$ph_anon_code] = api_get($base, 'action=process_history&monitor_id=2&kind=cpu&at=' . $now_ts . '&radius=10');
check('process_history bez přihlášení je odmítnut', $ph_anon_code, 401);
check('vrátí jen procesy z okna', count($ph['samples'] ?? []), 2);
check('nejvyšší je první', $ph['samples'][0]['name'] ?? null, 'hostapd');
check('a se svou hodnotou CPU', $ph['samples'][0]['cpuPct'] ?? null, 87.5);

// An unmeasured dimension stays null. A zero would claim "measured, the process
// used nothing" - different from "the agent did not report it for this one".
$kresd = null;
foreach ($ph['samples'] as $sample) {
    if ($sample['name'] === 'kresd') { $kresd = $sample; }
}
check_true('proces bez údaje o paměti je v odpovědi', $kresd !== null);
check('a paměť má null, ne nulu', $kresd['ramMb'], null);

check_true('odpověď přiznává, jestli je sběr zapnutý', array_key_exists('enabled', $ph ?? []));
check('bez prořezání je pruned false', $ph['pruned'] ?? null, false);

// An empty window is not the same as collection turned off - the client must tell them apart.
[, $ph_empty] = api_get_auth($base, 'action=process_history&monitor_id=2&kind=cpu&at=' . ($now_ts - 86400 * 3) . '&radius=5', $cookie_jar);
check('okno bez záznamů vrátí prázdno, ne chybu', $ph_empty['samples'] ?? null, []);
check('a pořád hlásí, že sběr běží', $ph_empty['enabled'] ?? null, true);
// R120: "pruned" came only from the rows returned, so an empty window of a
// thinned stretch said "nothing ran" instead of "only peaks were kept".
$ph_set = $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('process_history_peak_after_days', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
$ph_set->execute(['2']);
[, $ph_thin] = api_get_auth($base, 'action=process_history&monitor_id=2&kind=cpu&at=' . ($now_ts - 86400 * 3) . '&radius=5', $cookie_jar);
[, $ph_recent] = api_get_auth($base, 'action=process_history&monitor_id=2&kind=cpu&at=' . $now_ts . '&radius=10', $cookie_jar);
check('prázdné okno ve prořezané době je pruned, čerstvé ne', [$ph_thin['samples'] ?? null, $ph_thin['pruned'] ?? null, $ph_recent['pruned'] ?? null], [[], true, false]);
$ph_set->execute(['0']);

[$code] = api_get_auth($base, 'action=process_history&monitor_id=2&kind=cpu', $cookie_jar);
check('bez času vrací 400, ne prázdný seznam', $code, 400);

// --- Executive summary: how long, and because of what --------------------
//
// The summary used to say "X is online. No current issues detected." and
// nothing else - true, but it fit on the page without telling you anything the
// rest of it did not. A threshold breach is only meaningful with a duration
// ("above 85 % for 18 minutes", not "at 91 % right now") and with the process
// behind it, and both are computable from data we already store.
// R199: a gap in the measurements was counted as time above the threshold,
// and a NULL ended the run as if it were below it.
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
$dab_ins = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage, checked_at) VALUES (2, ?, 40, 50, NOW() - INTERVAL ? MINUTE)");
foreach ([[95, 0], [null, 1], [95, 2], [95, 4], [95, 180], [95, 182], [20, 184]] as [$dab_cpu, $dab_ago]) {
    $dab_ins->execute([$dab_cpu, $dab_ago]);
}
check('doba nad prahem skončí na mezeře v měření, ne na řádku bez hodnoty', bk_metric_duration_above($pdo, 2, 'cpu_usage', 90.0), 4);
check('hodnota přesně na mezi se počítá, jako u upozornění', [bk_metric_duration_above($pdo, 2, 'cpu_usage', 95.0), bk_metric_duration_above($pdo, 2, 'cpu_usage', 95.1)], [4, null]);
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
$dab_ins->execute([95, 60]);
check('poslední měření je hodinu staré: dobu nad prahem nikdo nezná', bk_metric_duration_above($pdo, 2, 'cpu_usage', 90.0), null);

$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
$pdo->exec("DELETE FROM process_samples WHERE monitor_id = 2");

// Ten minutes above the threshold, below it before.
for ($i = 14; $i >= 0; $i--) {
    $val = $i <= 10 ? 91 : 20;
    $st = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at)
                         VALUES (2, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
    $st->execute([$val, $i]);
}

$pressure = bk_metric_pressure($pdo, 2, 'cpu_usage', 85.0);
check_true('tlak nad prahem se rozpozná', $pressure !== null);
check('a trvá deset minut, ne patnáct', $pressure['minutes'], 10);
check('aktuální hodnota sedí', $pressure['current'], 91.0);

// The sentence of the summary, with whatever loads the machine.
$pdo->exec("UPDATE vps_metrics SET cpu_usage = 91.4 WHERE monitor_id = 2 ORDER BY checked_at DESC LIMIT 1");
$pdo->exec("INSERT INTO process_samples (monitor_id, kind, name, cpu_pct, ram_mb, sampled_at) VALUES (2, 'cpu', 'ffmpeg', 61.5, 200, DATE_SUB(NOW(), INTERVAL 5 MINUTE))");
$ps_said = fn (string $lang): ?string => bk_with_email_lang($lang, fn (): ?string => bk_summary_pressure_line($pdo,
    ['id' => 2, 'type' => 'openwrt', 'cpu_threshold' => 90], ['load1' => 2.85, 'wifi_clients_count' => 3]));
check('a věta o něm má čísla podle jazyka', [$ps_said('cs'), $ps_said('en')], [
    'CPU je na 91,4 % už 10 min. Nejvíc zatěžuje ffmpeg (61,5 %). load 2,85, Wi-Fi klientů 3.',
    'CPU has been at 91.4 % for 10 min. The heaviest user is ffmpeg (61.5 %). load 2.85, 3 Wi-Fi clients.',
]);

// A value below the threshold is not pressure, even if a spike came before.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (2, 30, NOW())");
check('po poklesu se tlak nehlásí', bk_metric_pressure($pdo, 2, 'cpu_usage', 85.0), null);

// A single measurement is not a duration.
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (2, 99, NOW())");
check('jeden vzorek se nevydává za trvání', bk_metric_pressure($pdo, 2, 'cpu_usage', 85.0), null);

// The column name goes into SQL, so only list members may pass.
check('neznámý sloupec se odmítne', bk_metric_pressure($pdo, 2, 'cpu_usage; DROP TABLE monitors', 85.0), null);

// --- Knowledge tips: the threshold comes from the monitor's settings ------
//
// Tips had limits of their own (CPU 80/50, disk 90/70) beside those of the
// alerts, the charts and the lists: four opinions on "too high".
require_once $root . '/lang.php';

$details_85 = ['cpu' => 85, 'top_cpu_processes' => [['name' => 'hostapd', 'cpu' => 61.0, 'ram_mb' => 8.0]]];

// Threshold 95: 85 % sits below it, no critical tip may appear.
$mon_high = ['id' => 2, 'name' => 'R', 'status' => 'up', 'type' => 'openwrt', 'cpu_threshold' => 95];
$tips_high = bk_get_knowledge_tips($mon_high, $details_85, [], 'up', [], $pdo);
$crit_high = array_filter($tips_high, fn($t) => $t['severity'] === 'critical');
check('s prahem 95 se při 85 % nekřičí', count($crit_high), 0);

// Threshold 80: the same measurement sits above it.
$mon_low = ['id' => 2, 'name' => 'R', 'status' => 'up', 'type' => 'openwrt', 'cpu_threshold' => 80];
$tips_low = bk_get_knowledge_tips($mon_low, $details_85, [], 'up', [], $pdo);
$crit_low = array_filter($tips_low, fn($t) => $t['severity'] === 'critical');
check_true('s prahem 80 kritický tip vznikne', count($crit_low) > 0);

// And it names the culprit - the sentence exists for that.
$text = implode(' ', array_column($crit_low, 'text'));
check_true('a jmenuje viníka', str_contains($text, 'hostapd'));

// From the limit on it is critical as the alert is, from 15 points below it a
// warning as in the app, and nothing under that. The defaults are the alerts'.
$tip_levels = fn (array $limits, array $details): array => array_column(array_filter(
    bk_get_knowledge_tips(['id' => 2, 'name' => 'R', 'status' => 'up', 'type' => 'openwrt'] + $limits, $details, [], 'up', [], $pdo),
    fn (array $tip): bool => preg_match('/_(cpu|ram|hdd)_high$/', $tip['kind']) === 1), 'severity', 'kind');
check('bez nastavených mezí platí ty, které má upozornění: 90, 95 a 90 %', [
    $tip_levels([], ['cpu' => 74.9, 'ram' => 79.9, 'hdd' => 74]), $tip_levels([], ['cpu' => 75, 'ram' => 80, 'hdd' => 89.9]), $tip_levels([], ['cpu' => 90, 'ram' => 95, 'hdd' => 90]),
], [[], ['knowledge_tip_cpu_high' => 'warn', 'knowledge_tip_ram_high' => 'warn', 'knowledge_tip_hdd_high' => 'warn'],
    ['knowledge_tip_cpu_high' => 'critical', 'knowledge_tip_ram_high' => 'critical', 'knowledge_tip_hdd_high' => 'critical']]);
check('nastavená mez platí stejně, i když se rovná staré konstantě', [
    $tip_levels(['hdd_threshold' => 70], ['hdd' => 70]), $tip_levels(['hdd_threshold' => 70], ['hdd' => 55]), $tip_levels(['cpu_threshold' => 80], ['cpu' => 60]),
], [['knowledge_tip_hdd_high' => 'critical'], ['knowledge_tip_hdd_high' => 'warn'], []]);
check('CPU v minutě vlastního testu rychlosti je ten test, paměť a disk ne', $tip_levels([], ['speedtest_active' => true, 'cpu' => 99, 'ram' => 96, 'hdd' => 91]),
    ['knowledge_tip_ram_high' => 'critical', 'knowledge_tip_hdd_high' => 'critical']);

// A server that has fallen keeps the TPS of its last good check.
$tps_tips = fn (string $status): int => count(bk_get_knowledge_tips(['id' => 2, 'name' => 'Hra', 'type' => 'minecraft'], ['tps_1m' => 12.5], [], $status, [], $pdo));
check('nízké TPS je nález běžícího serveru, ne spadlého', [$tps_tips('up'), $tps_tips('down')], [1, 0]);
$tps_said = fn (string $lang, float $tps): string => bk_with_email_lang($lang, fn (): string => preg_match('~\([^)]*\)~',
    bk_get_knowledge_tips(['id' => 2, 'name' => 'Hra', 'type' => 'minecraft'], ['tps_1m' => $tps], [], 'up', [], $pdo)[0]['text'], $m) ? $m[0] : '');
check('a jeho čísla píše jazyk čtenáře, u varování i u kritického', [$tps_said('cs', 12.5), $tps_said('cs', 18.25), $tps_said('en', 12.5), $tps_said('en', 18.25)],
    ['(12,50 / 20,0)', '(18,25 / 20,0)', '(12.50 / 20.0)', '(18.25 / 20.0)']);

// Btrfs keeps its count on the disk for good. The finding stayed critical
// for an error of last year.
$kt_btrfs = fn (array $details): array => array_column(array_filter(
    bk_get_knowledge_tips(['id' => 2, 'type' => 'openwrt', 'status' => 'up'], $details + ['agent_last_seen' => time()], [], 'up', [], $pdo),
    fn (array $tip): bool => $tip['kind'] === 'knowledge_tip_btrfs_errors'), 'text');
check('nález o Btrfs trvá týden po poslední nové chybě', array_map(fn (array $d): int => count($kt_btrfs($d)), [
    ['btrfs_errors' => 3, 'btrfs_seen' => ['errors' => 3, 'at' => time() - 6 * 86400]],
    ['btrfs_errors' => 3, 'btrfs_seen' => ['errors' => 3, 'at' => time() - 8 * 86400]],
    ['btrfs_errors' => null, 'btrfs_seen' => ['errors' => 3, 'at' => time() - 86400]],
    ['btrfs_errors' => 0, 'btrfs_seen' => ['errors' => 0, 'at' => null]],
    ['btrfs_errors' => 3],
    ['btrfs_errors' => null],
]), [1, 0, 1, 0, 1, 0]);
check_true('a říká počet i jak počítadlo vynulovat', str_contains($kt_btrfs(['btrfs_errors' => 3])[0], 'celkem 3.')
    && str_contains($kt_btrfs(['btrfs_errors' => 3])[0], 'btrfs device stats -z /'));

// R15: "DNS dotazů: 0" stood for a count nobody measured.
$dns_details = ['cpu' => 85, 'top_cpu_processes' => [['name' => 'dnsmasq', 'cpu' => 72.0, 'ram_mb' => 4.0]]];
$dns_tips = fn (array $extra): string => implode(' | ', array_column(bk_get_knowledge_tips($mon_high, $dns_details + $extra, [], 'up', [], $pdo), 'text'));
check_true('tip pro dnsmasq bez změřeného počtu dotazů žádný počet nevymyslí',
    str_contains($dns_tips([]), 'dnsmasq') && !str_contains($dns_tips([]), 'DNS dotazů'));
// R130: the count is dnsmasq's counter since its start, and the tip says so.
check_true('změřený počet dotazů tip uvede i s tím, odkdy se počítá', str_contains($dns_tips(['dns_queries' => 9000]), 'DNS dotazů od startu dnsmasq: 9000'));
// R47: "Wi-Fi klientů: 0" when no radio reported a count.
$hostapd_tips = fn (array $extra): string => implode(' | ', array_column(bk_get_knowledge_tips($mon_high, $details_85 + $extra, [], 'up', [], $pdo), 'text'));
check_true('tip pro hostapd bez nahlášeného počtu klientů žádný počet nevymyslí',
    str_contains($hostapd_tips(['wifi_radios' => [['band' => '5GHz', 'clients' => null]]]), 'hostapd')
    && !str_contains($hostapd_tips(['wifi_radios' => [['band' => '5GHz', 'clients' => null]]]), 'Wi-Fi klientů'));
check_true('nahlášený počet tip sečte', str_contains($hostapd_tips(['wifi_radios' => [['clients' => 3], ['clients' => null], ['clients' => '2']]]), 'Wi-Fi klientů: 5'));
// R261: the SSL tip had its own 14/30 days instead of ssl_alert_days, and
// called an expired certificate "brzy expiruje".
$ssl_mon = ['id' => 2, 'name' => 'W', 'status' => 'up', 'type' => 'web'];
$ssl_tip = function (int $days, string $alert_days) use ($ssl_mon, $pdo): string {
    $GLOBALS['system_settings']['ssl_alert_days'] = $alert_days;
    // null enabled metrics = every area on. [] would switch the SSL card off.
    $tips = bk_get_knowledge_tips($ssl_mon, [], ['tls' => ['ok' => true, 'cert' => ['days_remaining' => $days]]], 'up', null, $pdo);
    unset($GLOBALS['system_settings']['ssl_alert_days']);
    $ssl = array_values(array_filter($tips, fn ($t) => str_contains((string)$t['text'], 'ertifikát')));
    return $ssl ? $ssl[0]['severity'] . ':' . (str_contains((string)$ssl[0]['text'], 'vypršel') ? 'expired' : 'expiring') : 'none';
};
check('tip SSL se řídí nastavením ssl_alert_days a prošlý certifikát nazve prošlým',
    [$ssl_tip(20, '21'), $ssl_tip(20, '7'), $ssl_tip(40, '14'), $ssl_tip(0, '14'), $ssl_tip(-1, '14')],
    ['critical:expiring', 'none', 'none', 'critical:expiring', 'critical:expired']);

// R260: WireGuard's counters are totals since the tunnel came up, not
// "Průchod", and a tunnel without them read "RX 0 MB / TX 0 MB".
$wg_details = ['cpu' => 85, 'top_cpu_processes' => [['name' => 'wireguard', 'cpu' => 70.0, 'ram_mb' => 2.0]]];
$wg_tips = fn (array $extra): string => implode(' | ', array_column(bk_get_knowledge_tips($mon_high, $wg_details + $extra, [], 'up', [], $pdo), 'text'));
check_true('tip pro WireGuard bez čítačů žádné MB nevymyslí',
    str_contains($wg_tips(['wireguard_peers' => [['rx_bytes' => null]]]), 'WireGuard') && !str_contains($wg_tips(['wireguard_peers' => [['rx_bytes' => null]]]), 'MB'));
check_true('s čítači řekne, že jde o přenos od spuštění, ne průchod',
    str_contains($wg_tips(['wireguard_peers' => [['rx_bytes' => 10485760, 'tx_bytes' => 5242880]]]), 'Přeneseno od spuštění tunelů: RX 10 MB / TX 5 MB')
    && !str_contains($wg_tips(['wireguard_peers' => [['rx_bytes' => 10485760, 'tx_bytes' => 5242880]]]), 'Průchod'));

// The summary must not contradict itself in one breath.
//
// The first version said "No current problems detected." immediately followed
// by "CPU has been at 91 % for 18 min." - the calm sentence was assembled
// before the pressure was even computed. Caught on a demo with real data, not by reasoning.
// The summary composes sentences via t(), so without the dictionary it dies
// on an undefined function - the same trap cron.php and agent_api.php already took.
require_once $root . '/lang.php';
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
for ($i = 12; $i >= 0; $i--) {
    $st = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at)
                         VALUES (2, 91, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
    $st->execute([$i]);
}
$mon = ['id' => 2, 'name' => 'Router', 'status' => 'up', 'type' => 'openwrt', 'cpu_threshold' => 85];
$text = bk_build_executive_summary($mon, null, [], [], [], $pdo, []);
check_true('shrnutí hlásí tlak', str_contains($text, '91'));
check_false('a netvrdí zároveň, že je klid', str_contains($text, 'Žádné aktuální problémy'));

// Without pressure that sentence MUST appear, or the summary would stay silent.
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2");
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (2, 10, NOW())");
$calm = bk_build_executive_summary($mon, null, [], [], [], $pdo, []);
check_true('bez tlaku se přizná klid', str_contains($calm, 'Žádné aktuální problémy'));
// W2-2: the asset page's sentence leaves the concern and the all-clear to the findings list below it.
$tip = [['severity' => 'critical', 'text' => 'Disk je plný.']];
check_true('souhrn pro e-mail a starou stránku jmenuje hlavní starost', str_contains(bk_build_executive_summary($mon, null, $tip, [], [], $pdo, []), 'Disk je plný.'));
$only_state = bk_build_executive_summary($mon, null, $tip, [], [], $pdo, [], false);
check_false('statusSentence starost neopakuje (je hned pod ním v nálezech)', str_contains($only_state, 'Disk je plný.'));
check_false('a ani netvrdí klid, ten řekne seznam nálezů', str_contains($only_state, 'Žádné aktuální problémy'));
check_true('stav v něm zůstane', $only_state !== '' && str_contains($only_state, 'Router'));

$pdo->exec("DELETE FROM process_samples WHERE monitor_id = 2");
$pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, cpu_pct, ram_mb)
            VALUES (2, DATE_SUB(NOW(), INTERVAL 5 MINUTE), 'cpu', 'hostapd', 61.0, 12.0)");
$pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, cpu_pct, ram_mb)
            VALUES (2, DATE_SUB(NOW(), INTERVAL 5 MINUTE), 'cpu', 'kresd', 8.0, 30.0)");

$top = bk_top_process_in_window($pdo, 2, time() - 600, time(), 'cpu');
check('viník se najde', $top['name'] ?? null, 'hostapd');
check('i s hodnotou', $top['cpu'] ?? null, 61.0);

// Outside the window nothing is invented - process history is young and an
// older spike simply cannot be explained.
check('mimo okno se nehádá', bk_top_process_in_window($pdo, 2, time() - 86400 * 5, time() - 86400 * 4, 'cpu'), null);

// --- Set password from an invite token -----------------------------------
//
// The React page /app/set-password posts here. The token is consumed on first
// success, and an invalid token gets the same answer as an expired one.
// A browser of its own: a new password ends every sign-in of the account.
$sp_jar = tempnam(sys_get_temp_dir(), 'bk_test_sp');
$sp_hash_before = $pdo->query("SELECT password_hash FROM users WHERE id = 1")->fetchColumn();
$invite_token = bin2hex(random_bytes(24));
$pdo->prepare("UPDATE users SET password_reset_token_hash = ?, password_reset_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = 1")
    ->execute([hash('sha256', $invite_token)]);

[$code, $sp_short] = api_post($base, 'action=set_password', ['token' => $invite_token, 'password' => 'kratke'], $sp_jar);
check('krátké heslo vrací 400 a o odkazu nic netvrdí', [$code, $sp_short['code'] ?? null], [400, null]);

[$code, $sp_unknown] = api_post($base, 'action=set_password', ['token' => 'neexistujici-token', 'password' => 'NoveHeslo123!'], $sp_jar);
check('cizí token vrací 400 a kód, podle kterého stránka nabídne nový odkaz', [$code, $sp_unknown['code'] ?? null], [400, 'link_refused']);
// An invitation opened after its 48 hours.
$pdo->exec('UPDATE users SET password_reset_expires = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE id = 1');
[$code, $sp_late] = api_post($base, 'action=set_password', ['token' => $invite_token, 'password' => 'NoveHeslo123!'], $sp_jar);
check('prošlý token dostane tutéž odpověď jako cizí', [$code, $sp_late], [400, $sp_unknown]);
$pdo->exec('UPDATE users SET password_reset_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = 1');

[$code, $sp_ok] = api_post($base, 'action=set_password', ['token' => $invite_token, 'password' => 'NoveHeslo123!'], $sp_jar);
check('platný token nastaví heslo', $code, 200);
check_true('a hlásí úspěch', !empty($sp_ok['success']));

// The token was consumed - a second use must fail.
[$code] = api_post($base, 'action=set_password', ['token' => $invite_token, 'password' => 'JineHeslo123!'], $sp_jar);
check('spotřebovaný token vrací 400', $code, 400);

// And the new password can log in (into a new session, so the admin's stays intact).
$login_jar2 = tempnam(sys_get_temp_dir(), 'bk_test_c2');
[$code, $relog] = api_post($base, 'action=login', ['username' => 'admin', 'password' => 'NoveHeslo123!'], $login_jar2);
check_true('nové heslo funguje pro přihlášení', $code === 200 && !empty($relog['success']));
// Back to the stored hash itself, so the suite's own session is of this password again.
$pdo->prepare("UPDATE users SET password_hash = ? WHERE id = 1")->execute([$sp_hash_before]);
@unlink($login_jar2);

// --- update_profile: the e-mail asks for the password ---------------------
//
// A password reset goes to this address, so a stolen session that could change
// it could take the account.
// A signed-in session whose password is $ago seconds old, or never given
// (R356): made in a child PHP that loads the app like a request does, with
// $extra put into the session too. Returns its cookie jar and CSRF token.
$rs_session = function (?int $ago, int $uid = 1, string $username = 'admin', array $extra = [], string $role = 'admin') use ($root): array {
    $php = 'require ' . var_export($root . '/bootstrap.php', true) . ';'
        . '$_SESSION["admin_logged_in"] = true; $_SESSION["admin_id"] = ' . $uid . ';'
        . 'bk_session_password_set(' . $uid . ', (string)$pdo->query("SELECT password_hash FROM users WHERE id = ' . $uid . '")->fetchColumn());'
        . '$_SESSION["admin_username"] = ' . var_export($username, true) . ';'
        . '$_SESSION["admin_role"] = ' . var_export($role, true) . ';'
        . ($ago !== null ? '$_SESSION["reauth_at"] = time() - ' . $ago . ';' : '')
        . 'foreach (' . var_export($extra, true) . ' as $k => $v) { $_SESSION[$k] = $v; }'
        . 'echo json_encode(["sid" => session_id(), "csrf" => bk_csrf_token()]);';
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($php) . ' 2>&1', $out);
    $res = json_decode((string)end($out), true);
    $jar = (string)tempnam(sys_get_temp_dir(), 'bk_test_rs');
    file_put_contents($jar, "127.0.0.1\tFALSE\t/\tFALSE\t0\tPHPSESSID\t" . (string)($res['sid'] ?? '') . "\n");
    return [$jar, (string)($res['csrf'] ?? '')];
};
// Nobody knows which password a session from before the mark was signed in
// with, so it ends, also on the pages that ask for the session by themselves.
$rs_sees = fn (string $jar): array => [(bool)(api_get_auth($base, 'action=session', $jar)[1]['authenticated'] ?? null),
    $page_get('/health.php?format=json', $jar)[0], api_get_auth($base, 'action=install_cron', $jar)[0]];
check('přihlášení, o kterém se neví, jakým heslem vzniklo, skončí',
    [$rs_sees($rs_session(null)[0]), $rs_sees($rs_session(null, 1, 'admin', ['admin_password_mark' => null])[0])], [[true, 200, 200], [false, 403, 409]]);
$up_row = $pdo->query("SELECT email, phone, sms_notifications, whatsapp_notifications, email_lang FROM users WHERE id = 1")->fetch();
$up_email = fn (): string => (string)$pdo->query("SELECT email FROM users WHERE id = 1")->fetchColumn();
$up_audits = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'email_changed' AND target_id = 1")->fetchColumn();
$up_was = $up_row['email'];
$up_audits_was = $up_audits();
// Without the field and without a password from the last ten minutes the
// server asks for it (R356). The main jar signed in with a password, so its
// window is open, hence a session of its own.
[$up_jar, $up_csrf] = $rs_session(null);
$up_closed = api_post($base, 'action=update_profile', ['email' => 'unos@example.test'], $up_jar, $up_csrf);
check('změna e-mailu bez hesla neprojde', [$up_closed[0], $up_closed[1]['code'] ?? null, $up_email()], [403, 'reauth_required', $up_was]);
@unlink($up_jar);
[$code] = api_post($base, 'action=update_profile', ['email' => 'unos@example.test', 'oldPassword' => 'spatne-heslo'], $cookie_jar);
check('se špatným heslem taky ne', [$code, $up_email()], [400, $up_was]);
[$code] = api_post($base, 'action=update_profile', ['email' => $up_was, 'phone' => '+420111222333'], $cookie_jar);
check('stejný e-mail heslo nechce, ostatní se uloží',
    [$code, $pdo->query("SELECT phone FROM users WHERE id = 1")->fetchColumn(), $up_audits()], [200, '+420111222333', $up_audits_was]);
[$code] = api_post($base, 'action=update_profile', ['email' => 'novy@example.test', 'oldPassword' => $bk_test_admin_password], $cookie_jar);
check('se správným heslem se e-mail změní a zapíše do auditu', [$code, $up_email(), $up_audits()], [200, 'novy@example.test', $up_audits_was + 1]);
[$code] = api_post($base, 'action=update_profile', ['email' => 'okno@example.test'], $cookie_jar);
check('heslo z přihlášení před chvílí stačí i s prázdným polem', [$code, $up_email()], [200, 'okno@example.test']);
$pdo->prepare("UPDATE users SET email = ?, phone = ?, sms_notifications = ?, whatsapp_notifications = ?, email_lang = ? WHERE id = 1")
    ->execute(array_values($up_row));

// --- TOTP enrollment ------------------------------------------------------
//
// Two steps: the secret lives in the session until a code proves the QR
// scanned. The test computes a real code with the same bk_totp_calculate the
// server verifies with.
// A second session of the same account starts its own setup first, as a tab
// left open would.
$ts_jar = tempnam(sys_get_temp_dir(), 'bk_test_ts');
[, $ts_login] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password], $ts_jar, '');
$ts_csrf = (string)($ts_login['csrfToken'] ?? '');
[, $ts_other] = api_post($base, 'action=totp_setup', [], $ts_jar, $ts_csrf);
// R208: the label read a session key nothing sets, so every account was
// "…:admin" in the authenticator. Renamed for the call, so "admin" cannot pass.
$pdo->exec("UPDATE users SET username = 'pepa_r208' WHERE id = 1");
[$code, $ts] = api_post($base, 'action=totp_setup', [], $cookie_jar);
$pdo->exec("UPDATE users SET username = 'admin' WHERE id = 1");
check('totp_setup vrací 200', $code, 200);
check_true('a secret', !empty($ts['secret']));
check_true('a otpauth URI', str_starts_with($ts['otpauthUri'] ?? '', 'otpauth://totp/'));
check_true('štítek v aplikaci nese jméno účtu', str_contains((string)($ts['otpauthUri'] ?? ''), ':pepa_r208?secret='));

// A wrong code must not enable 2FA.
[$code] = api_post($base, 'action=totp_confirm', ['code' => '000000', 'password' => $bk_test_admin_password], $cookie_jar);
check('špatný kód vrací 400', $code, 400);
$totp_row = $pdo->query("SELECT totp_enabled FROM users WHERE id = 1")->fetchColumn();
check('a 2FA zůstává vypnuté', (int)$totp_row, 0);

// The right code computed from the same secret.
$valid_code = bk_totp_calculate($ts['secret'], (int)floor(time() / 30));
// Not without the password: a stolen session must not put its own authenticator on.
[$code] = api_post($base, 'action=totp_confirm', ['code' => $valid_code, 'password' => 'spatne-heslo'], $cookie_jar);
check('správný kód se špatným heslem 2FA nezapne', [$code, (int)$pdo->query("SELECT totp_enabled FROM users WHERE id = 1")->fetchColumn()], [400, 0]);
// Without a password and without one from the last ten minutes (R356), in a
// session of its own that holds the same pending secret.
[$ts_cj, $ts_cc] = $rs_session(null, 1, 'admin', ['totp_pending_secret' => $ts['secret']]);
$ts_closed = api_post($base, 'action=totp_confirm', ['code' => $valid_code], $ts_cj, $ts_cc);
check('správný kód bez hesla 2FA nezapne a zeptá se na heslo',
    [$ts_closed[0], $ts_closed[1]['code'] ?? null, (int)$pdo->query("SELECT totp_enabled FROM users WHERE id = 1")->fetchColumn()],
    [403, 'reauth_required', 0]);
@unlink($ts_cj);
// 2FA was on before its recovery codes were stored: when that failed, the page
// showed an error and the next sign-in wanted a code, with none to fall back on.
$pdo->exec('RENAME TABLE totp_recovery_codes TO totp_recovery_codes_away');
[$code] = api_post($base, 'action=totp_confirm', ['code' => $valid_code, 'password' => $bk_test_admin_password], $cookie_jar);
$pdo->exec('RENAME TABLE totp_recovery_codes_away TO totp_recovery_codes');
check('bez uložených záložních kódů se 2FA nezapne a kód zůstane nepoužitý',
    [$code, $pdo->query('SELECT totp_enabled, totp_secret, totp_last_step FROM users WHERE id = 1')->fetch(PDO::FETCH_NUM)],
    [500, [0, null, null]]);
[$code, $tc] = api_post($base, 'action=totp_confirm', ['code' => $valid_code, 'password' => $bk_test_admin_password], $cookie_jar);
check('správný kód 2FA zapne', $code, 200);
check('v databázi je zapnuto', (int)$pdo->query("SELECT totp_enabled FROM users WHERE id = 1")->fetchColumn(), 1);
check('a kód, kterým se aplikace potvrdila, je použitý',
    bk_totp_code_step($ts['secret'], $valid_code) === null // the window has moved on meanwhile
        || bk_totp_spend_step($pdo, 1, (int)bk_totp_code_step($ts['secret'], $valid_code)) === false, true);

// With 2FA on nothing replaces it, password or not: only totp_disable leads there.
$ts_state = fn (): array => [
    $pdo->query("SELECT totp_secret FROM users WHERE id = 1")->fetchColumn(),
    $pdo->query("SELECT GROUP_CONCAT(code_hash ORDER BY id) FROM totp_recovery_codes WHERE user_id = 1")->fetchColumn(),
];
$ts_before = $ts_state();
[$code] = api_post($base, 'action=totp_setup', [], $cookie_jar);
check('při zapnutém 2FA nové nastavení nezačne', $code, 409);
[$code, $ts_answer] = api_post($base, 'action=totp_confirm', [
    'code' => bk_totp_calculate($ts_other['secret'] ?? '', (int)floor(time() / 30)),
    'password' => $bk_test_admin_password,
], $ts_jar, $ts_csrf);
check('ani nastavení rozdělané v druhém okně ho nepřepíše', [$code, isset($ts_answer['recoveryCodes'])], [409, false]);
check('secret i záložní kódy zůstanou', $ts_state(), $ts_before);
@unlink($ts_jar);
