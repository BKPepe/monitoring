<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * error pages, migrations of old rows, a database that is down.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// The router's last error lines (W1-C3, owner decision 5.7).
//
// Agent 0.1.8 sends up to five masked lines. The server masks them again,
// keeps them in last_details only, and a monitor switched off keeps none and
// tells the agent so with an unspaced "log_lines":false it matches literally.
// =======================================================================
$c3_post = function (array $extra) use ($base, $agent_payload): array {
    [$code, , $body] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'],
        (string)json_encode(array_merge($agent_payload, $extra), JSON_UNESCAPED_UNICODE));
    return [$code, $body];
};
$c3_details = fn (): array => json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), true) ?: [];
$c3_lines = [
    'log_errors_recent' => [
        ['ts' => 1758600000, 'prog' => 'netifd', 'msg' => 'Interface wan (10.20.30.40) is down', 'count' => 3],
        ['ts' => 1758590000, 'prog' => 'kernel', 'msg' => 'eth1: link down aa:bb:cc:dd:ee:ff', 'count' => 1],
    ],
    'log_window_secs' => 5400,
    'log_lines_state' => 'on',
];
try {
    [$c3_code, $c3_body] = $c3_post($c3_lines);
    check('hlášení s řádky logu agent přijme', $c3_code, 200);
    check_true('odpověď řekne "log_lines":true', str_contains($c3_body, '"log_lines":true'));
    $c3_d = $c3_details();
    check('řádky se uloží, adresy zamaskované i u starého agenta', array_column($c3_d['log_errors_recent'] ?? [], 'msg'),
        ['Interface wan (<ipv4>) is down', 'eth1: link down <mac>']);
    check('okno logu se uloží', $c3_d['log_window_secs'] ?? null, 5400);
    check('stav se uloží', $c3_d['log_lines_state'] ?? null, 'on');
    check_false('syrová adresa v details není', str_contains((string)$pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn(), '10.20.30.40'));

    $pdo->exec("UPDATE monitors SET log_lines_enabled = 0 WHERE id = 2");
    [, $c3_off_body] = $c3_post($c3_lines);
    check_true('vypnuto u monitoru: odpověď "log_lines":false', str_contains($c3_off_body, '"log_lines":false'));
    $c3_off = $c3_details();
    check('vypnuto: žádný řádek se neuloží', array_key_exists('log_errors_recent', $c3_off) ? $c3_off['log_errors_recent'] : 'chybí', null);
    check('vypnuto: stav řekne, že u monitoru', $c3_off['log_lines_state'] ?? null, 'off_monitor');
    [, $c3_admin] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $c3_row = array_values(array_filter($c3_admin['monitors'] ?? [], fn ($m) => (int)$m['id'] === 2))[0] ?? [];
    check('admin vidí přepínač vypnutý', $c3_row['logLinesEnabled'] ?? null, false);
} finally {
    $pdo->exec("UPDATE monitors SET log_lines_enabled = 1 WHERE id = 2");
}

// =======================================================================
// The branded error page in both languages, absolute links (W1-F3).
// =======================================================================
[$f3_code, $f3_head, $f3_body] = bk_raw_request($base . '/error.php?code=410', ['Accept-Language: en-US,en;q=0.9']);
check('chybová stránka 410 odpoví 410', $f3_code, 410);
check_true('anglicky podle prohlížeče', str_contains($f3_body, '<html lang="en">') && str_contains($f3_body, 'This page is gone'));
check('tlačítko vede na stavovou stránku a druhé na tu samou tam není', [str_contains($f3_body, 'href="/app/public"'), substr_count($f3_body, 'class="btn ')], [true, 1]);
check_false('a ne na administraci', str_contains($f3_body, 'admin.php'));
check_true('stránka se neindexuje', str_contains($f3_body, '<meta name="robots" content="noindex">') && (bool)preg_match('/^x-robots-tag:\s*noindex/mi', $f3_head));
[$f3_503, $f3_503_head, $f3_503_body] = bk_raw_request($base . '/error.php?code=503', ['Accept-Language: cs']);
check('chybová stránka 503 odpoví 503 s Retry-After', [$f3_503, (bool)preg_match('/^retry-after:\s*60/mi', $f3_503_head)], [503, true]);
check_true('česky', str_contains($f3_503_body, 'Služba je dočasně nedostupná'));
[$f3_other] = bk_raw_request($base . '/error.php?code=418');
check('neznámý kód je 404', $f3_other, 404);

// =======================================================================
// A failed query is a 5xx JSON error, never 200 with an empty list (W1-A2).
//
// Catch blocks answered `monitors: []`, `incidents: []`, `series: {}` with a
// 200, and every reader turned that into "all online", "no outages" or
// "nothing in the database" exactly when nothing was known.
// =======================================================================

// 1. Statically: no catch block in api.php echoes a body without an error
//    status. A catch may log, rethrow, fall back to null or go on - but when
//    it answers, it answers with 4xx/5xx (bk_api_fail or http_response_code).
$a2_tokens = token_get_all((string)file_get_contents($root . '/api.php'));
$a2_bad = [];
$a2_count = 0;
for ($i = 0, $n = count($a2_tokens); $i < $n; $i++) {
    if (!is_array($a2_tokens[$i]) || $a2_tokens[$i][0] !== T_CATCH) {
        continue;
    }
    $a2_count++;
    $a2_line = $a2_tokens[$i][2];
    $j = $i;
    while ($j < $n && $a2_tokens[$j] !== '{') {
        $j++;
    }
    $depth = 0;
    $body = '';
    for ($k = $j; $k < $n; $k++) {
        $t = $a2_tokens[$k];
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        if ($t === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
        } elseif ($t === '}' && --$depth === 0) {
            break;
        }
        $body .= is_array($t) ? $t[1] : $t;
    }
    $answers = (bool)preg_match('/\b(echo|print)\b/', $body);
    $error_status = (bool)preg_match('/bk_api_fail\s*\(|http_response_code\s*\([^;]*\b[45]\d\d\b/', $body);
    if ($answers && !$error_status) {
        $a2_bad[] = 'api.php:' . $a2_line;
    }
    if (trim($body, " \t\n\r{") === '') {
        // An empty catch hides the failure from everyone, the log included.
        $a2_bad[] = 'api.php:' . $a2_line . ' (prázdný catch)';
    }
}
check_true('api.php má bloky catch ke kontrole', $a2_count > 50);
check('žádný catch v api.php neodpovídá úspěchem ani nemlčí', $a2_bad, []);

// 2. For real: the two tables almost every read touches disappear for a
//    moment, and each list endpoint must say it failed.
$pdo->exec("RENAME TABLE monitor_logs TO monitor_logs_a2, vps_metrics TO vps_metrics_a2");
try {
    $a2_actions = [
        'monitors' => 'monitors',
        'incidents' => 'incidents',
        'daily_uptime&days=7' => 'series',
        'uptime_windows' => 'windows',
        'sla_report&days=30' => 'monitors',
        'audit_logs&limit=5' => 'logs',
        'public_status' => 'status',
        'metric_series&monitor_id=1&metric=response_time&period=24h' => 'points',
        'metric_series_batch&monitor_id=1&period=24h' => 'series',
        'metric_heatmap&monitor_id=1&metric=response_time&days=7' => 'days',
        'websites_overview' => 'monitors',
    ];
    // The overview is cached for ten minutes. A cached answer is not the read under test.
    $pdo->exec("DELETE FROM settings WHERE key_name = 'websites_overview_cache'");
    foreach ($a2_actions as $a2_query => $a2_list_key) {
        [$a2_code, $a2_json, $a2_raw] = api_get_auth($base, 'action=' . $a2_query, $cookie_jar);
        $a2_label = explode('&', $a2_query)[0];
        check_true("selhaný dotaz, {$a2_label}: 5xx (dostal {$a2_code})", $a2_code >= 500 && $a2_code < 600);
        check_true("selhaný dotaz, {$a2_label}: JSON s kódem chyby", is_array($a2_json) && is_string($a2_json['error'] ?? null) && $a2_json['error'] !== '');
        check_false("selhaný dotaz, {$a2_label}: žádný prázdný seznam vedle chyby", is_array($a2_json) && array_key_exists($a2_list_key, $a2_json));
        check_false("selhaný dotaz, {$a2_label}: nic neprozradí", str_contains($a2_raw, 'SQLSTATE') || str_contains($a2_raw, 'monitor_logs'));
    }
} finally {
    $pdo->exec("RENAME TABLE monitor_logs_a2 TO monitor_logs, vps_metrics_a2 TO vps_metrics");
}
[$a2_after] = api_get_auth($base, 'action=monitors', $cookie_jar);
check('po obnovení tabulek monitory zase odpovídají', $a2_after, 200);

