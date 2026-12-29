<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * a broken config.php, the agents' own payloads, updates that wait.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// config.php that prints something (27 Sep 2026)
//
// A hand edit on the server left "Ah" before <?php. Every endpoint that loads
// config.php answered "Ah{...}", /app could not parse a single answer for an
// hour, and the monitoring noticed nothing. db.php now holds such output
// back: the machine endpoints answer exactly as before, health.php fails its
// check and site_health tells an admin what the file prints.
// =======================================================================
$co_clean = (string)file_get_contents($config_path);
[, $co_ps_clean] = api_get($base, 'action=public_status');
try {
    bk_test_put_config($config_path, 'Ah' . $co_clean);
    [$c, $j, $b] = api_get($base, 'action=public_status');
    check('config.php s „Ah": veřejné API odpoví čistým JSONem', [$c, substr($b, 0, 1), is_array($j)], [200, '{', true]);
    check('se stejnými klíči jako s čistým souborem', array_keys((array)$j), array_keys((array)$co_ps_clean));
    [$c, , $b] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], '{"agent_key":"neexistujici"}');
    check_true('příjem od agenta odpoví JSONem bez „Ah"', is_array(json_decode($b, true)) && !str_starts_with($b, 'Ah'));
    [$c, , $b] = hb_ping($base, str_repeat('b', 48));
    check_true('heartbeat taky', is_array(json_decode($b, true)) && !str_starts_with($b, 'Ah'));
    [$c, $j, $b] = api_get_auth($base, 'action=site_health', $cookie_jar);
    check('site_health adminovi řekne 2 bajty před <?php a jaké',
        [$c, $j['configOutput'] ?? null], [200, ['bytes' => 2, 'where' => ['before_open_tag'], 'excerpt' => 'Ah']]);
    check('a sám začíná JSONem', substr($b, 0, 1), '{');
    [$c] = api_get($base, 'action=site_health');
    check('anonym site_health nedostane', $c, 403);
    [$c, $b] = $page_get('/health.php?format=json', $cookie_jar);
    $co_health = json_decode($b, true);
    $co_check = array_values(array_filter($co_health['checks'] ?? [], fn ($x) => ($x['name'] ?? '') === 'config.php output'))[0] ?? [];
    check('health.php to hlásí jako chybu', [$c, $co_health['success'] ?? null, $co_check['ok'] ?? null], [200, false, false]);
    check_true('s počtem bajtů a úryvkem', str_contains((string)($co_check['detail'] ?? ''), 'prints 2 bytes')
        && str_contains((string)($co_check['detail'] ?? ''), '"Ah"'));

    // The classic ending: PHP swallows the one newline after the closing tag.
    bk_test_put_config($config_path, $co_clean . "?>\n");
    [$c, $j] = api_get_auth($base, 'action=site_health', $cookie_jar);
    check('klasické ukončení značkou a koncem řádku nic nevypisuje',
        [$c, array_key_exists('configOutput', (array)$j) ? $j['configOutput'] : 'chybí'], [200, null]);
    [, $b] = $page_get('/health.php?format=json', $cookie_jar);
    $co_check = array_values(array_filter(json_decode($b, true)['checks'] ?? [], fn ($x) => ($x['name'] ?? '') === 'config.php output'))[0] ?? [];
    check('a health.php ho nechá projít', $co_check['ok'] ?? null, true);
    bk_test_put_config($config_path, $co_clean . "?>\n\n");
    [, $j] = api_get_auth($base, 'action=site_health', $cookie_jar);
    check('prázdný řádek navíc za koncovou značkou je 1 bajt za ní',
        $j['configOutput'] ?? null, ['bytes' => 1, 'where' => ['after_close_tag'], 'excerpt' => '\\n']);
} finally {
    bk_test_put_config($config_path, $co_clean);
}
[, $j] = api_get_auth($base, 'action=site_health', $cookie_jar);
check('s čistým config.php site_health nic nehlásí', array_key_exists('configOutput', (array)$j) ? $j['configOutput'] : 'x', null);
check('a skryté soubory z balíčku má server všechny', $j['missingFiles'] ?? null, []);
rename($root . '/uploads/.htaccess', $root . '/uploads/htaccess-test');
try {
    check('soubor, který nahrávání vynechalo, site_health pojmenuje',
        api_get_auth($base, 'action=site_health', $cookie_jar)[1]['missingFiles'] ?? null, ['uploads/.htaccess']);
} finally {
    rename($root . '/uploads/htaccess-test', $root . '/uploads/.htaccess');
}

// =======================================================================
// The cron self-check of the site's own public API
//
// bk_self_check_run() against this server's real public_status, in a child
// PHP that loads the app the way cron.php does. The channels are replaced by
// a recorder, so nothing is sent. A failure is a stubbed "Ah{...}" answer on
// the same URL, because db.php keeps the real API clean now.
// =======================================================================
$sc_code = 'require ' . var_export($root . '/bootstrap.php', true) . ';'
    . '$notes = [];'
    . '$notify = function (PDO $p, string $e, array $s) use (&$notes): array {'
    . '    $notes[] = [$e, $s["failures"] ?? null];'
    . '    return ["attempted" => 2, "sent" => 0, "unknown" => 1, "failed" => 1];'
    . '};'
    . '$bad = fn (string $u): array => ["code" => 200, "body" => "Ah{\"status\":\"healthy\"}", "errno" => 0, "error" => ""];'
    . '$url = ' . var_export($base . '/api.php?action=public_status', true) . ';'
    . '$pdo->exec("DELETE FROM settings WHERE key_name = \'self_check_state\'");'
    . '$t = time(); $r = [];'
    . '$r[] = bk_self_check_run($pdo, $url, $t, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 30, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 300, fetch: $bad, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 360, fetch: $bad, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 420, fetch: $bad, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 480, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 540, notify: $notify);'
    . '$cfg = ["bytes" => 2, "where" => ["before_open_tag"], "excerpt" => "Ah"];'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 780, $cfg, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, $url, $t + 840, $cfg, notify: $notify);'
    . '$r[] = bk_self_check_run($pdo, null, $t + 900, notify: $notify);'
    . 'echo json_encode(["runs" => $r, "notes" => $notes]);';
$sc_out = [];
exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($sc_code) . ' 2>&1', $sc_out, $sc_rc);
$sc = json_decode((string)end($sc_out), true);
check('samokontrola proběhla v podřízeném PHP', [$sc_rc, is_array($sc)], [0, true]);
$sc_runs = $sc['runs'] ?? [];
check('skutečné veřejné API prochází', [$sc_runs[0]['state'] ?? null, $sc_runs[0]['ran'] ?? null,
    array_key_exists('reason', $sc_runs[0] ?? []) ? $sc_runs[0]['reason'] : 'chybí'], ['ok', true, null]);
check('za 30 s se znovu nečte', [$sc_runs[1]['ran'] ?? null, $sc_runs[1]['state'] ?? null], [false, 'ok']);
check('„Ah{…}": první selhání, zatím nikomu', [$sc_runs[2]['state'] ?? null, $sc_runs[2]['failures'] ?? null, $sc_runs[2]['reason'] ?? null],
    ['failed', 1, '2 bytes before the JSON: "Ah"']);
check('druhé: upozornění odešlo, převzetí nepotvrzené', [$sc_runs[3]['failures'] ?? null, $sc_runs[3]['alertResult'] ?? null, $sc_runs[3]['alerted'] ?? null],
    [2, 'unknown', true]);
