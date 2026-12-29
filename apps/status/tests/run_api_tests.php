<?php
/**
 * Integration tests of api.php against a real database and real HTTP.
 *
 * Running (requires MySQL/MariaDB and the PHP CLI):
 *   BK_TEST_DB_NAME=bk_test BK_TEST_DB_USER=root BK_TEST_DB_PASS=root \
 *     php apps/status/tests/run_api_tests.php
 *
 * Why this way: api.php is a monolith that loads its own config, opens
 * PDO and prints JSON directly. Extracting functions from it like the
 * other suites do is not possible. At the same time it is exactly the
 * queries and column names where this project kept tripping (the Prometheus
 * token wrote setting_key/setting_value instead of key_name/key_value and
 * the endpoint returned 500; daily_uptime referenced a variable that no
 * longer existed). Only really calling the endpoint reveals such bugs.
 *
 * The test therefore builds its own database from schema.sql, fills it with
 * known data, starts `php -S` over apps/status and talks to it via HTTP.
 */

require_once __DIR__ . '/assert_helpers.php';

$db_host = getenv('BK_TEST_DB_HOST') ?: '127.0.0.1';
$db_port = (int)(getenv('BK_TEST_DB_PORT') ?: 3306);
// An empty BK_TEST_DB_NAME is a typo in the caller's environment, never a wish
// to run against the default database: falling back to 'bk_test' would drop a
// database the caller did not name, and several suites in parallel would then
// share one and destroy each other. It ends the run instead.
$db_name_env = getenv('BK_TEST_DB_NAME');
if ($db_name_env !== false && trim($db_name_env) === '') {
    fwrite(STDERR, "BK_TEST_DB_NAME je prázdné - jméno testovací databáze musí být uvedené. Testy neproběhly.\n");
    exit(1);
}
$db_name = $db_name_env !== false ? trim($db_name_env) : 'bk_test';
$db_user = getenv('BK_TEST_DB_USER') ?: 'root';
$db_pass = getenv('BK_TEST_DB_PASS') ?: '';
$port = (int)(getenv('BK_TEST_PORT') ?: 8123);
$root = realpath(__DIR__ . '/..');

// The suite writes fixture rows that the application then reads, so it has to
// keep the application's time: config.php below defines TIMEZONE =
// 'Europe/Prague' and db.php puts the application's SESSION on that clock.
// Without the same two settings here the fixtures would be written with the
// database server's zone (UTC in the container) and every "three minutes ago"
// row would land two hours away from where the application looks for it.
date_default_timezone_set('Europe/Prague');

// --- 1. Database ----------------------------------------------------------
try {
    $pdo = new PDO("mysql:host={$db_host};port={$db_port};charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (PDOException $e) {
    // Not a skip: this suite IS the gate over api.php, and a run that never
    // reached the database verified nothing. Exiting 0 here made CI green on
    // zero checks - louder and red is the only honest answer.
    fwrite(STDERR, "MySQL není dostupná ({$e->getMessage()}) - integrační testy NEPROBĚHLY.\n");
    fwrite(STDERR, "Spusť databázi (kontejner bk-test-mysql) nebo oprav BK_TEST_DB_* a zkus to znovu.\n");
    exit(1);
}
// The same way db.php does it, or fixtures and api.php would disagree on any
// time from the other side of a DST switch. Copies in the test namespace:
// bootstrap.php brings db.php into this process further down, and a second
// declaration of bk_db_clock() would be fatal.
$clock_ns = bk_test_load_pinned($root . '/db.php', ['bk_db_clock', 'bk_db_clock_sync']);
($clock_ns . 'bk_db_clock_sync')($pdo, date_default_timezone_get());

$pdo->exec("DROP DATABASE IF EXISTS `{$db_name}`");
$pdo->exec("CREATE DATABASE `{$db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$db_name}`");

// schema.sql runs statement by statement - PDO::exec handles multiple
// queries at once only sometimes and an error would stay invisible.
$schema = file_get_contents($root . '/schema.sql');
$schema = preg_replace('/^\s*--.*$/m', '', $schema);
foreach (array_filter(array_map('trim', explode(";\n", $schema))) as $sql) {
    if ($sql === '') {
        continue;
    }
    try {
        $pdo->exec($sql);
    } catch (PDOException $e) {
        // The INSERT sequences with sample data do not matter for the tests.
        if (!str_contains($e->getMessage(), 'Duplicate')) {
            fwrite(STDERR, "schema.sql: " . substr($e->getMessage(), 0, 120) . "\n");
        }
    }
}

// --- 2. Known test data ---------------------------------------------------
// A website with a measured latency and SSL, an agent WITHOUT measured
// metrics. The latter is here on purpose: most regressions in this project
// were about an unmeasured value showing up as zero.
$pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, category)
            VALUES (1, 'Testovací web', 'web', 'https://example.com', 443, 'up', 'Weby')");