// =======================================================================
// Cloudflare Worker history (agents e13a2d4): until then the Worker put its
// egress IP's country on every colo, and production shows "🇺🇸 Mumbai, US"
// in the regions list and in every event. The schema migration gives those
// rows the colo's country and leaves every other label as it was.
// =======================================================================
$cf_suffix = ' (AS13335 Cloudflare)';
// The version db.php stores after the migrations, read from its source: a
// later bump (or a merge that needs a third value) keeps these checks true.
$cf_version = preg_match("/BK_SCHEMA_VERSION',\s*'([0-9a-z]+)'/", (string)file_get_contents($root . '/db.php'), $cf_v) ? $cf_v[1] : null;
check_true('db.php definuje BK_SCHEMA_VERSION', $cf_version !== null);
$cf_seed = [
    // [minutes ago, status, label, label after the migration]
    [180, 'up', '🇺🇸 Mumbai, US' . $cf_suffix, '🇮🇳 Mumbai, IN' . $cf_suffix],
    [120, 'up', '🇺🇸 Mumbai, US' . $cf_suffix, '🇮🇳 Mumbai, IN' . $cf_suffix],
    [100, 'up', '🇺🇸 TXL, US' . $cf_suffix, '🇩🇪 Berlin, DE' . $cf_suffix],
    [90, 'down', '🇺🇸 Frankfurt, US' . $cf_suffix, '🇩🇪 Frankfurt, DE' . $cf_suffix],
    // Only the flag is wrong - to the table's unicode_ci the same value as
    // the correct label below, which is older: grouped in unicode_ci, the
    // correct label would stand for both and this row would stay wrong.
    [80, 'up', '🇺🇸 Frankfurt, DE' . $cf_suffix, '🇩🇪 Frankfurt, DE' . $cf_suffix],
    [95, 'up', '🇩🇪 Frankfurt, DE' . $cf_suffix, '🇩🇪 Frankfurt, DE' . $cf_suffix],
    [5, 'up', '🇺🇸 Seattle, US' . $cf_suffix, '🇺🇸 Seattle, US' . $cf_suffix],
    [4, 'up', '🇩🇪 Frankfurt am Main, DE (RackNerd, LLC)', '🇩🇪 Frankfurt am Main, DE (RackNerd, LLC)'],
    [3, 'up', '🇺🇸 Ashburn, US' . $cf_suffix, '🇺🇸 Ashburn, US' . $cf_suffix],
    // No colo in the trace, and a colo the map does not know.
    [70, 'up', '🇺🇸 US' . $cf_suffix, '🌐 Cloudflare Edge' . $cf_suffix],
    [60, 'up', '🇺🇸 XYZ, US' . $cf_suffix, '🌐 XYZ' . $cf_suffix],
];
$cf_labels = function () use ($pdo): array {
    return $pdo->query("SELECT id, checked_from COLLATE utf8mb4_bin AS label FROM monitor_logs ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
};
$cf_snapshot = function () use ($pdo): ?array {
    $raw = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'digest_snapshot_weekly'")->fetchColumn();
    $regions = json_decode((string)$raw, true)['regions'] ?? null;
    if (is_array($regions)) {
        ksort($regions);
    }
    return $regions;
};
$cf_locations = fn (array $rows): array => array_values(array_unique(array_map(fn ($r) => (string)($r['location'] ?? ''), $rows)));
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, is_public, last_checked) VALUES
                (195, 'Web z Cloudflare', 'web', 'https://example.com/cf', 'up', 'Test', 1, NOW())");
    $cf_ins = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_at, checked_from)
                             VALUES (195, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE), ?)");
    $cf_ids = [];
    foreach ($cf_seed as [$cf_ago, $cf_status, $cf_label]) {
        $cf_ins->execute([$cf_status, $cf_status === 'up' ? 80 : null, $cf_status === 'up' ? null : 'Timeout', $cf_ago, $cf_label]);
        $cf_ids[] = (int)$pdo->lastInsertId();
    }
    $pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('digest_snapshot_weekly', '" . json_encode(['score' => 90, 'regions' => [
        '🇺🇸 Mumbai, US' . $cf_suffix => 120,
        '🇩🇪 Frankfurt am Main, DE (RackNerd, LLC)' => 30,
        '🇺🇸 Frankfurt, US' . $cf_suffix => 40,
        '🇩🇪 Frankfurt, DE' . $cf_suffix => 35,
    ]], JSON_UNESCAPED_UNICODE) . "') ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");

    // Both regions answers get cached with the wrong labels first.
    [, $cf_reg_before] = api_get_auth($base, 'action=regions&days=7', $cookie_jar);
    [, $cf_pub_before] = api_get($base, 'action=regions&days=7');
    check_true('před migrací: místa měření ukazují Mumbai s vlajkou USA',
        in_array('🇺🇸 Mumbai, US' . $cf_suffix, $cf_locations($cf_reg_before['regions'] ?? []), true)
        && in_array('🇺🇸 Mumbai, US' . $cf_suffix, $cf_locations($cf_pub_before['regions'] ?? []), true));

    $cf_before = $cf_labels();
    // The rows are older than the fix, so the database has not had it.
    $forget_data_fix('cloudflare-location-history');
    $force_schema_bump();
    api_get($base, 'action=public_status');
    check('migrace Cloudflare proběhla a uložila novou verzi', $pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn(), $cf_version);
    $cf_after = $cf_labels();

    $cf_expected = $cf_before;
    foreach ($cf_seed as $cf_i => $cf_row) {
        $cf_expected[$cf_ids[$cf_i]] = $cf_row[3];
    }
    check('přepíšou se jen špatné štítky Cloudflare, ostatní řádky beze změny', $cf_after, $cf_expected);
    check('změněné řádky: dva Mumbai, TXL, dva Frankfurty, bez kolokace a neznámý kód',
        array_keys(array_diff_assoc($cf_after, $cf_before)), [$cf_ids[0], $cf_ids[1], $cf_ids[2], $cf_ids[3], $cf_ids[4], $cf_ids[9], $cf_ids[10]]);

    [, $cf_reg] = api_get_auth($base, 'action=regions&days=7', $cookie_jar);
    $cf_reg_rows = array_values(array_filter($cf_reg['regions'] ?? [], fn ($r) => str_contains((string)($r['location'] ?? ''), 'Cloudflare') || str_contains((string)($r['location'] ?? ''), 'RackNerd')));
    $cf_reg_locs = $cf_locations($cf_reg_rows);
    sort($cf_reg_locs);
    $cf_reg_expected = [
        '🇩🇪 Berlin, DE' . $cf_suffix,
        '🇩🇪 Frankfurt am Main, DE (RackNerd, LLC)',
        '🇩🇪 Frankfurt, DE' . $cf_suffix,
        '🇮🇳 Mumbai, IN' . $cf_suffix,
        '🇺🇸 Ashburn, US' . $cf_suffix,
        '🇺🇸 Seattle, US' . $cf_suffix,
        '🌐 Cloudflare Edge' . $cf_suffix,
        '🌐 XYZ' . $cf_suffix,
    ];
    sort($cf_reg_expected);
    check('místa měření (administrace): opravené štítky, RackNerd a neznámé město beze změny', $cf_reg_locs, $cf_reg_expected);
    $cf_fra = array_values(array_filter($cf_reg_rows, fn ($r) => ($r['location'] ?? null) === '🇩🇪 Frankfurt, DE' . $cf_suffix))[0] ?? [];
    check('Frankfurt je jedno místo se všemi třemi kontrolami, výpadek v něm', [$cf_fra['checks'] ?? null, $cf_fra['downChecks'] ?? null], [3, 1]);

    [, $cf_pub] = api_get($base, 'action=regions&days=7');
    $cf_pub_locs = $cf_locations($cf_pub['regions'] ?? []);
    check_true('veřejná místa měření: Mumbai v Indii, žádná stará vlajka',
        in_array('🇮🇳 Mumbai, IN' . $cf_suffix, $cf_pub_locs, true)
        && !in_array('🇺🇸 Mumbai, US' . $cf_suffix, $cf_pub_locs, true)
        && !in_array('🇺🇸 Frankfurt, US' . $cf_suffix, $cf_pub_locs, true));

    [$cf_ev_code, $cf_ev] = api_get($base, 'action=events&monitor_id=195&limit=50&scope=public');
    check('události veřejně vrací 200', $cf_ev_code, 200);
    $cf_ev_locs = $cf_locations($cf_ev['events'] ?? []);
    sort($cf_ev_locs);
    $cf_ev_expected = array_values(array_unique(array_column($cf_seed, 3)));
    sort($cf_ev_expected);
    check('události: každá kontrola nese opravené místo', $cf_ev_locs, $cf_ev_expected);
    $cf_down = array_values(array_filter($cf_ev['events'] ?? [], fn ($e) => ($e['rawStatus'] ?? null) === 'down'))[0] ?? [];
    check('výpadek z Frankfurtu: vlajka a země Německa', $cf_down['location'] ?? null, '🇩🇪 Frankfurt, DE' . $cf_suffix);
    [, $cf_ev_admin] = api_get_auth($base, 'action=events&monitor_id=195&limit=50', $cookie_jar);
    $cf_ev_admin_locs = $cf_locations($cf_ev_admin['events'] ?? []);
    sort($cf_ev_admin_locs);
    check('události v administraci stejně', $cf_ev_admin_locs, $cf_ev_expected);

    check('týdenní digest porovná trend pod opraveným štítkem (správný už uložený vyhrává)', $cf_snapshot(), [
        '🇩🇪 Frankfurt am Main, DE (RackNerd, LLC)' => 30,
        '🇩🇪 Frankfurt, DE' . $cf_suffix => 35,
        '🇮🇳 Mumbai, IN' . $cf_suffix => 120,
    ]);

    // A second run (a run cut short before its record was stored) finds
    // nothing to change.
    $cf_snap_first = $cf_snapshot();
    $forget_data_fix('cloudflare-location-history');
    $force_schema_bump();
    api_get($base, 'action=public_status');
    check('druhý běh migrace: verze zase uložená', $pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn(), $cf_version);
    check('druhý běh migrace nezmění žádný řádek', $cf_labels(), $cf_after);
    check('druhý běh migrace nezmění snímek digestu', $cf_snapshot(), $cf_snap_first);
} finally {
    $pdo->exec("DELETE FROM monitors WHERE id = 195");
    $pdo->exec("DELETE FROM settings WHERE key_name = 'digest_snapshot_weekly' OR key_name LIKE 'regions_cache_%'");
}

// =======================================================================
// A migration that fails for real keeps the old schema_version.
//
// Every migration error used to be swallowed and the version stored anyway,
// so a failed statement was not tried again until the next bump. A check row
// with no status makes the migration that sets monitor_logs.status NOT NULL
// fail with 1138 in MySQL's strict mode (not an "already there" code): the
// version stays, the failed run is kept, and the list runs again 10 minutes
// later - not on every request in between, which reran every step while the
// cause lasted. health.php says so meanwhile. Once the row is gone, the next
// run after the 10 minutes succeeds, stores the version and drops the record.
// =======================================================================
$schema_stored = fn () => $pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn();
$schema_failed_run = fn (): ?array => json_decode((string)$pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_migrations_failed'")->fetchColumn(), true);
// The 10 minutes are over: the kept run moves 11 minutes back.
$schema_wait_over = function () use ($pdo, $schema_failed_run): void {
    $run = $schema_failed_run();
    if (!is_array($run)) {
        return;
    }
    $run['at'] -= 660;
    $run['retry'] -= 660;
    $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'schema_migrations_failed'")->execute([json_encode($run)]);
};
$schema_health = function () use ($page_get, $cookie_jar): array {
    [, $b] = $page_get('/health.php?format=json', $cookie_jar);
    return array_values(array_filter(json_decode($b, true)['checks'] ?? [], fn ($x) => ($x['name'] ?? '') === 'schema_version'))[0] ?? [];
};
check_true('testovací MySQL běží ve striktním režimu (bez něj NOT NULL nad NULL neselže)',
    str_contains((string)$pdo->query('SELECT @@GLOBAL.sql_mode')->fetchColumn(), 'STRICT_TRANS_TABLES'));
$me_log_before = count($migration_log());
$pdo->exec("ALTER TABLE monitor_logs MODIFY COLUMN status VARCHAR(20) NULL");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, checked_from) VALUES (1, NULL, 'Test migrace')");
try {
    $force_schema_bump();
    [$me_code] = api_get($base, 'action=public_status');
    check('migrace se skutečnou chybou: request sám projde', $me_code, 200);
    check('migrace se skutečnou chybou: verze schématu zůstane stará', $schema_stored(), 'test-old');
    $me_lines = array_slice($migration_log(), $me_log_before);
    check('a do logu jde ten jeden krok s chybou MySQL a verze, která zůstala, i s časem dalšího pokusu', [
        count($me_lines),
        preg_match('/\[db\] migration \d+ of \d+ failed \(ALTER TABLE monitor_logs MODIFY COLUMN status VARCHAR\(20\) NOT NULL\): SQLSTATE\[22004\]: .*1138/', $me_lines[0] ?? ''),
        preg_match("/\\[db\\] schema_version stays 'test-old': 1 migrations failed \\(\\d+\\), the list runs again after \\d\\d:\\d\\d:\\d\\d$/", $me_lines[1] ?? ''),
    ], [2, 1, 1]);
    $me_run = $schema_failed_run();
    check('neúspěšný běh se uloží s verzí, krokem a dalším pokusem za 10 minut', [
        $me_run['version'] ?? null, count($me_run['steps'] ?? []), abs((int)($me_run['at'] ?? 0) - time()) <= 60,
        (int)($me_run['retry'] ?? 0) - (int)($me_run['at'] ?? 0),
    ], [$schema_version_src, 1, true, 600]);
    [$me_code] = api_get($base, 'action=public_status');
    check('další request do 10 minut seznam znovu nespustí, projde a verze zůstane',
        [$me_code, $schema_stored(), count(array_slice($migration_log(), $me_log_before))], [200, 'test-old', 2]);
    $me_check = $schema_health();
    check('health.php místo OK hlásí krok, který selhal, a kdy se zkusí znovu', [
        $me_check['ok'] ?? null,
        preg_match("/^test-old, not {$schema_version_src}: migration step \\d+ failed at [0-9: -]{19}, next try after \\d\\d:\\d\\d:\\d\\d, the error log has the cause$/", (string)($me_check['detail'] ?? '')),
    ], [false, 1]);
    // After the 10 minutes the list runs again. The row is still there.
    $schema_wait_over();
    api_get($base, 'action=public_status');
    check('po 10 minutách seznam běží znovu, krok zase selže a čeká se dalších 10 minut', [
        $schema_stored(), count(array_slice($migration_log(), $me_log_before)), abs((int)($schema_failed_run()['at'] ?? 0) - time()) <= 60,
    ], ['test-old', 4, true]);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE checked_from = 'Test migrace'");
}
api_get($base, 'action=public_status');
check('opravená data: do konce 10 minut seznam neběží a verze je pořád stará',
    [$schema_stored(), count(array_slice($migration_log(), $me_log_before))], ['test-old', 4]);
$schema_wait_over();
api_get($base, 'action=public_status');
check('bez vadného řádku migrace doběhne, uloží verzi, záznam o selhání smaže a status je zase NOT NULL', [
    $schema_stored(),
    $schema_failed_run(),
    $pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'monitor_logs' AND COLUMN_NAME = 'status'")->fetchColumn(),
    count(array_slice($migration_log(), $me_log_before)),
], [$schema_version_src, null, 'NO', 4]);
$me_check = $schema_health();
check('a health.php verzi zase pustí', [$me_check['ok'] ?? null, $me_check['detail'] ?? null], [true, $schema_version_src]);

// health.php and cron's daily self-test check the database against every
// table and column of schema.sql (bk_schema_missing in db.php). Their own
// hand-picked lists passed a database without metric_annotations (R280).
$sm_health = function () use ($page_get, $cookie_jar): array {
    [, $b] = $page_get('/health.php?format=json', $cookie_jar);
    $out = [];
    foreach (json_decode($b, true)['checks'] ?? [] as $c) {
        if (in_array($c['name'] ?? '', ['Schema tables', 'Schema columns'], true)) {
            $out[$c['name']] = [$c['ok'] ?? null, $c['detail'] ?? null];
        }
    }
    return $out;
};
check('databáze ze schema.sql a migrací má všechno, co schema.sql zakládá', bk_schema_missing($pdo), ['tables' => [], 'columns' => []]);
check('health.php: tabulky i sloupce schema.sql projdou', $sm_health(), [
    'Schema tables' => [true, 'every table of schema.sql'],
    'Schema columns' => [true, 'every column of schema.sql in the tables present'],
]);
$pdo->exec("RENAME TABLE metric_annotations TO bk_test_annotations_away");
$pdo->exec("ALTER TABLE vps_metrics DROP COLUMN wan_oversize");
try {
    check('chybějící tabulku i sloupec schéma jmenuje', bk_schema_missing($pdo),
        ['tables' => ['metric_annotations'], 'columns' => ['vps_metrics.wan_oversize']]);
    check('health.php je jmenuje a neprojde', $sm_health(), [
        'Schema tables' => [false, 'Missing: metric_annotations (schema.sql creates them)'],
        'Schema columns' => [false, 'Missing: vps_metrics.wan_oversize (schema.sql defines them)'],
    ]);
} finally {
    $pdo->exec("RENAME TABLE bk_test_annotations_away TO metric_annotations");
    $pdo->exec("ALTER TABLE vps_metrics ADD COLUMN wan_oversize INT DEFAULT NULL");
}
check('vrácené schéma zase projde', bk_schema_missing($pdo), ['tables' => [], 'columns' => []]);

