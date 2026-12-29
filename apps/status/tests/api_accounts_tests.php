<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * sign-in, recovery codes, settings, alert subscriptions and maintenance.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// --- Recovery codes ----------------------------------------------------
// Enabling 2FA hands out ten one-time codes exactly once. Only hashes
// are stored. A code signs the user in IN PLACE of the TOTP code when
// the phone is gone - and is consumed by doing so.
$rc = $tc['recoveryCodes'] ?? [];
check('potvrzení vrací 10 záložních kódů', count($rc), 10);
check_true('kódy mají tvar xxxxx-xxxxx', (bool)preg_match('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $rc[0] ?? ''));
check('v DB je 10 hashů, ne kódy', (int)$pdo->query("SELECT COUNT(*) FROM totp_recovery_codes WHERE user_id = 1 AND used_at IS NULL")->fetchColumn(), 10);
check_true('plaintext kód v DB není', $pdo->query("SELECT COUNT(*) FROM totp_recovery_codes WHERE code_hash = " . $pdo->quote(str_replace('-', '', $rc[0])))->fetchColumn() == 0);

[, $mp_rc] = api_get_auth($base, 'action=my_profile', $cookie_jar);
check('profil hlásí 10 zbývajících kódů', $mp_rc['totpRecoveryRemaining'] ?? null, 10);

// Sign-in with a recovery code instead of the TOTP code (separate jar,
// the admin session must stay intact).
$rc_jar = tempnam(sys_get_temp_dir(), 'bk_test_rc');
[$code, $rc_login] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password, 'totp_code' => $rc[0]], $rc_jar, '');
check('záložní kód přihlásí', $code, 200);
check('a odpověď říká, kolik kódů zbývá', $rc_login['recoveryCodesRemaining'] ?? null, 9);

// Strictly single use: the same code a second time must fail.
[$code] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password, 'totp_code' => $rc[0]], $rc_jar, '');
check('použitý kód podruhé nepřihlásí', $code, 401);
@unlink($rc_jar);

// Regeneration requires the password and invalidates the old set.
$pa_clear();
[$code] = api_post($base, 'action=totp_recovery_regenerate', ['password' => 'spatne-heslo'], $cookie_jar);
check('regenerace se špatným heslem vrací 400', $code, 400);
[$code, $rr] = api_post($base, 'action=totp_recovery_regenerate', ['password' => $bk_test_admin_password], $cookie_jar);
check('se správným heslem vrací novou sadu', $code, 200);
check('nová sada má zase 10 kódů', count($rr['recoveryCodes'] ?? []), 10);
$rc_jar2 = tempnam(sys_get_temp_dir(), 'bk_test_rc2');
[$code] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password, 'totp_code' => $rc[1]], $rc_jar2, '');
check('starý kód po regeneraci neplatí', $code, 401);
@unlink($rc_jar2);

// Disabling without the password must fail - a stolen session must not quietly remove 2FA.
[$code] = api_post($base, 'action=totp_disable', ['password' => 'spatne-heslo'], $cookie_jar);
check('vypnutí se špatným heslem vrací 400', $code, 400);
check('2FA drží', (int)$pdo->query("SELECT totp_enabled FROM users WHERE id = 1")->fetchColumn(), 1);

[$code] = api_post($base, 'action=totp_disable', ['password' => $bk_test_admin_password], $cookie_jar);
check('se správným heslem se vypne', $code, 200);
check('a v databázi je vypnuto', (int)$pdo->query("SELECT totp_enabled FROM users WHERE id = 1")->fetchColumn(), 0);
// Codes without 2FA would be a sign-in backdoor - disabling removes them.
check('vypnutí 2FA smaže i záložní kódy', (int)$pdo->query("SELECT COUNT(*) FROM totp_recovery_codes WHERE user_id = 1")->fetchColumn(), 0);