$pdo->exec("INSERT INTO monitors (id, name, type, target, port, status, category)
            VALUES (2, 'Router bez metrik', 'openwrt', '10.0.0.1', NULL, 'up', 'Síť')");
$pdo->exec("UPDATE monitors SET last_details = '" . json_encode([
    'ssl_days_remaining' => 42,
    'ssl_issuer' => 'Test CA',
]) . "' WHERE id = 1");

/**
 * The website's checks that the SLA of section 4 reads: ten 'up' rows a
 * minute apart up to NOW() and one 'down' row 30 minutes back. From 00:00 to
 * 00:30 that 'down' row is yesterday's; the pinned block after the digest
 * runs this at 00:15.
 */
function bk_test_seed_sla_logs(PDO $pdo, int $monitor_id): void {
    $ins = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at)
                          VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
    for ($i = 0; $i < 10; $i++) {
        $ins->execute([$monitor_id, 'up', 120, $i]);
    }
    $ins->execute([$monitor_id, 'down', null, 30]);
}

/**
 * $seconds before $now, but not before Monday 00:00 of $iso_week ('o-\WW'),
 * as a DATETIME value. Half an hour before 00:15 on a Monday is last week.
 */
function bk_test_back_in_week(string $iso_week, int $now, int $seconds): string {
    return date('Y-m-d H:i:s', max($now - $seconds, (int)strtotime($iso_week)));
}

/**
 * The digest of the last seven or thirty days with today. The one that is
 * mailed is of the last whole week or month, and the tests write what happens
 * now: whether that is in it depends on the day they run.
 *
 * @return array<string, mixed>
 */
function bk_test_digest(PDO $pdo, string $period): array {
    return build_digest_data($pdo, $period, ['from' => (int)strtotime($period === 'monthly' ? '-29 day' : '-6 day', strtotime('today')), 'to' => time() + 1]);
}

bk_test_seed_sla_logs($pdo, 1);
// The agent reports it is alive but measured no metrics - the response must hold null.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage, checked_at)
            VALUES (2, NULL, NULL, NULL, NOW())");

// --- 3. config.php for the test instance ----------------------------------
$config_path = $root . '/config.php';
$config_backup = file_exists($config_path) ? file_get_contents($config_path) : null;
// The X-BK-Test-DB-Down header points one request at a closed port on
// 127.0.0.1: the database-down path is tested without stopping the shared
// MySQL container other suites may be using. It exists only in this generated
// file, never in a real config.php. X-BK-Test-Smtp-Pass fixes the password of
// the mail server for one request, as a constant in config.php does for all.
//
// Nothing here may reach Telegram. Its address is a closed port of this
// machine until the tests of the accounts' chats write theirs into the file.
$bk_test_telegram_api = sys_get_temp_dir() . '/bk_test_telegram_' . bin2hex(random_bytes(6));
register_shutdown_function(function () use ($bk_test_telegram_api) {
    @unlink($bk_test_telegram_api);
});
file_put_contents($config_path, "<?php\n"
    . "ini_set('display_errors', 1);\n"
    . "error_reporting(E_ALL);\n"
    . "if (session_status() === PHP_SESSION_NONE && !headers_sent()) { @session_start(); }\n"
    . "\$bk_test_db_down = isset(\$_SERVER['HTTP_X_BK_TEST_DB_DOWN']);\n"
    . "define('DB_DRIVER', 'mysql');\n"
    . "define('DB_HOST', \$bk_test_db_down ? '127.0.0.1' : " . var_export($db_host, true) . ");\n"
    . "define('DB_PORT', \$bk_test_db_down ? 1 : {$db_port});\n"
    . "define('DB_NAME', " . var_export($db_name, true) . ");\n"
    . "define('DB_USER', " . var_export($db_user, true) . ");\n"
    . "define('DB_PASS', " . var_export($db_pass, true) . ");\n"
    . "define('BK_TELEGRAM_API', is_file(" . var_export($bk_test_telegram_api, true) . ") ? file_get_contents(" . var_export($bk_test_telegram_api, true) . ") : 'https://127.0.0.1:1');\n"
    . "if (isset(\$_SERVER['HTTP_X_BK_TEST_SMTP_PASS'])) { define('SMTP_PASS', \$_SERVER['HTTP_X_BK_TEST_SMTP_PASS']); }\n"
    . "define('TIMEZONE', 'Europe/Prague');\n"
    . "date_default_timezone_set(TIMEZONE);\n");