check('třetí už nikomu', $sc_runs[4]['failures'] ?? null, 3);
// One pass after an announced failure is not a recovery yet: a flapping API
// would send a failure and a recovery every few minutes.
check('první úspěch po ohlášeném selhání: zatím se obnova neohlásí', [$sc_runs[5]['state'] ?? null, $sc_runs[5]['ran'] ?? null,
    $sc_runs[5]['alerted'] ?? null], ['recovering', true, true]);
check('druhý za sebou: stav ok a výsledek zprávy o obnově', [$sc_runs[6]['state'] ?? null, $sc_runs[6]['recoveryResult'] ?? null], ['ok', 'unknown']);
// db.php keeps the real API clean while config.php prints something, so the
// fault fails the check itself, or it would reach no channel.
check('výstup config.php selže kontrolu i s čistým API', [$sc_runs[7]['state'] ?? null, $sc_runs[7]['failures'] ?? null, $sc_runs[7]['reason'] ?? null],
    ['failed', 1, 'config.php prints 2 bytes (before_open_tag), held back from every answer']);
check('a po druhém za sebou jde upozornění stejnou cestou', [$sc_runs[8]['failures'] ?? null, $sc_runs[8]['alertResult'] ?? null,
    $sc_runs[8]['alerted'] ?? null], [2, 'unknown', true]);