// A duplicate row (1062) is "already there" only for the installer's seed
// INSERTs. In the migrations only CREATE UNIQUE INDEX raises it, over rows
// that break the index: two monitors with one heartbeat token leave the
// index unbuilt, and the version stays until the data is fixed.
$hb_tokens = $pdo->query("SELECT id, heartbeat_token FROM monitors WHERE id IN (1, 2)")->fetchAll(PDO::FETCH_KEY_PAIR);
$hb_index = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'monitors' AND INDEX_NAME = 'idx_monitors_heartbeat_token'")->fetchColumn();
check('unikátní index tokenů heartbeatu po migracích existuje', $hb_index(), 1);
$hb_log_before = count($migration_log());
$pdo->exec("DROP INDEX idx_monitors_heartbeat_token ON monitors");
$pdo->exec("UPDATE monitors SET heartbeat_token = 'test-dup-token' WHERE id IN (1, 2)");
try {
    $force_schema_bump();
    api_get($base, 'action=public_status');
    $hb_lines = array_slice($migration_log(), $hb_log_before);
    check('dva monitory s jedním tokenem: index nevznikne, verze zůstane a log jmenuje krok s 1062', [
        $hb_index(),
        $schema_stored(),
        count($hb_lines),
        preg_match('/\[db\] migration \d+ of \d+ failed \(CREATE UNIQUE INDEX idx_monitors_heartbeat_token ON monitors \(heartbeat_token\)\): SQLSTATE\[23000\]: .*1062/', $hb_lines[0] ?? ''),
        count($schema_failed_run()['steps'] ?? []),
    ], [0, 'test-old', 2, 1, 1]);
} finally {
    $hb_restore = $pdo->prepare("UPDATE monitors SET heartbeat_token = ? WHERE id = ?");
    foreach ([1, 2] as $hb_id) {
        $hb_restore->execute([$hb_tokens[$hb_id] ?? null, $hb_id]);
    }
}
$schema_wait_over();
api_get($base, 'action=public_status');
check('po opravě dat a 10 minutách migrace index postaví, uloží verzi a záznam smaže', [
    $hb_index(),
    $schema_stored(),
    $schema_failed_run(),
    count(array_slice($migration_log(), $hb_log_before)),
], [1, $schema_version_src, null, 2]);

// =======================================================================
// db.php runs only the list migrations.php holds for its own version, and
// only when the file is there.
//
// FTP replaces files in name order, so a deploy puts a new db.php next to
// the old migrations.php for a moment: that list finds its steps applied,
// and running it would store the new version without the new steps. A file
// that is gone (a malware scanner's quarantine took agent.sh before, and the
// sync state never uploads a file it thinks is there) was a fatal error on
// every request. Both are a logged skip: the request goes on and the version
// stays. A copy of db.php in a folder of its own runs both cases without
// touching the files the test server serves.
// =======================================================================
$hu_dir = sys_get_temp_dir() . '/bk_half_upload_' . bin2hex(random_bytes(4));
$hu_log = $hu_dir . '/error.log';
$hu_run = function () use ($hu_dir, $hu_log): array {
    @unlink($hu_log);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' -d log_errors=1 -d error_log=' . escapeshellarg($hu_log) . ' -r '
        . escapeshellarg('require ' . var_export($hu_dir . '/db.php', true) . '; echo "request done";') . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out), array_values(preg_grep('/\[db\] (migration|schema_version)/', file($hu_log, FILE_IGNORE_NEW_LINES) ?: []) ?: [])];
};
$hu_other = str_replace("return '{$schema_version_src}';", "return 'test-other';",
    (string)file_get_contents($root . '/migrations.php'), $hu_replaced);
mkdir($hu_dir, 0700);
try {
    // cloudflare_colos.php only for a list that should not have run.
    foreach (['db.php', 'config.php', 'cloudflare_colos.php'] as $hu_file) {
        copy($root . '/' . $hu_file, $hu_dir . '/' . $hu_file);
    }
    $force_schema_bump();
    [$hu_rc, $hu_out, $hu_lines] = $hu_run();
    check('bez migrations.php request doběhne, verze zůstane a log řekne proč', [
        $hu_rc, $hu_out, $schema_stored(), count($hu_lines),
        str_contains($hu_lines[0] ?? '', "[db] schema_version stays 'test-old': migrations.php is missing, the list did not run"),
    ], [0, 'request done', 'test-old', 1, true]);
    check('kopie migrations.php nese jinou verzi', $hu_replaced, 1);
    file_put_contents($hu_dir . '/migrations.php', $hu_other);
    [$hu_rc, $hu_out, $hu_lines] = $hu_run();
    check('migrations.php pro jinou verzi: seznam neběží, verze zůstane a log řekne proč', [
        $hu_rc, $hu_out, $schema_stored(), count($hu_lines),
        str_contains($hu_lines[0] ?? '', "[db] schema_version stays 'test-old': migrations.php is for test-other, db.php for {$schema_version_src}, the list did not run"),
    ], [0, 'request done', 'test-old', 1, true]);
} finally {
    foreach (['db.php', 'config.php', 'cloudflare_colos.php', 'migrations.php', 'error.log'] as $hu_file) {
        @unlink($hu_dir . '/' . $hu_file);
    }
    @rmdir($hu_dir);
    $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'schema_version'")->execute([$schema_version_src]);
}