// The panels of the hosting link tests speak TLS and the app verifies them, so
// each run makes two certificate authorities, each with a certificate for
// "localhost". The app's curl trusts the first one and no other: PHP hands it
// openssl.cafile, and curl.cainfo only when that is empty. For the websites
// there are two more: one of the first authority that ended in the second it
// was made, and one that signed itself.
$bk_test_tls_dir = sys_get_temp_dir() . '/bk_test_tls_' . bin2hex(random_bytes(6));
mkdir($bk_test_tls_dir, 0700);
$bk_test_tls = [];
foreach (['trusted', 'foreign'] as $tls_name) {
    file_put_contents("{$bk_test_tls_dir}/openssl.cnf", "[req]\ndistinguished_name = dn\n[dn]\n"
        . "[ca]\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign\n"
        . "[leaf]\nbasicConstraints = CA:FALSE\nsubjectAltName = DNS:localhost\n");
    $tls_options = ['config' => "{$bk_test_tls_dir}/openssl.cnf", 'digest_alg' => 'sha256',
        'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    $tls_ca_key = openssl_pkey_new($tls_options);
    $tls_ca = openssl_csr_sign(openssl_csr_new(['commonName' => "BK test CA {$tls_name}"], $tls_ca_key, $tls_options),
        null, $tls_ca_key, 60, ['x509_extensions' => 'ca'] + $tls_options, 1);
    openssl_x509_export_to_file($tls_ca, $bk_test_tls["{$tls_name}_ca"] = "{$bk_test_tls_dir}/{$tls_name}-ca.pem");
    foreach ($tls_name === 'trusted' ? ['trusted' => 60, 'expired' => 0, 'own' => 60] : ['foreign' => 60] as $tls_name => $tls_days) {
        $tls_key = openssl_pkey_new($tls_options);
        [$tls_issuer, $tls_issuer_key] = $tls_name === 'own' ? [null, $tls_key] : [$tls_ca, $tls_ca_key];
        $tls_leaf = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $tls_key, $tls_options),
            $tls_issuer, $tls_issuer_key, $tls_days, ['x509_extensions' => 'leaf'] + $tls_options, 2);
        openssl_x509_export($tls_leaf, $tls_leaf_pem);
        openssl_pkey_export($tls_key, $tls_key_pem, null, $tls_options);
        file_put_contents($bk_test_tls[$tls_name] = "{$bk_test_tls_dir}/{$tls_name}.pem", $tls_leaf_pem . $tls_key_pem);
    }
}
register_shutdown_function(function () use ($bk_test_tls_dir, $bk_test_tls) {
    array_map('unlink', array_filter([...array_values($bk_test_tls), "{$bk_test_tls_dir}/openssl.cnf"], 'is_file'));
    @rmdir($bk_test_tls_dir);
});

// --- 4. The built-in PHP server -------------------------------------------
// Its stderr is the error log of every request (error_log() writes there), so
// a check can read what one request logged: from the size before it. The
// migration checks read what db.php and migrations.php logged.
$server_log = (string)tempnam(sys_get_temp_dir(), 'bk_test_log');
$server = proc_open(
    // Its mail() is handed to cat: no message of a test may leave this machine.
    sprintf('php -d openssl.cafile=%s -d %s -S 127.0.0.1:%d -t %s', escapeshellarg($bk_test_tls['trusted_ca']),
        escapeshellarg('sendmail_path="cat >/dev/null"'), $port, escapeshellarg($root)),
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', $server_log, 'a']],
    $pipes
);