check('upozornění: selhání API, obnova, selhání kvůli config.php', $sc['notes'] ?? null, [['failed', 2], ['restored', 0], ['failed', 2]]);
check('bez site_url kontrola neběží a řekne to', [$sc_runs[9]['state'] ?? null, $sc_runs[9]['ran'] ?? null], ['unconfigured', false]);
[$c, $j] = api_get_auth($base, 'action=site_health', $cookie_jar);
check('site_health nese stav samokontroly', [$c, $j['selfCheck']['state'] ?? null], [200, 'unconfigured']);
$pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('self_check_state', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")
    ->execute([json_encode(['state' => 'failed', 'url' => 'https://example.com/status/api.php?action=public_status',
        'checkedAt' => '2026-09-27T18:10:00+02:00', 'failures' => 3, 'since' => '2026-09-27T18:00:00+02:00',
        'reason' => 'HTTP 500', 'lastOkAt' => null, 'alerted' => false, 'alertAttemptAt' => '2026-09-27T18:05:00+02:00',
        'alertResult' => 'failed', 'recoveredFrom' => null])]);
[, $j] = api_get_auth($base, 'action=site_health', $cookie_jar);
check('a selhání se vším, co /app ukazuje', $j['selfCheck'] ?? null, ['state' => 'failed',
    'url' => 'https://example.com/status/api.php?action=public_status', 'checkedAt' => '2026-09-27T18:10:00+02:00',
    'failures' => 3, 'since' => '2026-09-27T18:00:00+02:00', 'reason' => 'HTTP 500', 'lastOkAt' => null,
    'alertAttemptAt' => '2026-09-27T18:05:00+02:00', 'alertResult' => 'failed']);
$pdo->exec("DELETE FROM settings WHERE key_name = 'self_check_state'");
[, $j] = api_get_auth($base, 'action=site_health', $cookie_jar);
check('před prvním během cronu je selfCheck null', array_key_exists('selfCheck', (array)$j) ? $j['selfCheck'] : 'chybí', null);

// =======================================================================
// Agent contract: the agents' own golden payloads (agents/tests/golden).
//
// Every report above is written on this side of the wire. The agents repo
// keeps one normalised dry-run payload per agent, and its CI fails when the
// agent's output drifts from it (tests/README.md, "Golden payloads"). Here
// those files go through the real agent_api.php, twice, so the second report
// takes the "previous report" paths too. Each must be accepted with nothing in
// ingest_issues or details_dropped, and every key the agent sends must land
// in last_details or in a column, or be on the short list below that says
// where else it goes. A value the agent measured must not come out as null.
// A key the server drops is then a red test on the gitlink bump that brings
// it, instead of a value that quietly never shows up.
// =======================================================================
$ac_dir = $root . '/../../agents/tests/golden';
// File => the agent_type inside it, so a file mixed up with another cannot pass.
$ac_files = ['openwrt' => 'openwrt', 'linux-bash' => 'bash', 'linux-python' => 'python'];
// Keys that are deliberately NOT in last_details or a column, and where they go.
$ac_elsewhere = [
    'agent_key' => 'the credential: checked, never stored',
    'speedtests' => 'rows in speedtest_results, counted below',
];
// Ingest issues a golden payload is KNOWN to raise, pinned exactly: a new one
// fails, and so does an entry here once its cause is gone (then delete it).
// openwrt: the stub librespeed files of the agents' tests/openwrt-stubs carry
// byte counts that do not fit 15 s at the stated rate (1850.23 Mbit/s with
// 2531000000 B), so the server rightly flags the items as a unit error. The
// fix belongs to that stub fixture, not to the server.
$ac_known_issues = [
    'openwrt' => [
        ['type' => 'unit_mismatch', 'key' => '2026-09-20T05:23:41+02:00', 'bytes' => null],
        ['type' => 'unit_mismatch', 'key' => '2026-09-20T05:41:02+02:00', 'bytes' => null],
        ['type' => 'unit_mismatch', 'key' => '2026-09-20T06:02:00+02:00', 'bytes' => null],
    ],
];
$ac_not_metrics = require __DIR__ . '/fixtures/agent_not_metrics.php';

$ac_golden = [];
foreach ($ac_files as $ac_name => $ac_type) {
    $ac_raw = is_file("{$ac_dir}/{$ac_name}.json") ? file_get_contents("{$ac_dir}/{$ac_name}.json") : false;
    $ac_pl = is_string($ac_raw) ? json_decode($ac_raw, true) : null;
    $ac_ok = is_array($ac_pl) && ($ac_pl['agent_type'] ?? null) === $ac_type;
    // Never a skip: a green section over zero payloads would verify nothing,
    // exactly like a run without the submodule used to.
    check("kontrakt: agents/tests/golden/{$ac_name}.json je hlášení agenta {$ac_type}", $ac_ok, true);
    if ($ac_ok) {
        $ac_golden[$ac_name] = $ac_pl;
    } else {
        fwrite(STDERR, "  {$ac_dir}/{$ac_name}.json chybí nebo není platný. Chybí submodul `agents`?\n"
            . "  Spusťte: git submodule update --init (gitlink agents musí obsahovat tests/golden/)\n");
    }
}

// Which agent key feeds which vps_metrics column, read from $metric_row the
// way run_agent_metric_lint.php reads it. A column is 1:1 when its value is
// bk_agent_num/int($data, 'key') or one variable assigned from exactly one
// key. Composite values ($swap ?? $ow_swap_pct, band totals, WAN steps) count
// their keys as stored, but are not compared value by value.
$ac_api_src = (string)file_get_contents($root . '/agent_report.php');
$ac_col_of = [];
$ac_stored = [];
$ac_cols = [];
preg_match('/\$metric_row = \[(.*?)\n            \];/s', $ac_api_src, $ac_row_m);
preg_match_all("/^\s*'([a-z0-9_]+)' => (.+),\s*$/m", $ac_row_m[1] ?? '', $ac_rows, PREG_SET_ORDER);
foreach ($ac_rows as [, $ac_col, $ac_expr]) {
    $ac_cols[] = $ac_col;
    $ac_keys = [];
    if (preg_match("/^bk_agent_(?:num|int)\(\\\$data, '([a-z0-9_]+)'\)$/", $ac_expr, $ac_direct)) {
        $ac_keys = [$ac_direct[1]];
    } else {
        preg_match_all('/\$(\w+)/', $ac_expr, $ac_vars);
        foreach (array_unique($ac_vars[1]) as $ac_var) {
            if (preg_match('/\$' . preg_quote($ac_var, '/') . '\s*=(?!=)([^;]*);/', $ac_api_src, $ac_assign)) {
                preg_match_all("/\\\$data\['([a-z0-9_]+)'\]|bk_agent_(?:num|int|str|bool)\(\\\$data, '([a-z0-9_]+)'/", $ac_assign[1], $ac_km, PREG_SET_ORDER);
                foreach ($ac_km as $ac_k) {
                    $ac_keys[] = ($ac_k[2] ?? '') !== '' ? $ac_k[2] : $ac_k[1];
                }
            }
        }
        $ac_keys = array_values(array_unique($ac_keys));
        if (!preg_match('/^\$\w+$/', $ac_expr) || count($ac_keys) !== 1) {
            foreach ($ac_keys as $ac_k) {
                $ac_stored[$ac_k] = true;
            }
            continue;
        }
    }
    $ac_stored[$ac_keys[0]] = true;
    $ac_col_of[$ac_keys[0]] = $ac_col;
}
// The reading is tried on known rows first: a pattern that stopped matching
// would otherwise report every key as "fine" for ever.
check('kontrakt: mapa $metric_row se z agent_api.php přečte (vzorky)', [
    $ac_col_of['cpu'] ?? null, $ac_col_of['entropy'] ?? null, $ac_col_of['fw_accepted'] ?? null,
    $ac_col_of['cpu_core_max_pct'] ?? null, isset($ac_col_of['swap']), isset($ac_stored['swap_pct']),
    isset($ac_col_of['wan_rx_errors']), count($ac_cols) >= 80,
], ['cpu_usage', 'entropy_avail', 'fw_accepted', 'cpu_core_max', false, true, false, true]);

// The payload goes out exactly as the agent printed it. Only the key and the
// router's clock (the stored metric is its distance from ours) are replaced.
$ac_post = function (array $body) use ($base): array {
    $ch = curl_init($base . '/agent_api.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($raw, true), $raw];
};
$ac_details = function (int $id) use ($pdo): array {
    $st = $pdo->prepare("SELECT last_details FROM monitors WHERE id = ?");
    $st->execute([$id]);
    $d = json_decode((string)$st->fetchColumn(), true);
    return is_array($d) ? $d : [];
};
$ac_metrics = function (int $id) use ($pdo): array {
    $st = $pdo->prepare("SELECT * FROM vps_metrics WHERE monitor_id = ? ORDER BY id DESC LIMIT 1");
    $st->execute([$id]);
    return $st->fetch() ?: [];
};
// What one report left behind: [code, success, ingest_issues, details_dropped].
$ac_outcome = function (array $resp, int $code, string $raw, array $d): array {
    return [$code, $resp['success'] ?? substr($raw, 0, 300),
        array_key_exists('ingest_issues', $d) ? $d['ingest_issues'] : 'chybí', $d['details_dropped'] ?? []];
};
// Every object key path inside a value: 'wifi_radios[].noise', 'wan_path.sqm[].iface'.
$ac_paths = function ($v, string $prefix) use (&$ac_paths): array {
    $out = [];
    if (!is_array($v)) {
        return $out;
    }
    $list = array_is_list($v);
    foreach ($v as $k => $item) {
        $p = $list ? $prefix . '[]' : $prefix . '.' . $k;
        if (!$list) {
            $out[$p] = true;
        }
        $out += $ac_paths($item, $p);
    }
    return $out;
};
$ac_ids = [];
$ac_new_monitor = function (string $name, string $agent_type) use ($pdo, &$ac_ids): array {
    $id = 9301 + count($ac_ids);
    $key = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, agent_key) VALUES (?, ?, ?, '', 'unknown', 'Kontrakt', ?)")
        ->execute([$id, $name, $agent_type === 'openwrt' ? 'openwrt' : 'vps', $key]);
    $ac_ids[] = $id;
    return [$id, $key];
};

try {
    $ac_seen = [];
    foreach ($ac_golden as $ac_name => $ac_pl) {
        $ac_seen = array_merge($ac_seen, array_keys($ac_pl));
        [$ac_id, $ac_key] = $ac_new_monitor("Kontrakt {$ac_name}", $ac_pl['agent_type']);
        $ac_body = array_merge($ac_pl, ['agent_key' => $ac_key]);
        if (array_key_exists('agent_time', $ac_pl)) {
            $ac_body['agent_time'] = time();
        }
        foreach ([1, 2] as $ac_n) {
            [$ac_code, $ac_resp, $ac_raw] = $ac_post($ac_body);
            check("kontrakt {$ac_name}, hlášení {$ac_n}: přijato (200, success) a nic se neztratí (ingest_issues, details_dropped)",
                $ac_outcome(is_array($ac_resp) ? $ac_resp : [], $ac_code, $ac_raw, $ac_details($ac_id)),
                [200, true, $ac_known_issues[$ac_name] ?? [], []]);
        }

        $ac_d = $ac_details($ac_id);
        $ac_row = $ac_metrics($ac_id);
        $ac_lost = [];
        foreach ($ac_pl as $ac_k => $ac_v) {
            if (isset($ac_elsewhere[$ac_k])) {
                continue;
            }
            $ac_in_details = array_key_exists($ac_k, $ac_d);
            $ac_col = $ac_col_of[$ac_k] ?? null;
            if (!$ac_in_details && !isset($ac_stored[$ac_k])) {
                $ac_lost[] = "{$ac_k}: zahozený potichu, není v last_details ani ve sloupci";
                continue;
            }
            if ($ac_v === null) {
                continue;
            }
            if ($ac_in_details && $ac_d[$ac_k] === null) {
                $ac_lost[] = "{$ac_k}: agent poslal hodnotu, v last_details je null";
            }
            if ($ac_col !== null && (is_int($ac_v) || is_float($ac_v)) && ($ac_row[$ac_col] ?? null) === null) {
                $ac_lost[] = "{$ac_k}: agent poslal číslo, sloupec {$ac_col} je NULL";
            }
        }
        check("kontrakt {$ac_name}: každý klíč agenta se uloží a změřená hodnota nezmizí", $ac_lost, []);

        // The sanitizers (wifi_radios, storage_disks, wan_path, lan_ports, updates) keep
        // an allow-list of nested keys, and drop the rest on purpose: that is
        // where a new key of the agent would vanish without a trace. Today
        // they keep every key the agents send. A new one fails here.
        $ac_nested = [];
        foreach ($ac_pl as $ac_k => $ac_v) {
            if (is_array($ac_v) && is_array($ac_d[$ac_k] ?? null)) {
                $ac_nested = array_merge($ac_nested,
                    array_keys(array_diff_key($ac_paths($ac_v, $ac_k), $ac_paths($ac_d[$ac_k], $ac_k))));
            }
        }
        check("kontrakt {$ac_name}: ani vnořený klíč agenta se v last_details neztratí", $ac_nested, []);

        $ac_st = $pdo->prepare("SELECT COUNT(*) FROM speedtest_results WHERE monitor_id = ?");
        $ac_st->execute([$ac_id]);
        check("kontrakt {$ac_name}: každý speedtest je řádek speedtest_results, i po druhém hlášení jen jednou",
            (int)$ac_st->fetchColumn(), is_array($ac_pl['speedtests'] ?? null) ? count($ac_pl['speedtests']) : 0);

        // The lint reads the agents' sources with a regex. agent.py and keys
        // composed at run time slip past it. The golden payload does not.
        $ac_unlisted = [];
        foreach ($ac_pl as $ac_k => $ac_v) {
            if ((is_int($ac_v) || is_float($ac_v)) && !isset($ac_stored[$ac_k]) && !in_array($ac_k, $ac_not_metrics, true)) {
                $ac_unlisted[] = $ac_k;
            }
        }
        check("kontrakt {$ac_name}: číselný klíč je ukládaná metrika, nebo výjimka v fixtures/agent_not_metrics.php", $ac_unlisted, []);

        // A brand-new router's first report: nothing measured yet. Accepted,
        // nothing lost, and no column may make a number up.
        [$ac_id0, $ac_key0] = $ac_new_monitor("Kontrakt {$ac_name} (vše null)", $ac_pl['agent_type']);
        $ac_nulls = array_merge(array_fill_keys(array_keys($ac_pl), null),
            ['agent_key' => $ac_key0, 'agent_type' => $ac_pl['agent_type'], 'version' => $ac_pl['version'] ?? null]);
        [$ac_code, $ac_resp, $ac_raw] = $ac_post($ac_nulls);
        check("kontrakt {$ac_name}, vše null: přijato a nic se neztratí",
            $ac_outcome(is_array($ac_resp) ? $ac_resp : [], $ac_code, $ac_raw, $ac_details($ac_id0)), [200, true, [], []]);
        $ac_row0 = $ac_metrics($ac_id0);
        check("kontrakt {$ac_name}, vše null: žádný sloupec vps_metrics si hodnotu nevymyslí",
            array_keys(array_filter(array_intersect_key($ac_row0, array_flip($ac_cols)), fn ($v) => $v !== null)), []);
        check_true("kontrakt {$ac_name}, vše null: řádek metrik vznikl", $ac_row0 !== []);
    }
    // An entry no golden payload carries any more is stale and would hide the
    // next key of that name.
    if ($ac_golden !== []) {
        check('kontrakt: seznam klíčů mimo last_details nemá zastaralé položky', array_values(array_diff(array_keys($ac_elsewhere), $ac_seen)), []);
    }
} finally {
    if ($ac_ids !== []) {
        $ac_in = implode(', ', array_map('intval', $ac_ids));
        $ac_tables = $pdo->query("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'monitor_id'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ac_tables as $ac_table) {
            $pdo->exec("DELETE FROM `{$ac_table}` WHERE monitor_id IN ({$ac_in})");
        }
        $pdo->exec("DELETE FROM monitors WHERE id IN ({$ac_in})");
    }
}

// =======================================================================
// What waits to be updated, from the agent's report to the findings feed and
// the weekly report. The server takes the `updates` block before any agent
// sends it. It is always information: no count of problems may move.
// =======================================================================
$up_key = bin2hex(random_bytes(16));
$up_ins = $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, agent_key, is_public, last_details) VALUES (?, ?, 'vps', '', 'up', 'Kontrakt', ?, 1, ?)");
$up_ins->execute([9361, 'Čekající server', $up_key, null]);
// The newest version is read from the agent file. A deploy puts it here, so
// one is made only where it is missing, and its version is asked for.
$up_file = $root . '/agent.sh';
$up_file_made = !is_file($up_file) && file_put_contents($up_file, "AGENT_VERSION=\"0.0.2\"\n") !== false;
$up_latest = bk_get_agent_latest_version('bash');
$up_ins->execute([9362, 'Tichý server', null, json_encode(['agent_last_seen' => time() - 2 * 86400, 'reboot_required' => true, 'agent_type' => 'bash', 'agent_version' => '0.0.1'])]);
try {
    $up_report = function (array $extra) use ($ac_post, $up_key): int {
        return $ac_post(array_merge(['agent_key' => $up_key, 'agent_type' => 'bash', 'version' => '0.0.1', 'cpu' => 5, 'ram' => 20, 'hdd' => 30], $extra))[0];
    };
    $up_findings = function (string $lang) use ($base, $cookie_jar): array {
        [, $f] = api_get_auth($base, "action=findings&monitor_id=9361&lang={$lang}", $cookie_jar);
        return ['counts' => $f['counts'] ?? null, 'items' => array_column(array_filter($f['findings'] ?? [], fn ($i) => $i['source'] === 'update'), null, 'kind')];
    };
    // An agent that does not send the block, like all of them today, and is current.
    check('updates: hlášení bez bloku projde', $up_report(['version' => $up_latest]), 200);
    $up_d = $ac_details(9361);
    check('updates: a nic netvrdí', [$up_d['updates'] ?? 'nic', $up_d['reboot_required_since'] ?? 'nic', $up_findings('cs')['items']], ['nic', 'nic', []]);
    $up_quiet = build_digest_data($pdo, 'weekly');
    check('updates: v přehledu proto není', isset(array_column($up_quiet['updates'], 'reasons', 'name')['Čekající server']), false);

    $up_t = time();
    $up_block = ['manager' => 'apt', 'pending' => 12, 'security' => 3, 'listed_at' => $up_t - 3600, 'auto' => false, 'cizi_klic' => 'x'];
    check('updates: hlášení s blokem projde', $up_report(['reboot_required' => true, 'updates' => $up_block]), 200);
    $up_d = $ac_details(9361);
    $up_since = [$up_d['updates']['security_since'] ?? 0, $up_d['reboot_required_since'] ?? 0];
    check_true('updates: server si zapíše, od kdy to vidí (dostal ' . json_encode($up_since) . ')', min($up_since) >= $up_t && max($up_since) <= time());
    unset($up_d['updates']['security_since']);
    check('updates: uloží se jen známé klíče', $up_d['updates'], array_diff_key($up_block, ['cizi_klic' => 1]));

    // Three and nine days later, with automatic updates on by now.
    $up_d = $ac_details(9361);
    $up_d['reboot_required_since'] = $up_t - 3 * 86400;
    $up_d['updates']['security_since'] = $up_t - 9 * 86400;
    $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 9361")->execute([json_encode($up_d)]);
    $up_report(['reboot_required' => true, 'updates' => ['auto' => true] + $up_block]);
    $up_cs = $up_findings('cs');
    check('updates: nálezy jsou dva, informace, a od kdy drží přes další hlášení', array_map(fn ($i) => [$i['severity'], $i['title'], $i['since']], $up_cs['items']), [
        'os_security_stuck' => ['info', 'Bezpečnostní aktualizace čekají na instalaci', date('c', $up_t - 9 * 86400)],
        'reboot_pending' => ['info', 'Server čeká na restart', date('c', $up_t - 3 * 86400)],
    ]);
    check('updates: mezi problémy se nepočítají', [$up_cs['counts']['critical'] ?? null, $up_cs['counts']['warning'] ?? null], [0, 0]);
    check('updates: anglicky', array_column($up_findings('en')['items'], 'title'), ['Security updates are waiting to be installed', 'The server is waiting for a restart']);
    [, $up_mi] = api_get_auth($base, 'action=monitor_insights&monitor_id=9361&lang=cs', $cookie_jar);
    check_false('updates: tip na stránce serveru to neopakuje', str_contains((string)json_encode($up_mi['tips'] ?? null, JSON_UNESCAPED_UNICODE), 'restart'));
    [, , $up_public] = api_get($base, 'action=monitors&scope=public');
    check('updates: veřejná stránka server zná, ale o aktualizacích mlčí',
        [str_contains($up_public, 'ekající server') || str_contains($up_public, 'ekaj\u00edc\u00ed server'), (bool)preg_match('/security_since|reboot_required|"updates"/', $up_public)], [true, false]);

    $up_loud = build_digest_data($pdo, 'weekly');
    $up_rows = array_column($up_loud['updates'], 'reasons', 'name');
    check('updates: přehled má restart, aktualizace i starého agenta', array_column($up_rows['Čekající server'] ?? [], 'kind'), ['reboot_pending', 'os_security_stuck', 'agent_update']);
    check_false('updates: server, který se dva dny neozval, v přehledu není', isset($up_rows['Tichý server']));
    check('updates: počet varování v přehledu se nezmění', $up_loud['warning_count'], $up_quiet['warning_count']);
    $up_html = fn (string $lang): string => bk_with_email_lang($lang, fn () => render_digest_html($up_loud));
    check_true('updates: přehled to řekne česky i s datem', str_contains($up_html('cs'), 'Čekající server: Server čeká na restart (od ' . date('d.m.Y', $up_t - 3 * 86400) . ')'));
    check_true('updates: a anglicky', str_contains($up_html('en'), 'Čekající server: The server is waiting for a restart (since ' . date('d.m.Y', $up_t - 3 * 86400) . ')'));

    // An agent that updates itself and could not says why, of the version that is offered now.
    $up_tried = function (string $version) use ($up_report, $base, $cookie_jar, $pdo): array {
        $up_report(['auto_update' => 1, 'update_failed' => ['version' => $version, 'why' => 'space', 'need_kb' => 424, 'free_kb' => 60]]);
        [, $f] = api_get_auth($base, 'action=findings&monitor_id=9361&lang=cs', $cookie_jar);
        [, $m] = api_get_auth($base, 'action=monitors', $cookie_jar);
        $row = array_column($m['monitors'] ?? [], null, 'id')[9361] ?? [];
        return [str_contains((string)(array_column($f['findings'] ?? [], 'detail', 'kind')['agent_update'] ?? ''), 'je potřeba 424 kB a volných je 60 kB'),
            isset($row['agentUpdateAvailable']), $row['agentUpdateFailed'] ?? null,
            str_contains(bk_with_email_lang('cs', fn () => render_digest_html(build_digest_data($pdo, 'weekly'))), 'je potřeba 424 kB a volných je 60 kB')];
    };
    check('updates: proč se agent neaktualizoval, je v nálezu, u monitoru i v přehledu', $up_tried((string)$up_latest), [true, true, true, true]);
    check('updates: co platilo o jiné verzi, se neříká', $up_tried('0.0.1.9'), [false, true, null, false]);
    [, , $up_public] = api_get($base, 'action=monitors&scope=public');
    check_false('updates: ani tohle na veřejnou stránku nejde', str_contains($up_public, 'update_failed') || str_contains($up_public, 'agentUpdate'));

    // A new machine can say all of it in its very first report.
    $pdo->exec("UPDATE monitors SET last_details = NULL, status = 'unknown' WHERE id = 9361");
    check('updates: první hlášení nového serveru projde', $up_report(['reboot_required' => true, 'updates' => $up_block]), 200);
    $up_d = $ac_details(9361);
    check_true('updates: a obě data má hned', min($up_d['reboot_required_since'] ?? 0, $up_d['updates']['security_since'] ?? 0) >= $up_t);

    // Restarted and up to date: both dates end with it.
    $up_report(['reboot_required' => false, 'updates' => ['auto' => true, 'pending' => 0, 'security' => 0] + $up_block]);
    $up_d = $ac_details(9361);
    check('updates: po restartu a instalaci obě data skončí', [$up_d['reboot_required_since'] ?? null, $up_d['updates']['security_since'] ?? null, $up_findings('cs')['items']], [null, null, []]);
} finally {
    foreach (['monitor_logs', 'vps_metrics', 'metrics_daily', 'monitor_events'] as $up_table) {
        $pdo->exec("DELETE FROM {$up_table} WHERE monitor_id IN (9361, 9362)");
    }
    $pdo->exec("DELETE FROM monitors WHERE id IN (9361, 9362)");
    if ($up_file_made) {
        unlink($up_file);
    }
}