// =======================================================================
// A remote probe only adds a row to the measurement history (R144).
//
// node_api's post_results wrote the probe's status straight into monitors,
// past maintenance, alert_confirm_failures and every notification, and set
// last_details to NULL for a result without details - every web result of
// the Cloudflare Worker. That wiped cron's last_ssl_warn, so the SSL warning
// went out every five minutes. A monitor in maintenance turned 'up' and cron
// announced the maintenance again. A 'down' written first was never alerted.
// A monitor in maintenance gets no row at all: cron logs the window, and a
// probe's 503 in it was an outage in availability and the SLA report.
// =======================================================================
$np_key = 'test-node-key-' . str_repeat('x', 24);
$np_prev_key = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'cron_key'")->fetchColumn();
$np_details = json_encode(['last_ssl_warn' => 1767225600, 'latency_alert_sent' => true, 'ssl_days_remaining' => 10]);
$np_row = fn (): array => $pdo->query("SELECT id, status, last_checked, last_status_change, last_details
                                        FROM monitors WHERE id IN (176, 177, 179) ORDER BY id")->fetchAll();
try {
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('cron_key', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")
        ->execute([$np_key]);
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, last_checked, last_status_change, last_details) VALUES
                   (176, 'Web se sondou', 'web', 'https://example.com/sonda', 'up', 'Test', '2026-10-01 12:00:00', '2026-09-30 08:00:00', ?),
                   (177, 'Web v údržbě se sondou', 'web', 'https://example.com/udrzba-sonda', 'maintenance', 'Test', '2026-10-01 12:00:00', '2026-10-01 11:00:00', NULL),
                   (179, 'Web po skončené údržbě se sondou', 'web', 'https://example.com/po-okne-sonda', 'maintenance', 'Test', '2026-10-01 12:00:00', '2026-10-01 11:00:00', NULL)")
        ->execute([$np_details]);
    // 177's window runs now. 179's ended two days ago and cron has not yet
    // switched the flag off. Days, not minutes, so no time-zone difference
    // between PHP and this connection moves either window across now.
    $pdo->exec("UPDATE monitors SET maintenance = 1, maintenance_start = DATE_SUB(NOW(), INTERVAL 1 DAY),
                maintenance_end = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = 177");
    $pdo->exec("UPDATE monitors SET maintenance = 1, maintenance_start = DATE_SUB(NOW(), INTERVAL 3 DAY),
                maintenance_end = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = 179");
    $np_before = $np_row();
    [$np_code, , $np_body] = bk_raw_request($base . '/node_api.php?action=post_results&key=' . rawurlencode($np_key),
        ['Content-Type: application/json'], json_encode(['location' => 'Testovací uzel', 'results' => [
            ['id' => 176, 'status' => 'down', 'response_time' => 8000, 'error' => 'Timeout after 8000ms'],
            ['id' => 177, 'status' => 'up'],
            ['id' => 177, 'status' => 'down', 'error' => 'HTTP 503'],
            ['id' => 176],
            ['id' => 999999, 'status' => 'up', 'response_time' => 50],
            ['id' => 179, 'status' => 'up'],
        ]]));
    $np_resp = json_decode($np_body, true);
    check('sonda: výsledky přijaté', [$np_code, $np_resp['status'] ?? null, $np_resp['location'] ?? null], [200, 'success', 'Testovací uzel']);
    check('sonda: uložená jsou jen dvě měření (bez stavu, neznámý monitor a monitor v údržbě ne)', $np_resp['message'] ?? null, 'Úspěšně zpracováno 2 z 6 výsledků.');
    check('sonda nepřepíše stav, čas kontroly ani last_details monitoru', $np_row(), $np_before);
    [$np_get, $np_get_head] = bk_raw_request($base . '/node_api.php?action=post_results&key=' . rawurlencode($np_key));
    check('sonda: výsledky přijímá jen POST', [$np_get, preg_match('/^allow:\s*POST\s*$/mi', $np_get_head)], [405, 1]);
    [$np_get, , $np_get_body] = bk_raw_request($base . '/node_api.php?action=get_monitors&key=' . rawurlencode($np_key));
    check('sonda: seznam monitorů dostane', [$np_get, in_array(176, array_column(json_decode($np_get_body, true)['monitors'] ?? [], 'id'), false)], [200, true]);
    $pdo->exec('RENAME TABLE monitors TO np_monitors_away');
    try {
        [$np_get, , $np_get_body] = bk_raw_request($base . '/node_api.php?action=get_monitors&key=' . rawurlencode($np_key));
    } finally {
        $pdo->exec('RENAME TABLE np_monitors_away TO monitors');
    }
    check('sonda: slova databáze se k uzlu nedostanou', [$np_get, json_decode($np_get_body, true)], [500, ['error' => 'Chyba databáze při načítání monitorů.']]);

    // The key guards cron.php too. Without one, a run sooner than a scheduler
    // would start it is turned away and changes nothing.
    $np_cron = fn (): array => $pdo->query("SELECT key_name, key_value FROM settings WHERE key_name IN ('last_cron_run', 'last_cron_duration_ms') ORDER BY key_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    $np_health = function () use ($page_get, $cookie_jar): array {
        [, $b] = $page_get('/health.php?format=json', $cookie_jar);
        $row = array_column(json_decode($b, true)['checks'] ?? [], null, 'name')['Cron key'] ?? [];
        return [$row['ok'] ?? null, str_contains((string)($row['detail'] ?? ''), 'cron.php')];
    };
    check('health.php: s klíčem cronu je kontrola v pořádku', $np_health(), [true, false]);
    [$np_get] = bk_raw_request($base . '/cron.php?key=spatny');
    check('cron: se špatným klíčem se nespustí', $np_get, 403);
    $np_cron_was = $np_cron();
    $np_cron_set = $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
    try {
        $np_cron_set->execute(['cron_key', '']);
        $np_cron_set->execute(['last_cron_duration_ms', '900']);
        $np_cron_set->execute(['last_cron_run', date('Y-m-d H:i:s')]);
        $np_stamp = $np_cron();
        [$np_get, , $np_get_body] = bk_raw_request($base . '/cron.php');
        check('cron bez klíče: druhé volání hned po běhu se přeskočí', [$np_get, str_contains($np_get_body, 'tento se přeskakuje'), str_contains($np_get_body, 'Spouštím kontrolu')], [200, true, false]);
        check('a otisk běhu zůstane', $np_cron(), $np_stamp);
        check('health.php: bez klíče cronu to řekne', $np_health(), [false, true]);
    } finally {
        $np_cron_set->execute(['cron_key', $np_key]);
        foreach (['last_cron_run', 'last_cron_duration_ms'] as $np_name) {
            isset($np_cron_was[$np_name]) ? $np_cron_set->execute([$np_name, $np_cron_was[$np_name]]) : $pdo->exec("DELETE FROM settings WHERE key_name = '{$np_name}'");
        }
    }

    $np_logs = $pdo->query("SELECT monitor_id, status, response_time, error_message, checked_from
                            FROM monitor_logs WHERE monitor_id IN (176, 177, 179) ORDER BY id")->fetchAll();
    check('sonda zapíše měření do historie i s místem, bez času je odezva NULL, ne 0 ms, do běžící údržby nic, po jejím konci ano',
        array_map(fn ($r) => [(int)$r['monitor_id'], $r['status'], $r['response_time'] === null ? null : (int)$r['response_time'], $r['error_message'], $r['checked_from']], $np_logs),
        [[176, 'down', 8000, 'Timeout after 8000ms', 'Testovací uzel'], [179, 'up', null, null, 'Testovací uzel']]);
    // The column above comes from schema.sql (a migration adds it to an
    // older database). node_api.php ran the same ALTER TABLE on every
    // request and swallowed the duplicate-column error.
    check('sloupec místa měření je ve schema.sql i v migracích, node_api.php schéma nemění', [
        preg_match('/`checked_from` VARCHAR\(50\)/', (string)file_get_contents($root . '/schema.sql')),
        preg_match('/ALTER TABLE monitor_logs ADD COLUMN checked_from\b/', (string)file_get_contents($root . '/migrations.php')),
        preg_match_all('/\b(?:ALTER|CREATE|DROP)\s+TABLE\b/i', (string)file_get_contents($root . '/node_api.php')),
    ], [1, 1, 0]);

    // Cron confirmed the outage, then a probe's 'up' became the newest row:
    // the finding still gives the reason of the check that found it down.
    $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 176");
    $pdo->exec("UPDATE monitor_logs SET checked_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE monitor_id = 176");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_from, checked_at) VALUES (176, 'down', 0, 'HTTP 503', 'Main Server', DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
    bk_raw_request($base . '/node_api.php?action=post_results&key=' . rawurlencode($np_key),
        ['Content-Type: application/json'], json_encode(['location' => 'Testovací uzel', 'results' => [['id' => 176, 'status' => 'up', 'response_time' => 90]]]));
    [$np_f_code, $np_f] = api_get_auth($base, 'action=findings&monitor_id=176&lang=cs', $cookie_jar);
    $np_down = array_column($np_f['findings'] ?? [], null, 'key')['status:176:status_down'] ?? [];
    check('nález výpadku nese důvod kontroly, která výpadek našla, ne novější OK sondy',
        [$np_f_code, array_key_exists('detail', $np_down) ? $np_down['detail'] : 'chybí'], [200, 'HTTP 503']);

    // Switching maintenance off sets 'unknown' and logs no row. The reason is
    // looked for in the current state only: an 'unknown' row two weeks old
    // belongs to an earlier silence, not to this one.
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, last_checked, last_status_change) VALUES
                (178, 'Web po údržbě', 'web', 'https://example.com/po-udrzbe', 'unknown', 'Test', NOW(), DATE_SUB(NOW(), INTERVAL 1 HOUR))");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_from, checked_at) VALUES
                (178, 'unknown', NULL, 'Testovací agent přestal posílat výsledky', 'Agent', DATE_SUB(NOW(), INTERVAL 14 DAY)),
                (178, 'up', 120, NULL, 'Main Server', DATE_SUB(NOW(), INTERVAL 7 DAY)),
                (178, 'maintenance', 0, 'Plánovaná údržba', 'Main Server', DATE_SUB(NOW(), INTERVAL 2 HOUR))");
    [$np_u_code, $np_u] = api_get_auth($base, 'action=findings&monitor_id=178&lang=cs', $cookie_jar);
    $np_stale = array_column($np_u['findings'] ?? [], null, 'key')['status:178:status_unknown_stale'] ?? null;
    check('nález o neznámém stavu nevezme důvod ze starší epizody téhož stavu',
        [$np_u_code, is_array($np_stale) && array_key_exists('detail', $np_stale) ? $np_stale['detail'] : 'chybí'], [200, null]);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (176, 177, 178, 179)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (176, 177, 178, 179)");
    if ($np_prev_key === false) {
        $pdo->exec("DELETE FROM settings WHERE key_name = 'cron_key'");
    } else {
        $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'cron_key'")->execute([$np_prev_key]);
    }
}

// =======================================================================
// Who wrote a row (r024, step 2): a remote probe's row (source 'probe') is a
// measurement. It counts in availability and the history, but it confirms no
// outage, splits none and gives none its reason. Monitor 1451: cron found it
// down 30 minutes ago and still has it down. The probe, from another place,
// logged a 'down' ten minutes before cron's (which would start the outage
// early), a 'down' in the very second of the change (written first, so it
// would win the tie), an 'up' in the middle of cron's outage, a later
// 'down' of its own and the newest row of all, an 'up'.
// =======================================================================
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, last_checked, last_status_change)
                VALUES (1451, 'Web se sondou uprostřed výpadku', 'web', 'https://example.com/zdroj', 'down', 'Test',
                        NOW(), DATE_SUB(NOW(), INTERVAL 30 MINUTE))");
    $src_log = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_from, source, checked_at)
                              VALUES (1451, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))");
    foreach ([
        ['up', 120, null, 'Praha', 'cron', 3600],
        ['down', null, 'Probe early', 'Frankfurt', 'probe', 2400],
        ['down', null, 'Probe timeout', 'Frankfurt', 'probe', 1800],
        ['down', null, 'HTTP 503', 'Praha', 'cron', 1800],
        ['up', 95, null, 'Frankfurt', 'probe', 1200],
        ['down', null, 'HTTP 503', 'Praha', 'cron', 600],
        ['down', null, 'Timeout after 8000ms', 'Frankfurt', 'probe', 300],
        ['up', 90, null, 'Frankfurt', 'probe', 120],
    ] as $src_r) {
        $src_log->execute($src_r);
    }
    $src_cron_start = $pdo->query("SELECT checked_at FROM monitor_logs WHERE monitor_id = 1451 AND source = 'cron' AND status = 'down' ORDER BY id LIMIT 1")->fetchColumn();

    [$src_ev_code, $src_ev] = api_get_auth($base, 'action=events&monitor_id=1451&limit=50', $cookie_jar);
    check('zdroj: events vrací 200', $src_ev_code, 200);
    $src_sc = $src_ev['statusChange'] ?? [];
    check('statusChange je kontrola cronu, ne sonda ve stejné vteřině, a fromStatus přeskočí řádek sondy',
        [$src_sc['status'] ?? null, $src_sc['errorMsg'] ?? null, $src_sc['location'] ?? null, $src_sc['fromStatus'] ?? null],
        ['down', 'HTTP 503', 'Praha', 'up']);
    $src_events = $src_ev['events'] ?? [];
    check('v historii zůstávají všechny řádky, i sondy, a každý říká, kdo ho zapsal',
        array_map(fn ($e) => [$e['rawStatus'] ?? null, $e['source'] ?? null], $src_events),
        [['up', 'probe'], ['down', 'probe'], ['down', 'cron'], ['up', 'probe'], ['down', 'cron'], ['down', 'probe'], ['down', 'probe'], ['up', 'cron']]);
    check('down sondy není výpadek: isDown false a bez konce, down cronu je výpadek, který OK sondy neukončí',
        array_map(fn ($e) => [$e['isDown'] ?? null, $e['outageEnd'] ?? null, $e['isRecovery'] ?? null], $src_events),
        [[false, null, false], [false, null, false], [true, null, false], [false, null, false], [true, null, false], [false, null, false], [false, null, false], [false, null, false]]);

    [$src_sla_code, $src_sla] = api_get_auth($base, 'action=sla_report&days=7', $cookie_jar);
    $src_row = array_column($src_sla['monitors'] ?? [], null, 'id')[1451] ?? [];
    $src_out = $src_row['lastOutage'] ?? [];
    check('sla_report: poslední výpadek začal první kontrolou cronu a trvá, OK sondy ho neukončí ani nerozdělí, důvod je cronu',
        [$src_sla_code, $src_out['start'] ?? null, array_key_exists('end', $src_out) ? $src_out['end'] : 'chybí', $src_out['resolved'] ?? null, $src_out['reason'] ?? null],
        [200, $src_cron_start === false ? 'chybí' : date('d.m.Y H:i:s', strtotime((string)$src_cron_start)), null, false, 'HTTP 503']);
    check('sla_report: v dostupnosti se řádky sondy počítají dál',
        [$src_row['upChecks'] ?? null, $src_row['downChecks'] ?? null], [3, 5]);

    [, $src_f] = api_get_auth($base, 'action=findings&monitor_id=1451&lang=cs', $cookie_jar);
    $src_down = array_column($src_f['findings'] ?? [], null, 'key')['status:1451:status_down'] ?? [];
    check('nález výpadku nese důvod cronu, ne novější down sondy', $src_down['detail'] ?? 'chybí', 'HTTP 503');

    [, $src_inc] = api_get_auth($base, 'action=incidents', $cookie_jar);
    $src_card = null;
    foreach ($src_inc['incidents'] ?? $src_inc as $src_i) {
        if (is_array($src_i) && (int)($src_i['monitor_id'] ?? 0) === 1451) {
            $src_card = $src_i;
        }
    }
    check('karta probíhajícího výpadku má důvod cronu, ne sondy', $src_card['reason'] ?? 'chybí', 'HTTP 503');


    // 1452 recovered: cron's 'up' is the recovery and ends the outage, the
    // probe's 'up' before it is neither, and the probe's later 'down' starts
    // nothing: cron's next 'up' after it is no recovery and ends no outage.
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, last_checked, last_status_change)
                VALUES (1452, 'Web obnovený cronem', 'web', 'https://example.com/obnova', 'up', 'Test',
                        NOW(), DATE_SUB(NOW(), INTERVAL 5 MINUTE))");
    foreach ([
        ['down', null, 'HTTP 503', 'Praha', 'cron', 600],
        ['up', 80, null, 'Frankfurt', 'probe', 400],
        ['up', 110, null, 'Praha', 'cron', 300],
        ['down', null, 'Timeout after 8000ms', 'Frankfurt', 'probe', 200],
        ['up', 105, null, 'Praha', 'cron', 100],
    ] as $src_r) {
        $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_from, source, checked_at)
                       VALUES (1452, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))")->execute($src_r);
    }
    $src_cron_up = $pdo->query("SELECT checked_at FROM monitor_logs WHERE monitor_id = 1452 AND source = 'cron' AND status = 'up' ORDER BY id LIMIT 1")->fetchColumn();
    $src_cron_down = $pdo->query("SELECT checked_at FROM monitor_logs WHERE monitor_id = 1452 AND source = 'cron' AND status = 'down'")->fetchColumn();
    $src_fmt = fn ($at): string => $at === false ? 'chybí' : date('d.m.Y H:i:s', strtotime((string)$at));
    [, $src_ev2] = api_get_auth($base, 'action=events&monitor_id=1452&limit=50', $cookie_jar);
    check('obnovení je OK cronu po jeho výpadku, OK sondy před ním není, výpadek končí OK cronu',
        array_map(fn ($e) => [$e['source'] ?? null, $e['rawStatus'] ?? null, $e['isRecovery'] ?? null, $e['outageEnd'] ?? null], $src_ev2['events'] ?? []),
        [['cron', 'up', false, null], ['probe', 'down', false, null], ['cron', 'up', true, null], ['probe', 'up', false, null],
         ['cron', 'down', false, $src_fmt($src_cron_up)]]);
    // The same in sla_report: the newest 'down' is the probe's, so cron's is
    // looked up. The outage runs to cron's 'up', not to the probe's before it.
    [, $src_sla2] = api_get_auth($base, 'action=sla_report&days=7', $cookie_jar);
    $src_out2 = array_column($src_sla2['monitors'] ?? [], null, 'id')[1452]['lastOutage'] ?? [];
    check('sla_report: vyřešený výpadek končí OK cronu, ne dřívějším OK sondy, a novější down sondy ho nenahradí',
        [$src_out2['start'] ?? null, $src_out2['end'] ?? null, $src_out2['resolved'] ?? null, $src_out2['reason'] ?? null,
         $src_out2['durationSec'] ?? null],
        [$src_fmt($src_cron_down), $src_fmt($src_cron_up), true, 'HTTP 503',
         $src_cron_up === false || $src_cron_down === false ? 'chybí' : strtotime((string)$src_cron_up) - strtotime((string)$src_cron_down)]);

    [, $src_mi] = api_get_auth($base, 'action=monitor_insights&monitor_id=1451&lang=cs', $cookie_jar);
    check('časová osa monitoru: jen změny cronu, OK sondy uprostřed výpadek nerozdělí',
        array_values(array_map(fn ($e) => $e['type'], array_filter($src_mi['timeline'] ?? [], fn ($e) => str_starts_with((string)($e['type'] ?? ''), 'status_')))),
        ['status_changed_down']);
    // The charts of a device draw their marks from it, in the reader's zone.
    $src_change = array_column($src_mi['timeline'] ?? [], null, 'type')['status_changed_down'] ?? [];
    check('časová osa: vedle hodin serveru je tentýž okamžik i s posunem od UTC',
        $src_change['atIso'] ?? null, date('c', (int)strtotime((string)($src_change['at'] ?? ''))));

    // The writer itself: a real post is stored as the probe's, whatever the
    // post claims about itself.
    $src_key = 'test-node-key-' . str_repeat('y', 24);
    $src_prev_key = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'cron_key'")->fetchColumn();
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('cron_key', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")
        ->execute([$src_key]);
    bk_raw_request($base . '/node_api.php?action=post_results&key=' . rawurlencode($src_key),
        ['Content-Type: application/json'], json_encode(['location' => 'Testovací uzel', 'results' => [
            ['id' => 1451, 'status' => 'up', 'response_time' => 70, 'source' => 'cron'],
            ['id' => 1451, 'status' => 'warning', 'error' => 'Pomalá odezva'],
            ['id' => 1451, 'status' => 'maintenance'],
            ['id' => 1451, 'status' => 'unknown'],
        ]]));
    check('node_api uloží řádek jako sondu, i když výsledek tvrdí něco jiného, sonda měří jen up a down',
        $pdo->query("SELECT status, source FROM monitor_logs WHERE monitor_id = 1451 AND checked_from = 'Testovací uzel'")->fetchAll(PDO::FETCH_NUM),
        [['up', 'probe']]);
    if ($src_prev_key === false) {
        $pdo->exec("DELETE FROM settings WHERE key_name = 'cron_key'");
    } else {
        $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'cron_key'")->execute([$src_prev_key]);
    }
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (1451, 1452)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (1451, 1452)");
}

// =======================================================================
// The database is down (W1-A6): 503 for everyone, JSON for programs, the
// branded page for people, and not one word about why.
//
// It used to be a 500 HTML page with the PDO message in it - the database
// host, the account and "config.php" - served to browsers, to the app and to
// the agents alike. The X-BK-Test-DB-Down header points the request at a
// closed port (see the generated config.php above).
// =======================================================================
$dd_down = ['X-BK-Test-DB-Down: 1'];
$dd_said = ['error' => 'database_unavailable', 'message' => 'Databáze teď neodpovídá. Zkuste to za chvíli znovu.'];
$dd_leaks = ['SQLSTATE', 'config.php', 'PDO', 'Connection refused', $db_name, 'Warning', 'Fatal', 'Stack trace'];
$dd_machine = [
    'api.php?action=monitors' => [null, 'API: monitory'],
    'api.php?action=public_status' => [null, 'API: veřejný stav'],
    'agent_api.php' => ['{"agent_key":"x"}', 'příjem od agenta'],
    'node_api.php?action=get_monitors' => [null, 'API vzdálených uzlů'],
    'heartbeat.php?token=' . str_repeat('a', 48) => [null, 'heartbeat'],
];
foreach ($dd_machine as $dd_path => [$dd_post, $dd_label]) {
    [$dd_code, $dd_head, $dd_body] = bk_raw_request($base . '/' . $dd_path, $dd_down, $dd_post);
    check("databáze dole, {$dd_label}: 503", $dd_code, 503);
    check_true("databáze dole, {$dd_label}: JSON", (bool)preg_match('/^content-type:\s*application\/json/mi', $dd_head));
    check("databáze dole, {$dd_label}: kód a věta", json_decode($dd_body, true), $dd_said);
    check_true("databáze dole, {$dd_label}: Retry-After", (bool)preg_match('/^retry-after:\s*60\b/mi', $dd_head));
}
$dd_pages = ['index.php' => 'veřejná stránka', 'admin.php' => 'administrace', 'monitor.php?id=1' => 'detail monitoru'];
foreach ($dd_pages as $dd_path => $dd_label) {
    [$dd_code, $dd_head, $dd_body] = bk_raw_request($base . '/' . $dd_path, array_merge($dd_down, ['Accept: text/html']));
    check("databáze dole, {$dd_label}: 503", $dd_code, 503);
    check_true("databáze dole, {$dd_label}: HTML", (bool)preg_match('/^content-type:\s*text\/html/mi', $dd_head));
    check_true("databáze dole, {$dd_label}: značková stránka 503", str_contains($dd_body, 'CHYBA 503') && str_contains($dd_body, 'Blood Kings Monitoring'));
}
// A program asking a page for JSON gets JSON, not HTML it cannot parse.
[$dd_code, $dd_head, $dd_body] = bk_raw_request($base . '/index.php', array_merge($dd_down, ['Accept: application/json']));
check('databáze dole, stránka s Accept JSON: JSON', json_decode($dd_body, true), $dd_said);
check('databáze dole, anglické stránce anglicky', json_decode(bk_raw_request($base . '/api.php?action=monitors&lang=en', $dd_down)[2], true),
    ['error' => 'database_unavailable', 'message' => 'The database is not responding right now. Try again in a moment.']);