/** The migration lines the server has logged so far ("[db] migration ..." and the version). */
$migration_log = function () use ($server_log): array {
    return array_values(preg_grep('/\[db\] (migration|schema_version)/', file($server_log, FILE_IGNORE_NEW_LINES) ?: []) ?: []);
};

$cleanup = function () use ($server, $config_path, $config_backup, $server_log) {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    @unlink($server_log);
    // config.php belongs to the developer, not the test - restored to its original state.
    if ($config_backup !== null) {
        file_put_contents($config_path, $config_backup);
    } elseif (file_exists($config_path)) {
        unlink($config_path);
    }
};
register_shutdown_function($cleanup);

// The server takes a moment to start; wait for the first successful connection.
$base = "http://127.0.0.1:{$port}";
for ($i = 0; $i < 50; $i++) {
    if (@fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2)) {
        break;
    }
    usleep(100000);
}

/** Calls an endpoint and returns [status code, decoded JSON, raw body]. */
function api_get(string $base, string $query): array {
    $ch = curl_init($base . '/api.php?' . $query);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, json_decode((string)$body, true), (string)$body];
}

/** The cookie jar keeps the PHP session between requests (admin login). */
$cookie_jar = tempnam(sys_get_temp_dir(), 'bk_test_cookies');
register_shutdown_function(function () use ($cookie_jar) {
    if ($cookie_jar && file_exists($cookie_jar)) {
        unlink($cookie_jar);
    }
});

/** POST with a JSON body; shares the session via the cookie jar. */
function api_post(string $base, string $query, array $payload, string $jar, ?string $csrf = null, array $more_headers = []): array {
    // Since 2026-08-17 the server enforces a CSRF token on all writes - the
    // tests send it in the header just like the real client. Captured at
    // login (see $GLOBALS['bk_test_csrf'] at action=login). An explicit '' =
    // do not send (tests verifying the server refuses without a token).
    $headers = [...$more_headers, 'Content-Type: application/json'];
    $token = $csrf ?? ($GLOBALS['bk_test_csrf'] ?? '');
    if ($token !== '') {
        $headers[] = 'X-CSRF-Token: ' . $token;
    }
    $ch = curl_init($base . '/api.php?' . $query);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $data = json_decode((string)$body, true);
    // A jar registered in bk_test_reauth signed in with a password, which
    // covers the sensitive actions for ten minutes (R356). A loaded machine
    // runs the suite for longer than that, so the helper answers the request
    // for the password once, as /app does. The tests of the closed window
    // use sessions of their own, never a registered jar.
    $reauth = $GLOBALS['bk_test_reauth'][$jar] ?? null;
    if ($code === 403 && is_array($data) && ($data['code'] ?? null) === 'reauth_required' && $reauth !== null) {
        unset($GLOBALS['bk_test_reauth'][$jar]);
        api_post($base, 'action=reauth', ['password' => $reauth], $jar, $csrf);
        $again = api_post($base, $query, $payload, $jar, $csrf);
        $GLOBALS['bk_test_reauth'][$jar] = $reauth;
        return $again;
    }
    return [$code, $data, (string)$body];
}

/**
 * A signal to heartbeat.php - a different script from api.php, hence its own
 * helper. No login: the token is all the endpoint authorises.
 */
function hb_ping(string $base, string $token, string $extra = ''): array {
    $url = $base . '/heartbeat.php?token=' . rawurlencode($token) . ($extra !== '' ? '&' . $extra : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, json_decode((string)$body, true), (string)$body];
}

/** GET with a session - for endpoints returning more to the logged-in. */
function api_get_auth(string $base, string $query, string $jar): array {
    $ch = curl_init($base . '/api.php?' . $query);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR => $jar,
        CURLOPT_COOKIEFILE => $jar,
        CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, json_decode((string)$body, true), (string)$body];
}

/**
 * Two processes, each with its own connection, that want the row of $lock.
 * This one holds it until both of them wait, so they do meet. $code is their
 * PHP, which finds one of the $names in $argv[1]. Returns how many waited and
 * what each of them printed (JSON), sorted.
 */