// =======================================================================
// A check that measured nothing is not 0 ms (R2).
//
// Failed checks and maintenance rows were logged with response_time 0, and
// the raw latency readers filtered only IS NOT NULL: every outage was a 0 ms
// dip in the charts, averaged into the heatmap and previousAvg, exported to
// Prometheus and printed on the public map, while the daily rollup (NULLIF)
// left it out. Writers store NULL now. Older rows stay for the 30-day
// retention, so the readers skip 0 too. The 0 rows below are those older rows.
// Own monitors, removed at the end.
// =======================================================================
$rt_settings = $pdo->query("SELECT key_name, key_value FROM settings WHERE key_name IN ('cron_key', 'metrics_token')")->fetchAll(PDO::FETCH_KEY_PAIR);
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES
                (261, 'R2 web', 'web', 'https://r2.example.com', 'up', 'Test'),
                (262, 'R2 TeamSpeak', 'teamspeak', 'ts-r2.example.com', 'down', 'Test')");
    $rt_log = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, check_stages, checked_at)
                             VALUES (?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
    foreach ([
        // The 24 hours before the window, for previousAvg: three measured, three
        // outages. Inserted first - metrics.php reads the newest row by id.
        [261, 'down', 0, 'Timeout', null, 35 * 60], [261, 'down', 0, 'Timeout', null, 34 * 60], [261, 'down', 0, 'Timeout', null, 33 * 60],
        [261, 'up', 300, null, null, 32 * 60], [261, 'up', 300, null, null, 31 * 60], [261, 'up', 300, null, null, 30 * 60],
        // The last 24 hours: two measured checks, an outage and a maintenance tick.
        [261, 'up', 100, null, null, 50],
        [261, 'down', 0, 'cURL chyba: Connection refused', '{"dns":{"ok":true}}', 40],
        [261, 'maintenance', 0, 'Plánovaná údržba', null, 30],
        [261, 'up', 200, null, null, 20],
        // A TeamSpeak node that answered in 40 ms and then went down.
        [262, 'up', 40, null, null, 60],
        [262, 'down', 0, 'TS3 Query port nedostupný', null, 10],
    ] as $rt_row) {
        $rt_log->execute($rt_row);
    }
    $pdo->exec("UPDATE monitors SET last_status_change = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE id = 262");

    [, $rt_series] = api_get_auth($base, 'action=metric_series&monitor_id=261&metric=response_time&period=24h', $cookie_jar);
    check('R2: graf odezvy kreslí jen naměřené kontroly, výpadek ani údržba nejsou 0 ms',
        array_map(fn ($pt) => (float)$pt[1], $rt_series['points'] ?? []), [100.0, 200.0]);

    [, $rt_batch] = api_get_auth($base, 'action=metric_series_batch&monitor_id=261&period=24h', $cookie_jar);
    check('R2: dávka grafů detailu taky',
        array_map(fn ($pt) => (float)$pt[1], $rt_batch['series']['response_time']['points'] ?? []), [100.0, 200.0]);
    $rt_prev = $rt_batch['series']['response_time']['previousAvg'] ?? null;
    check('R2: průměr předchozího období nestahují výpadky k nule', $rt_prev === null ? null : (float)$rt_prev, 300.0);

    [, $rt_hm] = api_get_auth($base, 'action=metric_heatmap&monitor_id=261&metric=response_time&days=3', $cookie_jar);
    $rt_hm_samples = 0;
    $rt_hm_low = [];
    foreach ($rt_hm['days'] ?? [] as $rt_day) {
        $rt_hm_samples += array_sum($rt_day['samples'] ?? []);
        foreach ($rt_day['hours'] ?? [] as $rt_val) {
            if ($rt_val !== null && $rt_val < 100) {
                $rt_hm_low[] = $rt_val;
            }
        }
    }
    check('R2: heatmapa počítá jen naměřené vzorky a žádná hodina neklesne pod nejrychlejší kontrolu',
        [$rt_hm_samples, $rt_hm_low], [5, []]);

    [, $rt_ev] = api_get_auth($base, 'action=events&monitor_id=261&limit=50', $cookie_jar);
    $rt_ev_by = [];
    foreach ($rt_ev['events'] ?? [] as $rt_e) {
        $rt_ev_by[$rt_e['rawStatus'] . ':' . ($rt_e['responseTime'] ?? 'null')] = true;
    }
    check_true('R2: v událostech má výpadek i údržba odezvu null, naměřená kontrola svoje ms',
        isset($rt_ev_by['down:null'], $rt_ev_by['maintenance:null'], $rt_ev_by['up:200'])
        && !isset($rt_ev_by['down:0']) && !isset($rt_ev_by['maintenance:0']));
    [, $rt_ev_ts] = api_get_auth($base, 'action=events&monitor_id=262&limit=50', $cookie_jar);
    check('R2: řádek změny stavu taky',
        [$rt_ev_ts['statusChange']['status'] ?? 'chybí', array_key_exists('responseTime', $rt_ev_ts['statusChange'] ?? []) ? $rt_ev_ts['statusChange']['responseTime'] : 'chybí'],
        ['down', null]);

    [, $rt_stages] = api_get_auth($base, 'action=check_stages&monitor_id=261', $cookie_jar);
    check('R2: rozpad kontroly u výpadku neukazuje 0 ms',
        [$rt_stages['status'] ?? 'chybí', array_key_exists('responseMs', $rt_stages ?? []) ? $rt_stages['responseMs'] : 'chybí'], ['down', null]);
    // The TeamSpeak card tells by it whether its figures are old, and a bare
    // time is another moment in every other zone.
    check_true('rozpad kontroly nese čas i s posunem', preg_match('/T\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', (string)($rt_stages['checkedAt'] ?? '')) === 1);

    [, $rt_ps] = api_get_auth($base, 'action=public_status', $cookie_jar);
    $rt_node = array_values(array_filter($rt_ps['nodes'] ?? [], fn ($n) => ($n['name'] ?? '') === 'R2 TeamSpeak'))[0] ?? null;
    // Not the 40 ms from before the outage either: the map prints the value
    // next to the state word, as the latency the node has now.
    check('R2: uzel mimo provoz nemá na mapě webu odezvu, ani 0 ms z výpadku, ani starou',
        [$rt_node['status'] ?? 'chybí', array_key_exists('latencyMs', $rt_node ?? []) ? $rt_node['latencyMs'] : 'chybí'], ['offline', null]);

    $rt_token = 'r2-' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('metrics_token', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")->execute([$rt_token]);
    [$rt_prom_code, , $rt_prom] = bk_raw_request($base . '/metrics.php?token=' . $rt_token);
    check('R2: Prometheus exportuje odezvu webu z naměřené kontroly',
        [$rt_prom_code, (bool)preg_match('/^bloodkings_monitor_response_time_ms\{name="R2 web",type="web"\} 200$/m', $rt_prom)], [200, true]);
    check_false('R2: a TeamSpeak po výpadku žádnou 0 ms nemá',
        str_contains($rt_prom, 'bloodkings_monitor_response_time_ms{name="R2 TeamSpeak"'));
    // R58: an unknown state was exported as down, and a silent agent's last
    // CPU as current.
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, last_details) VALUES
                (263, 'R58 neznámý', 'agent_service', 'dnsmasq', 'unknown', 'Test', NULL),
                (264, 'R58 tichý', 'vps', 'vps-r58.example.com', 'down', 'Test', '" . json_encode(['cpu' => 42, 'agent_last_seen' => time() - 86400]) . "'),
                (265, 'R58 živý', 'vps', 'vps-r58b.example.com', 'up', 'Test', '" . json_encode(['cpu' => 17, 'agent_last_seen' => time() - 60]) . "')");
    [, , $rt_prom58] = bk_raw_request($base . '/metrics.php?token=' . $rt_token);
    check('R58: neznámý stav nemá vzorek, tichý agent nemá „aktuální“ CPU, živý ano', [
        str_contains($rt_prom58, 'bloodkings_monitor_up{name="R58 neznámý"'),
        str_contains($rt_prom58, 'bloodkings_vps_cpu_percent{name="R58 tichý"}'),
        str_contains($rt_prom58, 'bloodkings_vps_agent_last_seen_timestamp{name="R58 tichý"}'),
        str_contains($rt_prom58, 'bloodkings_vps_cpu_percent{name="R58 živý"} 17'),
    ], [false, false, true, true]);
    $pdo->exec("DELETE FROM monitors WHERE id IN (263, 264, 265)");

    // The deleted PHP node (node_client.php) sent 0 for a failed check. A
    // result that sends nothing used to be stored as 0 too. An 'up' result is
    // timed after the answer arrived (the Cloudflare Worker), so its 0 is an
    // answer under 1 ms.
    $rt_key = 'r2-' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('cron_key', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")->execute([$rt_key]);
    [$rt_node_code] = bk_raw_request($base . '/node_api.php?action=post_results&key=' . $rt_key, ['Content-Type: application/json'], json_encode([
        'location' => 'R2 sonda',
        'results' => [
            ['id' => 261, 'status' => 'down', 'response_time' => 0, 'error' => 'Zavřeno'],
            ['id' => 261, 'status' => 'down', 'error' => 'cURL chyba'],
            ['id' => 261, 'status' => 'up', 'response_time' => 150],
            // A measured answer under 1 ms was truncated to 0, then NULL.
            ['id' => 261, 'status' => 'up', 'response_time' => 0.4],
            ['id' => 261, 'status' => 'up', 'response_time' => 0],
        ],
    ]));
    $rt_probe = $pdo->query("SELECT response_time FROM monitor_logs WHERE monitor_id = 261 AND checked_from = 'R2 sonda' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    check('R2: vzdálená sonda uloží nezměřenou odezvu jako NULL a odezvu pod 1 ms jako 1 ms',
        [$rt_node_code, array_map(fn ($v) => $v === null ? null : (int)$v, $rt_probe)], [200, [null, null, 150, 1, 1]]);

    // A measured answer is never 0 either. monitor_logs keeps whole ms, and a
    // router whose WAN sits on another router's LAN reaches its gateway in
    // 0.3 ms: that went in as 0, which every reader above skips as unmeasured.
    $rt_wan_key = 'r2-wan-' . bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, agent_key) VALUES (263, 'R2 router', 'openwrt', 'r2-router.example.com', 'up', 'Test', ?)")
        ->execute([$rt_wan_key]);
    $rt_wan_codes = [];
    foreach ([0.3, 18.4, 0, -2, null] as $rt_wan) {
        [$rt_wan_codes[]] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'],
            (string)json_encode(['agent_key' => $rt_wan_key, 'cpu' => 10.0, 'ram' => 20.0, 'hdd' => 30.0, 'wan_latency_ms' => $rt_wan]));
    }
    $rt_wan_rows = $pdo->query("SELECT response_time FROM monitor_logs WHERE monitor_id = 263 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    check('R2: latence WAN pod 1 ms je v historii 1 ms, ne 0; nula, záporná a chybějící jsou NULL',
        [$rt_wan_codes, array_map(fn ($v) => $v === null ? null : (int)$v, $rt_wan_rows)],
        [[200, 200, 200, 200, 200], [1, 18, null, null, null]]);
    [, $rt_wan_series] = api_get_auth($base, 'action=metric_series&monitor_id=263&metric=response_time&period=24h', $cookie_jar);
    $rt_wan_points = array_map(fn ($pt) => (float)$pt[1], $rt_wan_series['points'] ?? []);
    sort($rt_wan_points);
    check('R2: a graf odezvy routeru tu 1 ms nakreslí', $rt_wan_points, [1.0, 18.0]);
    // A node in service keeps its newest measured latency on the map, past
    // the reports whose ping got no answer.
    [, $rt_ps_up] = api_get_auth($base, 'action=public_status', $cookie_jar);
    $rt_router = array_values(array_filter($rt_ps_up['nodes'] ?? [], fn ($n) => ($n['name'] ?? '') === 'R2 router'))[0] ?? null;
    check('R2: router v provozu má na mapě webu poslední naměřenou odezvu',
        [$rt_router['status'] ?? 'chybí', $rt_router['latencyMs'] ?? 'chybí'], ['online', 18]);

    // That look-back stays inside the node's current state. 264 answered in
    // 40 ms, went down a minute later and is up again through checks that
    // measured nothing (the agent fallback): its 40 ms predates the outage.
    // 265 shows why the bound starts a few seconds early: the check that
    // brought it up is logged before the change is stamped.
    // One clock for the stamp and the rows, so the second between them is exact.
    $rt_now = (string)$pdo->query("SELECT NOW()")->fetchColumn();
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, last_status_change) VALUES
                (264, 'R2 TeamSpeak po výpadku', 'teamspeak', 'ts-r2b.example.com', 'up', 'Test', DATE_SUB(?, INTERVAL 300 SECOND)),
                (265, 'R2 TeamSpeak po návratu', 'teamspeak', 'ts-r2c.example.com', 'up', 'Test', DATE_SUB(?, INTERVAL 300 SECOND))")
        ->execute([$rt_now, $rt_now]);
    $rt_spell = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (?, ?, ?, DATE_SUB(?, INTERVAL ? SECOND))");
    foreach ([
        [264, 'up', 40, 360], [264, 'down', null, 330], [264, 'up', null, 300], [264, 'up', null, 240],
        [265, 'down', null, 330], [265, 'up', 25, 301], [265, 'up', null, 240],
    ] as [$rt_mid, $rt_st, $rt_ms, $rt_ago]) {
        $rt_spell->execute([$rt_mid, $rt_st, $rt_ms, $rt_now, $rt_ago]);
    }
    [, $rt_ps_spell] = api_get_auth($base, 'action=public_status', $cookie_jar);
    $rt_spell_lat = [];
    foreach ($rt_ps_spell['nodes'] ?? [] as $rt_n) {
        if (in_array($rt_n['name'] ?? '', ['R2 TeamSpeak po výpadku', 'R2 TeamSpeak po návratu'], true)) {
            $rt_spell_lat[$rt_n['name']] = [$rt_n['status'] ?? 'chybí', array_key_exists('latencyMs', $rt_n) ? $rt_n['latencyMs'] : 'chybí'];
        }
    }
    ksort($rt_spell_lat);
    check('R2: uzel po výpadku nemá na mapě odezvu z doby před ním, jen naměřenou od změny stavu',
        $rt_spell_lat, ['R2 TeamSpeak po návratu' => ['online', 25], 'R2 TeamSpeak po výpadku' => ['online', null]]);
    [, $rt_spell_list] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $rt_spell_ms = array_column($rt_spell_list['monitors'] ?? [], 'responseMs', 'id');
    check('R2: a v seznamu monitorů to samé', [$rt_spell_ms[264] ?? null, $rt_spell_ms[265] ?? null], [null, 25]);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (261, 262, 264, 265)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (261, 262, 264, 265)");
    // The router's reports reach more tables than the log.
    foreach ($pdo->query("SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'monitor_id'")->fetchAll(PDO::FETCH_COLUMN) as $rt_table) {
        $pdo->exec("DELETE FROM `{$rt_table}` WHERE monitor_id = 263");
    }
    $pdo->exec("DELETE FROM monitors WHERE id = 263");
    foreach (['cron_key', 'metrics_token'] as $rt_name) {
        if (array_key_exists($rt_name, $rt_settings)) {
            $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = ?")->execute([$rt_settings[$rt_name], $rt_name]);
        } else {
            $pdo->prepare("DELETE FROM settings WHERE key_name = ?")->execute([$rt_name]);
        }
    }
}