foreach (array_merge(array_keys($dd_machine), array_keys($dd_pages)) as $dd_path) {
    [, , $dd_body] = bk_raw_request($base . '/' . $dd_path, $dd_down);
    $dd_found = array_values(array_filter($dd_leaks, fn (string $leak): bool => stripos($dd_body, $leak) !== false));
    check("databáze dole, {$dd_path}: tělo nic neprozradí", $dd_found, []);
}

// =======================================================================
// UX wave 2, server half.
//
// C-7   the strip day carries its coverage: partial and nodata instead of
//       'paused', warning counted as available with its minutes apart.
// C-11  one status vocabulary: maintenance and unknown are not "OK".
// C-12  one findings feed with severity and device.
// charts-06/15/25/29, W2-4, W2-7, W2-10.
// =======================================================================
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at, last_checked) VALUES
            (190, 'W2 děravý web', 'web', 'https://example.org', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW()),
            (191, 'W2 čeká na data', 'agent_service', 'nginx', 'unknown', 'Test', NOW(), NULL),
            (192, 'W2 zmlklý agent', 'agent_service', 'nginx', 'unknown', 'Test', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW()),
            (193, 'W2 router s čítači', 'openwrt', 'router-w2', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW()),
            (194, 'W2 nález', 'web', 'https://example.net', 'down', 'Test', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW()),
            (195, 'W2 v údržbě', 'web', 'https://example.com/udrzba', 'maintenance', 'Test', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW())");
$pdo->exec("UPDATE monitors SET last_status_change = DATE_SUB(NOW(), INTERVAL 1 HOUR),
            last_details = '" . json_encode(['ssl_days_remaining' => 9, 'ssl_valid_to' => date('c', time() + 3 * 86400 + 3600)]) . "' WHERE id = 194");
$w2_ud = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured)
                        VALUES (190, DATE_SUB(CURDATE(), INTERVAL ? DAY), ?, 0, ?, 0, 0, ?)");