function bk_test_rivals(PDO $pdo, string $lock, string $code, array $names, string $ca): array {
    $pdo->beginTransaction();
    $pdo->query($lock)->fetchAll();
    $rivals = [];
    foreach ($names as $name) {
        $process = proc_open([PHP_BINARY, '-d', 'openssl.cafile=' . $ca, '-r', $code, $name], [1 => ['pipe', 'w']], $pipes);
        $rivals[] = [$process, $pipes[1]];
    }
    // InnoDB refreshes this table only when nobody has read it for 0.1 s.
    for ($i = 0, $waiting = 0; $i < 300 && $waiting < 2; $i++) {
        usleep(150000);
        $waiting = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX t
            JOIN information_schema.PROCESSLIST p ON p.ID = t.trx_mysql_thread_id
            WHERE t.trx_state = 'LOCK WAIT' AND p.DB = DATABASE()")->fetchColumn();
    }
    $pdo->commit();
    $results = [];
    foreach ($rivals as [$process, $pipe]) {
        $results[] = json_decode((string)stream_get_contents($pipe), true);
        proc_close($process);
    }
    sort($results);
    return [$waiting, $results];
}

/**
 * One raw request that keeps the response headers.
 *
 * @return array{0: int, 1: string, 2: string} status, headers, body
 */
function bk_raw_request(string $url, array $headers = [], ?string $post_body = null): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 15,
    ];
    if ($post_body !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $post_body;
    }
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return [$code, substr($raw, 0, $size), substr($raw, $size)];
}

/**
 * The test itself rewrites config.php below. `php -S` runs OPcache with
 * revalidate_freq (2 s by default), counted in whole seconds from the last
 * check: a file changed right after a request can be served from the cache
 * for up to three seconds (2.2 s of waiting failed now and then). The
 * installer's own write invalidates the cache and needs no wait.
 */
function bk_test_put_config(string $path, string $text): void {
    file_put_contents($path, $text);
    usleep(3300000);
}

/** Starts the panel, or another of the fixtures, with one of $bk_test_tls. Its process, its port, its log and the pipes, which close it when they are gone. */
function bk_test_tls_server(string $certificate, string $fixture = 'solusvm_panel', string ...$more): array {
    $log = (string)tempnam(sys_get_temp_dir(), 'bk_test_panel');
    $process = proc_open([PHP_BINARY, __DIR__ . "/fixtures/{$fixture}.php", $certificate, $log, ...$more], [1 => ['pipe', 'w']], $pipes);
    return [$process, is_resource($process) ? (int)fgets($pipes[1]) : 0, $log, $pipes];
}
/** What reached such a server so far, one [method, target, form] per request. */
function bk_test_tls_asked(string $log): array {
    return array_map(fn (string $line): array => array_values((array)json_decode($line, true)), file($log, FILE_IGNORE_NEW_LINES) ?: []);
}