// =======================================================================
// R143: sla_report's last outage starts where the outage started.
//
// cron writes a row on every check, and the outage used to start at the
// latest down row: a two-hour outage read as one minute,
// an ongoing one was always a minute old, and a monitor that left 'down'
// for 'warning' without an 'up' ended at its own start, 0 s. A maintenance
// window bounds an outage as an 'up' does, the way availability counts it:
// its rows are no outage, but a 'down' logged inside it is one until the
// window's next row. The time to recovery is not from the checks (the monthly
// report's tests have it).
// =======================================================================
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at) VALUES
            (1431, 'R143 vyřešený', 'web', 'https://r143-a.example.com', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1432, 'R143 trvá', 'web', 'https://r143-b.example.com', 'down', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1433, 'R143 varování', 'web', 'https://r143-c.example.com', 'warning', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1434, 'R143 down po up v téže sekundě', 'web', 'https://r143-d.example.com', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1435, 'R143 down před up v téže sekundě', 'web', 'https://r143-e.example.com', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1436, 'R143 výpadek do údržby', 'web', 'https://r143-f.example.com', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1437, 'R143 sonda v údržbě', 'web', 'https://r143-g.example.com', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1438, 'R143 výpadek po údržbě', 'web', 'https://r143-h.example.com', 'down', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1439, 'R143 down po údržbě v téže sekundě', 'web', 'https://r143-i.example.com', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY)),
            (1440, 'R143 down před údržbou v téže sekundě', 'web', 'https://r143-j.example.com', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 1 DAY))");