$w2_ud->execute([1, 50400, 0, 36000]);   // 14 h measured of 24
$w2_ud->execute([2, 82800, 3600, 0]);    // a whole day, one hour degraded
try {
    // --- C-7 -------------------------------------------------------------
    [$w2_code, $w2_du] = api_get_auth($base, 'action=daily_uptime&days=5', $cookie_jar);
    check('C-7: daily_uptime vrací 200', $w2_code, 200);
    $w2_days = [];
    foreach ($w2_du['series']['190'] ?? [] as $w2_day) {
        $w2_days[$w2_day['day'] ?? ''] = $w2_day;
    }
    $w2_d1 = $w2_days[date('Y-m-d', strtotime('-1 day'))] ?? [];
    $w2_d2 = $w2_days[date('Y-m-d', strtotime('-2 day'))] ?? [];
    $w2_d3 = $w2_days[date('Y-m-d', strtotime('-3 day'))] ?? [];
    check('C-7: 14 h z 24 měřeno je partial, ne zelený den', [$w2_d1['status'] ?? null, $w2_d1['coveragePct'] ?? null], ['partial', 58.3]);
    check('C-7: měřené a očekávané sekundy', [$w2_d1['measuredSecs'] ?? null, $w2_d1['expectedSecs'] ?? null], [50400, 86400]);
    check_true('C-7: popis říká 14 h z 24 h (dostal ' . json_encode($w2_d1['detail'] ?? null, JSON_UNESCAPED_UNICODE) . ')',
        str_contains((string)($w2_d1['detail'] ?? ''), '14 h z 24 h'));
    check('C-7: varování je dostupné, minuty zhoršení zvlášť', [$w2_d2['status'] ?? null, (float)($w2_d2['uptimePct'] ?? -1), $w2_d2['degradedMin'] ?? null], ['warning', 100.0, 60]);
    check('C-7: den bez dat je nodata s null', [$w2_d3['status'] ?? null, $w2_d3['uptimePct'] ?? null], ['nodata', null]);
    $w2_statuses = [];
    foreach ($w2_du['series'] ?? [] as $w2_list) {
        foreach ($w2_list as $w2_day) {
            $w2_statuses[$w2_day['status']] = true;
        }
    }
    check_false('C-7: žádný den už není „paused“', isset($w2_statuses['paused']));
    [, $w2_du_en] = api_get_auth($base, 'action=daily_uptime&days=5&lang=en', $cookie_jar);
    $w2_en_d1 = array_values(array_filter($w2_du_en['series']['190'] ?? [], fn ($d) => ($d['day'] ?? '') === date('Y-m-d', strtotime('-1 day'))))[0] ?? [];
    check_true('C-7: popis i anglicky', str_contains((string)($w2_en_d1['detail'] ?? ''), 'of 24 h'));
    // ?lang= sticks to the session. The checks below read Czech again.
    api_get_auth($base, 'action=daily_uptime&days=1&lang=cs', $cookie_jar);

    // --- C-11 ------------------------------------------------------------
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES
                (195, 'maintenance', NULL, DATE_SUB(NOW(), INTERVAL 3 MINUTE)),
                (192, 'unknown', NULL, DATE_SUB(NOW(), INTERVAL 2 MINUTE)),
                (190, 'warning', 900, DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
    $w2_ev = function (int $mid) use ($base, $cookie_jar): array {
        [, $ev] = api_get_auth($base, 'action=events&monitor_id=' . $mid . '&limit=10', $cookie_jar);
        return $ev['events'][0] ?? [];
    };
    $w2_m = $w2_ev(195);
    check('C-11: údržba není „OK“', [$w2_m['status'] ?? null, $w2_m['statusKey'] ?? null, $w2_m['statusTone'] ?? null], ['ÚDRŽBA', 'maintenance', 'info']);
    check_false('C-11: a netvrdí, že kontrola prošla', str_contains((string)($w2_m['errorMsg'] ?? ''), 'v pořádku'));
    $w2_u = $w2_ev(192);
    check('C-11: řádek „unknown“ je agent mlčí, ne OK', [$w2_u['status'] ?? null, $w2_u['statusKey'] ?? null, $w2_u['statusTone'] ?? null], ['AGENT MLČÍ', 'unknown_stale', 'warning']);
    $w2_w = $w2_ev(190);
    check('C-11: varování bez zprávy', [$w2_w['status'] ?? null, $w2_w['errorMsg'] ?? null], ['VAROVÁNÍ', 'Kontrola hlásí zhoršený stav.']);
    [, $w2_al] = api_get_auth($base, 'action=audit_logs&limit=10', $cookie_jar);
    $w2_al_m = array_values(array_filter($w2_al['logs'] ?? [], fn ($l) => str_contains((string)($l['action'] ?? ''), 'W2 v údržbě')))[0] ?? [];
    check('C-11: protokol kontrol - údržba se jmenuje údržba', [$w2_al_m['action'] ?? null, $w2_al_m['statusKey'] ?? null], ['ÚDRŽBA: W2 v údržbě', 'maintenance']);
    check_false('C-11: a bez „(Odezva  ms)“, když se odezva neměřila', str_contains((string)($w2_al_m['details'] ?? ''), ' ms)'));
    // Every row named the cron as its author, also an agent's or a probe's (R57).
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, checked_from, source) VALUES
                (190, 'up', 30, NOW(), 'Main Server', 'agent'), (190, 'up', 40, NOW(), 'Frankfurt', 'probe'),
                (190, 'up', 50, NOW(), 'Main Server', 'cron'), (190, 'up', 60, NOW(), 'Main Server', NULL)");
    $w2_src_first = (int)$pdo->lastInsertId();
    [, $w2_al2] = api_get_auth($base, 'action=audit_logs&limit=10', $cookie_jar);
    $w2_users = [];
    foreach ($w2_al2['logs'] ?? [] as $w2_l) {
        if ((int)($w2_l['id'] ?? 0) >= $w2_src_first) {
            $w2_users[(int)$w2_l['id'] - $w2_src_first] = $w2_l['user'] ?? null;
        }
    }
    ksort($w2_users);
    check('protokol kontrol jmenuje zdroj řádku: agent, sonda, cron, neuvedený',
        $w2_users, [0 => 'Agent na zařízení', 1 => 'Sonda Frankfurt', 2 => 'Cron serveru', 3 => 'Zdroj neuveden']);
    [, $w2_mons] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $w2_key = [];
    foreach ($w2_mons["monitors"] ?? [] as $w2_mon) {
        $w2_key[(int)($w2_mon['id'] ?? 0)] = $w2_mon['statusKey'] ?? null;
    }
    check('C-11: nikdy nehlásil = čeká na data, zmlkl = agent mlčí', [$w2_key[191] ?? null, $w2_key[192] ?? null, $w2_key[195] ?? null], ['unknown_new', 'unknown_stale', 'maintenance']);
    [, $w2_sum] = api_get_auth($base, 'action=monitor_insights&monitor_id=195', $cookie_jar);
    check_false('C-11: souhrn údržby neříká „nedostupný“', str_contains((string)($w2_sum['summary'] ?? ''), 'nedostupný'));
    check('C-11: souhrn nese stav ve sdíleném slovníku', $w2_sum['status']['key'] ?? null, 'maintenance');
    check_true('W2-2: souhrn nese i statusSentence (stav bez starostí, ty jsou v nálezech)',
        is_string($w2_sum['statusSentence'] ?? null) && ($w2_sum['statusSentence'] ?? '') !== '');
    [, $w2_sum_new] = api_get_auth($base, 'action=monitor_insights&monitor_id=191', $cookie_jar);
    check_true('C-11: nový monitor čeká na data (dostal ' . json_encode($w2_sum_new['summary'] ?? null, JSON_UNESCAPED_UNICODE) . ')',
        str_contains((string)($w2_sum_new['summary'] ?? ''), 'čeká na data'));

    // --- charts-06/15: counters as increments, nothing across a gap -------
    // fw_accepted is a lifetime counter. Readings a minute apart, a reboot
    // (the counter drops) and a three-hour gap: 10, 20, (reset), 15, (gap), 10.
    $w2_vm = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, checked_at, fw_accepted, load_avg_1, load_avg_5, load_avg_15, cpu_usage, iowait_pct, entropy_avail)
                            VALUES (193, DATE_SUB(NOW(), INTERVAL ? SECOND), ?, ?, ?, ?, ?, ?, 256)");
    $w2_series = [[14400, 900000], [14340, 900010], [14280, 900030], [14220, 5], [14160, 20],
        [1800, 700000], [1740, 700010]];
    foreach ($w2_series as $w2_i => [$w2_ago, $w2_val]) {
        $w2_vm->execute([$w2_ago, $w2_val, $w2_i, $w2_i * 0.8 + 1, $w2_i * 0.5 + 2, ($w2_i * 7) % 5 + $w2_i, ($w2_i * 3) % 4]);
    }
    // More readings for the correlations (at least ten pairs).
    for ($w2_i = 0; $w2_i < 12; $w2_i++) {
        $w2_vm->execute([1680 - $w2_i * 60, 700020 + $w2_i * 10, 7 + $w2_i, (7 + $w2_i) * 0.8 + 1, (7 + $w2_i) * 0.5 + 2, ($w2_i * 7) % 5 + $w2_i, ($w2_i * 3) % 4]);
    }
    [$w2_b_code, $w2_b] = api_get_auth($base, 'action=metric_series_batch&monitor_id=193&period=24h', $cookie_jar);
    check('charts-06: metric_series_batch vrací 200', $w2_b_code, 200);
    $w2_fw = $w2_b['series']['fw_accepted'] ?? [];
    check('charts-06: čítač v dávce jako přírůstky, ne celoživotní součet', array_map('floatval', array_slice(array_column($w2_fw['points'] ?? [], 1), 0, 4)), [10.0, 20.0, 15.0, 10.0]);
    check_true('charts-06: a řekne to v popisku', str_contains((string)($w2_fw['label'] ?? ''), '(přírůstek)') && ($w2_fw['counter'] ?? false) === true);
    [, $w2_ms] = api_get_auth($base, 'action=metric_series&monitor_id=193&metric=fw_accepted&period=24h', $cookie_jar);
    check('charts-15: metric_series stejné přírůstky, přes mezeru nic', array_map('floatval', array_slice(array_column($w2_ms['points'] ?? [], 1), 0, 4)), [10.0, 20.0, 15.0, 10.0]);
    [, $w2_ent] = api_get_auth($base, 'action=metric_series&monitor_id=193&metric=entropy&period=24h', $cookie_jar);
    check('W2-4: konstantní metrika má jednu hodnotu', $w2_ent['distinctValues'] ?? null, 1);

    // --- W2-4 / charts-29: no correlation with the own family ---------------
    [, $w2_corr] = api_get_auth($base, 'action=metric_correlations&monitor_id=193&metric=load1&period=24h&all=1', $cookie_jar);
    $w2_corr_keys = array_column($w2_corr['correlations'] ?? [], 'key');
    check_false('charts-29: load1 se nesrovnává s load5/load15', in_array('load5', $w2_corr_keys, true) || in_array('load15', $w2_corr_keys, true));
    check('charts-29: rodina předmětu', $w2_corr['family'] ?? null, 'load');
    [, $w2_corr_cpu] = api_get_auth($base, 'action=metric_correlations&monitor_id=193&metric=cpu&period=24h', $cookie_jar);
    $w2_loads = array_intersect(array_column($w2_corr_cpu['correlations'] ?? [], 'key'), ['load1', 'load5', 'load15']);
    check('charts-29: z rodiny load jen nejsilnější člen', count($w2_loads), 1);

    // --- charts-25: the heatmap starts where the data starts --------------
    [, $w2_hm] = api_get_auth($base, 'action=metric_heatmap&monitor_id=193&metric=cpu&days=30', $cookie_jar);
    $w2_first = $pdo->query("SELECT DATE(MIN(checked_at)) FROM vps_metrics WHERE monitor_id = 193")->fetchColumn();
    check('charts-25: firstSampleDay je první den se vzorkem', $w2_hm['firstSampleDay'] ?? null, $w2_first);
    $w2_hm_days = array_column($w2_hm['days'] ?? [], 'day');
    check_true('charts-25: mřížka zůstává hustá a ten den v ní je', count($w2_hm_days) === 30 && in_array($w2_first, $w2_hm_days, true));
    check('charts-25: požadované okno zůstává čitelné', $w2_hm['requestedDays'] ?? null, 30);

    // --- W2-10: the recorded HTTP code, not an invented "200 OK" ----------
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, check_stages) VALUES
                (1, 'down', 120, '" . json_encode(['http' => ['ok' => false, 'status_code' => 502]]) . "')");
    [, $w2_wo] = api_get_auth($base, 'action=websites_overview', $cookie_jar);
    check('W2-10: přehled webů nese zaznamenaný kód HTTP', $w2_wo['monitors']['1']['httpStatusCode'] ?? 'chybí', 502);
    check_true('W2-10: a čas té kontroly', is_string($w2_wo['monitors']['1']['httpCheckedAt'] ?? null));
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message) VALUES (1, 'down', NULL, 'DNS selhalo')");
    [, $w2_wo2] = api_get_auth($base, 'action=websites_overview', $cookie_jar);
    check('W2-10: kontrola bez HTTP fáze nemá kód, ne 200', array_key_exists('httpStatusCode', $w2_wo2['monitors']['1'] ?? []) ? $w2_wo2['monitors']['1']['httpStatusCode'] : 'chybí', null);

    // --- W2-7: downtime against the budget, incidents per monitor ---------
    $pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('W2 incident', 'minor', 'resolved', 190)");
    [$w2_sla_code, $w2_sla] = api_get_auth($base, 'action=sla_report&days=7', $cookie_jar);
    check('W2-7: sla_report vrací 200', $w2_sla_code, 200);
    $w2_sla_row = array_values(array_filter($w2_sla['monitors'] ?? [], fn ($r) => (int)($r['id'] ?? 0) === 190))[0] ?? [];
    check('W2-7: počet incidentů v okně', $w2_sla_row['incidentCount'] ?? null, 1);
    $w2_budget = $w2_sla_row['measuredMinutes'] !== null ? round($w2_sla_row['measuredMinutes'] * (100 - (float)$w2_sla['slaGoal']) / 100, 1) : null;
    check_true('W2-7: rozpočet výpadku je cíl nad změřeným časem (dostal ' . json_encode([$w2_sla_row['measuredMinutes'] ?? null, $w2_sla_row['budgetMinutes'] ?? null]) . ')',
        ($w2_sla_row['measuredMinutes'] ?? 0) > 0 && ($w2_sla_row['budgetMinutes'] ?? null) === $w2_budget);

    // --- charts-15: which day an interface's bytes belong to ---------------
    $pdo->exec("DELETE FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface IN ('w2test0', 'w2big0')");
    $w2_if = function (float $rx) use ($base, $agent_payload): int {
        $ch = curl_init($base . '/agent_api.php');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_POSTFIELDS => json_encode(array_merge($agent_payload, ['interfaces' => [['iface' => 'w2test0', 'rx_bytes' => $rx, 'tx_bytes' => 0]]])),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        ]);
        curl_exec($ch);
        return (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    };
    $w2_today_rx = fn (): ?float => ($v = $pdo->query("SELECT rx_bytes_total FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface = 'w2test0' AND date = CURDATE()")->fetchColumn()) === false ? null : (float)$v;
    check('charts-15: hlášení s rozhraním projde', $w2_if(5e12), 200);
    check('charts-15: první čtení je základ, ne dnešních 5 TB', $w2_today_rx(), 0.0);
    $w2_if(5e12 + 1000);
    check('charts-15: další čtení téhož dne se připíše', $w2_today_rx(), 1000.0);
    // The router was off over midnight: the row is yesterday's and old.
    $pdo->exec("UPDATE monitor_interface_traffic SET date = DATE_SUB(CURDATE(), INTERVAL 1 DAY), updated_at = DATE_SUB(NOW(), INTERVAL 2 DAY)
                WHERE monitor_id = 2 AND iface = 'w2test0'");
    $w2_if(5e12 + 8e11);
    check('charts-15: bajty chybějících dnů se dnešku nepřipíšou', $w2_today_rx(), 0.0);
    $pdo->exec("INSERT INTO monitor_interface_traffic (monitor_id, iface, date, rx_bytes_total, tx_bytes_total) VALUES (2, 'w2big0', CURDATE(), 2e14, 1000)");
    [, $w2_itd] = api_get_auth($base, 'action=interface_traffic_daily&monitor_id=2&days=3', $cookie_jar);
    $w2_big = array_values(array_filter($w2_itd['interfaces'] ?? [], fn ($i) => ($i['iface'] ?? '') === 'w2big0'))[0]['days'][0] ?? [];
    check('charts-15: den nad rychlostí linky × 24 h se odmítne, ne nakreslí',
        [array_key_exists('rxBytes', $w2_big) ? $w2_big['rxBytes'] : 'chybí', (float)($w2_big['txBytes'] ?? -1), $w2_big['rejected'] ?? null], [null, 1000.0, ['rx']]);
    $w2_big_if = array_values(array_filter($w2_itd['interfaces'] ?? [], fn ($i) => ($i['iface'] ?? '') === 'w2big0'))[0] ?? [];
    check('charts-15: neznámá rychlost linky je null, ne vymyšlená', array_key_exists('linkMbit', $w2_big_if) ? $w2_big_if['linkMbit'] : 'chybí', null);

    // --- C-12: one findings feed -------------------------------------------
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message) VALUES (194, 'down', NULL, 'HTTP 502 Bad Gateway')");
    [$w2_anon] = api_get($base, 'action=findings');
    check('C-12: zjištění jen po přihlášení', $w2_anon, 401);
    [$w2_f_code, $w2_f] = api_get_auth($base, 'action=findings&limit=500&lang=cs', $cookie_jar);
    check('C-12: findings vrací 200', $w2_f_code, 200);
    $w2_by_key = [];
    foreach ($w2_f['findings'] ?? [] as $w2_item) {
        $w2_by_key[$w2_item['key']] = $w2_item;
    }
    $w2_down = $w2_by_key['status:194:status_down'] ?? [];
    check('C-12: výpadek je kritický nález u svého zařízení', [$w2_down['severity'] ?? null, $w2_down['monitorName'] ?? null, $w2_down['title'] ?? null], ['critical', 'W2 nález', 'Nedostupný']);
    check('C-12: a nese důvod poslední kontroly', $w2_down['detail'] ?? null, 'HTTP 502 Bad Gateway');
    check_true('C-12: a od kdy', is_string($w2_down['since'] ?? null));
    check('C-12: certifikát za 3 dny je varování', [$w2_by_key['certificate:194:ssl_expiring']['severity'] ?? null, $w2_by_key['certificate:194:ssl_expiring']['detail'] ?? null], ['warning', 'Zbývá dní: 3.']);
    // The website has been down since its last check counted nine.
    check('stejné dny má i seznam monitorů', array_column(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? [], 'details', 'id')[194]['ssl_days_remaining'] ?? null, 3);
    check_true('C-12: agent mlčí je nález', isset($w2_by_key['status:192:status_unknown_stale']));
    check_false('C-12: čekání na data ani údržba nálezem nejsou', isset($w2_by_key['status:191:status_unknown_stale']) || count(array_filter(array_keys($w2_by_key), fn ($k) => str_contains($k, ':195:'))) > 0);
    check('C-12: kritické první', $w2_f['findings'][0]['severity'] ?? null, 'critical');
    check('C-12: zdroj se nerozbil', $w2_f['sourceErrors'] ?? null, []);
    $w2_dev = array_values(array_filter($w2_f['devices'] ?? [], fn ($d) => ($d['monitorId'] ?? 0) === 194))[0] ?? [];
    check('C-12: zařízení s nejhorším nálezem', [$w2_dev['worst'] ?? null, $w2_dev['critical'] ?? null], ['critical', 1]);
    check_true('C-12: počty a prohlédnutá zařízení', ($w2_f['counts']['critical'] ?? 0) >= 1 && ($w2_f['monitorsChecked'] ?? 0) >= count($w2_f['devices'] ?? []));
    [, $w2_one] = api_get_auth($base, 'action=findings&monitor_id=194', $cookie_jar);
    check_true('C-12: jedno zařízení = jen jeho nálezy', ($w2_one['total'] ?? 0) >= 2
        && array_unique(array_column($w2_one['findings'] ?? [], 'monitorId')) === [194]);
    // Nobody is called to a monitor that is switched off or in a window, and its
    // certificate and disk are not measured meanwhile. Its own page still says it.
    $w2_quiet = function (string $set) use ($pdo, $base, $cookie_jar, $w2_f): array {
        $pdo->exec("UPDATE monitors SET {$set} WHERE id = 194");
        $fleet = api_get_auth($base, 'action=findings&limit=500&lang=cs', $cookie_jar)[1];
        $own = api_get_auth($base, 'action=findings&monitor_id=194&lang=cs', $cookie_jar)[1];
        return [in_array(194, array_merge(array_column($fleet['findings'] ?? [], 'monitorId'), array_column($fleet['devices'] ?? [], 'monitorId')), true),
            ($fleet['monitorsChecked'] ?? 0) - ($w2_f['monitorsChecked'] ?? 0), in_array('ssl_expiring', array_column($own['findings'] ?? [], 'kind'), true)];
    };
    check('C-12: pozastavený, v údržbě, s údržbou naplánovanou na zítra a po údržbě', [$w2_quiet("status = 'paused'"), $w2_quiet("status = 'down', maintenance = 1"),
        $w2_quiet('maintenance_start = NOW() + INTERVAL 1 DAY'), $w2_quiet('maintenance = 0, maintenance_start = NULL')], [[false, -1, true], [false, -1, true], [true, 0, true], [true, 0, true]]);
    [, $w2_en] = api_get_auth($base, 'action=findings&monitor_id=194&lang=en', $cookie_jar);
    check('C-12: anglicky', array_column($w2_en['findings'] ?? [], 'title', 'key')['status:194:status_down'] ?? null, 'Down');
    api_get_auth($base, 'action=findings&limit=1&lang=cs', $cookie_jar);
    [, $w2_page] = api_get_auth($base, 'action=findings&limit=1&offset=1', $cookie_jar);
    check('C-12: stránkování', [count($w2_page['findings'] ?? []), $w2_page['offset'] ?? null, $w2_page['total'] ?? null], [1, 1, $w2_f['total'] ?? -1]);

    // --- C-3: previousAvg, the mean of the window before -------------------
    // The previous 24 h window lies 24-48 h back. Readings 25 h ago, a minute
    // apart: CPU 10/20/30, TS3 process CPU only twice (too few for a mean),
    // fw_accepted 1000 -> 1030 (increments 5, 10, 15), entropy never.
    $s3_prev = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, checked_at, cpu_usage, ts_clients_online, ts_process_cpu, fw_accepted)
                              VALUES (?, DATE_SUB(NOW(), INTERVAL ? SECOND), ?, ?, ?, ?)");
    foreach ([[90000, 10, null, 50, 1000], [89940, 20, null, 70, 1005], [89880, 30, null, null, 1015], [89820, null, null, null, 1030]] as $s3_row) {
        $s3_prev->execute([193, ...$s3_row]);
    }
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES
                (193, 'up', 100, DATE_SUB(NOW(), INTERVAL 25 HOUR)), (193, 'up', 200, DATE_SUB(NOW(), INTERVAL 25 HOUR)),
                (193, 'up', 300, DATE_SUB(NOW(), INTERVAL 25 HOUR))");
    $s3_avg = fn (array $b, string $k) => array_key_exists('previousAvg', $b['series'][$k] ?? [])
        ? ($b['series'][$k]['previousAvg'] === null ? null : (float)$b['series'][$k]['previousAvg']) : 'chybí';
    [$s3_code, $s3_b] = api_get_auth($base, 'action=metric_series_batch&monitor_id=193&period=24h&lang=cs', $cookie_jar);
    check('C-3: dávka vrací 200', $s3_code, 200);
    check('C-3: průměr předchozího okna', [$s3_avg($s3_b, 'cpu'), $s3_avg($s3_b, 'response_time')], [20.0, 200.0]);
    check('C-3: čítač srovnává přírůstky, ne celoživotní součet', $s3_avg($s3_b, 'fw_accepted'), 10.0);
    check('C-3: dva vzorky jsou málo, null', $s3_avg($s3_b, 'ts_process_cpu'), null);
    check('C-3: nic neměřeno = null, ne nula', $s3_avg($s3_b, 'entropy'), null);
    check('C-3: každá řada nese previousAvg', array_keys(array_filter($s3_b['series'] ?? [], fn ($s) => !array_key_exists('previousAvg', $s))), []);
    // columns=1 is what the app asks for: the times once, the values beside
    // them. Put together again they are the points of the older form.
    $sc_points = static function (array $answer): array {
        foreach ($answer['series'] as $key => $of) {
            $times = $of['times'] ?? $answer['times'];
            $points = [];
            foreach ($of['values'] as $i => $value) {
                if ($value !== null) {
                    $points[] = [$times[$i], $value];
                }
            }
            unset($of['values'], $of['times']);
            $answer['series'][$key] = $of + ['points' => $points];
        }
        unset($answer['times']);
        return $answer;
    };
    $sc_same = [];
    foreach ([[193, '24h'], [193, '7d'], [2, '24h'], [1, '24h']] as [$sc_id, $sc_period]) {
        [, $sc_old] = api_get_auth($base, "action=metric_series_batch&monitor_id={$sc_id}&period={$sc_period}&lang=cs", $cookie_jar);
        [$sc_code, $sc_new] = api_get_auth($base, "action=metric_series_batch&monitor_id={$sc_id}&period={$sc_period}&lang=cs&columns=1", $cookie_jar);
        $sc_same["{$sc_id} {$sc_period}"] = [$sc_code, count($sc_old['series'] ?? []) > 50, $sc_points($sc_new) == $sc_old];
    }
    check('se společnými časy (columns=1) vyjdou tytéž body, jednotky i průměry', $sc_same, array_fill_keys(['193 24h', '193 7d', '2 24h', '1 24h'], [200, true, true]));
    [, $sc_new] = api_get_auth($base, 'action=metric_series_batch&monitor_id=193&period=24h&columns=1', $cookie_jar);
    check('časy jsou v odpovědi jednou a řada, kterou nikdo neměří, je prázdná',
        [count($sc_new['times']) === count($sc_new['series']['cpu']['values']), $sc_new['series']['hdd']['values'], isset($sc_new['series']['cpu']['times']), isset($sc_new['series']['response_time']['times'])],
        [true, [], false, true]);
    // Several series share ts_clients_online. Its SQL alias must not slide
    // onto the next column and hand TeamSpeak clients the TS3 CPU mean.
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at, last_checked) VALUES
                (196, 'W2 TeamSpeak', 'teamspeak', 'ts.example.org', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW())");
    foreach ([[90000, null, 4, 50, null], [89940, null, 6, 70, null], [89880, null, 8, 90, null]] as $s3_row) {
        $s3_prev->execute([196, ...$s3_row]);
    }
    [, $s3_ts] = api_get_auth($base, 'action=metric_series_batch&monitor_id=196&period=24h', $cookie_jar);
    check('C-3: sdílený sloupec nepřebere průměr jiné metriky', [$s3_avg($s3_ts, 'ts_clients'), $s3_avg($s3_ts, 'ts_process_cpu')], [6.0, 70.0]);

    // --- R351: TeamSpeak's summary quotes the ring's score ------------------
    // It quoted TeamSpeak's own area score, so the sentence and the ring next
    // to it could show two different numbers for one server. An open
    // incident costs the ring points, the area score none: here they differ.
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES
                (196, 'up', 40, DATE_SUB(NOW(), INTERVAL 3 MINUTE)),
                (196, 'up', 42, DATE_SUB(NOW(), INTERVAL 2 MINUTE)),
                (196, 'up', 41, DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
    $pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('W2 incident', 'minor', 'investigating', 196)");
    [$ts_mi_code, $ts_mi] = api_get_auth($base, 'action=monitor_insights&monitor_id=196&lang=cs', $cookie_jar);
    $ts_ring = $ts_mi['health']['score'] ?? null;
    check_true('R351: TeamSpeak má skóre prstence jiné než staré skóre oblastí (dostal ' . json_encode([$ts_ring, $ts_mi['healthScore']['score'] ?? null]) . ')',
        $ts_mi_code === 200 && is_int($ts_ring) && $ts_ring !== ($ts_mi['healthScore']['score'] ?? null));
    check_true('R351: věta i stavová věta citují skóre prstence (dostal ' . json_encode([$ts_mi['summary'] ?? null, $ts_mi['healthScore']['score'] ?? null], JSON_UNESCAPED_UNICODE) . ')',
        str_contains((string)($ts_mi['summary'] ?? ''), "({$ts_ring}/100)") && str_contains((string)($ts_mi['statusSentence'] ?? ''), "({$ts_ring}/100)"));
    check_true('R351: staré healthScore pro starší klienty zůstává', is_array($ts_mi['healthScore'] ?? null));
    [, $w2_web_mi] = api_get_auth($base, 'action=monitor_insights&monitor_id=193&lang=cs', $cookie_jar);
    check_false('R351: jiný typ dál skóre do věty nedává', str_contains((string)($w2_web_mi['summary'] ?? ''), '/100)'));

    // --- charts-22: an English page gets English metric names ---------------
    [, $s3_en] = api_get_auth($base, 'action=metric_series_batch&monitor_id=193&period=24h&lang=en', $cookie_jar);
    check('charts-22: dávka anglicky', [$s3_en['series']['cpu']['label'] ?? null, $s3_en['series']['response_time']['label'] ?? null, $s3_en['series']['fw_accepted']['label'] ?? null],
        ['CPU usage', 'Response time (HTTP/Ping)', 'Firewall - accepted (increase)']);
    [, $s3_ms] = api_get_auth($base, 'action=metric_series&monitor_id=193&metric=fw_accepted&period=24h&lang=en', $cookie_jar);
    check('charts-22: řada čítače anglicky', $s3_ms['label'] ?? null, 'Firewall - accepted (increase)');
    [, $s3_md] = api_get_auth($base, 'action=metric_detail&monitor_id=193&metric=cpu&lang=en', $cookie_jar);
    check('charts-22: stránka metriky anglicky i s příbuznými', [$s3_md['metric']['label'] ?? null, array_column($s3_md['related'] ?? [], 'label', 'key')['load1'] ?? null], ['CPU usage', 'Load average (1 min)']);
    [, $s3_hm] = api_get_auth($base, 'action=metric_heatmap&monitor_id=193&metric=cpu&days=30&lang=en', $cookie_jar);
    check('charts-22: heatmapa anglicky', $s3_hm['label'] ?? null, 'CPU usage');
    [, $s3_corr] = api_get_auth($base, 'action=metric_correlations&monitor_id=193&metric=load1&period=24h&all=1&lang=en', $cookie_jar);
    check('charts-22: korelace anglicky', [$s3_corr['label'] ?? null, array_column($s3_corr['correlations'] ?? [], 'label', 'key')['cpu'] ?? null], ['Load average (1 min)', 'CPU usage']);
    // ?lang sticks to the session (lang.php): switch back, and Czech returns.
    [, $s3_cs] = api_get_auth($base, 'action=metric_series_batch&monitor_id=193&period=24h&lang=cs', $cookie_jar);
    check('charts-22: zpět česky', [$s3_cs['series']['cpu']['label'] ?? null, $s3_cs['series']['fw_accepted']['label'] ?? null], ['Využití CPU', 'Firewall - propuštěno (přírůstek)']);
} finally {
    $pdo->exec("DELETE FROM monitor_interface_traffic WHERE monitor_id = 2 AND iface IN ('w2test0', 'w2big0')");
    $pdo->exec("DELETE FROM incidents WHERE title = 'W2 incident'");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 1 AND (check_stages LIKE '%502%' OR error_message = 'DNS selhalo')");
    $pdo->exec("DELETE FROM settings WHERE key_name IN ('websites_overview_cache', 'dashboard_insights_cache_cs', 'dashboard_insights_cache_en')");
    foreach ([190, 191, 192, 193, 194, 195, 196] as $w2_mid) {
        $pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = {$w2_mid}");
        $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = {$w2_mid}");
        $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id = {$w2_mid}");
        $pdo->exec("DELETE FROM monitors WHERE id = {$w2_mid}");
    }
}