// --- OAuth sign-in and 2FA ------------------------------------------------
//
// OAuth signed a linked account in at once in admin.php, so an account with
// 2FA never gave the code its password sign-in asks for (R346), and every
// sign-in ended in the legacy admin.php. The flow now runs in api.php
// (oauth_start, oauth_callback) and ends in /app. admin.php only forwards the
// provider's answer, so the callback URL the providers know still works.
// The provider's round trip (code -> token -> account id over HTTPS) cannot
// run here. Everything around it does: the start and its state, the stub,
// the callback up to that request, and bk_oauth_finish(), what the callback
// does with the identity, which a child PHP calls in a real session. The code
// step of a pending session then runs over HTTP (action=login_2fa).
$oa_secret = bk_totp_generate_secret();
$oa_password = 'OauthHeslo123!';
$oa_ins = $pdo->prepare("INSERT INTO users (username, email, role, password_hash, oauth_provider, oauth_id, totp_secret, totp_enabled)
                         VALUES (?, ?, 'user', ?, 'github', ?, ?, ?)");
$oa_ins->execute(['oauth_totp', 'oauth-totp@example.com', password_hash($oa_password, PASSWORD_BCRYPT), '9000001', $oa_secret, 1]);
$oa_totp_id = (int)$pdo->lastInsertId();
$oa_ins->execute(['oauth_plain', 'oauth-plain@example.com', password_hash($oa_password, PASSWORD_BCRYPT), '9000002', null, 0]);
$oa_plain_id = (int)$pdo->lastInsertId();
// A code that passes now. A code passes once, so what the account has used so
// far is forgotten first: the tests here are quicker than the next code.
$oa_code = function () use ($pdo, $oa_secret, $oa_totp_id): string {
    $pdo->exec("UPDATE users SET totp_last_step = NULL WHERE id = {$oa_totp_id}");
    return bk_totp_calculate($oa_secret, intdiv(time(), 30));
};

// bk_oauth_finish() in a child PHP that loads the app like a request to
// $script does: where it sends the browser, what it left in the session, and
// that session's id. $link links to that account instead, in a session signed
// in as $as: the account that started the link unless a test says otherwise,
// 0 = signed out. $next is the page the start of the sign-in named.
$oa_finish = function (string $oauth_id, ?int $link = null, ?int $as = null, string $script = '/status/api.php', ?string $next = null) use ($root): array {
    $as ??= $link;
    $php = 'require ' . var_export($root . '/bootstrap.php', true) . ';'
        . '$_SERVER["SCRIPT_NAME"] = ' . var_export($script, true) . ';'
        . ($as ? '$_SESSION["admin_logged_in"] = true; $_SESSION["admin_id"] = ' . $as . '; $_SESSION["admin_username"] = "linker";'
            . 'bk_session_password_set(' . $as . ', (string)$pdo->query("SELECT password_hash FROM users WHERE id = ' . $as . '")->fetchColumn());' : '')
        . '$r = bk_oauth_finish($pdo, "github", ' . var_export($oauth_id, true) . ', ' . var_export($link, true) . ', ' . var_export($next, true) . ');'
        . 'echo json_encode(["result" => $r, "session" => $_SESSION, "sid" => session_id()]);';
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($php) . ' 2>&1', $out, $rc);
    $res = json_decode((string)end($out), true);
    return [$rc, is_array($res) ? $res : ['output' => implode(' ', $out)]];
};
// A cookie jar that carries the child's session to the server.
$oa_jar = function (string $sid): string {
    $file = tempnam(sys_get_temp_dir(), 'bk_test_oa');
    file_put_contents($file, "127.0.0.1\tFALSE\t/\tFALSE\t0\tPHPSESSID\t{$sid}\n");
    return $file;
};
// A navigation in that session, redirects not followed: [HTTP code, Location].
$oa_nav = function (string $path, string $jar) use ($base): array {
    $ch = curl_init($base . '/' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true,
        CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    $raw = (string)curl_exec($ch);
    $head = substr($raw, 0, (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE));
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : ''];
};
$oa_last_success = function (int $user_id) use ($pdo): ?string {
    $stmt = $pdo->prepare("SELECT description FROM audit_log WHERE action = 'login_success' AND actor_user_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$user_id]);
    $d = $stmt->fetchColumn();
    return $d === false ? null : (string)$d;
};
$oa_fails = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'login_failed' AND actor_username = 'oauth_totp'")->fetchColumn();
$oa_l2 = fn (string $jar, string $code): array => api_post($base, 'action=login_2fa', ['totp_code' => $code], $jar, '');

// An account with 2FA: the provider stands in for the password only, and the
// browser goes to the login page of /app, which asks for the code.
[$oa_rc, $oa] = $oa_finish('9000001');
check('OAuth účtu s 2FA vede na přihlášení v /app, ne do admin.php (' . ($oa['output'] ?? 'ok') . ')',
    [$oa_rc, $oa['result'] ?? null], [0, '/app/setup']);
check('session drží jen čekající účet, žádné přihlášení',
    [(int)($oa['session']['pending_2fa_user_id'] ?? 0), $oa['session']['admin_logged_in'] ?? null, $oa['session']['admin_id'] ?? null],
    [$oa_totp_id, null, null]);
check('a audit žádné přihlášení nezapsal', $oa_last_success($oa_totp_id), null);
$oa_cj = $oa_jar((string)($oa['sid'] ?? ''));
[, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('API tu session nebere jako přihlášenou, ale řekne, že čeká na kód',
    [$oa_sess['authenticated'] ?? null, $oa_sess['pending2fa'] ?? null], [false, true]);

$pa_clear();
[$code, $oa_api] = $oa_l2($oa_cj, '000000');
check('špatný kód nepřihlásí', [$code, $oa_api['code'] ?? null], [401, 'bad_code']);
check('a zapíše se jako login_failed, který počítá zámek', $oa_fails(), 1);
[, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('krok s kódem po špatném kódu trvá', [$oa_sess['authenticated'] ?? null, $oa_sess['pending2fa'] ?? null], [false, true]);
[$code, $oa_api] = $oa_l2($oa_cj, $oa_code());
check('správný kód přihlásí jako action=login',
    [$code, $oa_api['authenticated'] ?? null, $oa_api['user']['username'] ?? null,
        array_key_exists('recoveryCodesRemaining', $oa_api ?? []) ? $oa_api['recoveryCodesRemaining'] : 'chybí'],
    [200, true, 'oauth_totp', null]);
[, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('pak je session přihlášená za ten účet a nic nečeká',
    [$oa_sess['authenticated'] ?? null, $oa_sess['user']['username'] ?? null, $oa_sess['pending2fa'] ?? null], [true, 'oauth_totp', false]);
check('audit říká, že první krok byl OAuth, ne heslo', $oa_last_success($oa_totp_id), 'Přes GitHub OAuth + 2FA');
[$code] = $oa_l2($oa_cj, $oa_code());
check('přihlášená session už žádný kód nečeká', $code, 401);
@unlink($oa_cj);

// A recovery code in place of the TOTP code, as after the password.
$oa_recovery = bk_totp_generate_recovery_codes($pdo, $oa_totp_id);
[, $oa] = $oa_finish('9000001');
$oa_cj = $oa_jar((string)($oa['sid'] ?? ''));
[$code, $oa_api] = $oa_l2($oa_cj, $oa_recovery[0]);
check('záložní kód po OAuth přihlásí a řekne, kolik jich zbývá',
    [$code, $oa_api['authenticated'] ?? null, $oa_api['recoveryCodesRemaining'] ?? null], [200, true, 9]);
check('a spotřebuje se', bk_totp_recovery_remaining($pdo, $oa_totp_id), 9);
check('audit zaznamená použitý záložní kód',
    (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'totp_recovery_used' AND actor_user_id = {$oa_totp_id}")->fetchColumn(), 1);
@unlink($oa_cj);

// The lockout of the code step holds after OAuth: five failures on the
// account's name refuse even the right code.
$oa_fail = $pdo->prepare("INSERT INTO audit_log (actor_username, action, description) VALUES ('oauth_totp', 'login_failed', 'test')");
for ($i = 0; $i < 5; $i++) {
    $oa_fail->execute();
}
[, $oa] = $oa_finish('9000001');
$oa_cj = $oa_jar((string)($oa['sid'] ?? ''));
[$code] = $oa_l2($oa_cj, $oa_code());
[, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('zamčený účet nepřihlásí ani správný kód po OAuth', [$code, $oa_sess['authenticated'] ?? null], [429, false]);
// The suite signs in from 127.0.0.1 throughout. These failures must not lock out what follows.
$pdo->exec("DELETE FROM audit_log WHERE action = 'login_failed' AND actor_username = 'oauth_totp'");
// A pending account that has dropped 2FA since starts again from its first step.
$pdo->exec("UPDATE users SET totp_enabled = 0 WHERE id = {$oa_totp_id}");
[$code] = $oa_l2($oa_cj, $oa_code());
[, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('účet, který mezitím 2FA vypnul, kód nepřihlásí a čekání skončí',
    [$code, $oa_sess['authenticated'] ?? null, $oa_sess['pending2fa'] ?? null], [401, false, false]);
$pdo->exec("UPDATE users SET totp_enabled = 1 WHERE id = {$oa_totp_id}");
@unlink($oa_cj);

// Without 2FA an OAuth identity signs in at once, as it always did, and the
// browser opens the dashboard of /app.
[$oa_rc, $oa] = $oa_finish('9000002');
check('OAuth bez 2FA přihlásí hned a vede na /app/',
    [$oa_rc, $oa['result'] ?? null, $oa['session']['admin_logged_in'] ?? null, (int)($oa['session']['admin_id'] ?? 0)],
    [0, '/app/', true, $oa_plain_id]);
check_false('a nic nečeká na kód', isset($oa['session']['pending_2fa_user_id']));
$oa_cj = $oa_jar((string)($oa['sid'] ?? ''));
[, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('server tu session bere jako přihlášenou',
    [$oa_sess['authenticated'] ?? null, $oa_sess['user']['username'] ?? null], [true, 'oauth_plain']);
check('audit zapíše přihlášení přes OAuth', $oa_last_success($oa_plain_id), 'Přes GitHub OAuth');
// /app reads its CSRF token from action=session, and nothing on the way from
// the callback to /app answers with one: without a token in the session every
// write of an OAuth sign-in failed, and a reload read null again.
$oa_token = (string)($oa_sess['csrfToken'] ?? '');
check_true('přihlášení přes OAuth nechá v session CSRF token a action=session ho vrátí',
    (bool)preg_match('/^[0-9a-f]{64}$/', $oa_token) && $oa_token === ($oa['session']['csrf_token'] ?? null));
[$code, $oa_api] = api_post($base, 'action=alerts_read_state', ['readUpToId' => 7], $oa_cj, $oa_token);
check('a zápis s ním projde', [$code, $oa_api['success'] ?? null,
    (int)$pdo->query("SELECT alerts_read_log_id FROM users WHERE id = {$oa_plain_id}")->fetchColumn()], [200, true, 7]);
@unlink($oa_cj);

// An identity no account has linked signs nobody in and says so on the login page.
[, $oa] = $oa_finish('9000999');
check('nepropojený OAuth účet nepřihlásí nikoho a /app řekne proč',
    [$oa['result'] ?? null, $oa['session'] ?? null], ['/app/setup?oauth_error=not_linked&provider=github', []]);

// A link writes the identity to the account that started it and opens the profile.
[, $oa] = $oa_finish('9000777', $oa_plain_id);
$oa_linked = $pdo->query("SELECT oauth_provider, oauth_id FROM users WHERE id = {$oa_plain_id}")->fetch();
check('propojení zapíše identitu k účtu, který ho začal, a vede na profil',
    [$oa['result'] ?? null, $oa_linked['oauth_provider'] ?? null, $oa_linked['oauth_id'] ?? null],
    ['/app/profile?oauth=linked&provider=github', 'github', '9000777']);
check('a audit ho zapíše',
    (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'oauth_linked' AND target_id = {$oa_plain_id}")->fetchColumn(), 1);
// The same identity again changes no row, which MySQL counts as 0: still a
// link, not a missing account.
[, $oa] = $oa_finish('9000777', $oa_plain_id);
check('opakované propojení téže identity je pořád propojení', $oa['result'] ?? null, '/app/profile?oauth=linked&provider=github');
// The account that started the link is not the one signed in any more:
// another account's session, a signed-out one, or an account deleted after
// bootstrap's sync, which the UPDATE finds no row of (the child sets the
// session after bootstrap). Nothing is written or audited, and the reason
// goes to the page this session can open. On a real callback a sign-in or a
// sign-out has dropped the round trip already (state, below), and bootstrap
// signs out a session whose account is gone: link_session on /app/setup.
$oa_audits = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'oauth_linked'")->fetchColumn();
$oa_audit_before = $oa_audits();
$oa_gone = (int)$pdo->query("SELECT MAX(id) + 1000 FROM users")->fetchColumn();
[, $oa_other] = $oa_finish('9000888', $oa_plain_id, $oa_totp_id);
[, $oa_out] = $oa_finish('9000888', $oa_plain_id, 0);
[, $oa_deleted] = $oa_finish('9000888', $oa_gone);
check('propojení za jiný, odhlášený nebo smazaný účet odmítne a /app řekne proč',
    [$oa_other['result'] ?? null, $oa_out['result'] ?? null, $oa_deleted['result'] ?? null],
    ['/app/profile?oauth_error=link_session&provider=github', '/app/setup?oauth_error=link_session&provider=github',
        '/app/profile?oauth_error=link_session&provider=github']);
check('identita účtu zůstane a audit nic nezapíše',
    [$pdo->query("SELECT oauth_id FROM users WHERE id = {$oa_plain_id}")->fetchColumn(),
        (int)$pdo->query("SELECT COUNT(*) FROM users WHERE oauth_id = '9000888'")->fetchColumn(), $oa_audits()],
    ['9000777', 0, $oa_audit_before]);
// Linked to two accounts it would sign in whichever the database returned first.
[, $oa_taken] = $oa_finish('9000001', $oa_plain_id);
check('identita, kterou má propojenou někdo jiný, se nepropojí', [$oa_taken['result'] ?? null,
    $pdo->query("SELECT GROUP_CONCAT(id) FROM users WHERE oauth_id = '9000001'")->fetchColumn(), $oa_audits()],
    ['/app/profile?oauth_error=taken&provider=github', (string)$oa_totp_id, $oa_audit_before]);

// The page the person was going to: a link in an e-mail opened the sign-in,
// and a provider's button in it used to end on the overview.
$oa_going = fn (string $id, string $next, string $script = '/status/api.php'): ?string
    => $oa_finish($id, null, null, $script, $next)[1]['result'] ?? null;
check('po přihlášení přes poskytovatele se otevře stránka, na kterou člověk mířil',
    [$oa_going('9000777', '/infrastructure/12?tab=net&days=7'), $oa_going('9000777', '/reports', '/monitoring/status/api.php')],
    ['/app/infrastructure/12?tab=net&days=7', '/monitoring/app/reports']);
check('kód druhého kroku i nepropojený účet si ji nesou dál',
    [$oa_going('9000001', '/incidents/3?a=1&b=2'), $oa_going('9000999', '/incidents/3')],
    ['/app/setup?next=%2Fincidents%2F3%3Fa%3D1%26b%3D2',
        '/app/setup?oauth_error=not_linked&provider=github&next=%2Fincidents%2F3']);

// An install under a subdirectory has its /app next to its /status, and
// every end of the callback goes there.
$oa_sub = '/monitoring/status/api.php';
check('instalace v podadresáři končí v /app vedle svého /status',
    [$oa_finish('9000777', null, null, $oa_sub)[1]['result'] ?? null, $oa_finish('9000001', null, null, $oa_sub)[1]['result'] ?? null,
        $oa_finish('9000999', null, null, $oa_sub)[1]['result'] ?? null, $oa_finish('9000777', $oa_plain_id, null, $oa_sub)[1]['result'] ?? null,
        $oa_finish('9000777', $oa_plain_id, 0, $oa_sub)[1]['result'] ?? null],
    ['/monitoring/app/', '/monitoring/app/setup', '/monitoring/app/setup?oauth_error=not_linked&provider=github',
        '/monitoring/app/profile?oauth=linked&provider=github', '/monitoring/app/setup?oauth_error=link_session&provider=github']);

// The start: a provider without a client ID, or one the server does not
// know, goes back to /app with the reason instead of to an error page.
$oa_cj = tempnam(sys_get_temp_dir(), 'bk_test_oa');
check('start u poskytovatele bez client ID vrátí /app s důvodem',
    $oa_nav('api.php?action=oauth_start&provider=github', $oa_cj), [302, '/app/setup?oauth_error=unavailable&provider=github']);
check('neznámý poskytovatel taky, bez jména',
    $oa_nav('api.php?action=oauth_start&provider=nikdo', $oa_cj), [302, '/app/setup?oauth_error=unavailable']);
check('propojení bez přihlášení vede na přihlášení a pak do profilu',
    $oa_nav('api.php?action=oauth_start&provider=github&link=1', $oa_cj), [302, '/app/setup?next=%2Fprofile']);
$pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('oauth_github_client_id', 'test-client') ON DUPLICATE KEY UPDATE key_value = 'test-client'");
[$code, $oa_to] = $oa_nav('api.php?action=oauth_start&provider=github', $oa_cj);
parse_str((string)parse_url($oa_to, PHP_URL_QUERY), $oa_q);
check('start pošle prohlížeč na GitHub s callbackem na admin.php, jak ho poskytovatel zná',
    [$code, strtok($oa_to, '?'), $oa_q['client_id'] ?? null, $oa_q['redirect_uri'] ?? null, $oa_q['response_type'] ?? null],
    [302, 'https://github.com/login/oauth/authorize', 'test-client', $base . '/admin.php', 'code']);
check_true('se stavem z 32 hex znaků', (bool)preg_match('/^[0-9a-f]{32}$/', (string)($oa_q['state'] ?? '')));
// The callback: a state this session did not issue leaves its own one standing.
check('callback s cizím stavem vrátí /app s důvodem state',
    $oa_nav('api.php?action=oauth_callback&code=x&state=' . str_repeat('0', 32), $oa_cj),
    [302, '/app/setup?oauth_error=state&provider=github']);
check('zrušení u poskytovatele s platným stavem: /app řekne denied',
    $oa_nav('api.php?action=oauth_callback&error=access_denied&state=' . ($oa_q['state'] ?? ''), $oa_cj),
    [302, '/app/setup?oauth_error=denied&provider=github']);
check('stav se spotřebuje, podruhé už neprojde',
    $oa_nav('api.php?action=oauth_callback&error=access_denied&state=' . ($oa_q['state'] ?? ''), $oa_cj),
    [302, '/app/setup?oauth_error=state']);
// The provider's error goes to the log, and whoever holds a state writes it.
[, $oa_to] = $oa_nav('api.php?action=oauth_start&provider=github', $oa_cj);
parse_str((string)parse_url($oa_to, PHP_URL_QUERY), $oa_q);
clearstatcache();
$oa_log_from = (int)filesize($server_log);
check('chyba poskytovatele se zapíše do logu, ale nový řádek v ní řádek nezaloží',
    $oa_nav('api.php?action=oauth_callback&state=' . ($oa_q['state'] ?? '') . '&error='
        . rawurlencode("x\n[api.php action=save_user] HTTP 500: podvrh"), $oa_cj),
    [302, '/app/setup?oauth_error=provider&provider=github']);
$oa_logged = (string)file_get_contents($server_log, false, null, $oa_log_from);
check('v logu je opsaná v \xNN na řádku [oauth], podvržený řádek tam není',
    [str_contains($oa_logged, '[oauth] github answered without a code: x\x0A[api.php action=save_user] HTTP 500: podvrh'),
        (bool)preg_match('/^\[api\.php action=save_user\]/m', $oa_logged)],
    [true, false]);
// The page to go on to is kept in the session from the start to the answer,
// belongs to that round trip alone and is only ever a path inside the app.
$oa_denied_after = function (string $start) use ($oa_nav, $oa_cj): string {
    [, $to] = $oa_nav('api.php?action=oauth_start&provider=github' . $start, $oa_cj);
    parse_str((string)parse_url($to, PHP_URL_QUERY), $q);
    return $oa_nav('api.php?action=oauth_callback&error=access_denied&state=' . ($q['state'] ?? ''), $oa_cj)[1];
};
$oa_denied = '/app/setup?oauth_error=denied&provider=github';
check('stránka, na kterou se má jít, přečká cestu k poskytovateli i zrušení u něj',
    $oa_denied_after('&next=' . rawurlencode('/infrastructure/12?tab=net')), $oa_denied . '&next=%2Finfrastructure%2F12%3Ftab%3Dnet');
check('další přihlášení bez ní ji po předchozím nezdědí', $oa_denied_after(''), $oa_denied);
foreach (['https://jinde.example/', '//jinde.example/', '/\\jinde.example', '/x?to=https://jinde.example/', 'reports',
    "/a\r\nX-Podvrh: 1", '/s mezerou', '', '/../status/admin.php?action=logout', '/%2e%2E/status/', '/x/.%2e#a', '/.'] as $oa_bad) {
    check('mimo aplikaci nevede: ' . json_encode($oa_bad), $oa_denied_after('&next=' . rawurlencode($oa_bad)), $oa_denied);
}
check('ani když přijde jako pole', $oa_denied_after('&next[]=%2Freports'), $oa_denied);
check('tečky, které z aplikace nevedou, projdou',
    $oa_denied_after('&next=' . rawurlencode('/x/v1.2/...?file=/../a')), $oa_denied . '&next=%2Fx%2Fv1.2%2F...%3Ffile%3D%2F..%2Fa');
check('poskytovatel bez client ID ji taky neztratí',
    $oa_nav('api.php?action=oauth_start&provider=google&next=%2Freports', $oa_cj),
    [302, '/app/setup?oauth_error=unavailable&provider=google&next=%2Freports']);
@unlink($oa_cj);
// A link started while signed in comes back to the profile.
$oa_cj = tempnam(sys_get_temp_dir(), 'bk_test_oa');
[, $oa_in] = api_post($base, 'action=login', ['username' => 'oauth_plain', 'password' => $oa_password], $oa_cj, '');
$oa_link = fn (array $body, string $csrf) => api_post($base, 'action=oauth_link_start', $body + ['provider' => 'github'], $oa_cj, $csrf);
$pa_clear();
// A linked provider signs in without the password, so a link needs it: a stolen
// session must not add its own provider account. Nothing may start without it.
check('starý odkaz na propojení vede na profil a k poskytovateli nepustí',
    $oa_nav('api.php?action=oauth_start&provider=github&link=1', $oa_cj), [302, '/app/profile']);
[$code] = $oa_nav('api.php?action=oauth_link_start', $oa_cj);
check('propojení přes GET se odmítne', $code, 405);
[$code] = $oa_link(['password' => $oa_password], '');
check('bez CSRF tokenu se odmítne', $code, 403);
[$code, $oa_ans] = $oa_link(['password' => 'spatne-heslo'], (string)($oa_in['csrfToken'] ?? ''));
check('propojení se špatným heslem se odmítne a adresu nevrátí', [$code, isset($oa_ans['url'])], [400, false]);
// Without a password and without one from the last ten minutes (R356).
[$oa_rj, $oa_rcsrf] = $rs_session(null, $oa_plain_id, 'oauth_plain', [], 'user');
[$code, $oa_ans] = api_post($base, 'action=oauth_link_start', ['provider' => 'github'], $oa_rj, $oa_rcsrf);
check('propojení bez hesla se zeptá na heslo a adresu nevrátí',
    [$code, $oa_ans['code'] ?? null, isset($oa_ans['url'])], [403, 'reauth_required', false]);
@unlink($oa_rj);
$oa_nav('api.php?action=oauth_start&provider=github&next=%2Freports', $oa_cj);
[$code, $oa_ans] = $oa_link(['password' => $oa_password], (string)($oa_in['csrfToken'] ?? ''));
$oa_to = (string)($oa_ans['url'] ?? '');
parse_str((string)parse_url($oa_to, PHP_URL_QUERY), $oa_q);
check('propojení přihlášeného účtu s heslem jde ke GitHubu', [$code, strtok($oa_to, '?')], [200, 'https://github.com/login/oauth/authorize']);
check('a jeho konec vede zpět na profil',
    $oa_nav('api.php?action=oauth_callback&error=server_error&state=' . ($oa_q['state'] ?? ''), $oa_cj),
    [302, '/app/profile?oauth_error=provider&provider=github']);
// A sign-in ends the round trip the session had started: a link one account
// began cannot finish after another account signed in in the same browser.
[, $oa_ans] = $oa_link(['password' => $oa_password], (string)($oa_in['csrfToken'] ?? ''));
parse_str((string)parse_url((string)($oa_ans['url'] ?? ''), PHP_URL_QUERY), $oa_q);
[, $oa_in] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password], $oa_cj, '');
check('přihlášení jiného účtu rozběhnuté propojení zahodí, jeho konec už neprojde',
    [strlen((string)($oa_q['state'] ?? '')),
        $oa_nav('api.php?action=oauth_callback&error=server_error&state=' . ($oa_q['state'] ?? ''), $oa_cj)],
    [32, [302, '/app/setup?oauth_error=state']]);
// The account cannot be read for a moment. An access check then gives the least
// rights there are, but told to the app that would be a fact: it took the
// administration away until the next return to its tab.
$pdo->exec('ALTER TABLE users RENAME COLUMN role TO role_away');
[$code, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
$pdo->exec('ALTER TABLE users RENAME COLUMN role_away TO role');
check('když účet nejde přečíst, je to chyba, a ne správce bez práv',
    [$code, $oa_sess['error'] ?? null, $oa_sess['user'] ?? null], [503, 'database_unavailable', null]);
[$code, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('a hned potom je to zase správce', [$code, $oa_sess['user']['role'] ?? null], [200, 'admin']);
// Only the check at the start of the request fails, the answer's own read does not.
$pdo->exec('ALTER TABLE users RENAME COLUMN password_hash TO password_hash_away');
[$code, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
$pdo->exec('ALTER TABLE users RENAME COLUMN password_hash_away TO password_hash');
check('role v odpovědi je ta z účtu, ne nejmenší práva z kontroly přístupu', [$code, $oa_sess['user']['role'] ?? null], [200, 'admin']);
// A sign-out ends it too: the session is gone, so its answer is a state no
// session issued, not link_session.
[, $oa_ans] = $oa_link(['password' => $bk_test_admin_password], (string)($oa_in['csrfToken'] ?? ''));
parse_str((string)parse_url((string)($oa_ans['url'] ?? ''), PHP_URL_QUERY), $oa_q);
api_post($base, 'action=logout', [], $oa_cj, '');
check('odhlášení rozběhnuté propojení zahodí, jeho konec skončí na state',
    [strlen((string)($oa_q['state'] ?? '')),
        $oa_nav('api.php?action=oauth_callback&error=server_error&state=' . ($oa_q['state'] ?? ''), $oa_cj)],
    [32, [302, '/app/setup?oauth_error=state']]);
@unlink($oa_cj);
$pdo->exec("DELETE FROM settings WHERE key_name = 'oauth_github_client_id'");
// A provider without a client ID ends the same way as a sign-in does, on the profile.
$oa_cj = tempnam(sys_get_temp_dir(), 'bk_test_oa');
[, $oa_in] = api_post($base, 'action=login', ['username' => 'oauth_plain', 'password' => $oa_password], $oa_cj, '');
[$code, $oa_ans] = api_post($base, 'action=oauth_link_start', ['provider' => 'github', 'password' => $oa_password], $oa_cj, (string)($oa_in['csrfToken'] ?? ''));
check('propojení u poskytovatele bez client ID skončí na profilu s důvodem', [$code, $oa_ans['url'] ?? null], [200, '/app/profile?oauth_error=unavailable&provider=github']);
@unlink($oa_cj);

// admin.php stays the callback URL the four providers know and forwards it,
// and the old start links, with their query.
$oa_cj = tempnam(sys_get_temp_dir(), 'bk_test_oa');
check('admin.php předá odpověď poskytovatele do api.php',
    $oa_nav('admin.php?code=abc&state=def', $oa_cj), [302, 'api.php?action=oauth_callback&code=abc&state=def']);
check('i zrušení u poskytovatele',
    $oa_nav('admin.php?error=access_denied&state=def', $oa_cj), [302, 'api.php?action=oauth_callback&state=def&error=access_denied']);
check('starý odkaz na přihlášení míří na oauth_start',
    $oa_nav('admin.php?login_oauth=github', $oa_cj), [302, 'api.php?action=oauth_start&provider=github']);
check('starý odkaz na propojení taky, s link=1',
    $oa_nav('admin.php?link_oauth=google', $oa_cj), [302, 'api.php?action=oauth_start&provider=google&link=1']);
@unlink($oa_cj);

// The password of the same account stops at the same step: the API asks for
// the code before it signs in.
$oa_cj = tempnam(sys_get_temp_dir(), 'bk_test_oa');
[$code, $oa_api] = api_post($base, 'action=login', ['username' => 'oauth_totp', 'password' => $oa_password], $oa_cj, '');
[, $oa_sess] = api_get_auth($base, 'action=session', $oa_cj);
check('API: heslo účtu s 2FA vrátí requires2fa a nepřihlásí',
    [$code, $oa_api['requires2fa'] ?? null, $oa_sess['authenticated'] ?? null], [200, true, false]);
[$code, $oa_api] = api_post($base, 'action=login', ['username' => 'oauth_totp', 'password' => $oa_password, 'totp_code' => $oa_code()], $oa_cj, '');
check('API: s kódem přihlásí, bez záložního kódu', [$code, $oa_api['authenticated'] ?? null,
    array_key_exists('recoveryCodesRemaining', $oa_api ?? []) ? $oa_api['recoveryCodesRemaining'] : 'chybí'], [200, true, null]);
check('audit u API zůstává Password + 2FA', $oa_last_success($oa_totp_id), 'Password + 2FA');
@unlink($oa_cj);
// After the password alone, the code by itself finishes the sign-in too.
$oa_cj = tempnam(sys_get_temp_dir(), 'bk_test_oa');
api_post($base, 'action=login', ['username' => 'oauth_totp', 'password' => $oa_password], $oa_cj, '');
[$code, $oa_api] = $oa_l2($oa_cj, $oa_code());
check('API: po heslu stačí login_2fa jen s kódem', [$code, $oa_api['authenticated'] ?? null], [200, true]);
check('audit pak říká Password + 2FA', $oa_last_success($oa_totp_id), 'Password + 2FA');
@unlink($oa_cj);
$oa_cj = tempnam(sys_get_temp_dir(), 'bk_test_oa');
[$code, $oa_api] = $oa_l2($oa_cj, $oa_code());
check('login_2fa bez čekajícího přihlášení nepřihlásí nikoho',
    [$code, $oa_api['code'] ?? null], [401, 'no_pending']);
@unlink($oa_cj);

// --- A code passes once -----------------------------------------------------
//
// RFC 6238 (5.2). A code is valid for about ninety seconds and nothing
// remembered it, so whoever saw the password and the code typed could sign in
// with both as well. A run that crosses into the next step is taken again.
// A crash answers 200 here too, so a sign-in counts by its `success`.
$tu_login = function (string $code) use ($base, $oa_password): array {
    $jar = tempnam(sys_get_temp_dir(), 'bk_test_tu');
    [$http, $answer] = api_post($base, 'action=login', ['username' => 'oauth_totp', 'password' => $oa_password, 'totp_code' => $code], $jar, '');
    @unlink($jar);
    return [$http, $answer['code'] ?? $answer['success'] ?? null];
};
do {
    $pa_clear();
    $oa_code();
    $tu_step = intdiv(time(), 30);
    $tu_got = [
        'poprvé' => $tu_login(bk_totp_calculate($oa_secret, $tu_step)),
        'podruhé' => $tu_login(bk_totp_calculate($oa_secret, $tu_step)),
        'předchozí' => $tu_login(bk_totp_calculate($oa_secret, $tu_step - 1)),
        'následující' => $tu_login(bk_totp_calculate($oa_secret, $tu_step + 1)),
    ];
} while (intdiv(time(), 30) !== $tu_step);
check('kód z aplikace přihlásí jednou, podruhé ani starší už ne, následující ano', $tu_got,
    ['poprvé' => [200, true], 'podruhé' => [401, 'totp_used'], 'předchozí' => [401, 'totp_used'], 'následující' => [200, true]]);
check('druhé použití se počítá do zámku a audit řekne, co se stalo',
    $pdo->query("SELECT description FROM audit_log WHERE action = 'login_failed' AND actor_username = 'oauth_totp'")->fetchAll(PDO::FETCH_COLUMN),
    ['2FA code used a second time', '2FA code used a second time']);
$pa_clear();
// A clock that ran an hour ahead wrote a step of the future. Set right, it
// would have kept the account out for that hour.
$pdo->exec("UPDATE users SET totp_last_step = " . (intdiv(time(), 30) + 120) . " WHERE id = {$oa_totp_id}");
$tu_code = bk_totp_calculate($oa_secret, intdiv(time(), 30));
check('krok uložený podle hodin, které šly napřed, účet nezamkne a kód pak zase platí jednou',
    [$tu_login($tu_code), $tu_login($tu_code)], [[200, true], [401, 'totp_used']]);
// Where the migration failed, a sign-in works as it did before it.
$pdo->exec('ALTER TABLE users DROP COLUMN totp_last_step');
$tu_got = $tu_login(bk_totp_calculate($oa_secret, intdiv(time(), 30)));
$pdo->exec('ALTER TABLE users ADD COLUMN totp_last_step INT UNSIGNED DEFAULT NULL AFTER totp_enabled');
check('bez nového sloupce se dá přihlásit dál', $tu_got, [200, true]);
$pa_clear();

// The same for a recovery code: another request uses it up just before this
// one writes that it did. Read first and written after, both signed in.
$tu_codes = bk_totp_generate_recovery_codes($pdo, $oa_totp_id);
$tu_pdo = new class ("mysql:host={$db_host};port={$db_port};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]) extends PDO {
    /** @var ?Closure(string): void */
    public ?Closure $before = null;
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->before !== null) {
            ($this->before)($query);
        }
        return parent::prepare($query, $options);
    }
};
$tu_pdo->before = function (string $query) use ($pdo, $oa_totp_id): void {
    if (str_starts_with($query, 'UPDATE totp_recovery_codes')) {
        $pdo->exec("UPDATE totp_recovery_codes SET used_at = NOW() WHERE user_id = {$oa_totp_id} AND used_at IS NULL");
    }
};
check('záložní kód, který mezitím použil jiný požadavek, už nepřihlásí', bk_totp_try_recovery_code($tu_pdo, $oa_totp_id, $tu_codes[0]), null);
$tu_pdo->before = null;
// A new set replaces the old one whole or not at all.
$tu_codes = bk_totp_generate_recovery_codes($pdo, $oa_totp_id);
$tu_pdo->before = static function (string $query): void {
    if (str_starts_with($query, 'INSERT INTO totp_recovery_codes')) {
        throw new PDOException('the connection is gone');
    }
};
$tu_error = null;
try {
    bk_totp_generate_recovery_codes($tu_pdo, $oa_totp_id);
} catch (PDOException $e) {
    $tu_error = $e->getMessage();
}
check('když se nová sada neuloží, platí dál ta stará',
    [$tu_error, bk_totp_try_recovery_code($pdo, $oa_totp_id, $tu_codes[0])], ['the connection is gone', 9]);
unset($tu_pdo);

$pdo->exec("DELETE FROM totp_recovery_codes WHERE user_id IN ({$oa_totp_id}, {$oa_plain_id})");
$pdo->exec("DELETE FROM users WHERE id IN ({$oa_totp_id}, {$oa_plain_id})");

// The provider's request cannot run here, so the callback's source is held to
// the tested path. admin_logged_in is set only by bk_login_start_session()
// and by api.php action=setup (the install's first account).
// bk_login_start_session() runs only for an account without 2FA
// (bk_login_first_factor_passed) or after bk_login_second_factor(): in
// api.php action=login and action=login_2fa. A
// callback that set admin_logged_in itself or called bk_login_start_session()
// would sign a 2FA account in without its code, and the checks above, which
// call bk_oauth_finish(), would still pass.
$oa_src = [];
foreach (glob($root . '/*.php') ?: [] as $oa_file) {
    $oa_stripped = '';
    foreach (token_get_all((string)file_get_contents($oa_file)) as $oa_tok) {
        if (!is_array($oa_tok) || !in_array($oa_tok[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $oa_stripped .= is_array($oa_tok) ? $oa_tok[1] : $oa_tok;
        }
    }
    $oa_src[basename($oa_file)] = $oa_stripped;
}
// Each match as where it is: the function in functions.php, the action in
// api.php, the file alone elsewhere.
$oa_sites = function (string $pattern) use ($oa_src): array {
    $sites = [];
    foreach ($oa_src as $file => $src) {
        preg_match_all($pattern, $src, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [, $offset]) {
            $before = substr($src, 0, $offset);
            if ($file === 'functions.php' && preg_match_all('/\nfunction ([a-zA-Z_0-9]+)\s*\(/', $before, $fm)) {
                $sites[] = $file . ' ' . end($fm[1]);
            } elseif ($file === 'api.php' && preg_match_all("/\\\$action === '([a-z_0-9]+)'/", $before, $am)) {
                $sites[] = $file . ' action=' . end($am[1]);
            } else {
                $sites[] = $file;
            }
        }
    }
    sort($sites);
    return $sites;
};
check('admin_logged_in nastavuje jen bk_login_start_session a setup prvního účtu',
    $oa_sites('/\$_SESSION\[\s*[\'"]admin_logged_in[\'"]\s*\]\s*=(?!=)/'),
    ['api.php action=setup', 'functions.php bk_login_start_session']);
check('bk_login_start_session se volá jen bez 2FA nebo po druhém faktoru',
    $oa_sites('/(?<!function )\bbk_login_start_session\s*\(/'),
    ['api.php action=login', 'api.php action=login_2fa', 'functions.php bk_login_first_factor_passed']);
check('OAuth callback v api.php končí přes bk_oauth_finish, ten přihlašuje přes bk_oauth_login',
    [$oa_sites('/(?<!function )\bbk_oauth_finish\s*\(/'), $oa_sites('/(?<!function )\bbk_oauth_login\s*\(/')],
    [['api.php action=oauth_callback'], ['functions.php bk_oauth_finish']]);
check('a předává dál stránku, na kterou se má jít, i když poskytovatel účet nepotvrdí',
    [preg_match_all('/bk_oauth_finish\([^;]*, \$oc_next\)/', $oa_src['api.php']),
        preg_match_all('/bk_oauth_problem_url\([^;]*, \$oc_next\)/', $oa_src['api.php'])], [1, 2]);
check('admin.php už nikoho přes OAuth nepřihlašuje, jen přeposílá',
    preg_match_all('/\bbk_oauth_(?:login|finish|fetch_identity)\s*\(/', $oa_src['admin.php'] ?? ''), 0);

// --- R356: one password covers ten minutes of the sensitive actions --------
// A stolen admin session made another admin, or changed its own e-mail and
// password through save_user, without the password R333, R337 and R354 ask
// for elsewhere. The sign-in with a password opens the window, an OAuth one
// does not. Sessions with the window closed or long gone are made in a child
// PHP like the OAuth ones above.
check_false('OAuth přihlášení okno na heslo neotevře', isset($oa['session']['reauth_at']));
$rs_code = fn (array $r): array => [$r[0], $r[1]['code'] ?? null];
[$rs_jar, $rs_csrf] = $rs_session(null);
$rs_admin = $pdo->query("SELECT username, email, phone FROM users WHERE id = 1")->fetch();
check('bez hesla: vlastní e-mail přes správu uživatelů ne',
    $rs_code(api_post($base, 'action=save_user', ['id' => 1, 'username' => $rs_admin['username'],
        'email' => 'utocnik@example.com', 'role' => 'admin'], $rs_jar, $rs_csrf)),
    [403, 'reauth_required']);
check('a e-mail zůstal', $pdo->query("SELECT email FROM users WHERE id = 1")->fetchColumn(), $rs_admin['email']);
check('nový admin ne', $rs_code(api_post($base, 'action=save_user', ['username' => 'r356_novy',
    'email' => 'r356@example.com', 'role' => 'admin', 'password' => 'R356heslo!'], $rs_jar, $rs_csrf)), [403, 'reauth_required']);
check('smazání účtu ne', $rs_code(api_post($base, 'action=delete_user', ['id' => 999999], $rs_jar, $rs_csrf)),
    [403, 'reauth_required']);
check('nový token pro Prometheus ne', $rs_code(api_post($base, 'action=generate_metrics_token', [], $rs_jar, $rs_csrf)),
    [403, 'reauth_required']);
check('jiný panel hostingu ne', $rs_code(api_post($base, 'action=hosting_link_save',
    ['asset_id' => 1, 'panel' => 'https://panel.utocnik.example', 'key' => 'k', 'hash' => 'h'], $rs_jar, $rs_csrf)), [403, 'reauth_required']);
check('automatické zapínání serveru ne, vypnout ho ale jde i bez hesla', array_map(
    fn (bool $on): array => $rs_code(api_post($base, 'action=hosting_auto_start', ['asset_id' => 999999, 'enabled' => $on], $rs_jar, $rs_csrf)),
    [true, false]), [[403, 'reauth_required'], [404, null]]);
check('dovolit zapínání někomu dalšímu ne, zakázat ho jde', array_map(
    fn (bool $on): array => $rs_code(api_post($base, 'action=hosting_start_allow', ['asset_id' => 999999, 'user_id' => 1, 'allowed' => $on], $rs_jar, $rs_csrf)),
    [true, false]), [[403, 'reauth_required'], [404, null]]);
check('automatický restart služby taky ne, vypnout ho jde', array_map(
    fn (string $service): array => $rs_code(api_post($base, 'action=service_restart_rule', ['monitor_id' => 999999, 'service' => $service], $rs_jar, $rs_csrf)),
    ['nginx', '']), [[403, 'reauth_required'], [404, null]]);
$rs_router = ['name' => 'R356 router', 'type' => 'openwrt', 'target' => '', 'remote_actions_enabled' => 1, 'allowed_actions' => ['restart_wan']];
check('automatický restart WAN taky ne, a router se s ním ani nezaloží', [
    $rs_code(api_post($base, 'action=save_monitor', ['restart_wan' => true] + $rs_router, $rs_jar, $rs_csrf)),
    $pdo->query("SELECT COUNT(*) FROM monitors WHERE name = 'R356 router'")->fetchColumn()], [[403, 'reauth_required'], 0]);
$rs_router['id'] = bk_monitor_create($pdo, ['name' => 'R356 router', 'type' => 'openwrt', 'target' => '', 'remote_actions_enabled' => 1,
    'allowed_actions' => 'restart_wan', 'restart_wan' => 1])['id'];
check('co je zapnuté, se bez hesla uloží beze změny a jde i vypnout, zapnout zpátky už ne', array_map(function (array $with) use ($pdo, $base, $rs_code, $rs_router, $rs_jar, $rs_csrf): array {
    return [$rs_code(api_post($base, 'action=save_monitor', $with + $rs_router, $rs_jar, $rs_csrf))[0],
        (int)$pdo->query("SELECT restart_wan FROM monitors WHERE id = {$rs_router['id']}")->fetchColumn()];
}, [['restart_wan' => true], [], ['restart_wan' => false], ['restart_wan' => true]]), [[200, 1], [200, 1], [200, 0], [403, 0]]);
api_post($base, 'action=delete_monitor', ['id' => $rs_router['id']], $cookie_jar);
$rs_smtp = (string)$pdo->query("SELECT COALESCE((SELECT key_value FROM settings WHERE key_name = 'smtp_host'), '')")->fetchColumn();
check('jiný SMTP server ne', $rs_code(api_post($base, 'action=save_settings',
    ['settings' => ['smtp_host' => 'mail.utocnik.example']], $rs_jar, $rs_csrf)), [403, 'reauth_required']);
check('a nic se nezapsalo',
    (string)$pdo->query("SELECT COALESCE((SELECT key_value FROM settings WHERE key_name = 'smtp_host'), '')")->fetchColumn(), $rs_smtp);
[$rs_dotted, $rs_dotted_res] = api_post($base, 'action=save_settings', ['settings' => ['smtp_pass' => '••••••abcdX']], $rs_jar, $rs_csrf);
check('co je připsané za tečky, se odmítne dřív, než se zeptá na heslo', [$rs_dotted, $rs_dotted_res['invalidKeys'] ?? null], [400, ['smtp_pass']]);
$rs_title = (string)$pdo->query("SELECT COALESCE((SELECT key_value FROM settings WHERE key_name = 'site_title'), '')")->fetchColumn();
check('obyčejné nastavení heslo nechce', api_post($base, 'action=save_settings',
    ['settings' => ['site_title' => 'R356 název', 'smtp_host' => $rs_smtp]], $rs_jar, $rs_csrf)[0], 200);
// The settings page posts every field it loaded. Sent back unchanged, the
// masked secrets and the defaults included, it must not ask for anything.
[, $rs_form] = api_get_auth($base, 'action=get_settings', $rs_jar);
check('celý formulář nastavení beze změny heslo nechce', api_post($base, 'action=save_settings',
    ['settings' => $rs_form['settings'] ?? ['chybí' => 'nastavení']], $rs_jar, $rs_csrf)[0], 200);
check('změna e-mailu v profilu bez hesla: zeptá se', $rs_code(api_post($base, 'action=update_profile',
    ['email' => 'utocnik@example.com', 'phone' => $rs_admin['phone'] ?? ''], $rs_jar, $rs_csrf)), [403, 'reauth_required']);
check('špatné heslo okno neotevře', api_post($base, 'action=reauth', ['password' => 'spatne-heslo'], $rs_jar, $rs_csrf)[0], 400);
$pdo->exec("DELETE FROM audit_log WHERE action = 'login_failed' AND description = 'Wrong password for a signed-in action'");
check('správné ano', api_post($base, 'action=reauth', ['password' => $bk_test_admin_password], $rs_jar, $rs_csrf)[0], 200);
check('a pak smazání neexistujícího účtu dojde až k 404',
    api_post($base, 'action=delete_user', ['id' => 999999], $rs_jar, $rs_csrf)[0], 404);
check('i SMTP server jde změnit', api_post($base, 'action=save_settings',
    ['settings' => ['smtp_host' => 'mail.r356.example']], $rs_jar, $rs_csrf)[0], 200);
api_post($base, 'action=save_settings', ['settings' => ['smtp_host' => $rs_smtp, 'site_title' => $rs_title]], $rs_jar, $rs_csrf);
@unlink($rs_jar);
// Ten minutes and it is over. A time ahead of now proves nothing.
foreach ([[700, 'po 11 minutách'], [-120, 'čas z budoucnosti']] as [$rs_ago, $rs_label]) {
    [$rs_jar, $rs_csrf] = $rs_session($rs_ago);
    check('okno ' . $rs_label . ' neplatí', $rs_code(api_post($base, 'action=generate_metrics_token', [], $rs_jar, $rs_csrf)),
        [403, 'reauth_required']);
    @unlink($rs_jar);
}
[$rs_jar, $rs_csrf] = $rs_session(60);
check('minutu staré heslo platí', api_post($base, 'action=delete_user', ['id' => 999999], $rs_jar, $rs_csrf)[0], 404);
@unlink($rs_jar);
// The sign-in with the password opens the window by itself, on a fresh jar
// that the helper does not answer for.
$rs_fresh = (string)tempnam(sys_get_temp_dir(), 'bk_test_rs');
[, $rs_login] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password], $rs_fresh, '');
check('přihlášení heslem okno otevře', api_post($base, 'action=delete_user', ['id' => 999999], $rs_fresh,
    (string)($rs_login['csrfToken'] ?? ''))[0], 404);
@unlink($rs_fresh);

// --- Retention for process history --------------------------------------
//
// The two-stage prune is the part that can quietly destroy data, so it is
// tested against a real database rather than reasoned about. Timestamps are
// built with MySQL DATE_SUB so they share a timezone with NOW() inside the
// function - the same mismatch already produced one bug in this endpoint.
$seed_samples = function (PDO $pdo) {
    $pdo->exec("DELETE FROM process_samples");
    $rows = [
        // [days back, name, cpu, ram]
        [1, 'dnesni-klidny', 3.0, 10.0],
        [1, 'dnesni-spicka', 95.0, 10.0],
        [10, 'stary-klidny', 3.0, 10.0],
        [10, 'stary-spicka', 95.0, 10.0],
        [10, 'stary-zravy-na-pamet', 1.0, 800.0],
        [90, 'davno-za-retenci', 99.0, 900.0],
    ];
    foreach ($rows as [$days_ago, $name, $cpu, $ram]) {
        $st = $pdo->prepare(
            "INSERT INTO process_samples (monitor_id, sampled_at, kind, name, cpu_pct, ram_mb)
             VALUES (2, DATE_SUB(NOW(), INTERVAL ? DAY), 'cpu', ?, ?, ?)"
        );
        $st->execute([$days_ago, $name, $cpu, $ram]);
    }
};

$names_left = function (PDO $pdo): array {
    $rows = $pdo->query("SELECT name FROM process_samples ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    return $rows ?: [];
};

// 1. Without thinning only what is beyond retention is dropped.
$seed_samples($pdo);
$r = bk_prune_process_samples($pdo, 30, 0, 50.0);
check('za retencí se smaže', $r['deleted'], 1);
check('bez prořezávání se nic neprořezává', $r['pruned'], 0);
check(
    'v okně retence zůstane všechno',
    $names_left($pdo),
    ['dnesni-klidny', 'dnesni-spicka', 'stary-klidny', 'stary-spicka', 'stary-zravy-na-pamet']
);

// 2. With thinning on, old calm samples vanish and the peaks stay.
$seed_samples($pdo);
$r = bk_prune_process_samples($pdo, 30, 7, 50.0);
check('prořezal se jeden klidný starý vzorek', $r['pruned'], 1);
check('a dvě špičky se označily', $r['marked'], 2);
check(
    'dnešek nedotčen, ze starých zbyly špičky',
    $names_left($pdo),
    ['dnesni-klidny', 'dnesni-spicka', 'stary-spicka', 'stary-zravy-na-pamet']
);

// The marking must be visible in the data - a thinned window would otherwise
// look like a time when nothing happened.
$kept = $pdo->query("SELECT kept_reason FROM process_samples WHERE name = 'stary-spicka'")->fetchColumn();
check('přeživší vzorek přizná, že je z prořezaného okna', $kept, 'peak');
$fresh = $pdo->query("SELECT kept_reason FROM process_samples WHERE name = 'dnesni-klidny'")->fetchColumn();
check('čerstvý vzorek zůstává raw', $fresh, 'raw');

// 3. Thinning configured beyond the retention boundary is a no-op.
//
// Mind what this case does NOT test: it does not guard data loss, because
// the first phase deletes the affected window before the second reaches it -
// verified by sabotage, the tests kept passing with the guard removed. The
// guard therefore protects no data, it only saves two pointless queries.
// The test guards what matters: fresh samples stay untouched in that configuration.
$seed_samples($pdo);
$r = bk_prune_process_samples($pdo, 5, 30, 50.0);
check('prořezání za hranicí retence nic neprořeže', $r['pruned'], 0);
check('a nic neoznačí', $r['marked'], 0);
check('čerstvé vzorky zůstanou nedotčené', $names_left($pdo), ['dnesni-klidny', 'dnesni-spicka']);

// 4. Disabled history empties the table - data nobody collects and
//    nobody sees has no business in the database.
$seed_samples($pdo);
$r = bk_prune_process_samples($pdo, 0);
check_true('vypnutá historie se přizná', $r['disabled']);
check('a tabulka je prázdná', $names_left($pdo), []);

// --- Settings: save, read back, save again ------------------------------
//
// This set exists because of one specific silent data loss: `whatsapp_*` could
// be saved, but get_settings never returned those keys. The form therefore
// showed them empty and the next "Save all" overwrote them with empty values -
// the settings vanished without anyone making a mistake and without anything
// being reported. This reproduces the whole cycle, not just a single save.
if ($logged_in) {
    // The key list checked at the end is the server's own bk_settings_keys(),
    // not a copy in the test - a copy would drift apart exactly like the
    // original three.
    [$code, $res] = api_post($base, 'action=save_settings', [
        'settings' => [
            'escalation_enabled' => '1',
            'escalation_after_mins' => '20',
            'escalation_webhook_url' => 'https://discord.com/api/webhooks/test',
            'smtp_host' => 'smtp.example.com',
            'smtp_pass' => 'TajneHeslo123',
        ],
    ], $cookie_jar);
    check('save_settings vrací 200', $code, 200);

    [$code, $got] = api_get_auth($base, 'action=get_settings', $cookie_jar);
    check('get_settings vrací 200', $code, 200);
    $s = $got['settings'] ?? [];

    // The test buttons send a REAL message and report the channel's verdict.
    // Without a saved webhook the verdict is an honest failure, not "Test OK".
    // Historie doručení: řádek vzniká i u neúspěchu, protože to je ta
    // zajímavější půlka. Bez přihlášení se nevydá vůbec - jsou tam adresáti.
    $pdo->exec("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, error_message)
                VALUES (1, 'down', 'email', 'admin@example.com', 1, NULL)");
    $pdo->exec("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, error_message)
                VALUES (1, 'down', 'discord', NULL, 0, 'HTTP 404')");
    // Vymazání historie je nevratné, takže server chce zpátky přesný název.
    // Překlep nebo prázdné pole nesmí smazat měsíce měření.
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (1, 'up', 111, NOW())");
    [$clr_anon] = api_post($base, 'action=clear_monitor_history', ['monitor_id' => 1, 'confirm_name' => 'Testovací web'], '');
    check('anonym historii nesmaže', $clr_anon, 403);
    [$clr_bad] = api_post($base, 'action=clear_monitor_history', ['monitor_id' => 1, 'confirm_name' => 'špatný název'], $cookie_jar);
    check('špatné potvrzení je 400', $clr_bad, 400);
    $clr_before = (int)$pdo->query("SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = 1")->fetchColumn();
    check_true('a nic nesmazalo', $clr_before > 0);
    [$clr_ok] = api_post($base, 'action=clear_monitor_history', ['monitor_id' => 1, 'confirm_name' => 'Testovací web'], $cookie_jar);
    check('se správným názvem projde', $clr_ok, 200);
    check('a historie je pryč', (int)$pdo->query("SELECT COUNT(*) FROM monitor_logs WHERE monitor_id = 1")->fetchColumn(), 0);
    // Stav jde s ní: „up“ vedle prázdné historie by tvrdilo měření, které
    // už neexistuje.
    check('stav se vrátil na neznámý', $pdo->query("SELECT status FROM monitors WHERE id = 1")->fetchColumn(), 'unknown');

    // R156: the dialog promises every measurement, log row and daily
    // aggregate, and the action took three tables. A monitor of its own, a
    // row in every measured table and in every kept one, and a neighbour
    // whose rows must survive.
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, last_heartbeat, heartbeat_last_result)
                VALUES (9156, 'R156', 'openwrt', 'r156.example.test', 'up', NOW(), 'ok')");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (9156, 'up', 12, NOW())");
    $pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, checked_at) VALUES (9156, 5, NOW()), (2, 7, NOW())");
    $pdo->exec("INSERT INTO metrics_daily (monitor_id, day, metric_key) VALUES (9156, CURDATE(), 'cpu')");
    $pdo->exec("INSERT INTO uptime_daily (monitor_id, day) VALUES (9156, CURDATE())");
    $pdo->exec("INSERT INTO monitor_events (monitor_id, monitor_name, event_type) VALUES (9156, 'R156', 'down')");
    $pdo->exec("INSERT INTO monitor_interface_traffic (monitor_id, iface, date) VALUES (9156, 'wan', CURDATE())");
    $pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name) VALUES (9156, NOW(), 'cpu', 'dnsmasq')");
    $pdo->exec("INSERT INTO speedtest_results (monitor_id, measured_at) VALUES (9156, NOW())");
    $pdo->exec("INSERT INTO storage_disks (monitor_id, disk_key, name, transport, first_seen, last_seen)
                VALUES (9156, 'r156disk', 'sda', 'sata', NOW(), NOW())");
    $r156_disk = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO storage_disk_daily (disk_id, day) VALUES ({$r156_disk}, CURDATE())");
    $pdo->exec("INSERT INTO metric_annotations (monitor_id, metric_key, timestamp, note) VALUES (9156, 'cpu', NOW(), 'R156')");
    $pdo->exec("INSERT INTO incidents (title, monitor_id) VALUES ('R156', 9156)");
    $pdo->exec("INSERT INTO agent_actions (monitor_id, action_type) VALUES (9156, 'reboot')");
    $pdo->exec("INSERT INTO router_rec_state (monitor_id, rec_key, rule_id) VALUES (9156, 'r156', 'r156')");
    $pdo->exec("INSERT INTO notification_log (monitor_id, status, channel, ok) VALUES (9156, 'down', 'email', 1)");
    $r156_count = fn (string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM {$table} WHERE monitor_id = 9156")->fetchColumn();
    $r156_kept = ['metric_annotations', 'incidents', 'agent_actions', 'router_rec_state', 'notification_log'];
    [$r156_code] = api_post($base, 'action=clear_monitor_history', ['monitor_id' => 9156, 'confirm_name' => 'R156'], $cookie_jar);
    check('R156: smazání historie projde', $r156_code, 200);
    foreach (['monitor_logs', 'vps_metrics', 'metrics_daily', 'uptime_daily', 'monitor_events',
        'monitor_interface_traffic', 'process_samples', 'speedtest_results', 'storage_disks'] as $r156_table) {
        check("R156: {$r156_table} monitoru je prázdná", $r156_count($r156_table), 0);
    }
    check('R156: denní souhrny jeho disků taky',
        (int)$pdo->query("SELECT COUNT(*) FROM storage_disk_daily WHERE disk_id = {$r156_disk}")->fetchColumn(), 0);
    foreach ($r156_kept as $r156_table) {
        check("R156: {$r156_table} zůstala (napsali nebo rozhodli to lidé)", $r156_count($r156_table), 1);
    }
    check('R156: poslední heartbeat a jeho výsledek jsou pryč',
        $pdo->query("SELECT CONCAT(COALESCE(last_heartbeat, '-'), '/', COALESCE(heartbeat_last_result, '-')) FROM monitors WHERE id = 9156")->fetchColumn(), '-/-');
    check_true('R156: měření sousedního monitoru zůstala',
        (int)$pdo->query("SELECT COUNT(*) FROM vps_metrics WHERE monitor_id = 2")->fetchColumn() > 0);
    $pdo->exec("DELETE FROM monitors WHERE id = 9156");

    // Údržba jedním voláním, klidně pro víc monitorů. Vypnutí musí smazat i
    // okno, jinak by další údržba vypršela hned, jak ji někdo zapne.
    [$tm_anon] = api_post($base, 'action=toggle_maintenance', ['monitor_ids' => [1], 'maintenance' => true], '');
    check('anonym údržbu nepřepne', $tm_anon, 403);
    [$tm_code, $tm_res] = api_post(
        $base,
        'action=toggle_maintenance',
        ['monitor_ids' => [1, 2], 'maintenance' => true, 'description' => 'Výměna disku', 'maintenance_end' => '2030-01-02 03:00:00'],
        $cookie_jar
    );
    check('toggle_maintenance vrací 200', $tm_code, 200);
    // R218: a window that ends before it starts never applied and was saved.
    [$tm_back] = api_post($base, 'action=toggle_maintenance',
        ['monitor_ids' => [1], 'maintenance' => true, 'maintenance_end' => date('Y-m-d H:i:s', time() - 3600)], $cookie_jar);
    check('toggle_maintenance s koncem v minulosti je 400', $tm_back, 400);
    check('a přepne oba monitory', $tm_res['changed'] ?? 0, 2);
    [, $tm_list] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $tm_by_id = [];
    foreach (($tm_list['monitors'] ?? []) as $m) { $tm_by_id[(int)$m['id']] = $m; }
    check_true('údržba je zapnutá u obou', ($tm_by_id[1]['maintenance'] ?? null) === true && ($tm_by_id[2]['maintenance'] ?? null) === true);
    check('a popis je veřejný, dokud běží', $tm_by_id[1]['maintenanceDescription'] ?? null, 'Výměna disku');
    api_post($base, 'action=toggle_maintenance', ['monitor_ids' => [1, 2], 'maintenance' => false], $cookie_jar);
    [, $tm_off] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $tm_off_by_id = [];
    foreach (($tm_off['monitors'] ?? []) as $m) { $tm_off_by_id[(int)$m['id']] = $m; }
    check_false('po vypnutí už údržba neběží', ($tm_off_by_id[1]['maintenance'] ?? null) === true);
    $tm_win = $pdo->query("SELECT maintenance_end FROM monitors WHERE id = 1")->fetchColumn();
    check_true('a okno je smazané, ne jen příznak', $tm_win === null);

    // Kdo bral výkon za období, ne kdo byl náhodou nahoře v posledním hlášení.
    // Seskupuje se podle jména: služba, která se restartuje, žere dál pod novým
    // pid a per-pid žebříček by ji rozdrobil na neškodně vypadající řádky.
    $pdo->exec("DELETE FROM process_samples WHERE monitor_id = 2");
    for ($i = 1; $i <= 5; $i++) {
        $pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb)
                    VALUES (2, DATE_SUB(NOW(), INTERVAL {$i} MINUTE), 'cpu', 'hogger', " . (100 + $i) . ", " . (60 + $i) . ", NULL)");
        $pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb)
                    VALUES (2, DATE_SUB(NOW(), INTERVAL {$i} MINUTE), 'cpu', 'quiet', 200, 2, NULL)");
    }
    [$pt_anon] = api_get($base, 'action=process_top&monitor_id=2');
    check('anonym žebříček procesů nedostane', $pt_anon, 401);
    [$pt_code, $pt] = api_get_auth($base, 'action=process_top&monitor_id=2&kind=cpu&minutes=1440', $cookie_jar);
    check('process_top vrací 200', $pt_code, 200);
    check('nejžravější je první', $pt['processes'][0]['name'] ?? null, 'hogger');
    check_true('a nese průměr i špičku', ($pt['processes'][0]['max'] ?? 0) >= ($pt['processes'][0]['avg'] ?? 0));
    check_true('pět vzorků pod jedním jménem, ne pět řádků', ($pt['processes'][0]['samples'] ?? 0) === 5);
    // R300: the average counted only the minutes a process was in the top
    // ten, so a one-minute spike outranked a load that lasted all day.
    // One clock reading dates every sample: the window divides by its
    // snapshots, COUNT(DISTINCT sampled_at), and with a NOW() per INSERT an
    // insert that crossed a second boundary under load made the spike's
    // minute an eleventh snapshot (40 read as 36.36).
    $pdo->exec("DELETE FROM process_samples WHERE monitor_id = 2");
    $pt_now = (string)$pdo->query("SELECT NOW()")->fetchColumn();
    for ($i = 1; $i <= 10; $i++) {
        $pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb)
                    VALUES (2, DATE_SUB('{$pt_now}', INTERVAL {$i} MINUTE), 'cpu', 'steady', 300, 40, NULL)");
    }
    $pdo->exec("INSERT INTO process_samples (monitor_id, sampled_at, kind, name, pid, cpu_pct, ram_mb)
                VALUES (2, DATE_SUB('{$pt_now}', INTERVAL 3 MINUTE), 'cpu', 'spike', 400, 95, NULL)");
    [, $pt2] = api_get_auth($base, 'action=process_top&monitor_id=2&kind=cpu&minutes=1440', $cookie_jar);
    check('průměr je za celé okno: celodenní zátěž před minutovou špičkou',
        array_map(fn ($p) => [$p['name'] ?? null, $p['avg'] ?? null, $p['max'] ?? null], $pt2['processes'] ?? []),
        [['steady', 40, 40], ['spike', 9.5, 95]]);
    $pdo->exec("DELETE FROM process_samples WHERE monitor_id = 2");

    // Denní provoz per rozhraní: tabulka ho drží dávno, četl ho jen součet.
    $pdo->exec("INSERT INTO monitor_interface_traffic (monitor_id, iface, date, rx_bytes_total, tx_bytes_total, rx_packets_total, tx_packets_total)
                VALUES (2, 'wan', DATE_SUB(CURDATE(), INTERVAL 2 DAY), 5000000000, 1000000000, 10, 10)
                ON DUPLICATE KEY UPDATE rx_bytes_total = VALUES(rx_bytes_total)");
    $pdo->exec("INSERT INTO monitor_interface_traffic (monitor_id, iface, date, rx_bytes_total, tx_bytes_total, rx_packets_total, tx_packets_total)
                VALUES (2, 'wan', DATE_SUB(CURDATE(), INTERVAL 1 DAY), 7000000000, 2000000000, 10, 10)
                ON DUPLICATE KEY UPDATE rx_bytes_total = VALUES(rx_bytes_total)");
    [$itd_anon] = api_get($base, 'action=interface_traffic_daily&monitor_id=2');
    check('anonym denní provoz rozhraní nedostane', $itd_anon, 401);
    [$itd_code, $itd] = api_get_auth($base, 'action=interface_traffic_daily&monitor_id=2&days=30', $cookie_jar);
    check('interface_traffic_daily vrací 200', $itd_code, 200);
    check_true('a vrací dny, ne jen součet', count($itd['interfaces'][0]['days'] ?? []) === 2);
    check_true('nejvytíženější rozhraní je první', ($itd['interfaces'][0]['iface'] ?? '') === 'wan');
    $pdo->exec("DELETE FROM monitor_interface_traffic WHERE monitor_id = 2");

    [$nl_anon_code] = api_get($base, 'action=notification_log&monitor_id=1');
    check('anonym historii notifikací nedostane', $nl_anon_code, 403);
    [$nl_code, $nl] = api_get_auth($base, 'action=notification_log&monitor_id=1&limit=50', $cookie_jar);
    check('notification_log vrací 200', $nl_code, 200);
    check_true('a obě odeslání', count($nl['entries'] ?? []) === 2);
    $nl_fail = null;
    foreach ($nl['entries'] ?? [] as $e) {
        if (($e['channel'] ?? '') === 'discord') $nl_fail = $e;
    }
    check('neúspěch je zaznamenaný jako neúspěch', $nl_fail['ok'] ?? null, false);
    check('i s důvodem', $nl_fail['error'] ?? null, 'HTTP 404');
    $pdo->exec("DELETE FROM notification_log");

    // --- Protokol odchozích zpráv: filtry, stránkování, souhrn -------------
    // Od chvíle, kdy zapisuje send_email(), tu nejsou jen výstrahy, ale i
    // pozvánky, digesty a resety hesla. Bez filtrů a stránkování se v tom
    // nedá hledat a bez souhrnu se jeden neúspěch schová mezi úspěchy.
    // [monitor, druh, kanál, příjemce, ok, chyba, předmět, způsob, stáří v minutách]
    // Od nejstaršího: řadí se podle id, protože podle něj se i stránkuje, a
    // ve skutečném provozu řádky přibývají v čase.
    foreach ([
        [null, 'password_reset', 'email', 'admin@example.com', 1, null, 'Nové heslo', 'smtp', 4320],
        [null, 'daily_reminder', 'email', 'admin@example.com', 1, null, 'Co je rozbité', 'smtp', 1500],
        [null, 'digest', 'email', 'sef@example.com', 0, 'SMTP connect() failed', 'Týdenní přehled', null, 120],
        [null, 'invitation', 'email', 'novy@example.com', 1, null, 'Pozvánka', 'fallback', 30],
        [1, 'alert', 'discord', null, 0, 'HTTP 404', null, null, 10],
        [1, 'alert', 'email', 'admin@example.com', 1, null, 'Monitor je dole', 'smtp', 5],
    ] as $nl_seed) {
        $st = $pdo->prepare("INSERT INTO notification_log
            (monitor_id, status, channel, recipient, ok, error_message, kind, subject, method, created_at)
            VALUES (?, '', ?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
        $st->execute([$nl_seed[0], $nl_seed[2], $nl_seed[3], $nl_seed[4], $nl_seed[5], $nl_seed[1], $nl_seed[6], $nl_seed[7], $nl_seed[8]]);
    }

    [, $nl_all] = api_get_auth($base, 'action=notification_log&limit=50', $cookie_jar);
    check('bez filtru vrátí celý protokol, ne jen výstrahy', count($nl_all['entries'] ?? []), 6);
    check('nejnovější je první', $nl_all['entries'][0]['subject'] ?? null, 'Monitor je dole');
    check('řádek nese druh zprávy', $nl_all['entries'][0]['kind'] ?? null, 'alert');
    check('i způsob odeslání', $nl_all['entries'][0]['method'] ?? null, 'smtp');
    // array_key_exists, ne ??: ?? by z testovaného nullu udělalo náhradní
    // hodnotu a klíč, který server vůbec neposlal, by prošel jako null.
    check_true('na jedné stránce se kurzor nenabízí', array_key_exists('nextCursor', $nl_all ?: []) && $nl_all['nextCursor'] === null);
    // Nabídka filtrů se bere z celého protokolu - jinak by filtr sebral
    // možnost, která ho zruší.
    check('nabídka druhů je celý protokol', $nl_all['kinds'] ?? [], ['alert', 'daily_reminder', 'digest', 'invitation', 'password_reset']);
    check('nabídka kanálů taky', $nl_all['channels'] ?? [], ['discord', 'email']);

    [, $nl_kind] = api_get_auth($base, 'action=notification_log&kind=alert', $cookie_jar);
    check('filtr na druh vybere jen výstrahy', count($nl_kind['entries'] ?? []), 2);
    check_true('a nabídka zůstane úplná', count($nl_kind['kinds'] ?? []) === 5);
    [, $nl_ch] = api_get_auth($base, 'action=notification_log&channel=discord', $cookie_jar);
    check('filtr na kanál vybere jen ten kanál', count($nl_ch['entries'] ?? []), 1);
    [, $nl_bad] = api_get_auth($base, 'action=notification_log&kind=neexistuje', $cookie_jar);
    check('neznámý druh vrátí prázdno, ne všechno', count($nl_bad['entries'] ?? []), 0);
    [, $nl_fails] = api_get_auth($base, 'action=notification_log&ok=0', $cookie_jar);
    check('ok=0 vybere jen neúspěchy', count($nl_fails['entries'] ?? []), 2);
    check_true('a opravdu jen neúspěchy', !array_filter($nl_fails['entries'] ?? [], fn($e) => $e['ok'] !== false));
    [$nl_ok_code] = api_get_auth($base, 'action=notification_log&ok=mozna', $cookie_jar);
    check('nesmyslné ok je 400, ne tiše širší odpověď', $nl_ok_code, 400);

    [, $nl_q] = api_get_auth($base, 'action=notification_log&q=' . rawurlencode('novy@'), $cookie_jar);
    check('hledání podle příjemce', count($nl_q['entries'] ?? []), 1);
    check('a najde toho správného', $nl_q['entries'][0]['recipient'] ?? null, 'novy@example.com');
    // Podtržítko je v LIKE zástupný znak. Kdyby se neescapovalo, „admin_example"
    // by našlo „admin@example.com" a filtr by se sám rozšířil.
    [, $nl_wild] = api_get_auth($base, 'action=notification_log&q=' . rawurlencode('admin_example'), $cookie_jar);
    check('zástupný znak v hledání se nebere jako zástupný', count($nl_wild['entries'] ?? []), 0);

    // Stránkuje se kurzorem: během čtení přibývají řádky a offset by jeden
    // zopakoval a jiný přeskočil. Stránky proto musí být disjunktní.
    $nl_seen = [];
    $nl_cursor = null;
    $nl_pages = 0;
    do {
        [, $nl_page] = api_get_auth($base, 'action=notification_log&limit=2' . ($nl_cursor !== null ? '&before_id=' . $nl_cursor : ''), $cookie_jar);
        foreach ($nl_page['entries'] ?? [] as $e) {
            $nl_seen[] = (int)$e['id'];
        }
        $nl_cursor = $nl_page['nextCursor'] ?? null;
        $nl_pages++;
    } while ($nl_cursor !== null && $nl_pages < 10);
    check('kurzor projde celý protokol', count($nl_seen), 6);
    check('a žádný řádek nedá dvakrát', count(array_unique($nl_seen)), 6);
    check('po třech stránkách po dvou končí', $nl_pages, 3);
    $nl_desc = $nl_seen;
    rsort($nl_desc);
    check('a chodí od nejnovějšího', $nl_seen, $nl_desc);
    // Karta u monitoru volá pořád to samé volání jako dřív - filtry ji nesmí
    // rozbít.
    [, $nl_mon] = api_get_auth($base, 'action=notification_log&monitor_id=1&limit=50', $cookie_jar);
    check('filtr na monitor bere jen jeho zprávy', count($nl_mon['entries'] ?? []), 2);
    check('a nese jméno monitoru jako dřív', $nl_mon['entries'][0]['monitorName'] ?? null, 'Testovací web');
    // A message about several monitors belongs to each of them and names them all.
    bk_log_notification($pdo, [2, 1, 1], 'down', 'email', 'admin@example.com', true, null, 'alert', 'Výpadek dvou', delivery: 'sent');
    foreach ([1, 2] as $nl_id) {
        [, $nl_mon] = api_get_auth($base, "action=notification_log&monitor_id={$nl_id}&limit=50", $cookie_jar);
        $nl_top = $nl_mon['entries'][0] ?? [];
        check("společnou zprávu najde i monitor {$nl_id}, se jmény obou", [$nl_top['subject'] ?? null, $nl_top['monitorId'] ?? null, array_column($nl_top['monitors'] ?? [], 'name', 'id')],
            ['Výpadek dvou', null, $pdo->query('SELECT id, name FROM monitors WHERE id IN (1, 2) ORDER BY name')->fetchAll(PDO::FETCH_KEY_PAIR)]);
    }
    [, $nl_mon] = api_get_auth($base, 'action=notification_log&monitor_id=1&limit=50', $cookie_jar);
    check('u monitoru s vlastními zprávami jsou všechny tři', [count($nl_mon['entries']), $nl_mon['entries'][1]['monitors'], $nl_mon['entries'][1]['monitorName']], [3, [], 'Testovací web']);
    [, $nl_mon] = api_get_auth($base, 'action=notification_log&monitor_id=3', $cookie_jar);
    check('monitor, kterého se netýká, ji nemá', array_column($nl_mon['entries'] ?? [null], 'subject'), []);
    $pdo->exec("DELETE FROM notification_log WHERE subject = 'Výpadek dvou'");
    check('se smazanou zprávou zmizí i její seznam', (int)$pdo->query('SELECT COUNT(*) FROM notification_log_monitors')->fetchColumn(), 0);

    // Souhrn se neptá na filtry. Pruh „něco neodešlo" musí říct pravdu i
    // uživateli, který si právě prohlíží jen pozvánky.
    [, $nl_sum] = api_get_auth($base, 'action=notification_log&summary=1', $cookie_jar);
    check('souhrn za 24 h počítá jen posledních 24 h', $nl_sum['summary']['last24h']['total'] ?? null, 4);
    check('a ví, kolik z toho neodešlo', $nl_sum['summary']['last24h']['failed'] ?? null, 2);
    check('souhrn za 7 dní vidí i starší', $nl_sum['summary']['last7d']['total'] ?? null, 6);
    check('a neúspěchy se mu nerozmnožily', $nl_sum['summary']['last7d']['failed'] ?? null, 2);
    $nl_by = [];
    foreach ($nl_sum['summary']['last24h']['byChannel'] ?? [] as $c) {
        $nl_by[$c['channel']] = $c;
    }
    // The invitation went through mail() (fallback): handed over, nobody
    // confirmed it, so it is unknown - neither sent nor failed.
    check('souhrn rozpadá 24 h po kanálech', $nl_by['email'] ?? null,
        ['channel' => 'email', 'total' => 3, 'sent' => 1, 'unknown' => 1, 'failed' => 1]);
    check('včetně kanálu, kde selhalo všechno', $nl_by['discord'] ?? null,
        ['channel' => 'discord', 'total' => 1, 'sent' => 0, 'unknown' => 0, 'failed' => 1]);
    check('souhrn za 24 h rozliší potvrzené od nepotvrzeného',
        [$nl_sum['summary']['last24h']['sent'] ?? null, $nl_sum['summary']['last24h']['unknown'] ?? null], [1, 1]);
    [, $nl_sum_f] = api_get_auth($base, 'action=notification_log&summary=1&kind=invitation', $cookie_jar);
    check('filtr zúží tabulku', count($nl_sum_f['entries'] ?? []), 1);
    check('ale souhrn ne - jinak by pruh mlčel kvůli filtru', $nl_sum_f['summary']['last24h']['failed'] ?? null, 2);
    check('v tichých hodinách nic nečeká', array_key_exists('held', $nl_sum) ? $nl_sum['held'] : 'chybí', null);
    $pdo->exec("INSERT INTO alert_queue (monitor_id, status, reason, occurred_at, held) VALUES (1, 'latency_degraded', '', NOW(), 1), (1, 'down', '', NOW(), 0)");
    [, $nl_held] = api_get_auth($base, 'action=notification_log&summary=1', $cookie_jar);
    [, $nl_nosum] = api_get_auth($base, 'action=notification_log', $cookie_jar);
    check('co čeká na konec tichých hodin, je u souhrnu', [$nl_held['held'] ?? null, $nl_nosum['held'] ?? null], [['count' => 1, 'untilIso' => null,
        'monitors' => [['id' => 1, 'name' => $pdo->query('SELECT name FROM monitors WHERE id = 1')->fetchColumn()]]], null]);
    $pdo->exec('DELETE FROM alert_queue');
    check_true('bez summary=1 se souhrn nepočítá', array_key_exists('summary', $nl_nosum ?: []) && $nl_nosum['summary'] === null);

    // Časové meze se porovnávají v databázi, takže hranice musí přijít taky
    // z ní - PHP testu a MySQL nesdílí časovou zónu.
    $nl_hour_ago = (string)$pdo->query("SELECT DATE_FORMAT(DATE_SUB(NOW(), INTERVAL 60 MINUTE), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
    [, $nl_from] = api_get_auth($base, 'action=notification_log&from=' . rawurlencode($nl_hour_ago), $cookie_jar);
    check('from vybere jen novější', count($nl_from['entries'] ?? []), 3);
    [, $nl_to] = api_get_auth($base, 'action=notification_log&to=' . rawurlencode($nl_hour_ago), $cookie_jar);
    check('to vybere jen starší', count($nl_to['entries'] ?? []), 3);
    [$nl_date_code] = api_get_auth($base, 'action=notification_log&from=vcera', $cookie_jar);
    check('nečitelné datum je 400, ne odpověď bez meze', $nl_date_code, 400);
    // Holé datum v „to" znamená celý den. Kdyby znamenalo půlnoc, tenhle
    // řádek by ve výběru nebyl a filtr by tiše mlžil o tom, co ten den odešlo.
    $pdo->exec("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, kind, subject, created_at)
                VALUES (NULL, '', 'email', 'historik@example.com', 1, 'admin_notice', 'Starý dopis', '2026-01-15 20:00:00')");
    [, $nl_day] = api_get_auth($base, 'action=notification_log&from=2026-01-15&to=2026-01-15', $cookie_jar);
    check('holé datum v to znamená celý den', count($nl_day['entries'] ?? []), 1);
    check('a je to ten řádek', $nl_day['entries'][0]['recipient'] ?? null, 'historik@example.com');
    // The day the clock goes back has 25 hours, and the last one was missing.
    $pdo->exec("UPDATE notification_log SET created_at = '2025-10-26 23:30:00' WHERE recipient = 'historik@example.com'");
    check('den, kdy se vrací čas, má i svou poslední hodinu',
        count(api_get_auth($base, 'action=notification_log&from=2025-10-26&to=2025-10-26', $cookie_jar)[1]['entries'] ?? []), 1);
    $pdo->exec("DELETE FROM notification_log");

    // --- Delivery: what a row may claim ------------------------------------
    // ok = 1 used to be "sent" whatever it meant. Rows from before the
    // delivery column are derived when read, never better than they proved:
    // WhatsApp's ok was any HTTP 2xx and mail() fallback only a hand-off.
    // [kanál, ok, způsob, stav, uložené delivery, odpověď, očekávané delivery]
    $nl_dv_cases = [
        'wa_legacy_ok' => ['whatsapp', 1, null, 'down', null, null, 'unknown'],
        'wa_legacy_fail' => ['whatsapp', 0, null, 'down', null, null, 'failed'],
        'mail_legacy_smtp' => ['email', 1, 'smtp', 'digest', null, null, 'sent'],
        'mail_legacy_fallback' => ['email', 1, 'fallback', 'digest', null, null, 'unknown'],
        'mail_legacy_nomethod' => ['email', 1, null, 'digest', null, null, 'unknown'],
        'discord_legacy_ok' => ['discord', 1, null, 'down', null, null, 'sent'],
        'reminder_skipped' => ['none', 1, null, 'skipped', null, null, 'skipped'],
        'wa_recorded_sent' => ['whatsapp', 1, null, 'up', 'sent', 'Message queued. You have 0 Messages left', 'sent'],
        'wa_recorded_unknown' => ['whatsapp', 1, null, 'up', 'unknown', null, 'unknown'],
        'wa_recorded_failed' => ['whatsapp', 0, null, 'up', 'failed', 'Your Account is Paused', 'failed'],
    ];
    foreach ($nl_dv_cases as $nl_dv_key => $c) {
        $pdo->prepare("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, kind, method, delivery, provider_reply, subject)
                       VALUES (NULL, ?, ?, NULL, ?, 'alert', ?, ?, ?, ?)")
            ->execute([$c[3], $c[0], $c[1], $c[2], $c[4], $c[5], $nl_dv_key]);
    }
    [, $nl_dv] = api_get_auth($base, 'action=notification_log&limit=50', $cookie_jar);
    $nl_dv_by = [];
    foreach ($nl_dv['entries'] ?? [] as $e) {
        $nl_dv_by[(string)$e['subject']] = $e;
    }
    foreach ($nl_dv_cases as $nl_dv_key => $c) {
        check("delivery {$nl_dv_key}", $nl_dv_by[$nl_dv_key]['delivery'] ?? null, $c[6]);
        check("deliveryRecorded {$nl_dv_key}", $nl_dv_by[$nl_dv_key]['deliveryRecorded'] ?? null, $c[4] !== null);
    }
    check('řádek nese slova poskytovatele', $nl_dv_by['wa_recorded_failed']['providerReply'] ?? null, 'Your Account is Paused');
    check_true('a starý řádek žádná nemá',
        array_key_exists('providerReply', $nl_dv_by['wa_legacy_ok'] ?? []) && $nl_dv_by['wa_legacy_ok']['providerReply'] === null);

    [, $nl_dvf] = api_get_auth($base, 'action=notification_log&limit=50&delivery=' . rawurlencode('failed,unknown'), $cookie_jar);
    $nl_dvf_keys = array_map(fn ($e) => (string)$e['subject'], $nl_dvf['entries'] ?? []);
    sort($nl_dvf_keys);
    check('filtr delivery=failed,unknown bere i odvozené hodnoty', $nl_dvf_keys,
        ['mail_legacy_fallback', 'mail_legacy_nomethod', 'wa_legacy_fail', 'wa_legacy_ok', 'wa_recorded_failed', 'wa_recorded_unknown']);
    [, $nl_dvs] = api_get_auth($base, 'action=notification_log&limit=50&delivery=sent', $cookie_jar);
    check('delivery=sent vrátí jen potvrzené', count($nl_dvs['entries'] ?? []), 3);
    [$nl_dv_bad] = api_get_auth($base, 'action=notification_log&delivery=' . rawurlencode('sent,delivered'), $cookie_jar);
    check('neznámá hodnota delivery je 400, ne tiše širší odpověď', $nl_dv_bad, 400);
    [$nl_dv_inj] = api_get_auth($base, 'action=notification_log&delivery=' . rawurlencode("sent') OR 1=1 -- "), $cookie_jar);
    check('a podvržený SQL v delivery taky', $nl_dv_inj, 400);

    [, $nl_dv_sum] = api_get_auth($base, 'action=notification_log&summary=1', $cookie_jar);
    $nl_dv_24 = $nl_dv_sum['summary']['last24h'] ?? [];
    check('souhrn: tichý den připomínky není pokus o odeslání',
        [$nl_dv_24['total'] ?? null, $nl_dv_24['sent'] ?? null, $nl_dv_24['unknown'] ?? null, $nl_dv_24['failed'] ?? null],
        [9, 3, 4, 2]);
    $nl_dv_ch = array_column($nl_dv_24['byChannel'] ?? [], null, 'channel');
    check('kanál jen s přeskočenými řádky v rozpadu není', isset($nl_dv_ch['none']), false);
    check('WhatsApp v rozpadu', $nl_dv_ch['whatsapp'] ?? null,
        ['channel' => 'whatsapp', 'total' => 5, 'sent' => 1, 'unknown' => 2, 'failed' => 2]);
    $pdo->exec("DELETE FROM notification_log");

    // --- notification_health: the /app warning ----------------------------
    // The owner's day: WhatsApp refused (quota), the e-mail went through
    // mail() and nobody confirmed it. Both must be named, neither address shown.
    [$nh_anon] = api_get($base, 'action=notification_health');
    check('anonym stav doručování nedostane', $nh_anon, 403);
    $pdo->prepare("UPDATE users SET phone = ?, whatsapp_notifications = 1 WHERE username = ?")->execute(['777 123 456', 'admin']);
    $nh_people = $pdo->prepare("INSERT INTO users (username, password_hash, email, role) VALUES (?, 'x', ?, 'user')");
    foreach (['nh-owner@example.com', 'stary@example.com'] as $nh_mail) {
        $nh_people->execute(['nh_' . strstr($nh_mail, '@', true), $nh_mail]);
    }
    $nh_ins = $pdo->prepare("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, kind, delivery,
                                 error_message, provider_reply, method, created_at)
                             VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE))");
    $nh_ins->execute(['storage_warning', 'whatsapp', '+420777123456', 1, 'alert', 'sent', null, 'Message queued. You have 2 Messages left', null, 600]);
    $nh_ins->execute(['lte_backup_restored', 'whatsapp', '+420777123456', 0, 'alert', 'failed', 'CallMeBot 209: Quota exceeded or banned', null, null, 200]);
    $nh_ins->execute(['storage_recovered', 'whatsapp', '+420777123456', 0, 'alert', 'failed', 'CallMeBot 209: Quota exceeded or banned', null, null, 10]);
    $nh_ins->execute(['storage_recovered', 'email', 'nh-owner@example.com', 1, 'alert', 'unknown',
        "Handed to the hosting's mail(), nothing confirmed delivery. SMTP not configured: missing smtp_host.", null, 'fallback', 10]);
    // A one-off invitation that failed is not a channel's health.
    $nh_ins->execute(['invitation', 'email', 'pozvany@example.com', 0, 'invitation', 'failed', 'SMTP Error', null, null, 5]);
    // An old row whose reason still quotes the address.
    $nh_ins->execute(['down', 'email', 'stary@example.com', 0, 'alert', null, 'SMTP Error: The following recipients failed: stary@example.com', null, null, 30]);
    [$nh_code, $nh, $nh_raw] = api_get_auth($base, 'action=notification_health', $cookie_jar);
    check('notification_health vrací 200', $nh_code, 200);
    $nh_by = [];
    foreach ($nh['problems'] ?? [] as $p) {
        $nh_by[$p['channel'] . ':' . ($p['recipient'] ?? '')] = $p;
    }
    check('WhatsApp, který odmítá, je jmenovaný jako neodesláno', $nh_by['whatsapp:•••456']['state'] ?? null, 'failed');
    check('i s účtem, kterému nic nechodí', $nh_by['whatsapp:•••456']['username'] ?? null, 'admin');
    check('a počtem pokusů od posledního potvrzení', $nh_by['whatsapp:•••456']['count'] ?? null, 2);
    check_true('a kdy naposledy něco prošlo', ($nh_by['whatsapp:•••456']['lastSentAtIso'] ?? null) !== null);
    check('e-mail přes mail() je nepotvrzený', $nh_by['email:n…@example.com']['state'] ?? null, 'unknown');
    check('jednorázová pozvánka do stavu kanálů nepatří', isset($nh_by['email:p…@example.com']), false);
    check('starý řádek bez výsledku se odvodí a označí', [$nh_by['email:s…@example.com']['state'] ?? null, $nh_by['email:s…@example.com']['legacy'] ?? null], ['failed', true]);
    foreach (['+420777123456', '777123456', 'nh-owner@example.com', 'stary@example.com', 'pozvany@example.com'] as $nh_secret) {
        check_false("odpověď neobsahuje {$nh_secret}", str_contains((string)$nh_raw, $nh_secret)
            || str_contains((string)$nh_raw, json_encode($nh_secret)));
    }
    check('neořezáno', $nh['truncated'] ?? null, false);

    // A later confirmed send clears the channel: it reaches the owner again.
    $nh_ins->execute(['storage_recovered', 'whatsapp', '+420777123456', 1, 'alert', 'sent', null, 'Message queued. You have 30 Messages left', null, 1]);
    [, $nh2] = api_get_auth($base, 'action=notification_health', $cookie_jar);
    $nh2_channels = array_map(fn ($p) => $p['channel'] . ':' . ($p['recipient'] ?? ''), $nh2['problems'] ?? []);
    check_false('potvrzené odeslání problém WhatsAppu ukončí', in_array('whatsapp:•••456', $nh2_channels, true));
    check_true('e-mail pořád nepotvrzený', in_array('email:n…@example.com', $nh2_channels, true));
    $pdo->exec("DELETE FROM notification_log");

    // The cron's message about a broken channel, over the same log. Told once,
    // and quiet runs read nothing but the newest id.
    $pdo->exec("DELETE FROM settings WHERE key_name = 'channel_notice_state'");
    $cn_calls = [];
    $cn_answer = ['attempted' => 1, 'sent' => 0, 'unknown' => 0, 'failed' => 1];
    $cn_notify = function (array $problems, array $skip) use (&$cn_calls, &$cn_answer): array {
        $cn_calls[] = [array_column($problems, 'channel'), count($skip)];
        return $cn_answer;
    };
    $cn_now = time();
    foreach ([30, 20] as $cn_min) {
        $nh_ins->execute(['down', 'whatsapp', '+420777123456', 0, 'alert', 'failed', 'CallMeBot 209', null, null, $cn_min]);
    }
    check('dvě selhání: zatím nikomu', [bk_channel_notice_run($pdo, $cn_now, $cn_notify)['told'], $cn_calls], [[], []]);
    check('beze změny v protokolu se nic nečte', bk_channel_notice_run($pdo, $cn_now + 60, $cn_notify)['ran'], false);
    $nh_ins->execute(['down', 'whatsapp', '+420777123456', 0, 'alert', 'failed', 'CallMeBot 209', null, null, 10]);
    // Quiet hours that have begun this hour.
    $cn_was = $GLOBALS['system_settings'];
    $GLOBALS['system_settings'] = ['quiet_hours_enabled' => '1', 'quiet_hours_from' => date('G', $cn_now + 120), 'quiet_hours_to' => date('G', $cn_now + 7320)] + $cn_was;
    check('třetí v tichých hodinách: počká se na jejich konec', [bk_channel_notice_run($pdo, $cn_now + 120, $cn_notify), $cn_calls],
        [['ran' => false, 'told' => [], 'untold' => []], []]);
    $GLOBALS['system_settings'] = $cn_was;
    check('třetí: zpráva, kterou nikdo nepřevzal', bk_channel_notice_run($pdo, $cn_now + 120, $cn_notify),
        ['ran' => true, 'told' => [], 'untold' => ['WhatsApp']]);
    check('do hodiny se nezkouší znovu', bk_channel_notice_run($pdo, $cn_now + 1800, $cn_notify)['ran'], false);
    $cn_answer = ['attempted' => 1, 'sent' => 1, 'unknown' => 0, 'failed' => 0];
    check('za hodinu ano a kanál je vynechaný', [bk_channel_notice_run($pdo, $cn_now + 3720, $cn_notify)['told'], end($cn_calls)],
        [['WhatsApp'], [['whatsapp'], 1]]);
    $nh_ins->execute(['down', 'whatsapp', '+420777123456', 0, 'alert', 'failed', 'CallMeBot 209', null, null, 1]);
    check('další selhání téhož kanálu už nehlásí', [bk_channel_notice_run($pdo, $cn_now + 7200, $cn_notify)['told'], count($cn_calls)], [[], 2]);
    check_false('uložený stav nenese číslo příjemce', str_contains((string)$pdo->query(
        "SELECT key_value FROM settings WHERE key_name = 'channel_notice_state'")->fetchColumn(), '777123456'));
    $pdo->exec("DELETE FROM settings WHERE key_name = 'channel_notice_state'");
    $pdo->exec("DELETE FROM notification_log");
    $pdo->prepare("UPDATE users SET phone = NULL, whatsapp_notifications = 0 WHERE username = ?")->execute(['admin']);

    // A channel that was switched off and an address nobody has any more were
    // reported as broken for a week, as long as the log is read back.
    $nh_was = $GLOBALS['system_settings'];
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE users SET phone = NULL, sms_notifications = 0, whatsapp_notifications = 0, telegram_chat_id = NULL");
        $pdo->exec("UPDATE monitors SET discord_webhook_url = NULL, slack_webhook_url = NULL, telegram_bot_token = NULL, telegram_chat_id = NULL");
        $pdo->exec("INSERT INTO users (username, password_hash, email, role, phone, sms_notifications, whatsapp_notifications, telegram_chat_id, telegram_notifications)
            VALUES ('nh_vse', 'x', 'nh-vse@example.com', 'user', '777 111 222', 1, 1, 777000111, 1)");
        $pdo->exec("UPDATE monitors SET telegram_bot_token = 'bot2', telegram_chat_id = '-100300', slack_webhook_url = 'https://slack.example.test/own' WHERE id = 1");
        $nh_all = ['discord_webhook_url' => 'https://discord.example.test/shared', 'telegram_bot_token' => 'bot', 'telegram_chat_id' => '-100200', 'pushover_user_key' => 'u', 'pushover_api_token' => 't',
            'pagerduty_routing_key' => 'r', 'escalation_enabled' => '1', 'escalation_webhook_url' => 'https://chat.example.test/escalation', 'sms_gateway_type' => 'smsbrana'] + $nh_was;
        foreach ([['email', 'nh-vse@example.com'], ['sms', '777 111 222'], ['whatsapp', '+420 777111222'], ['telegram', '777000111'], ['telegram', '-100200'], ['telegram', '-100300'], ['discord', null],
            ['slack', null], ['pushover', null], ['pagerduty', 'trigger'], ['escalation_webhook', null]] as [$nh_channel, $nh_to]) {
            bk_log_notification($pdo, 1, 'down', $nh_channel, $nh_to, false, 'odmítnuto', 'alert', delivery: 'failed');
        }
        /** What the log still reports with these settings and after this change of the database, which is taken back. */
        $nh_left = function (array $settings, string $sql = '') use ($pdo): array {
            $GLOBALS['system_settings'] = $settings;
            $pdo->exec('SAVEPOINT nh_left');
            $sql === '' || $pdo->exec($sql);
            $left = array_map(fn (array $row): string => rtrim("{$row['channel']} {$row['recipient']}"), bk_notification_health_rows($pdo)['rows']);
            $pdo->exec('ROLLBACK TO SAVEPOINT nh_left');
            return $left;
        };
        $nh_full = $nh_left($nh_all);
        check('dokud se používá všechno, hlásí se všechno', count($nh_full), 11);
        foreach ([
            'odpojený Discord' => [['discord_webhook_url' => ''], '', ['discord']],
            'Slack jen u monitoru, a ten je v archivu' => [[], 'UPDATE monitors SET archived_at = NOW() WHERE id = 1', ['telegram -100300', 'slack']],
            'jiný společný chat' => [['telegram_chat_id' => '-100999'], '', ['telegram -100200']],
            'bez bota zbude monitor, který má vlastního' => [['telegram_bot_token' => ''], '', ['telegram -100200']],
            'Pushover bez klíče' => [['pushover_api_token' => ''], '', ['pushover']],
            'PagerDuty bez klíče' => [['pagerduty_routing_key' => ''], '', ['pagerduty trigger']],
            'vypnutá eskalace' => [['escalation_enabled' => '0'], '', ['escalation_webhook']],
            'bez SMS brány' => [['sms_gateway_type' => ''], '', ['sms 777 111 222']],
            'vypnuté SMS účtu' => [[], "UPDATE users SET sms_notifications = 0 WHERE username = 'nh_vse'", ['sms 777 111 222']],
            'vypnutý WhatsApp účtu' => [[], "UPDATE users SET whatsapp_notifications = 0 WHERE username = 'nh_vse'", ['whatsapp +420 777111222']],
            'nové číslo' => [[], "UPDATE users SET phone = '777 111 223' WHERE username = 'nh_vse'", ['sms 777 111 222', 'whatsapp +420 777111222']],
            'vypnutý vlastní Telegram' => [[], "UPDATE users SET telegram_notifications = 0 WHERE username = 'nh_vse'", ['telegram 777000111']],
            'nová adresa' => [[], "UPDATE users SET email = 'nh-nova@example.com' WHERE username = 'nh_vse'", ['email nh-vse@example.com']],
            'zrušený účet' => [[], "DELETE FROM users WHERE username = 'nh_vse'", ['email nh-vse@example.com', 'sms 777 111 222', 'whatsapp +420 777111222', 'telegram 777000111']],
        ] as $nh_what => [$nh_set, $nh_sql, $nh_gone]) {
            check("co se nepoužívá, není rozbité: {$nh_what}", array_values(array_diff($nh_full, $nh_left($nh_set + $nh_all, $nh_sql))), $nh_gone);
        }

        // The webhook is repaired and its test arrives. The warning used to
        // stay until the next alert, and the test was in no log.
        $GLOBALS['system_settings'] = $nh_all;
        $nh_discord = fn (): array => array_map(fn (array $p): array => [$p['state'], $p['refused']],
            array_values(array_filter(bk_notification_problems(bk_notification_health_rows($pdo)['rows']), fn (array $p): bool => $p['channel'] === 'discord')));
        $nh_test = function (string $webhook) use ($pdo, $nh_discord): array {
            $GLOBALS['system_settings']['discord_webhook_url'] = $webhook;
            return [bk_send_test_notification($pdo, 'discord', null, 'cs')['ok'], $nh_discord()];
        };
        check('zkouška, která neprošla, kanál nehodnotí, ta, která dorazila, varování ukončí', [$nh_test($base . '/api.php?action=bk_zkouska_neexistuje'), $nh_test($base . '/api.php?action=ui_config')],
            [[false, [['failed', 1]]], [true, []]]);
        check('a obě jsou v protokolu', $pdo->query("SELECT status, channel, delivery, error_message FROM notification_log WHERE kind = 'test' ORDER BY id")->fetchAll(PDO::FETCH_NUM),
            [['test', 'discord', 'failed', 'HTTP 400'], ['test', 'discord', 'sent', null]]);
    } finally {
        $pdo->rollBack();
        $GLOBALS['system_settings'] = $nh_was;
    }

    // Which kinds a channel is judged by, end to end: one failed e-mail of
    // every kind (and one nobody declared), each to its own domain. Only the
    // messages about the monitoring come back.
    $nh_kind_ins = $pdo->prepare("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, kind, delivery,
                                      error_message, created_at)
                                  VALUES (NULL, 'down', 'email', ?, 0, ?, 'failed', 'SMTP Error', DATE_SUB(NOW(), INTERVAL 5 MINUTE))");
    foreach (array_merge(bk_notification_kinds(), ['neznamy_druh']) as $nh_kind) {
        $nh_people->execute(["nh_{$nh_kind}", 'k@' . str_replace('_', '-', $nh_kind) . '.example.com']);
        $nh_kind_ins->execute(['k@' . str_replace('_', '-', $nh_kind) . '.example.com', $nh_kind]);
    }
    [, $nh_k] = api_get_auth($base, 'action=notification_health', $cookie_jar);
    $nh_k_kinds = [];
    foreach ($nh_k['problems'] ?? [] as $p) {
        $nh_k_kinds[] = preg_match('/@(.+)\.example\.com$/', (string)($p['recipient'] ?? ''), $nh_k_m) ? $nh_k_m[1] : '?';
    }
    sort($nh_k_kinds);
    check('stav kanálů čte výstrahy, připomínky, souhrny, oznámení a eskalace', $nh_k_kinds,
        ['admin-notice', 'alert', 'daily-reminder', 'digest', 'escalation']);
    $pdo->exec("DELETE FROM notification_log");
    $pdo->exec("DELETE FROM users WHERE username LIKE 'nh\\_%'");

    // Every status change is stored as kind 'alert', so the kind alone named
    // a recovered disk "Outage alert". The row carries the tone the e-mail
    // uses. It is derived when read, so rows written before it get it too.
    foreach (['storage_recovered', 'storage_warning', 'down', 'maintenance'] as $nl_tone_status) {
        $pdo->prepare("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, kind)
                       VALUES (1, ?, 'whatsapp', '+420000000000', 1, 'alert')")->execute([$nl_tone_status]);
    }
    $pdo->exec("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, kind)
                VALUES (NULL, 'invitation', 'email', 'novy@example.com', 1, 'invitation')");
    [, $nl_tone] = api_get_auth($base, 'action=notification_log&limit=50', $cookie_jar);
    $nl_tones = [];
    foreach ($nl_tone['entries'] ?? [] as $e) {
        $nl_tones[(string)$e['status']] = array_key_exists('alertTone', $e) ? $e['alertTone'] : 'CHYBÍ';
    }
    check('obnovení úložiště má tón obnovení, ne výpadku', $nl_tones['storage_recovered'] ?? null, 'good');
    check('varování má tón varování', $nl_tones['storage_warning'] ?? null, 'warn');
    check('výpadek zůstává výpadkem', $nl_tones['down'] ?? null, 'bad');
    check('údržba má třídu varování (štítek si ji rozliší sám)', $nl_tones['maintenance'] ?? null, 'warn');
    // array_key_exists, not ??: ?? would turn the null under test into the fallback.
    check_true('zpráva jiného druhu tón nemá',
        array_key_exists('invitation', $nl_tones) && $nl_tones['invitation'] === null);
    $pdo->exec("DELETE FROM notification_log");

    [$tn_code, $tn_res] = api_post($base, 'action=test_notification', ['channel' => 'fax'], $cookie_jar);
    check('test_notification: neznámý kanál je 400', $tn_code, 400);
    $pdo->exec("DELETE FROM settings WHERE key_name IN ('discord_webhook_url', 'telegram_bot_token', 'telegram_chat_id')");
    [$tn_code, $tn_res] = api_post($base, 'action=test_notification', ['channel' => 'discord'], $cookie_jar);
    check('test_notification: bez webhooku odpoví 200', $tn_code, 200);
    check('test_notification: bez webhooku ok=false', $tn_res['ok'] ?? null, false);
    check_true('test_notification: říká, co chybí', str_contains((string)($tn_res['message'] ?? ''), 'Discord'));
    [$tn_code, $tn_res] = api_post($base, 'action=test_notification', ['channel' => 'telegram'], $cookie_jar);
    check('test_notification: telegram bez tokenu ok=false', $tn_res['ok'] ?? null, false);

    check('eskalace se uložila a přečetla', $s['escalation_enabled'] ?? null, '1');
    check('lhůta na převzetí se uložila', $s['escalation_after_mins'] ?? null, '20');
    // A webhook URL is a credential: masked like a password, stored whole.
    check('eskalační webhook se vrací maskovaný a uložil se celý',
        [$s['escalation_webhook_url'] ?? null, $pdo->query("SELECT key_value FROM settings WHERE key_name = 'escalation_webhook_url'")->fetchColumn()],
        ['••••••test', 'https://discord.com/api/webhooks/test']);

    // The heart of it: whatever can be saved must also be readable. If a key
    // dropped out of the read path again, the next save would erase it.
    // (The original canary were the whatsapp_* keys - they turned out dead on
    // 2026-08-17 and were deleted. The canary is now the SMTP plain+secret pair.)
    check('smtp host se vrací zpátky (jinak ho další uložení smaže)', $s['smtp_host'] ?? null, 'smtp.example.com');
    check_true('smtp heslo se vrací maskované, ne prázdné a ne plaintext',
        ($s['smtp_pass'] ?? '') !== '' && ($s['smtp_pass'] ?? '') !== 'TajneHeslo123');

    // The second save sends back what the form loaded - exactly like a user
    // flipping some other option and hitting save.
    api_post($base, 'action=save_settings', ['settings' => $s], $cookie_jar);
    [, $again] = api_get_auth($base, 'action=get_settings', $cookie_jar);
    check('druhé uložení nastavení nesmaže', $again['settings']['smtp_host'] ?? null, 'smtp.example.com');
    // And a masked password sent back must NOT overwrite the real value.
    $smtp_pass_db = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'smtp_pass'")->fetchColumn();
    check('maskovaný secret nepřepsal skutečné heslo', $smtp_pass_db, 'TajneHeslo123');
    // Whatever starts with the dots was taken for the untouched field: what
    // was typed behind them got lost and the answer said saved.
    $sd_mask = (string)($again['settings']['smtp_pass'] ?? '');
    $sd_save = function (string $sent, array $headers = []) use ($pdo, $base, $cookie_jar): array {
        [$code, $res] = api_post($base, 'action=save_settings', ['settings' => ['smtp_host' => 'jiny.example.com', 'smtp_pass' => $sent]], $cookie_jar, null, $headers);
        return [$code, $res['invalidKeys'] ?? null,
            ...$pdo->query("SELECT key_value FROM settings WHERE key_name IN ('smtp_host', 'smtp_pass') ORDER BY key_name")->fetchAll(PDO::FETCH_COLUMN)];
    };
    check('co je připsané za tečky, se neuloží, ani nic z ostatních polí', $sd_save($sd_mask . '5'), [400, ['smtp_pass'], 'smtp.example.com', 'TajneHeslo123']);
    $pdo->exec("UPDATE settings SET key_value = 'ZmenenoJinde1' WHERE key_name = 'smtp_pass'");
    check('tečky hodnoty, kterou mezitím někdo změnil, taky ne', $sd_save($sd_mask), [400, ['smtp_pass'], 'smtp.example.com', 'ZmenenoJinde1']);
    check('celá nová hodnota ano', $sd_save('TajneHeslo123'), [200, null, 'jiny.example.com', 'TajneHeslo123']);
    check('heslo, které určuje config.php, se odsud neukládá, takže u něj tečky nevadí', $sd_save($sd_mask . '5', ['X-BK-Test-Smtp-Pass: ZConfigu5678']), [200, null, 'jiny.example.com', 'TajneHeslo123']);
    api_post($base, 'action=save_settings', ['settings' => ['smtp_host' => 'smtp.example.com']], $cookie_jar);

    // Every key the server accepts must also be returnable. Without this the
    // same bug could be recreated with a different key.
    $missing = array_values(array_diff(bk_settings_keys(), array_keys($s)));
    check('get_settings vrací všechny klíče, které save_settings přijímá', $missing, []);
}

// =======================================================================
// A fresh install followed by one save leaves every alert switch unchanged.
//
// get_settings used to answer '' for a key nobody had saved, the form posted
// that '' back with its first "Save", and a stored '' read as "off": one save
// of an unrelated field silenced every WAN, LTE, disk and firewall alert and
// sent agent alerts to all users instead of admins. Reproduced end to end:
// the rows of a fresh install, the read the form does, the save it sends.
// =======================================================================
if ($logged_in) {
    $fi_defaults = bk_settings_defaults();
    $fi_switches = bk_settings_boolean_keys();
    $fi_backup = $pdo->query("SELECT key_name, key_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);

    $fi_keys = array_keys($fi_defaults);
    $pdo->prepare("DELETE FROM settings WHERE key_name IN (" . implode(',', array_fill(0, count($fi_keys), '?')) . ")")
        ->execute($fi_keys);

    [$code, $fi_read] = api_get_auth($base, 'action=get_settings', $cookie_jar);
    check('čerstvá instalace: get_settings vrací 200', $code, 200);
    $fi_s = $fi_read['settings'] ?? [];
    $fi_shown = array_intersect_key($fi_s, $fi_defaults);
    ksort($fi_shown);
    $fi_expected = $fi_defaults;
    ksort($fi_expected);
    check('nikdy neuložený klíč ukáže svou výchozí hodnotu, ne prázdno', $fi_shown, $fi_expected);

    // One save of exactly what the form loaded.
    [$code] = api_post($base, 'action=save_settings', ['settings' => $fi_s], $cookie_jar);
    check('první uložení čerstvé instalace projde', $code, 200);
    $fi_rows = $pdo->query("SELECT key_name, key_value FROM settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    $fi_stored = [];
    foreach ($fi_switches as $fi_key) {
        $fi_stored[$fi_key] = $fi_rows[$fi_key] ?? null;
    }
    check(
        'po jednom uložení zůstal každý přepínač upozornění na výchozí hodnotě',
        $fi_stored,
        array_intersect_key($fi_defaults, array_flip($fi_switches))
    );
    [, $fi_again] = api_get_auth($base, 'action=get_settings', $cookie_jar);
    $fi_after = array_intersect_key($fi_again['settings'] ?? [], $fi_defaults);
    ksort($fi_after);
    check('a čte se stejně jako před uložením', $fi_after, $fi_shown);

    // A production row already damaged by the old form: '' reads as the
    // default, so the alerts come back on the deploy, not on the next save.
    $pdo->exec("REPLACE INTO settings (key_name, key_value) VALUES ('agent_notifications_enabled', ''), ('agent_notify_admin_only', '')");
    [, $fi_legacy] = api_get_auth($base, 'action=get_settings', $cookie_jar);
    check('uložené prázdné upozornění z agentů se čte jako zapnuté', $fi_legacy['settings']['agent_notifications_enabled'] ?? null, '1');
    check('uložené prázdné "jen adminům" se čte jako zapnuté', $fi_legacy['settings']['agent_notify_admin_only'] ?? null, '1');
    // SMTP had no default: an empty port reached the mailer as 0, and the
    // forms showed SSL on 465 where the mailer used STARTTLS (R174).
    $pdo->exec("REPLACE INTO settings (key_name, key_value) VALUES ('smtp_port', ''), ('smtp_secure', '')");
    [, $fi_smtp] = api_get_auth($base, 'action=get_settings', $cookie_jar);
    check('prázdný SMTP port a zabezpečení se čtou jako 587 a STARTTLS',
        [$fi_smtp['settings']['smtp_port'] ?? null, $fi_smtp['settings']['smtp_secure'] ?? null], ['587', 'tls']);

    // An empty switch is refused as a whole: nothing of that save is written.
    $fi_host_before = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'smtp_host'")->fetchColumn();
    [$code, $fi_bad] = api_post($base, 'action=save_settings', [
        'settings' => ['agent_notifications_enabled' => '', 'smtp_host' => 'smtp.nesmi-se-ulozit.example'],
    ], $cookie_jar);
    check('prázdný přepínač uložení odmítne (400)', $code, 400);
    check('a odpověď jmenuje ten klíč', $fi_bad['invalidKeys'] ?? null, ['agent_notifications_enabled']);
    check(
        'a z odmítnutého uložení se nezapsalo nic',
        $pdo->query("SELECT key_value FROM settings WHERE key_name = 'smtp_host'")->fetchColumn(),
        $fi_host_before
    );
    [$code] = api_post($base, 'action=save_settings', ['settings' => ['escalation_enabled' => 'ano']], $cookie_jar);
    check('přepínač s jinou hodnotou než 0/1 je taky 400', $code, 400);
    [$code] = api_post($base, 'action=save_settings', ['settings' => ['agent_notifications_enabled' => '0']], $cookie_jar);
    check('vědomé vypnutí (0) se uložit dá', $code, 200);
    check(
        'a opravdu se uložilo',
        $pdo->query("SELECT key_value FROM settings WHERE key_name = 'agent_notifications_enabled'")->fetchColumn(),
        '0'
    );

    // The rest of the suite runs on the settings it had before this block.
    $pdo->exec("DELETE FROM settings");
    $fi_restore = $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES (?, ?)");
    foreach ($fi_backup as $fi_key => $fi_val) {
        $fi_restore->execute([$fi_key, $fi_val]);
    }
}