try {
    // Oldest first, so the ids follow time as they do for cron. Whole minutes
    // from one NOW(), or the seconds the inserts take land in the durations.
    $r143_now = (string)$pdo->query('SELECT NOW()')->fetchColumn();
    $r143_log = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_at)
                               VALUES (?, ?, ?, ?, DATE_SUB(?, INTERVAL ? MINUTE))");
    $r143_run = function (int $mid, string $status, int $from_min, int $to_min) use ($r143_log, $r143_now): void {
        // A failed check and a maintenance tick measured no response time.
        $words = ['down' => 'HTTP 503', 'maintenance' => 'Plánovaná údržba'];
        for ($min = $from_min; $min >= $to_min; $min--) {
            $r143_log->execute([$mid, $status, isset($words[$status]) ? null : 100, $words[$status] ?? null, $r143_now, $min]);
        }
    };
    // An earlier outage, then two hours down with one warning check inside
    // (the incident stays open over it), then up again an hour ago.
    $r143_run(1431, 'up', 300, 241);
    $r143_run(1431, 'down', 240, 231);
    $r143_run(1431, 'up', 230, 181);
    $r143_run(1431, 'down', 180, 121);
    $r143_run(1431, 'warning', 120, 120);
    $r143_run(1431, 'down', 119, 61);
    $r143_run(1431, 'up', 60, 0);
    // Down for three hours and still down. No 'up' anywhere in the logs.
    $r143_run(1432, 'down', 180, 0);
    // Down for an hour, then warning for half an hour, no 'up' since.
    $r143_run(1433, 'up', 120, 91);
    $r143_run(1433, 'down', 90, 31);
    $r143_run(1433, 'warning', 30, 0);
    // cron and a remote probe both log a monitor, so an 'up' and a 'down' can
    // share a second. The id says which came first. These rows have no source,
    // as every row from before schema r024 (a probe's then included), so they
    // all count. The r024 block above has a probe's row skipped. 1434: the outage's first
    // down row is written after the 'up' in that second, and it counts.
    $r143_run(1434, 'up', 180, 121);
    $r143_run(1434, 'down', 121, 61);
    $r143_run(1434, 'up', 60, 0);
    // 1435: a down row written before the 'up' in that second is not part of
    // the outage that follows it.
    $r143_run(1435, 'up', 180, 122);
    $r143_run(1435, 'down', 121, 121);
    $r143_run(1435, 'up', 121, 121);
    $r143_run(1435, 'down', 120, 61);
    $r143_run(1435, 'up', 60, 0);
    // An hour down, then an hour of maintenance (cron logs 'maintenance' and
    // checks nothing and the incident stays open), then up again.
    $r143_run(1436, 'up', 240, 181);
    $r143_run(1436, 'down', 180, 121);
    $r143_run(1436, 'maintenance', 120, 61);
    $r143_run(1436, 'up', 60, 0);
    // No outage of its own: an hour of maintenance in which a remote probe
    // logged the planned work's 503 every five minutes, 20 s after cron's
    // row (from before r024: no source, so it counts, node_api has since
    // stopped logging in a window). Each such 'down' is down until cron's
    // next row, 40 s, which is what availability counts - not one outage
    // across the whole window.
    $r143_probe = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_at)
                                 VALUES (?, 'down', NULL, 'HTTP 503', DATE_SUB(?, INTERVAL ? SECOND))");
    $r143_run(1437, 'up', 180, 121);
    for ($min = 120; $min >= 61; $min--) {
        $r143_run(1437, 'maintenance', $min, $min);
        if ($min % 5 === 0) {
            $r143_probe->execute([1437, $r143_now, $min * 60 - 20]);
        }
    }
    $r143_run(1437, 'up', 60, 0);
    // Down before an hour of maintenance and down again after it, still.
    $r143_run(1438, 'down', 180, 121);
    $r143_run(1438, 'maintenance', 120, 61);
    $r143_run(1438, 'down', 60, 0);
    // The same tie with a 'maintenance' row, which bounds an outage as an
    // 'up' does. 1439: a probe's 'down' written after the window's first
    // row in that second is an outage until the window's next row, 60 s,
    // not part of the one before the window.
    $r143_run(1439, 'up', 240, 181);
    $r143_run(1439, 'down', 180, 121);
    $r143_run(1439, 'maintenance', 120, 120);
    $r143_run(1439, 'down', 120, 120);
    $r143_run(1439, 'maintenance', 119, 61);
    $r143_run(1439, 'up', 60, 0);
    // 1440: a 'down' written before the window's last row in that second
    // is not part of the outage that follows the window.
    $r143_run(1440, 'maintenance', 180, 122);
    $r143_run(1440, 'down', 121, 121);
    $r143_run(1440, 'maintenance', 121, 121);
    $r143_run(1440, 'down', 120, 61);
    $r143_run(1440, 'up', 60, 0);

    [$r143_code, $r143_sla] = api_get_auth($base, 'action=sla_report&days=7', $cookie_jar);
    check('R143: sla_report vrací 200', $r143_code, 200);
    $r143_rows = array_column($r143_sla['monitors'] ?? [], null, 'id');
    $r143_a = $r143_rows[1431]['lastOutage'] ?? [];
    check('R143: vyřešený výpadek trvá od prvního down po posledním up do dalšího up, ne jednu kontrolu',
        [$r143_a['durationSec'] ?? null, $r143_a['resolved'] ?? null], [7200, true]);
    $r143_a_start = DateTime::createFromFormat('d.m.Y H:i:s', (string)($r143_a['start'] ?? ''));
    $r143_a_end = DateTime::createFromFormat('d.m.Y H:i:s', (string)($r143_a['end'] ?? ''));
    check('R143: konec minus začátek je ta délka',
        $r143_a_start !== false && $r143_a_end !== false ? $r143_a_end->getTimestamp() - $r143_a_start->getTimestamp() : null, 7200);

    $r143_b = $r143_rows[1432]['lastOutage'] ?? [];
    check_true('R143: trvající výpadek běží od nejstaršího down, ne od poslední kontroly (dostal ' . json_encode($r143_b['durationSec'] ?? null) . ')',
        ($r143_b['resolved'] ?? null) === false && ($r143_b['durationSec'] ?? 0) >= 10800 && ($r143_b['durationSec'] ?? 0) < 10800 + 300);
    // array_key_exists, not ?? - the ?? operator treats NULL as a missing value.
    check('R143: a nemá konec', array_key_exists('end', $r143_b) ? $r143_b['end'] : 'chybí', null);

    $r143_c = $r143_rows[1433]['lastOutage'] ?? [];
    check('R143: výpadek bez dalšího up nemá konec ani délku, ne 0 s',
        [
            $r143_c['resolved'] ?? null,
            array_key_exists('end', $r143_c) ? $r143_c['end'] : 'chybí',
            array_key_exists('durationSec', $r143_c) ? $r143_c['durationSec'] : 'chybí',
        ],
        [true, null, null]);
    check_true('R143: a začátek má', is_string($r143_c['start'] ?? null) && $r143_c['start'] !== '');

    check('R143: down zapsaný v téže sekundě po up výpadek začíná, ne až další kontrola',
        $r143_rows[1434]['lastOutage']['durationSec'] ?? null, 3660);
    check('R143: down zapsaný v téže sekundě před up do výpadku po něm nepatří',
        $r143_rows[1435]['lastOutage']['durationSec'] ?? null, 3600);

    $r143_f = $r143_rows[1436]['lastOutage'] ?? [];
    check('R143: výpadek, který přešel do údržby, končí jejím začátkem, údržba do délky nepatří',
        [$r143_f['durationSec'] ?? null, $r143_f['resolved'] ?? null], [3600, true]);
    check('R143: down sondy v údržbě trvá do další kontroly cronu jako v dostupnosti, ne celé okno',
        $r143_rows[1437]['lastOutage']['durationSec'] ?? null, 40);
    $r143_h = $r143_rows[1438]['lastOutage'] ?? [];
    check_true('R143: výpadek po údržbě běží od jejího konce, ne od výpadku před ní (dostal ' . json_encode($r143_h['durationSec'] ?? null) . ')',
        ($r143_h['resolved'] ?? null) === false && ($r143_h['durationSec'] ?? 0) >= 3600 && ($r143_h['durationSec'] ?? 0) < 3600 + 300);
    check('R143: down zapsaný v téže sekundě po začátku údržby trvá do její další kontroly, ne od výpadku před ní',
        $r143_rows[1439]['lastOutage']['durationSec'] ?? null, 60);
    check('R143: down zapsaný v téže sekundě před koncem údržby do výpadku po ní nepatří',
        $r143_rows[1440]['lastOutage']['durationSec'] ?? null, 3600);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (1431, 1432, 1433, 1434, 1435, 1436, 1437, 1438, 1439, 1440)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (1431, 1432, 1433, 1434, 1435, 1436, 1437, 1438, 1439, 1440)");
}