// =======================================================================
// UX wave 2 on main (w2m), server.
//
// N-2  the 90-day strip reads finished days from the uptime_daily rollup, so
//      days 31-90 keep their response and check counts after log pruning.
// N-3  findings&summary=1: the bell's counts, kept a minute, cleared by an
//      archive or a mute.
// CR-9b the knowledge tips in the findings feed, without repeating a reason.
// N-1  the health score 0-100 with its breakdown, public without hardware.
//      Regions carry the country for the public page's flags.
// =======================================================================
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at, last_checked) VALUES
            (197, 'W2M web s historií', 'web', 'https://w2m.example.org', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 100 DAY), NOW()),
            (198, 'W2M server', 'vps', 'w2m-server', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 6 DAY), NOW()),
            (199, 'W2M bez dat', 'web', 'https://w2m-nic.example.org', 'unknown', 'Test', NOW(), NULL)");
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 198")->execute([json_encode([
    'agent_last_seen' => time(), 'cpu' => 97, 'ram' => 30, 'temperature' => 85, 'agent_type' => 'bash',
    // A latch of the router rules (two bad reports in a row): an open problem.
    'wan_alert_sent' => true,
])]);
$pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('W2M incident', 'minor', 'monitoring', 197)");
$w2m_ud = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up, checks_down, checks_warning, avg_response_ms,
                         secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured)
                         VALUES (197, DATE_SUB(CURDATE(), INTERVAL ? DAY), ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)");
