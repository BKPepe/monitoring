<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * the installer, and every page of this tree on this instance.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// First run: the installer (site W1-5).
//
// db.php used to copy config.sample.php over a missing config.php, so a fresh
// upload died on placeholder credentials with a 500 page. Now: needs_setup
// (503 JSON for programs and machine endpoints, 302 to /app/setup for a
// browser), and installer.php walks config -> schema -> account -> cron in a
// scratch database. Then the lock: a finished install refuses every step, and
// a real config.php whose database is down is never replaced.
// =======================================================================
/** The session cookie from a curl cookie jar, for a raw request that must carry it. */
function bk_test_jar_cookie(string $jar): string {
    foreach (file($jar, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        // curl writes HttpOnly cookies with this prefix, which is not a comment.
        $line = (string)preg_replace('/^#HttpOnly_/', '', $line);
        $parts = explode("\t", $line);
        if ($line !== '' && $line[0] !== '#' && count($parts) >= 7) {
            return $parts[5] . '=' . $parts[6];
        }
    }
    return '';
}

/**
 * Whether an installer response hands a password back: as a value of its own,
 * or quoted the way config.php (var_export) or JSON would carry it. A bare
 * substring proves nothing for a short password - CI's "test" is part of the
 * database name bk_test_* and of the config text's own "connection test"
 * comment. The define lines filled with known non-secret values are removed
 * first, so a password equal to the user name or to 'mysql' is no false alarm.
 *
 * @param array<string, string|int> $known  define name => the value it was given
 */
function bk_test_returns_secret(string $raw, string $secret, array $known): bool {
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        return str_contains($raw, $secret);
    }
    $lines = [];
    foreach ($known as $name => $value) {
        $lines[] = "define('{$name}', " . var_export($value, true) . ');';
    }
    $quoted = [var_export($secret, true), json_encode($secret, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    $leak = false;
    array_walk_recursive($body, static function ($value) use ($secret, $lines, $quoted, &$leak): void {
        if (!is_string($value)) {
            return;
        }
        $text = str_replace($lines, '', $value);
        $leak = $leak || $value === $secret || str_contains($text, $quoted[0]) || str_contains($text, $quoted[1]);
    });
    return $leak;
}

$in_test_config = (string)file_get_contents($config_path);
$in_db = $db_name . '_inst';
$pdo->exec("DROP DATABASE IF EXISTS `{$in_db}`");
$pdo->exec("CREATE DATABASE `{$in_db}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(function () use ($pdo, $in_db) {
    try {
        $pdo->exec("DROP DATABASE IF EXISTS `{$in_db}`");
    } catch (Throwable $e) {
        fwrite(STDERR, "Databázi {$in_db} se nepodařilo smazat: {$e->getMessage()}\n");
    }
});
$in_jar = (string)tempnam(sys_get_temp_dir(), 'bk_inst');
$in_anon = (string)tempnam(sys_get_temp_dir(), 'bk_inst_anon');
$in_cfg = ['host' => $db_host, 'port' => $db_port, 'database' => $in_db, 'user' => $db_user, 'password' => $db_pass];
$in_machine = [
    'agent_api.php' => ['{"agent_key":"x"}', 'příjem od agenta'],
    'heartbeat.php?token=' . str_repeat('a', 48) => [null, 'heartbeat'],
    'node_api.php?action=get_monitors' => [null, 'API vzdálených uzlů'],
    'metrics.php' => [null, 'Prometheus'],
    'cron.php' => [null, 'cron přes HTTP'],
];
$in_chmod = false;
$in_sync = $root . '/.ftp-deploy-sync-state.json';
$in_sync_made = false;
try {
    // --- A fresh upload: no config.php at all ---------------------------
    unlink($config_path);
    [$c, , $b] = bk_raw_request($base . '/api.php?action=session');
    $j = json_decode($b, true);
    check('čerstvé nahrání: API odpoví 503 needs_setup', [$c, $j['error'] ?? null, $j['reason'] ?? null, $j['setupUrl'] ?? null], [503, 'needs_setup', 'config_missing', '/app/setup']);
    check_false('db.php už nekopíruje vzorový config.php', file_exists($config_path));
    [$c, $h] = bk_raw_request($base . '/index.php', ['Accept: text/html']);
    check('čerstvé nahrání: prohlížeč jde do instalátoru', [$c, preg_match('/^location:\s*\/app\/setup\s*$/mi', $h)], [302, 1]);
    foreach ($in_machine as $in_path => [$in_post, $in_label]) {
        [$c, $h, $b] = bk_raw_request($base . '/' . $in_path, [], $in_post);
        check("čerstvé nahrání, {$in_label}: 503 needs_setup v JSON, bez přesměrování",
            [$c, json_decode($b, true)['error'] ?? null, preg_match('/^location:/mi', $h)], [503, 'needs_setup', 0]);
    }

    [$c, $st] = api_get_auth($base, 'action=install_status', $in_jar);
    check('instalátor: krok config, nic nezamčeno', [$c, $st['step'] ?? null, $st['locked'] ?? null, $st['config']['exists'] ?? null], [200, 'config', false, false]);
    check('instalátor ukáže požadavky na server', [is_bool($st['requirements']['extensions']['pdo_mysql'] ?? null), $st['requirements']['missingFiles'] ?? null], [true, []]);
    $in_csrf = (string)($st['csrfToken'] ?? '');
    check_true('instalátor vydá CSRF token', strlen($in_csrf) === 64);

    [$c, $r] = api_post($base, 'action=install_test_db', $in_cfg, $in_jar, '');
    check('test databáze bez CSRF tokenu: 403', [$c, $r['error'] ?? null], [403, 'csrf_invalid']);
    [$c] = api_get_auth($base, 'action=install_write_config', $in_jar);
    check('zápis configu přes GET: 405 (heslo nikdy v URL)', $c, 405);
    [$c, $r] = api_post($base, 'action=install_test_db', ['host' => 'db;unix_socket=/tmp/x'] + $in_cfg, $in_jar, $in_csrf);
    check('host se středníkem se do DSN nedostane', [$c, $r['error'] ?? null], [400, 'invalid_host']);
    [$c, $r] = api_post($base, 'action=install_test_db', ['password' => 'heslo_databaze'] + $in_cfg, $in_jar, $in_csrf);
    check('vzorové heslo instalátor odmítne', [$c, $r['error'] ?? null], [400, 'invalid_password']);
    $in_wrong = 'Spatne-' . bin2hex(random_bytes(6));
    [$c, $r, $raw] = api_post($base, 'action=install_test_db', ['password' => $in_wrong] + $in_cfg, $in_jar, $in_csrf);
    check('špatné heslo: ok=false a access_denied', [$c, $r['ok'] ?? null, $r['error'] ?? null], [200, false, 'access_denied']);
    check_false('a heslo se v odpovědi nevrátí', str_contains($raw, $in_wrong));
    [$c, $r] = api_post($base, 'action=install_test_db', ['database' => $in_db . '_nope'] + $in_cfg, $in_jar, $in_csrf);
    check('neexistující databáze: unknown_database', [$r['ok'] ?? null, $r['error'] ?? null], [false, 'unknown_database']);
    [$c, $r] = api_post($base, 'action=install_test_db', $in_cfg, $in_jar, $in_csrf);
    check('správné údaje: prázdná databáze bez schématu a účtů', [$c, $r['ok'] ?? null, $r['database']['schema'] ?? null, $r['database']['users'] ?? null], [200, true, 'missing', 0]);
    check_false('test připojení nic nezapíše', file_exists($config_path));

    // Another application's table with a name of ours. The import would leave
    // it as it is, and the migrations would add our columns to its accounts.
    $pdo->exec("CREATE TABLE `{$in_db}`.users (ID BIGINT PRIMARY KEY, user_login VARCHAR(60))");
    foreach (['prázdná' => null, 's účtem' => "INSERT INTO `{$in_db}`.users VALUES (1, 'nekdo')"] as $in_label => $in_sql) {
        if ($in_sql !== null) {
            $pdo->exec($in_sql);
        }
        [$c, $r] = api_post($base, 'action=install_test_db', $in_cfg, $in_jar, $in_csrf);
        [$in_wc, $in_wr] = api_post($base, 'action=install_write_config', $in_cfg, $in_jar, $in_csrf);
        check("databáze jiné aplikace ({$in_label} tabulka users): test ji odmítne a config.php nevznikne",
            [$c, $r['ok'] ?? null, $r['error'] ?? null, str_contains((string)($r['message'] ?? ''), 'users'), $in_wc, $in_wr['error'] ?? null, file_exists($config_path)],
            [200, false, 'foreign_table', true, 409, 'foreign_table', false]);
    }
    $pdo->exec("DROP TABLE `{$in_db}`.users");

    // PHP without write access: the text comes back, the password does not.
    $in_can_chmod = !(function_exists('posix_geteuid') && posix_geteuid() === 0);
    if ($in_can_chmod) {
        $in_chmod = chmod($root, 0555);
        clearstatcache();
        [$c, $r, $raw] = api_post($base, 'action=install_write_config', $in_cfg, $in_jar, $in_csrf);
        chmod($root, 0755);
        $in_chmod = false;
        check('bez práva zápisu: written=false a text ke zkopírování', [$c, $r['written'] ?? null, $r['passwordPlaceholder'] ?? null], [200, false, '__DB_PASSWORD__']);
        check_true('text má místo hesla zástupný znak', str_contains((string)($r['configText'] ?? ''), "define('DB_PASS', '__DB_PASSWORD__');"));
        check_true('a testovanou databázi', str_contains((string)($r['configText'] ?? ''), "define('DB_NAME', " . var_export($in_db, true) . ");"));
        check_false('a soubor nevznikl', file_exists($config_path));
        if (strlen($db_pass) >= 4) {
            check_false('heslo databáze se nevrátí ani v textu ke zkopírování', bk_test_returns_secret($raw, $db_pass,
                ['DB_DRIVER' => 'mysql', 'DB_HOST' => $db_host, 'DB_PORT' => $db_port, 'DB_NAME' => $in_db, 'DB_USER' => $db_user]));
        }
    } else {
        echo "  (přeskočeno: pod rootem nejde složku zamknout proti zápisu)\n";
    }
    // --- config -> schema -> account --------------------------------------
    [$c, $r] = api_post($base, 'action=install_write_config', $in_cfg + ['timezone' => 'Europe/Prague'], $in_jar, $in_csrf);
    check('zápis configu po úspěšném testu', [$c, $r['written'] ?? null, $r['next'] ?? null], [200, true, 'schema']);
    $in_written = (string)@file_get_contents($config_path);
    check_true('config.php nese testovanou databázi', str_contains($in_written, "define('DB_NAME', " . var_export($in_db, true) . ");"));
    check_true('a session blok ze vzoru', str_contains($in_written, 'session_set_cookie_params'));
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($config_path) . ' 2>&1', $in_lint, $in_lint_rc);
    check('zapsaný config.php je platné PHP', $in_lint_rc, 0);
    [$c, , $b] = bk_raw_request($base . '/api.php?action=session');
    check('config bez schématu: needs_setup schema_missing', [$c, json_decode($b, true)['reason'] ?? null], [503, 'schema_missing']);
    [$c, $h] = bk_raw_request($base . '/monitor.php?id=1', ['Accept: text/html']);
    check('a prohlížeč pořád do instalátoru', [$c, preg_match('/^location:\s*\/app\/setup\s*$/mi', $h)], [302, 1]);
    foreach (['install_test_db', 'install_write_config'] as $in_action) {
        [$c, $r] = api_post($base, 'action=' . $in_action, $in_cfg, $in_jar, $in_csrf);
        check("funkční config.php už instalátor nepřepíše ({$in_action})", [$c, $r['error'] ?? null], [409, 'config_exists']);
    }
    [$c, $r] = api_post($base, 'action=install_import_schema', [], $in_jar, $in_csrf);
    check('import schema.sql', [$c, $r['imported'] ?? null, $r['next'] ?? null], [200, true, 'account']);
    $in_tables = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ?");
    $in_tables->execute([$in_db]);
    check('v databázi jsou všechny tabulky ze schema.sql', (int)$in_tables->fetchColumn(), preg_match_all('/CREATE TABLE IF NOT EXISTS/', (string)file_get_contents($root . '/schema.sql')));
    $in_key = $pdo->query("SELECT key_value FROM `{$in_db}`.settings WHERE key_name = 'cron_key'")->fetchColumn();
    check_true('čerstvá instalace dostane vlastní cron klíč', is_string($in_key) && strlen($in_key) === 32);
    // The version comes after the whole file, from the installer, and it is
    // not the current one: the next request runs the migrations, which add
    // what schema.sql lacks, and stores the real version.
    check('po importu jen cron klíč a verze z instalátoru',
        $pdo->query("SELECT key_name, key_value FROM `{$in_db}`.settings WHERE key_name <> 'cron_key' ORDER BY key_name")->fetchAll(PDO::FETCH_KEY_PAIR),
        ['schema_version' => 'schema.sql']);
    [$c, $r] = api_post($base, 'action=install_import_schema', [], $in_jar, $in_csrf);
    check('druhý import nic nepřepíše', [$c, $r['imported'] ?? null, $r['alreadyImported'] ?? null], [200, false, true]);
    [$c, $s] = api_get($base, 'action=session');
    check('po importu API běží a nabídne první účet', [$c, $s['installed'] ?? 'chybí'], [200, false]);
    check('první požadavek po importu doběhne migrace a uloží verzi',
        $pdo->query("SELECT key_value FROM `{$in_db}`.settings WHERE key_name = 'schema_version'")->fetchColumn(), $schema_version_src);
    [$c, $cr] = api_get_auth($base, 'action=install_cron', $in_jar);
    check('cron řádek z __DIR__, každou minutu', [$c, $cr['script'] ?? null, $cr['schedule'] ?? null], [200, $root . '/cron.php', '* * * * *']);
    check_true('crontab řádek = plán + příkaz', ($cr['crontabLine'] ?? '') === '* * * * * ' . ($cr['command'] ?? '-'));
    // config.php is readable for this user only, so the line belongs to their crontab.
    check('a uživatel, pod kterým web běží', array_key_exists('user', (array)$cr) ? $cr['user'] : 'chybí',
        function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid())['name'] : null);
    check('adresa s klíčem se bez účtu nikomu neřekne', [array_key_exists('urlPath', (array)$cr), $cr['urlPath'] ?? null], [true, null]);
    [$c, $su] = api_post($base, 'action=setup', ['username' => 'installer', 'email' => 'installer@example.com', 'password' => 'Inst-' . bin2hex(random_bytes(6))], $in_jar, '');
    check('první účet po instalátoru', [$c, $su['id'] ?? null], [200, 1]);

    // --- the first cron run, with exactly the command the installer printed
    [, $ch] = api_get($base, 'action=collection_health');
    check('před prvním během: lastRunAt null a stale, žádná zelená',
        [is_array($ch) && array_key_exists('lastRunAt', $ch) ? $ch['lastRunAt'] : 'chybí', $ch['stale'] ?? null], [null, true]);
    [$c, $cr] = api_get_auth($base, 'action=install_cron', $in_jar);
    check('po instalaci dostane cron řádek admin', $c, 200);
    exec((string)($cr['command'] ?? 'false'), $in_cron_out, $in_cron_rc);
    check('příkaz z instalátoru doběhne', $in_cron_rc, 0);
    [, $ch] = api_get($base, 'action=collection_health');
    check_true('a první běh je vidět v collection_health', is_string($ch['lastRunAt'] ?? null) && ($ch['stale'] ?? null) === false);

    // --- the same job as an address, called by somebody who does not wait --
    // PHP ended such a run at its next line of output: nothing was checked and
    // no finished run was stamped. The server here is its own, without output
    // buffering, which only puts the end off by a few kilobytes.
    check('správce dostane i adresu s klíčem', $cr['urlPath'] ?? null, '/cron.php?key=' . $in_key);
    for ($in_i = 1; $in_i <= 5; $in_i++) {
        $pdo->exec("INSERT INTO `{$in_db}`.monitors (id, name, type, target, agent_key) VALUES ({$in_i}, 'Úloha {$in_i}', 'heartbeat', '', 'zavesi-{$in_i}')");
    }
    $pdo->exec("DELETE FROM `{$in_db}`.settings WHERE key_name = 'last_cron_run'");
    $in_free = stream_socket_server('tcp://127.0.0.1:0');
    $in_cut_port = (int)substr((string)strrchr((string)stream_socket_get_name($in_free, false), ':'), 1);
    fclose($in_free);
    $in_cut = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-d', 'sendmail_path=cat >/dev/null', '-S', "127.0.0.1:{$in_cut_port}", '-t', $root],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $in_cut_pipes);
    try {
        $in_caller = false;
        for ($in_i = 0; $in_i < 50 && !$in_caller; $in_i++) {
            usleep(100000);
            $in_caller = @fsockopen('127.0.0.1', $in_cut_port, $errno, $errstr, 0.5);
        }
        check_true('server pro volajícího, který nečeká, běží', $in_caller !== false);
        if ($in_caller) {
            fwrite($in_caller, 'GET ' . ($cr['urlPath'] ?? '/cron.php') . " HTTP/1.1\r\nHost: 127.0.0.1:{$in_cut_port}\r\nConnection: close\r\n\r\n");
            fclose($in_caller);
        }
        $in_stamp = false;
        for ($in_i = 0; $in_i < 60 && $in_stamp === false; $in_i++) {
            usleep(250000);
            $in_stamp = $pdo->query("SELECT key_value FROM `{$in_db}`.settings WHERE key_name = 'last_cron_run'")->fetchColumn();
        }
        check('cron přes adresu: volající zavěsí hned, běh přesto zkontroluje všechno a doběhne',
            [(int)$pdo->query("SELECT COUNT(DISTINCT monitor_id) FROM `{$in_db}`.monitor_logs")->fetchColumn(), is_string($in_stamp)], [5, true]);
    } finally {
        proc_terminate($in_cut);
        proc_close($in_cut);
    }

    // --- a run after two hours in which nobody could be heard ------------
    // Everybody was heard just before them. The hosting stood, or its web was
    // out of reach while cron went on: neither is an outage of the others.
    $in_set = $pdo->prepare("REPLACE INTO `{$in_db}`.settings (key_name, key_value) VALUES (?, ?)");
    foreach ([
        'hosting monitoringu dvě hodiny stál' => [7200, 'ok', 60, ['up', 'unknown'], [[7200, 0]], 7230, null],
        'web monitoringu nebyl dvě hodiny vidět' => [60, 'failed', 7260, ['up', 'unknown'], [[7230, 0]], 7230, null],
        'monitoring běžel a slyšel, mlčí server i úloha' => [60, 'ok', 60, ['down', 'down'], [], 7230, null],
        // Cron came ten minutes late while the web went on.
        'opozdil se jen cron, úloha se dostala' => [600, 'ok', 60, ['down', 'up'], [], 300, null],
        'opozdil se jen cron, regionální sonda se dostala' => [600, 'ok', 60, ['down', 'down'], [], 7230, 300],
        'ta samá mezera a nikdo se nedostal' => [600, 'ok', 60, ['down', 'down'], [[600, 0]], 7230, null],
    ] as $in_label => [$in_ran, $in_web, $in_web_ok, $in_expect, $in_stood, $in_job, $in_probe]) {
        $in_now = time();
        $pdo->exec("DELETE FROM `{$in_db}`.monitors");
        $pdo->prepare("INSERT INTO `{$in_db}`.monitors (id, name, type, target, status, last_checked, last_details, agent_key) VALUES (1, 'Server', 'vps', '', 'up', FROM_UNIXTIME(?), ?, 'pauza-1')")
            ->execute([$in_now - 7230, json_encode(['agent_last_seen' => $in_now - 7230])]);
        $pdo->prepare("INSERT INTO `{$in_db}`.monitors (id, name, type, target, status, last_checked, last_heartbeat, heartbeat_interval, heartbeat_grace, agent_key) VALUES (2, 'Úloha', 'heartbeat', '', 'up', FROM_UNIXTIME(?), FROM_UNIXTIME(?), 300, 120, 'pauza-2')")
            ->execute([$in_now - 60, $in_now - $in_job]);
        if ($in_probe !== null) {
            $pdo->prepare("INSERT INTO `{$in_db}`.monitor_logs (monitor_id, status, response_time, source, checked_at) VALUES (1, 'up', 20, 'probe', FROM_UNIXTIME(?))")
                ->execute([$in_now - $in_probe]);
        }
        $in_set->execute(['collection_rhythm', json_encode(['at' => $in_now - $in_ran, 'step' => 60, 'standstills' => []])]);
        $in_set->execute(['self_check_state', json_encode(['state' => $in_web, 'lastOkAt' => date('c', $in_now - $in_web_ok), 'failures' => 9, 'alerted' => true])]);
        $in_cron_out = [];
        exec((string)($cr['command'] ?? 'false'), $in_cron_out, $in_cron_rc);
        $in_noted = json_decode((string)$pdo->query("SELECT key_value FROM `{$in_db}`.settings WHERE key_name = 'collection_rhythm'")->fetchColumn(), true)['standstills'] ?? null;
        check("cron, {$in_label}: server, úloha, zapsaná pauza", [
            $pdo->query("SELECT status FROM `{$in_db}`.monitors ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
            // Whole minutes: the run itself takes a moment.
            array_map(fn (array $s): array => array_map(fn (int $at): int => intdiv($in_now - $at + 30, 60) * 60, $s), $in_noted ?? []),
        ], [$in_expect, array_map(fn (array $s): array => array_map(fn (int $at): int => intdiv($at + 30, 60) * 60, $s), $in_stood)]);
    }

    $pdo->exec("DELETE FROM `{$in_db}`.monitors");
    foreach (['před minutou' => 60, 'před hodinou' => 3600, 'nikdy' => null] as $in_label => $in_ago) {
        $pdo->prepare("INSERT INTO `{$in_db}`.monitors (name, type, target, last_checked, agent_key) VALUES (?, 'heartbeat', '', FROM_UNIXTIME(?), ?)")
            ->execute([$in_label, $in_ago === null ? null : time() - $in_ago, "pořadí-{$in_label}"]);
    }
    exec((string)($cr['command'] ?? 'false'), $in_cron_out, $in_cron_rc);
    check('cron začíná tím, co nejdéle nikdo nezkontroloval, takže ukončený běh nevynechává pořád tytéž',
        $pdo->query("SELECT m.name FROM `{$in_db}`.monitor_logs l JOIN `{$in_db}`.monitors m ON m.id = l.monitor_id ORDER BY l.id")->fetchAll(PDO::FETCH_COLUMN), ['nikdy', 'před hodinou', 'před minutou']);

    // --- a run after two weeks without one ------------------------------
    // The agent reported all that time. Its readings go after a month, and the
    // long history would never have got these days. A table that an upgrade
    // could not make does not stop the clean-up behind it either.
    $in_day = date('Y-m-d', strtotime('-10 day'));
    $pdo->exec("INSERT INTO `{$in_db}`.monitors (id, name, type, target, status, created_at) VALUES (77, 'Server v pauze', 'vps', '', 'up', NOW() - INTERVAL 20 DAY)");
    $pdo->exec("INSERT INTO `{$in_db}`.monitor_logs (monitor_id, status, source, checked_at) VALUES (77, 'up', 'agent', '{$in_day} 12:00:00'), (77, 'up', 'agent', '{$in_day} 12:05:00')");
    $pdo->exec("INSERT INTO `{$in_db}`.vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (77, 40, '{$in_day} 12:00:00'), (77, 60, '{$in_day} 12:05:00')");
    $pdo->exec("INSERT INTO `{$in_db}`.notification_log (status, channel, created_at) VALUES ('down', 'email', NOW() - INTERVAL 200 DAY)");
    foreach (['uptime_daily_backfilled', 'uptime_daily_response_hosting', 'metrics_daily_backfilled', 'counter_days_backfilled', 'uptime_daily_time_backfilled'] as $in_flag) {
        $in_set->execute([$in_flag, '1']);
    }
    foreach (['last_cron_run', 'last_metrics_rollup', 'last_uptime_time_rollup'] as $in_stamp) {
        $in_set->execute([$in_stamp, date('Y-m-d H:i:s', strtotime('-14 day'))]);
    }
    $pdo->exec("RENAME TABLE `{$in_db}`.hosting_starts TO `{$in_db}`.hosting_starts_away");
    try {
        exec((string)($cr['command'] ?? 'false'), $in_cron_out, $in_cron_rc);
    } finally {
        $pdo->exec("RENAME TABLE `{$in_db}`.hosting_starts_away TO `{$in_db}`.hosting_starts");
    }
    check('dny, kdy cron stál, se dopočítají, dokud jsou měření', [
        array_map('intval', $pdo->query("SELECT checks_up, secs_up > 0 FROM `{$in_db}`.uptime_daily WHERE monitor_id = 77 AND day = '{$in_day}'")->fetch(PDO::FETCH_NUM) ?: []),
        (float)$pdo->query("SELECT avg_val FROM `{$in_db}`.metrics_daily WHERE monitor_id = 77 AND day = '{$in_day}' AND metric_key = 'cpu'")->fetchColumn(),
    ], [[2, 1], 50.0]);
    // --- the first run after the update that counts the response anew ---
    // A day from before it held the mix with a remote place. It is counted
    // again once, and the indexes the new way reads learn who wrote a check.
    $in_old = date('Y-m-d', strtotime('-20 day'));
    $pdo->exec("INSERT INTO `{$in_db}`.monitor_logs (monitor_id, status, response_time, source, checked_at) VALUES
        (77, 'up', 50, 'cron', '{$in_old} 12:00:00'), (77, 'up', 300, 'probe', '{$in_old} 12:01:00')");
    $pdo->exec("ALTER TABLE `{$in_db}`.monitor_logs DROP INDEX idx_logs_cover_latency, DROP INDEX idx_logs_regions,
        ADD INDEX idx_logs_cover_latency (monitor_id, status, checked_at, response_time),
        ADD INDEX idx_logs_regions (checked_at, checked_from, status, response_time, monitor_id)");
    $in_day_mean = function () use ($pdo, $in_db, $in_old, $cr): float {
        $pdo->exec("REPLACE INTO `{$in_db}`.uptime_daily (monitor_id, day, checks_total, avg_response_ms) VALUES (77, '{$in_old}', 2, 175)");
        exec((string)($cr['command'] ?? 'false'), $in_cron_out, $in_cron_rc);
        return (float)$pdo->query("SELECT avg_response_ms FROM `{$in_db}`.uptime_daily WHERE monitor_id = 77 AND day = '{$in_old}'")->fetchColumn();
    };
    $pdo->exec("DELETE FROM `{$in_db}`.settings WHERE key_name = 'uptime_daily_response_hosting'");
    check('první běh po aktualizaci přepočítá průměrnou odezvu starších dní, další už ne', [$in_day_mean(), $in_day_mean()], [50.0, 175.0]);
    $pdo->exec("DELETE FROM `{$in_db}`.settings WHERE key_name = 'uptime_daily_response_hosting'");
    $pdo->exec("RENAME TABLE `{$in_db}`.uptime_daily TO `{$in_db}`.uptime_daily_away");
    try {
        exec((string)($cr['command'] ?? 'false'), $in_cron_out, $in_cron_rc);
    } finally {
        $pdo->exec("RENAME TABLE `{$in_db}`.uptime_daily_away TO `{$in_db}`.uptime_daily");
    }
    check('přepočet, který se nepovedl, udělá až další běh', [
        (int)$pdo->query("SELECT COUNT(*) FROM `{$in_db}`.settings WHERE key_name = 'uptime_daily_response_hosting'")->fetchColumn(), $in_day_mean(),
    ], [0, 50.0]);
    $in_indexes = $pdo->query("SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = '{$in_db}' AND TABLE_NAME = 'monitor_logs' AND INDEX_NAME IN ('idx_logs_cover_latency', 'idx_logs_regions')
        GROUP BY INDEX_NAME ORDER BY INDEX_NAME")->fetchAll(PDO::FETCH_KEY_PAIR);
    $in_fresh = (string)file_get_contents($root . '/schema.sql');
    check('a indexy měření dostanou zdroj, stejně jako v nové instalaci', array_map(
        fn (string $name, string $columns): array => [$name, $columns, str_contains($in_fresh, "INDEX `{$name}` (`" . str_replace(',', '`, `', $columns) . '`)')],
        array_keys($in_indexes), $in_indexes),
        [['idx_logs_cover_latency', 'monitor_id,status,checked_at,response_time,source', true],
         ['idx_logs_regions', 'checked_at,checked_from,status,response_time,monitor_id,source', true]]);
    check('chybějící tabulka zastaví jen svou část úklidu', (int)$pdo->query("SELECT COUNT(*) FROM `{$in_db}`.notification_log WHERE created_at < NOW() - INTERVAL 199 DAY")->fetchColumn(), 0);
    $pdo->exec("DELETE FROM `{$in_db}`.monitors WHERE id = 77");

    // --- what a run says over HTTP: nothing about the monitors ----------
    // Its lines name them with their addresses, and without a key they went to
    // whoever asked.
    $in_web_run = function (string $path) use ($base, $pdo, $in_db): array {
        $pdo->exec("DELETE FROM `{$in_db}`.settings WHERE key_name = 'last_cron_run'");
        [$c, , $b] = bk_raw_request($base . $path);
        return [$c, $b];
    };
    check('cron přes adresu s klíčem řekne jen, jak běh skončil', $in_web_run((string)$cr['urlPath']), [200, "Kontrola dokončena.\n"]);
    $in_bare = fsockopen((string)parse_url($base, PHP_URL_HOST), (int)parse_url($base, PHP_URL_PORT));
    if ($in_bare !== false) {
        fwrite($in_bare, "GET /cron.php HTTP/1.0\r\n\r\n");
        check('požadavek beze jména serveru není příkazová řádka', str_contains((string)fgets($in_bare), '403'), true);
        fclose($in_bare);
    }
    $in_set->execute(['cron_key', '']);
    $pdo->exec("RENAME TABLE `{$in_db}`.monitor_logs TO `{$in_db}`.monitor_logs_away");
    try {
        check('když se nepodaří zkontrolovat nic, řekne to i stavem odpovědi', $in_web_run('/cron.php'), [500, "CHYBA: žádný monitor se nepodařilo zkontrolovat.\n"]);
    } finally {
        $pdo->exec("RENAME TABLE `{$in_db}`.monitor_logs_away TO `{$in_db}`.monitor_logs");
    }
    check('bez klíče je odpověď stejná', $in_web_run('/cron.php'), [200, "Kontrola dokončena.\n"]);
    $in_set->execute(['cron_key', $in_key]);

    // --- the lock: a finished install refuses every step ----------------
    $in_before = md5_file($config_path);
    [$c, $st] = api_get_auth($base, 'action=install_status', $in_anon);
    check('hotová instalace prozradí jen, že je hotová', [$c, $st], [200, ['step' => 'installed', 'locked' => true]]);
    foreach (['install_test_db', 'install_write_config', 'install_import_schema'] as $in_action) {
        [$c, $r] = api_post($base, 'action=' . $in_action, $in_cfg, $in_anon, 'x');
        check("druhý běh, {$in_action}: 409 installer_locked", [$c, $r['error'] ?? null], [409, 'installer_locked']);
        [$c, $r] = api_post($base, 'action=' . $in_action, $in_cfg, $in_jar, $in_csrf);
        check("druhý běh i s tokenem admina, {$in_action}: 409", [$c, $r['error'] ?? null], [409, 'installer_locked']);
    }
    [$c, $r] = api_get_auth($base, 'action=install_cron', $in_anon);
    check('cron řádek anonymovi po instalaci ne', [$c, $r['error'] ?? null], [409, 'installer_locked']);
    [$c] = api_post($base, 'action=setup', ['username' => 'x', 'email' => 'x@example.com', 'password' => 'Xx-12345678'], $in_anon, '');
    check('ani druhý první účet', $c, 409);
    check('config.php zůstal, jak byl', md5_file($config_path), $in_before);

    // Machine endpoints on the finished install: their own answers, no redirect.
    $in_expect = ['agent_api.php' => 401, 'heartbeat.php?token=' . str_repeat('a', 48) => 404,
        'node_api.php?action=get_monitors' => 403, 'metrics.php' => 404, 'cron.php' => 403];
    foreach ($in_machine as $in_path => [$in_post, $in_label]) {
        [$c, $h] = bk_raw_request($base . '/' . $in_path, [], $in_post);
        check("po instalaci, {$in_label}: vlastní odpověď, žádné přesměrování", [$c, preg_match('/^location:/mi', $h)], [$in_expect[$in_path], 0]);
    }

    // --- the files uploaded again, the database still there ----------------
    unlink($config_path);
    [$c, $r] = api_post($base, 'action=install_test_db', $in_cfg, $in_jar, $in_csrf);
    check('vlastní databáze s účtem není cizí', [$c, $r['ok'] ?? null, $r['database']['users'] ?? null], [200, true, 1]);

    // --- the sample's placeholder config: still a first run ---------------
    bk_test_put_config($config_path, (string)file_get_contents($root . '/config.sample.php'));
    [$c, , $b] = bk_raw_request($base . '/api.php?action=session');
    check('vzorový config.php: needs_setup config_sample', [$c, json_decode($b, true)['reason'] ?? null], [503, 'config_sample']);
    [, $st] = api_get_auth($base, 'action=install_status', $in_anon);
    check('a instalátor ho smí nahradit', [$st['step'] ?? null, $st['config']['sample'] ?? null], ['config', true]);

    // --- a REAL config.php whose database is down: an outage, not a setup --
    bk_test_put_config($config_path, $in_test_config);
    [$c, , $b] = bk_raw_request($base . '/api.php?action=session', ['X-BK-Test-DB-Down: 1']);
    check('výpadek databáze zůstává database_unavailable', [$c, json_decode($b, true)['error'] ?? null], [503, 'database_unavailable']);
    [$c, $h, $b] = bk_raw_request($base . '/api.php?action=install_status', ['X-BK-Test-DB-Down: 1']);
    check('instalátor při výpadku: zamčeno, bez tokenu', json_decode($b, true), ['step' => 'config_unreachable', 'locked' => true]);
    [$c, $h, $b] = bk_raw_request($base . '/api.php?action=install_write_config',
        ['X-BK-Test-DB-Down: 1', 'Content-Type: application/json', 'X-CSRF-Token: ' . $in_csrf, 'Cookie: ' . bk_test_jar_cookie($in_jar)],
        json_encode($in_cfg));
    check('při výpadku instalátor skutečný config.php nepřepíše', [$c, json_decode($b, true)['error'] ?? null], [409, 'config_exists']);
    check('config.php je pořád ten testovací', (string)file_get_contents($config_path), $in_test_config);

    // --- a CI-deployed directory that lost its config.php: still locked --
    // FTP-Deploy-Action leaves .ftp-deploy-sync-state.json next to what it
    // uploads. A fresh upload never has it. config.php gone there (a scanner's
    // quarantine, an FTP mistake) or back to the sample is a broken deploy,
    // and a config step would let whoever noticed point the site elsewhere.
    $in_sync_made = !file_exists($in_sync) && file_put_contents($in_sync, '{"version":"1.0.0","data":[]}') !== false;
    check_true('složka z CI: stav synchronizace FTP je na místě', $in_sync_made);
    unlink($config_path);
    foreach (['anonym' => $in_anon, 'relace s tokenem' => $in_jar] as $in_who => $in_who_jar) {
        [$c, $st] = api_get_auth($base, 'action=install_status', $in_who_jar);
        check("složka z CI bez config.php ({$in_who}): zamčeno, bez tokenu", [$c, $st], [200, ['step' => 'config_unreachable', 'locked' => true]]);
    }
    foreach (['install_test_db' => 'config_exists', 'install_write_config' => 'config_exists',
        'install_import_schema' => 'database_not_configured'] as $in_action => $in_error) {
        [$c, $r] = api_post($base, 'action=' . $in_action, $in_cfg, $in_anon, 'x');
        check("složka z CI, {$in_action} bez tokenu: 403", [$c, $r['error'] ?? null], [403, 'csrf_invalid']);
        [$c, $r] = api_post($base, 'action=' . $in_action, $in_cfg, $in_jar, $in_csrf);
        check("složka z CI, {$in_action} i s tokenem: 409 {$in_error}", [$c, $r['error'] ?? null], [409, $in_error]);
    }
    [$c, $r] = api_get_auth($base, 'action=install_cron', $in_anon);
    check('složka z CI: cron řádek ne', [$c, $r['error'] ?? null], [409, 'database_not_configured']);
    [$c, $r] = api_post($base, 'action=setup', ['username' => 'x', 'email' => 'x@example.com', 'password' => 'Xx-12345678'], $in_anon, '');
    check('složka z CI: ani první účet', [$c, $r['error'] ?? null], [503, 'needs_setup']);
    check_false('složka z CI: config.php nevznikl', file_exists($config_path));
    $in_sample = (string)file_get_contents($root . '/config.sample.php');
    bk_test_put_config($config_path, $in_sample);
    [$c, $st] = api_get_auth($base, 'action=install_status', $in_anon);
    check('složka z CI se vzorovým config.php: taky zamčeno', [$c, $st], [200, ['step' => 'config_unreachable', 'locked' => true]]);
    [$c, $r] = api_post($base, 'action=install_write_config', $in_cfg, $in_jar, $in_csrf);
    check('a vzorový config.php tam instalátor nepřepíše', [$c, $r['error'] ?? null], [409, 'config_exists']);
    check('config.php je pořád vzorový', (string)file_get_contents($config_path), $in_sample);
} finally {
    if ($in_chmod) {
        chmod($root, 0755);
    }
    if ($in_sync_made) {
        @unlink($in_sync);
    }
    file_put_contents($config_path, $in_test_config);
    @unlink($in_jar);
    @unlink($in_anon);
}

// --- Every page of this tree, on this instance (R352) ----------------------
// The Quality Gate used to request production's pages instead: on main while
// the deploy of the same commit was still uploading (30. 10. it caught
// admin.php half written and went red over a healthy site), and from a gate
// ref whose code production had never seen. The deploy requests production's
// pages after its upload. Here they are this tree's, before anything ships.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, is_public)
            VALUES (9352, 'R352 smoke', 'web', 'https://r352.example.test', 'up', 'Test', 1)");
putenv('BK_SMOKE_BASE=' . $base);
putenv('BK_SMOKE_LOCAL=1');
putenv('BK_SMOKE_MONITOR_ID=9352');
$smoke_out = [];
$smoke_rc = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/run_page_smoke.php') . ' 2>&1', $smoke_out, $smoke_rc);
check('každá stránka tohoto stromu odpovídá bez pádu (run_page_smoke.php na testovací instanci)', $smoke_rc, 0);
if ($smoke_rc !== 0) {
    echo implode("\n", $smoke_out), "\n";
}

// --- The deploy's speed check, on this instance ----------------------------
// Everything below 500 used to count as an answer, so a quick 404 or a
// refused sign-in was a fast page.
$perf = static function (string $at): array {
    $out = [];
    $rc = 0;
    exec('BK_PERF_BASE=' . escapeshellarg($at) . ' ' . escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg(__DIR__ . '/run_perf_check.php') . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};
[, $pf_said] = $perf($base);
check('kontrola rychlosti změří bez přihlášení všech sedm adres',
    [preg_match_all('/^\w+\s+\d+\.\d{3}s /m', $pf_said), substr_count($pf_said, 'HTTP ')], [7, 0]);
// heartbeat.php answers 404 to anything but a token behind its name.
[$pf_rc, $pf_said] = $perf($base . '/heartbeat.php');
check('a rychlá odpověď 404 pro ni není rychlá stránka',
    [$pf_rc, preg_match_all('/ HTTP 404$/m', $pf_said)], [1, 7]);