// No known default password. schema.sql used to create "admin" with a
// password printed in the public repository; now a fresh install has no
// account at all and the first administrator comes from the setup step, with
// a password only the installer knows. The suite installs itself the same way,
// with a password generated for this run.
check('schema.sql nezakládá žádný účet (žádné výchozí heslo)', (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(), 0);
// Nor a setting: every default comes from bk_settings_defaults(), which a
// fresh and an upgraded install share.
check('schema.sql nezapíše žádné nastavení', (int)$pdo->query("SELECT COUNT(*) FROM settings")->fetchColumn(), 0);
[, $fresh_session] = api_get($base, 'action=session');
check('čerstvá instalace hlásí installed=false', $fresh_session['installed'] ?? 'chybí', false);
// schema.sql stores no schema_version, so that first request ran every
// migration over a fresh schema: each one found its change already there,
// none failed for real, and the version was stored.
$schema_version_src = preg_match("/BK_SCHEMA_VERSION',\s*'([0-9a-z]+)'/", (string)file_get_contents($root . '/db.php'), $sv_m) ? $sv_m[1] : null;
check('čerstvá instalace: migrace doběhnou bez chyby a uloží verzi schématu',
    [$pdo->query("SELECT key_value FROM settings WHERE key_name = 'schema_version'")->fetchColumn(), $migration_log()],
    [$schema_version_src, []]);
// W2-12: the login page draws a button only for a provider with a client ID.
check('bez OAuth klienta session nenabízí žádného poskytovatele', $fresh_session['oauthProviders'] ?? 'chybí', []);
$pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('oauth_github_client_id', 'Iv1.example') ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
[, $oauth_session] = api_get($base, 'action=session');
check('s GitHub client ID nabídne session jen GitHub (klíč, ne ID)', $oauth_session['oauthProviders'] ?? 'chybí', ['github']);
check_true('client ID samo session neprozradí', !str_contains(json_encode($oauth_session), 'Iv1.example'));
$pdo->exec("DELETE FROM settings WHERE key_name = 'oauth_github_client_id'");
$bk_test_admin_password = 'Test-' . bin2hex(random_bytes(8));
$setup_jar = tempnam(sys_get_temp_dir(), 'bk_setup0');
[$code, $fresh_setup] = api_post($base, 'action=setup', [
    'username' => 'admin', 'email' => 'admin@bloodkings.eu', 'password' => $bk_test_admin_password,
], $setup_jar, '');
check('průvodce instalací založí prvního admina', $code, 200);
check('a je to účet 1', $fresh_setup['id'] ?? null, 1);
// These tables did not come from the installer, whose import ends with it.
check('s prvním účtem vznikne i klíč cronu, když ještě není', strlen((string)$pdo->query("SELECT key_value FROM settings WHERE key_name = 'cron_key'")->fetchColumn()), 32);
$pdo->exec("DELETE FROM settings WHERE key_name = 'cron_key'");
// The wizard signs the new admin in; that session must be able to write. It
// had no CSRF token, so the first save in the app ended on 403.
[, $setup_session] = api_get_auth($base, 'action=session', $setup_jar);
check_true('po instalaci má relace CSRF token a setup ho vrací',
    ($setup_session['csrfToken'] ?? '') !== '' && ($setup_session['csrfToken'] ?? null) === ($fresh_setup['csrfToken'] ?? false));
// A write that passes the CSRF gate and then refuses its input (400, nothing
// stored) - 403 would be the gate.
[$code] = api_post($base, 'action=save_settings', ['settings' => 'x'], $setup_jar, (string)($fresh_setup['csrfToken'] ?? ''));
check('a první zápis nového admina projde branou CSRF (400 za vstup, ne 403)', $code, 400);
@unlink($setup_jar);

// Monitor data belongs to the accounts assigned to it, so almost every read
// below needs a session. The admin logs in first; the tests that check what an
// anonymous caller or a plain user gets call without this jar on purpose.
[$code, $login] = api_post($base, 'action=login', [
    'username' => 'admin',
    'password' => $bk_test_admin_password,
], $cookie_jar);
$logged_in = $code === 200 && !empty($login['success']);
check_true('přihlášení admina projde', $logged_in);
// The CSRF token for all further writes - the same source as the real client.
$GLOBALS['bk_test_csrf'] = (string)($login['csrfToken'] ?? '');
$GLOBALS['bk_test_reauth'] = [$cookie_jar => $bk_test_admin_password];
check_true('login vrací CSRF token', $GLOBALS['bk_test_csrf'] !== '');

// The tests, in this order: many of them read what an earlier one left behind.
// They share one scope and stand in several files because of PHPStan, which
// needed over 4 GB for nineteen thousand lines in one.
require __DIR__ . '/api_basics_tests.php';
require __DIR__ . '/api_jobs_tests.php';
require __DIR__ . '/api_agent_tests.php';
require __DIR__ . '/api_check_tests.php';
require __DIR__ . '/api_accounts_tests.php';
require __DIR__ . '/api_digest_tests.php';
require __DIR__ . '/api_router_tests.php';
require __DIR__ . '/api_uptime_tests.php';
require __DIR__ . '/api_history_tests.php';
require __DIR__ . '/api_contract_tests.php';
require __DIR__ . '/api_repairs_tests.php';
require __DIR__ . '/api_domains_tests.php';
require __DIR__ . '/api_alerts_tests.php';
require __DIR__ . '/api_installer_tests.php';

$failed = bk_test_report('api.php (integrační)');
exit($failed > 0 ? 1 : 0);