// 60 days back: known only from its check counts (rolled up before the time
// columns existed, its logs long pruned). 45 days back: a whole day in time.
$w2m_ud->execute([60, 100, 98, 2, 250.0, null, null, null, null, null, null]);
$w2m_ud->execute([45, 288, 288, 0, 180.0, 86400, 0, 0, 0, 0, 0]);
$w2m_logs = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_from, checked_at) VALUES (?, 'up', ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
foreach ([50, 40, 30, 20, 10, 2] as $w2m_min) {
    $w2m_logs->execute([198, 20, null, $w2m_min]);
    $w2m_logs->execute([197, 120, '🇩🇪 Frankfurt, DE (AS13335 Cloudflare)', $w2m_min]);
}
$pdo->exec("INSERT INTO vps_metrics (monitor_id, checked_at, cpu_usage, ram_usage) VALUES (198, NOW(), 97, 30)");
try {
    // --- N-2 ---------------------------------------------------------------
    [$w2m_code, $w2m_du] = api_get_auth($base, 'action=daily_uptime&days=90&lang=cs', $cookie_jar);
    check('N-2: daily_uptime na 90 dní vrací 200', $w2m_code, 200);
    $w2m_days = array_column($w2m_du['series']['197'] ?? [], null, 'day');
    $w2m_d60 = $w2m_days[date('Y-m-d', strtotime('-60 day'))] ?? [];
    $w2m_d45 = $w2m_days[date('Y-m-d', strtotime('-45 day'))] ?? [];
    $w2m_d50 = $w2m_days[date('Y-m-d', strtotime('-50 day'))] ?? [];
    check('N-2: den jen z počtů kontrol: výpadek, odezva ze souhrnu, pokrytí neznámé',
        [$w2m_d60['status'] ?? null, $w2m_d60['avgMs'] ?? null, array_key_exists('coveragePct', $w2m_d60) ? $w2m_d60['coveragePct'] : 'chybí'], ['down', 250, null]);
    check_true('N-2: a věta cituje počty kontrol (dostal ' . json_encode($w2m_d60['detail'] ?? null, JSON_UNESCAPED_UNICODE) . ')',
        str_contains((string)($w2m_d60['detail'] ?? ''), '2 z 100'));
    check('N-2: den v čase po pročištění logů: zelený, odezva ze souhrnu, celé pokrytí',
        [$w2m_d45['status'] ?? null, $w2m_d45['avgMs'] ?? null, (float)($w2m_d45['coveragePct'] ?? -1)], ['up', 180, 100.0]);
    check('N-2: den bez souhrnu i logů je nodata bez odezvy', [$w2m_d50['status'] ?? null, array_key_exists('avgMs', $w2m_d50) ? $w2m_d50['avgMs'] : 'chybí'], ['nodata', null]);
    check('N-2: dnešek dál z logů', $w2m_days[date('Y-m-d')]['avgMs'] ?? null, 120);
    check('N-2: řada má všech 90 dní', count($w2m_du['series']['197'] ?? []), 90);

    // --- CR-9b: tips in the feed -------------------------------------------
    $pdo->exec("DELETE FROM settings WHERE key_name LIKE 'findings\\_summary\\_%'");
    [$w2m_fc, $w2m_f] = api_get_auth($base, 'action=findings&monitor_id=198&lang=cs', $cookie_jar);
    check('CR-9b: zjištění jednoho zařízení vrací 200 bez chyb zdroje', [$w2m_fc, $w2m_f['sourceErrors'] ?? null], [200, []]);
    $w2m_keys = array_column($w2m_f['findings'] ?? [], 'source', 'key');
    check('CR-9b: tip o teplotě je v jednom seznamu jako zdroj tip',
        [$w2m_keys['tip:198:knowledge_tip_temperature_high'] ?? null, $w2m_keys['metric:198:metric_high'] ?? null], ['tip', 'metric']);
    check_false('CR-9b: tip o CPU vedle metric_high CPU nezdvojí', isset($w2m_keys['tip:198:knowledge_tip_cpu_high']));

    // --- N-3: the bell's counts ---------------------------------------------
    $pdo->exec("UPDATE monitors SET status = 'paused' WHERE id = 199");
    [$w2m_sc, $w2m_s] = api_get_auth($base, 'action=findings&summary=1', $cookie_jar);
    [, $w2m_full] = api_get_auth($base, 'action=findings&limit=500', $cookie_jar);
    $pdo->exec("UPDATE monitors SET status = 'unknown' WHERE id = 199");
    check('N-3: souhrn vrací 200 a jen počty', [$w2m_sc, array_key_exists('findings', $w2m_s), array_key_exists('cachedAt', $w2m_s) ? $w2m_s['cachedAt'] : 'chybí'], [200, false, null]);
    check('N-3: počty souhlasí s plným seznamem, i když je něco pozastavené', [$w2m_s['counts'] ?? null, $w2m_s['total'] ?? null, $w2m_s['monitorsChecked'] ?? null],
        [$w2m_full['counts'] ?? -1, $w2m_full['total'] ?? -1, $w2m_full['monitorsChecked'] ?? -1]);
    [, $w2m_s2] = api_get_auth($base, 'action=findings&summary=1', $cookie_jar);
    check_true('N-3: druhý dotaz do minuty je z uložených počtů a přizná to', is_string($w2m_s2['cachedAt'] ?? null) && ($w2m_s2['counts'] ?? null) === ($w2m_s['counts'] ?? -1));
    // The counts may be a minute old, whether cron runs is always asked now:
    // otherwise the bell of a stopped collection would say that all is well.
    $w2m_ran = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'last_cron_run'")->fetchColumn();
    $w2m_fresh = function (string $ran) use ($base, $cookie_jar, $set_setting): array {
        $set_setting('last_cron_run', $ran);
        [, $kept] = api_get_auth($base, 'action=findings&summary=1', $cookie_jar);
        [, $full] = api_get_auth($base, 'action=findings&limit=1', $cookie_jar);
        return [is_string($kept['cachedAt'] ?? null), $kept['collectionFresh'] ?? null, $full['collectionFresh'] ?? null];
    };
    check('N-3: cron běží: řeknou to i uložené počty', $w2m_fresh(date('Y-m-d H:i:s')), [true, true, true]);
    check('N-3: cron stojí: řeknou to i uložené počty', $w2m_fresh(date('Y-m-d H:i:s', time() - 3600)), [true, false, false]);
    $pdo->exec("DELETE FROM settings WHERE key_name LIKE 'findings\\_summary\\_%'");
    [, $w2m_s3] = api_get_auth($base, 'action=findings&summary=1', $cookie_jar);
    check('N-3: a souhrn počítaný teď také', [$w2m_s3['cachedAt'] ?? null, $w2m_s3['collectionFresh'] ?? null], [null, false]);
    $w2m_ran === false ? $pdo->exec("DELETE FROM settings WHERE key_name = 'last_cron_run'") : $set_setting('last_cron_run', (string)$w2m_ran);
    // The public health score is kept for a minute as well, and the archive's
    // own list of keys used to leave it out.
    api_get($base, 'action=health&scope=public&lang=cs');
    $w2m_hc_kept = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM settings WHERE key_name = 'health_cache_public'")->fetchColumn();
    check('N-3: veřejné skóre zdraví je v cache', $w2m_hc_kept(), 1);
    [$w2m_ac] = api_post($base, 'action=archive_monitor', ['id' => 199], $cookie_jar);
    check('N-3: archivace projde', $w2m_ac, 200);
    check('N-3: archivace smaže uložené počty', (int)$pdo->query("SELECT COUNT(*) FROM settings WHERE key_name LIKE 'findings\\_summary\\_%'")->fetchColumn(), 0);
    check('N-3: i veřejné skóre zdraví, které monitor ještě počítalo', $w2m_hc_kept(), 0);
    api_post($base, 'action=unarchive_monitor', ['id' => 199], $cookie_jar);
    $pdo->exec("UPDATE monitors SET status = 'unknown', last_checked = NULL WHERE id = 199");

    // --- N-1: health score --------------------------------------------------
    [$w2m_mi_code, $w2m_mi] = api_get_auth($base, 'action=monitor_insights&monitor_id=198&lang=cs', $cookie_jar);
    check('N-1: monitor_insights vrací 200', $w2m_mi_code, 200);
    $w2m_h = $w2m_mi['health'] ?? [];
    $w2m_hc = array_column($w2m_h['components'] ?? [], null, 'key');
    // availability 100, WAN 20 ms 100, alerts 50 (WAN lost), fresh 100,
    // CPU 97 % = 0, 85 °C = 20, disk unmeasured:
    // (3000 + 1000 + 750 + 1000 + 0 + 200) / 90 = 66,1.
    check('N-1: skóre serveru jen ze změřeného', [$w2m_h['score'] ?? null, $w2m_h['grade'] ?? null, $w2m_h['measuredWeight'] ?? null, $w2m_h['measuredComponents'] ?? null], [66, 'poor', 90, 6]);
    $w2m_pts = fn (string $k) => array_key_exists($k, $w2m_hc) ? $w2m_hc[$k]['points'] : 'chybí';
    check('N-1: rozpad bodů pod prstencem', [$w2m_pts('cpu_ram'), $w2m_pts('temperature'), $w2m_pts('disk'), $w2m_pts('latency'), $w2m_pts('alerts')], [0, 20, null, 100, 50]);
    check('N-1: složky nesou český název', $w2m_hc['availability']['label'] ?? null, 'Dostupnost');
    check('N-1: jmenované srážky česky, s hodnotou a prahem, od největší',
        array_map(fn ($d) => [$d['kind'], $d['label'], $d['points']], $w2m_h['deductions'] ?? []),
        [['cpu_high', 'Vytížení CPU 97 %, nad 70 %', 16.7], ['cpu_temp_high', 'Teplota CPU 85 °C, nad 65 °C', 8.9], ['wan_lost', 'Primární WAN bez internetu', 8.3]]);
    check_false('N-1: srážka nevrací vnitřní parametry', array_key_exists('params', $w2m_h['deductions'][0] ?? ['params' => 1]));
    [, $w2m_mi197] = api_get_auth($base, 'action=monitor_insights&monitor_id=197&lang=cs', $cookie_jar);
    check_true('N-1: otevřený incident běžícího webu je jmenovaná srážka',
        in_array(['incident_open', 'Otevřený incident'], array_map(fn ($d) => [$d['kind'], $d['label']], $w2m_mi197['health']['deductions'] ?? []), true));
    // The website shares an asset with the server's agent: the page's tips
    // borrow the agent's CPU/RAM (bk_enrich_monitor_details), the score must not.
    $pdo->exec("INSERT INTO assets (id, name) VALUES (9197, 'W2M stroj')");
    $pdo->exec("UPDATE monitors SET asset_id = 9197, agent_key = 'w2m-score-key' WHERE id = 198");
    $pdo->exec("UPDATE monitors SET asset_id = 9197 WHERE id = 197");
    [, $w2m_mi197b] = api_get_auth($base, 'action=monitor_insights&monitor_id=197&lang=cs', $cookie_jar);
    $w2m_c197 = array_column($w2m_mi197b['health']['components'] ?? [], null, 'key');
    check('N-1: web na stejném stroji nepřebírá CPU serveru', array_key_exists('cpu_ram', $w2m_c197) ? $w2m_c197['cpu_ram']['points'] : 'chybí', null);
    [, $w2m_mi_en] = api_get_auth($base, 'action=monitor_insights&monitor_id=198&lang=en', $cookie_jar);
    check('N-1: anglicky anglická slova', array_column($w2m_mi_en['health']['deductions'] ?? [], 'label'),
        ['CPU usage 97 %, above 70 %', 'CPU temperature 85 °C, above 65 °C', 'Primary WAN has no internet']);
    // lang sticks to the session (lang.php): back to Czech for what follows.
    api_get_auth($base, 'action=monitor_insights&monitor_id=198&lang=cs', $cookie_jar);

    [$w2m_hs_code, $w2m_hs] = api_get_auth($base, 'action=health&lang=cs', $cookie_jar);
    check('N-1: action=health vrací 200', $w2m_hs_code, 200);
    $w2m_assets = array_column($w2m_hs['assets'] ?? [], null, 'monitorId');
    check('N-1: zařízení bez dat nemá skóre, ne 100', array_key_exists(199, $w2m_assets) ? $w2m_assets[199]['score'] : 'chybí', null);
    check('N-1: skóre zařízení v přehledu = skóre na jeho stránce, i se srážkami',
        [$w2m_assets[198]['score'] ?? null, array_column($w2m_assets[198]['deductions'] ?? [], 'label')], [66, array_column($w2m_h['deductions'] ?? [], 'label')]);
    check('N-1: i web sdílející stroj s agentem má v přehledu totéž skóre jako na své stránce',
        [$w2m_assets[197]['score'] ?? 'chybí', array_column($w2m_assets[197]['deductions'] ?? [], 'kind')],
        [$w2m_mi197b['health']['score'] ?? 'chybí', array_column($w2m_mi197b['health']['deductions'] ?? [], 'kind')]);
    // The network: the mean of the scored, non-paused monitors - or null when
    // fewer than half of them have a score. The test database holds fixtures
    // of earlier blocks too, so the rule is checked against the answer's own list.
    $w2m_live = array_filter($w2m_hs['assets'] ?? [], fn ($a) => empty($a['paused']));
    $w2m_scored = array_values(array_filter(array_column($w2m_live, 'score'), fn ($v) => $v !== null));
    $w2m_net = $w2m_hs['network'] ?? [];
    check('N-1: síť počítá změřená a nepozastavená zařízení', [$w2m_net['assetsScored'] ?? null, $w2m_net['assetsTotal'] ?? null], [count($w2m_scored), count($w2m_live)]);
    check('N-1: síť je průměr změřených, nebo null pod polovinou',
        array_key_exists('score', $w2m_net) ? $w2m_net['score'] : 'chybí', 2 * count($w2m_scored) >= count($w2m_live) && $w2m_scored ? (int)round(array_sum($w2m_scored) / count($w2m_scored)) : null);
    check_true('N-1: srážky sítě nesou zařízení a český popis', ($w2m_net['score'] ?? null) === null
        || array_filter($w2m_net['deductions'] ?? [], fn ($d) => !is_int($d['monitorId'] ?? null) || !is_string($d['label'] ?? null) || $d['label'] === '') === []);

    $pdo->exec("DELETE FROM settings WHERE key_name = 'health_cache_public'");
    [$w2m_pub_code, $w2m_pub] = api_get($base, 'action=health&scope=public&lang=cs');
    check('N-1: veřejné skóre vrací 200', $w2m_pub_code, 200);
    check('N-1: veřejně jen skóre sítě, žádné skóre po zařízeních', array_keys($w2m_pub), ['network', 'formulaVersion', 'generatedAt']);
    check('N-1: veřejně bez hardwaru', array_values(array_intersect(array_column($w2m_pub['network']['components'] ?? [], 'key'), ['cpu_ram', 'disk', 'temperature'])), []);
    $w2m_pub_ids = array_map('intval', array_column(api_get($base, 'action=monitors&scope=public')[1]['monitors'] ?? [], 'id'));
    check('N-1: veřejné srážky jen veřejných služeb, bez hardwaru a vnitřností routeru',
        array_values(array_filter($w2m_pub['network']['deductions'] ?? [], fn ($d) => !in_array((int)($d['monitorId'] ?? 0), $w2m_pub_ids, true)
            || in_array($d['kind'] ?? '', ['cpu_high', 'ram_high', 'disk_full', 'smart_failed', 'cpu_temp_high', 'disk_temp_high', 'wan_lost', 'lte_backup_lost', 'wan_link_degraded', 'conntrack_full', 'firewall_disabled', 'dns_resolver_failed',
                'service_failed', 'unit_failed', 'fs_readonly'], true))), []);
    check_false('N-1: soukromý server se veřejně nejmenuje', in_array(198, array_map(fn ($d) => (int)($d['monitorId'] ?? 0), $w2m_pub['network']['deductions'] ?? []), true));
    [, $w2m_pub_en] = api_get($base, 'action=health&scope=public&lang=en');
    check_true('N-1: uložená veřejná odpověď se přesto popíše jazykem návštěvníka',
        ($w2m_pub_en['network']['components'][0]['label'] ?? null) === 'Availability' && ($w2m_pub_en['generatedAt'] ?? 1) === ($w2m_pub['generatedAt'] ?? 2));

    // --- regions: the country for the flags ---------------------------------
    $pdo->exec("DELETE FROM settings WHERE key_name LIKE 'regions_cache_%'");
    [$w2m_rc, $w2m_rg] = api_get($base, 'action=regions&scope=public');
    $w2m_fra = array_values(array_filter($w2m_rg['regions'] ?? [], fn ($r) => str_contains((string)($r['location'] ?? ''), 'Frankfurt')))[0] ?? [];
    check('vlajky: veřejná místa nesou zemi', [$w2m_rc, $w2m_fra['country'] ?? null], [200, 'DE']);
    check_true('vlajky: každé místo má klíč country (null = bez vlajky)', array_filter($w2m_rg['regions'] ?? [], fn ($r) => !array_key_exists('country', $r)) === []);
} finally {
    $pdo->exec("DELETE FROM settings WHERE key_name LIKE 'findings\\_summary\\_%' OR key_name LIKE 'regions_cache_%' OR key_name = 'health_cache_public'");
    $pdo->exec("DELETE FROM incidents WHERE monitor_id IN (197, 198, 199)");
    $pdo->exec("DELETE FROM assets WHERE id = 9197");
    foreach ([197, 198, 199] as $w2m_mid) {
        $pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = {$w2m_mid}");
        $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = {$w2m_mid}");
        $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id = {$w2m_mid}");
        $pdo->exec("DELETE FROM monitors WHERE id = {$w2m_mid}");
    }
}
