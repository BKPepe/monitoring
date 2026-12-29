<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * mails sent, session cookies, availability in time and the SLA report.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// Outgoing message log - one row per attempt, written inside send_email()
// =======================================================================
// Only alerts used to be logged, so "did that invitation e-mail go out?" had
// no answer. These checks run against a real database and a real (failing)
// SMTP server, because the interesting half is the failure.
check('migrace doplní protokolu zpráv druh, předmět a způsob odeslání', [
    $column_exists('notification_log', 'kind'),
    $column_exists('notification_log', 'subject'),
    $column_exists('notification_log', 'method'),
], [true, true, true]);
check('a výsledek doručení s odpovědí poskytovatele', [
    $column_exists('notification_log', 'delivery'),
    $column_exists('notification_log', 'provider_reply'),
], [true, true]);

$pdo->exec("DELETE FROM notification_log");

// A closed privileged port on loopback refuses the connection at once: nothing
// is really sent anywhere and the failure looks the same on every machine.
// Port 1 deliberately - an unprivileged process cannot occupy it, so the test
// cannot accidentally meet a listening server and wait out PHPMailer's timeout.
$set_setting('smtp_host', '127.0.0.1');
$set_setting('smtp_port', '1');
$set_setting('smtp_user', 'odesilatel@example.invalid');
$set_setting('smtp_pass', 'tajne');

$mail_kinds = ['invitation', 'password_reset', 'digest', 'subscriber_confirm', 'test', 'daily_reminder'];
$secret_body = '<p>TAJNE-TELO-ZPRAVY</p>';
$claimed_sent = 0;
foreach ($mail_kinds as $mk) {
    if (send_email('prijemce-' . $mk . '@example.invalid', 'Předmět ' . $mk, $secret_body, [], ['kind' => $mk])) {
        $claimed_sent++;
    }
}
check('neodeslaná zpráva se nehlásí jako odeslaná', $claimed_sent, 0);

$log_rows = $pdo->query("SELECT kind, channel, recipient, subject, ok, error_message, method, status, delivery, provider_reply
                         FROM notification_log ORDER BY id")->fetchAll();
check('každý pokus o odeslání má v protokolu právě jeden řádek', count($log_rows), count($mail_kinds));
check('a každý zná svůj druh zprávy', array_column($log_rows, 'kind'), $mail_kinds);
check('kanálem je e-mail', array_values(array_unique(array_column($log_rows, 'channel'))), ['email']);
check('bez události monitoru se stavem stává druh zprávy', array_column($log_rows, 'status'), $mail_kinds);
check('adresáta protokol drží', $log_rows[0]['recipient'] ?? null, 'prijemce-invitation@example.invalid');
check('předmět protokol drží', $log_rows[0]['subject'] ?? null, 'Předmět invitation');
check('selhání je zapsané jako selhání', array_values(array_unique(array_map('intval', array_column($log_rows, 'ok')))), [0]);
check_true('a nese text chyby, ne prázdno',
    str_contains((string)($log_rows[0]['error_message'] ?? ''), 'SMTP'));
// A failed attempt honestly knows no delivery route - claiming 'smtp' because
// SMTP was tried would turn the column into a guess.
// array_key_exists, ne ?? - fallback by pod testem zaměnil NULL za hodnotu.
check_true('u selhání zůstává způsob odeslání neznámý',
    array_key_exists('method', $log_rows[0] ?? []) && $log_rows[0]['method'] === null);
check('odmítnuté SMTP je zapsané jako neodesláno, ne jako nepotvrzené',
    array_values(array_unique(array_column($log_rows, 'delivery'))), ['failed']);
// PHPMailer names the recipient in some refusals. The row keeps it in its own
// column, so the reason never has to.
check_false('důvod neopakuje adresu příjemce',
    str_contains((string)($log_rows[0]['error_message'] ?? ''), 'prijemce-invitation@example.invalid'));

$body_leak = (int)$pdo->query("SELECT COUNT(*) FROM notification_log
    WHERE subject LIKE '%TAJNE-TELO%' OR error_message LIKE '%TAJNE-TELO%'
       OR recipient LIKE '%TAJNE-TELO%' OR status LIKE '%TAJNE-TELO%'")->fetchColumn();
check('tělo zprávy se do protokolu nikdy neukládá', $body_leak, 0);

// The other half: a confirmed delivery keeps the route it really used.
bk_log_notification($pdo, null, 'digest', 'email', 'admin@example.invalid', true, null, 'digest', 'Týdenní přehled', 'smtp');
$ok_row = $pdo->query("SELECT ok, method, error_message FROM notification_log ORDER BY id DESC LIMIT 1")->fetch();
check('potvrzené odeslání má ok = 1', (int)($ok_row['ok'] ?? -1), 1);
check('a pojmenuje ověřenou cestu', $ok_row['method'] ?? null, 'smtp');
check_true('a nevymýšlí si chybu',
    array_key_exists('error_message', $ok_row ?: []) && $ok_row['error_message'] === null);

$pdo->exec("DELETE FROM notification_log");
foreach (['smtp_host', 'smtp_user', 'smtp_pass'] as $smtp_key) {
    $set_setting($smtp_key, '');
}
$set_setting('smtp_port', '587');

// Retence protokolu: 180 dnů. Hranice se testuje z obou stran, protože chyba
// o den se pozná až tím, že důkaz o odeslání zmizel dřív, než na něj došlo.
$pdo->exec("DELETE FROM notification_log");
foreach ([
    'cerstvy' => 'DATE_SUB(NOW(), INTERVAL 1 HOUR)',
    'tesne_uvnitr' => 'DATE_ADD(DATE_SUB(NOW(), INTERVAL 180 DAY), INTERVAL 1 MINUTE)',
    'tesne_venku' => 'DATE_SUB(DATE_SUB(NOW(), INTERVAL 180 DAY), INTERVAL 1 MINUTE)',
    'davny' => 'DATE_SUB(NOW(), INTERVAL 400 DAY)',
] as $ret_key => $ret_when) {
    $pdo->exec("INSERT INTO notification_log (monitor_id, status, channel, recipient, ok, kind, subject, created_at)
                VALUES (NULL, '', 'email', '{$ret_key}@example.invalid', 1, 'digest', 'Retence', {$ret_when})");
}
$ret_result = bk_prune_notification_log($pdo);
check('retence smaže jen řádky za hranicí 180 dnů', $ret_result['deleted'], 2);
$ret_left = $pdo->query("SELECT recipient FROM notification_log ORDER BY recipient")->fetchAll(PDO::FETCH_COLUMN);
check('a nechá ty uvnitř, včetně řádku minutu před hranicí', $ret_left, ['cerstvy@example.invalid', 'tesne_uvnitr@example.invalid']);
// Kratší retence je volba volajícího, ne přepsaná konstanta - test si ji smí
// zavolat, aniž by čekal půl roku.
check('kratší retence se řídí parametrem', bk_prune_notification_log($pdo, 1)['deleted'], 1);
check_true('a nechá to, co je mladší než den', (int)$pdo->query("SELECT COUNT(*) FROM notification_log")->fetchColumn() === 1);
$pdo->exec("DELETE FROM notification_log");

// A visitor's address leaves the log after 30 days, subscribed or not, and
// the row stays for the rest of the 180. 'x@e.cz' with a full column: its
// mask is a character longer than the address, and a strict database refuses
// a value that no longer fits.
$pdo->exec("DELETE FROM public_subscribers");
$pdo->exec("INSERT INTO public_subscribers (email, lang, confirmed_at, unsubscribe_token)
    VALUES ('stary@example.invalid', 'cs', NOW(), 'mask-1'), ('x@e.cz', 'cs', NOW(), 'mask-2'), ('novy@example.invalid', 'cs', NOW(), 'mask-3')");
$sub_mask_long = str_pad('550 x@e.cz ', 255, '.');
foreach ([
    ['subscriber_broadcast', 'stary@example.invalid', '550 stary@example.invalid', 'DATE_SUB(DATE_SUB(NOW(), INTERVAL 30 DAY), INTERVAL 1 MINUTE)'],
    ['subscriber_confirm', 'x@e.cz', $sub_mask_long, 'DATE_SUB(NOW(), INTERVAL 90 DAY)'],
    ['subscriber_broadcast', 'novy@example.invalid', null, 'DATE_ADD(DATE_SUB(NOW(), INTERVAL 30 DAY), INTERVAL 1 MINUTE)'],
    ['alert', 'spravce@example.invalid', null, 'DATE_SUB(NOW(), INTERVAL 90 DAY)'],
] as [$sm_kind, $sm_to, $sm_error, $sm_when]) {
    $pdo->prepare("INSERT INTO notification_log (status, channel, recipient, ok, error_message, kind, created_at)
                   VALUES ('', 'email', ?, 0, ?, ?, {$sm_when})")->execute([$sm_to, $sm_error, $sm_kind]);
}
check('po 30 dnech se maskují jen adresy odběratelů', [bk_mask_subscriber_log($pdo),
    $pdo->query("SELECT recipient FROM notification_log ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)],
    [2, ['s…@example.invalid', 'x…@e.cz', 'novy@example.invalid', 'spravce@example.invalid']]);
check('a zmizí i z důvodu, který se do sloupce vejde',
    $pdo->query("SELECT error_message FROM notification_log WHERE error_message IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
    ['550 s…@example.invalid', mb_substr(str_replace('x@', 'x…@', $sub_mask_long), 0, 255)]);
check('druhý běh už nic nemění', bk_mask_subscriber_log($pdo), 0);
$pdo->exec("DELETE FROM notification_log");
$pdo->exec("DELETE FROM public_subscribers");

// The security log holds IPs and browsers, and the privacy page says 90 days.
foreach (['DATE_ADD(DATE_SUB(NOW(), INTERVAL 90 DAY), INTERVAL 1 MINUTE)', 'DATE_SUB(DATE_SUB(NOW(), INTERVAL 90 DAY), INTERVAL 1 MINUTE)'] as $al_when) {
    $pdo->exec("INSERT INTO audit_log (actor_username, action, ip_address, created_at) VALUES ('retence', 'test_retence', '192.0.2.1', {$al_when})");
}
check('bezpečnostní záznam zmizí po 90 dnech, mladší zůstane', [bk_prune_audit_log($pdo),
    (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'test_retence'")->fetchColumn()], [1, 1]);
$pdo->exec("DELETE FROM audit_log WHERE action = 'test_retence'");
// The confirmation mail names its limit in words, so it is held to the same number.
foreach (['cs' => ' dní', 'en' => ' days'] as $cl_lang => $cl_unit) {
    check_true("potvrzovací e-mail ({$cl_lang}) uvádí lhůtu, po které úklid přihlášení smaže",
        str_contains(bk_with_email_lang($cl_lang, fn (): string => t('pubsub_confirm_intro')), bk_personal_data_limits()['unconfirmed_days'] . $cl_unit));
}

// =======================================================================
// Who gets a session cookie, and with which flags (W1-H1).
//
// The deployed config.php starts the session on every request and without a
// cookie block of its own, and this suite's config.php is exactly such a bare
// one, which makes it the right witness. A visitor who is not signing in has
// nothing to keep in a session, so no public answer may set a cookie, and the
// answers that do start a session carry the flags db.php sets.
// =======================================================================
$ck_set = function (string $path, array $headers = [], ?string $post = null) use ($base): array {
    [, $head] = bk_raw_request($base . '/' . $path, $headers, $post);
    preg_match_all('/^set-cookie:\s*([^\r\n]*)/mi', $head, $m);
    return $m[1];
};
foreach (['api.php?action=session' => 'dotaz na přihlášení', 'api.php?action=public_status' => 'veřejný stav',
    'api.php?action=monitors' => 'seznam služeb', 'api.php?action=daily_uptime&days=2&lang=cs' => 'historie s češtinou',
    'api.php?action=badge' => 'odznak', 'rss.php' => 'RSS', 'index.php' => 'stará veřejná stránka',
    'admin.php' => 'stará administrace', 'health.php' => 'health'] as $ck_path => $ck_label) {
    check("{$ck_label}: návštěvník nedostane žádnou cookie", $ck_set($ck_path), []);
}
check('hlášení agenta: žádná cookie', $ck_set('agent_api.php', ['Content-Type: application/json'], '{}'), []);
$ck_en = $ck_set('api.php?action=daily_uptime&days=2&lang=en');
check_true('angličtina: jediná cookie si pamatuje jazyk', count($ck_en) === 1 && str_starts_with($ck_en[0], 'bk_lang=en;')
    && str_contains($ck_en[0], 'SameSite=Lax'));
check('stejný jazyk podruhé cookie nenastaví', $ck_set('api.php?action=daily_uptime&days=2&lang=en', ['Cookie: bk_lang=en']), []);
$ck_back = $ck_set('api.php?action=daily_uptime&days=2&lang=cs', ['Cookie: bk_lang=en']);
check_true('návrat k češtině uloženou volbu přepíše', count($ck_back) === 1 && str_starts_with($ck_back[0], 'bk_lang=cs;'));

// oauth_start is one of the actions that start a session (BK_STARTS_SESSION),
// and with an unknown provider it does nothing else.
$ck_start = $ck_set('api.php?action=oauth_start&provider=neznamy');
check_true('začátek přihlášení: cookie relace přijde', count($ck_start) === 1 && str_starts_with($ck_start[0], 'PHPSESSID='));
check_true('cookie relace má HttpOnly', (bool)preg_match('/;\s*HttpOnly/i', $ck_start[0] ?? ''));
check_true('cookie relace má SameSite=Lax', (bool)preg_match('/;\s*SameSite=Lax/i', $ck_start[0] ?? ''));
$ck_https = $ck_set('api.php?action=oauth_start&provider=neznamy', ['X-Forwarded-Proto: https']);
check_true('za HTTPS proxy má cookie relace i Secure', (bool)preg_match('/;\s*Secure/i', $ck_https[0] ?? ''));

// =======================================================================
// Availability in time, through the real tables (W1-B1).
//
// run_tests.php pins the arithmetic without a database. This is the path the
// numbers really take: the rows cron and the agents write, uptime_windows,
// the cron rollup into uptime_daily and the 30-day strip. A router reported
// every five minutes for twelve hours, cron wrote its one "not responding"
// row, and it has been silent for almost eight hours since. By rows that was
// 145 up of 146 (99.3 %). In time it is 12 h up of 20 h measured. A website
// with the same rows and no silence row (cron stopped) keeps 100 %: the gap
// says nothing about the site, so it is unmeasured, not an outage.
// =======================================================================
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at) VALUES
            (160, 'Router, který zmlkl', 'openwrt', 'router-b1', 'down', 'Síť', DATE_SUB(NOW(), INTERVAL 3 DAY)),
            (161, 'Web bez cronu', 'web', 'https://example.org', 'up', 'Weby', DATE_SUB(NOW(), INTERVAL 3 DAY))");
// One clock for every row: NOW() per insert let the 290 rows drift apart on
// a loaded host (43506-43532 s instead of 43500), and a flaky check is how a
// real failure gets ignored.
$b1_now = (string)$pdo->query('SELECT NOW()')->fetchColumn();
$b1_ins = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at)
                         VALUES (?, 'up', 20, DATE_SUB(?, INTERVAL ? MINUTE))");
for ($b1_min = 20 * 60; $b1_min >= 8 * 60; $b1_min -= 5) {
    $b1_ins->execute([160, $b1_now, $b1_min]);
    $b1_ins->execute([161, $b1_now, $b1_min]);
}
$pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at)
               VALUES (160, 'down', 'Agent routeru neodpovídá', DATE_SUB(?, INTERVAL 475 MINUTE))")
    ->execute([$b1_now]);
try {
    [$b1_code, $b1_uw] = api_get_auth($base, 'action=uptime_windows', $cookie_jar);
    check('uptime_windows vrací 200', $b1_code, 200);
    $b1_router = $b1_uw['windows']['160']['d1'] ?? null;
    $b1_web = $b1_uw['windows']['161']['d1'] ?? null;
    check_true('mlčící router: 24 h v čase kolem 60 %, ne 99,3 % z řádků (dostal ' . json_encode($b1_router) . ')', is_numeric($b1_router) && $b1_router > 55 && $b1_router < 62);
    check_true('web bez cronu: mezera není výpadek, 100 % z naměřeného (dostal ' . json_encode($b1_web) . ')', is_numeric($b1_web) && (float)$b1_web === 100.0);

    // The rollup cron runs every ten minutes, over the same rows.
    check_true('časový souhrn dnů se zapsal', bk_rollup_daily_uptime_time($pdo, 2) > 0);
    $b1_sum = fn (int $mid) => $pdo->query("SELECT COALESCE(SUM(secs_up), -1) AS up, COALESCE(SUM(secs_down), -1) AS down,
                                                  COALESCE(SUM(secs_silent), -1) AS silent
                                           FROM uptime_daily WHERE monitor_id = {$mid}")->fetch();
    $b1_r = $b1_sum(160);
    check('souhrn routeru: 12 h 5 min provozu', (int)$b1_r['up'], 43500);
    check('souhrn routeru: řádek „neodpovídá“ platí 2,5 intervalu', (int)$b1_r['down'], 750);
    check_true('souhrn routeru: mlčení je výpadek, ~7 h 42 min (dostal ' . $b1_r['silent'] . ' s)', abs((int)$b1_r['silent'] - 27750) < 300);
    $b1_w = $b1_sum(161);
    check('souhrn webu: bez cronu žádný výpadek ani mlčení', (int)$b1_w['down'] + (int)$b1_w['silent'], 0);

    // Today's strip day tells the silence apart from failed checks.
    [$b1_du_code, $b1_du] = api_get_auth($base, 'action=daily_uptime&days=2', $cookie_jar);
    check('daily_uptime vrací 200', $b1_du_code, 200);
    $b1_today = null;
    foreach ($b1_du['series']['160'] ?? [] as $b1_day) {
        if (($b1_day['date'] ?? '') === date('j.n.')) {
            $b1_today = $b1_day;
        }
    }
    check('dnešní den mlčícího routeru je výpadek', $b1_today['status'] ?? null, 'down');
    check_true('a popis říká, že agent mlčel (dostal ' . json_encode($b1_today['detail'] ?? null, JSON_UNESCAPED_UNICODE) . ')', str_contains((string)($b1_today['detail'] ?? ''), 'mlčel'));
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (160, 161)");
    $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id IN (160, 161)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (160, 161)");
}

// =======================================================================
// The public page shows a curated set (W1-G3, owner decision 5.3).
//
// It is indexed by search engines and listed every server and the home
// router by name. Servers, the router and agent services now stay off it
// unless the owner puts them on. Websites and game services stay.
// =======================================================================
$g3_ids = fn (?array $list): array => array_map(fn ($m) => (int)$m['id'], $list['monitors'] ?? []);
[, $g3_anon] = api_get($base, 'action=monitors&scope=public');
check_true('veřejný seznam ukáže web', in_array(1, $g3_ids($g3_anon), true));
check_false('veřejný seznam neukáže domácí router', in_array(2, $g3_ids($g3_anon), true));
check('ani žádný server, router či službu pod agentem',
    array_values(array_filter($g3_anon['monitors'] ?? [], fn ($m) => in_array($m['type'], ['vps', 'openwrt', 'agent_service'], true))), []);
[, $g3_admin_pub] = api_get_auth($base, 'action=monitors&scope=public', $cookie_jar);
check('přihlášený admin na veřejné stránce vidí totéž co návštěvník', $g3_ids($g3_admin_pub), $g3_ids($g3_anon));
[, $g3_admin] = api_get_auth($base, 'action=monitors', $cookie_jar);
$g3_row = fn (int $id): array => array_values(array_filter($g3_admin['monitors'] ?? [], fn ($m) => (int)$m['id'] === $id))[0] ?? [];
check('admin vidí u webu, že je veřejný', $g3_row(1)['isPublic'] ?? null, true);
check('a u routeru, že veřejný není', $g3_row(2)['isPublic'] ?? null, false);
check('řádky logu jsou u routeru zapnuté', $g3_row(2)['logLinesEnabled'] ?? null, true);
// CR-5: the app's list carries the certificate limit cron alerts at, so the
// dashboard's attention list uses the same rule. A non-default value proves it
// is read from the setting, and the public view does not get it.
$pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('ssl_alert_days', '21') ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
try {
    [, $cr5_admin] = api_get_auth($base, 'action=monitors', $cookie_jar);
    check('seznam monitorů nese mez upozornění na certifikát z nastavení', $cr5_admin['sslAlertDays'] ?? null, 21);
    [, $cr5_pub] = api_get($base, 'action=monitors&scope=public');
    check_false('veřejný seznam mez nenese', array_key_exists('sslAlertDays', $cr5_pub ?? []));
} finally {
    $pdo->exec("DELETE FROM settings WHERE key_name = 'ssl_alert_days'");
}

[, $g3_ps] = api_get($base, 'action=public_status');
check('veřejný souhrn počítá jen veřejnou sadu', $g3_ps['totalMonitors'] ?? null, count($g3_ids($g3_anon)));
check_false('router není mezi veřejnými uzly', in_array('Router bez metrik', array_column($g3_ps['nodes'] ?? [], 'name'), true));

// The switch: a new server is hidden, the owner can put it on and hand the
// choice back to the type's default. "false" as text is refused, not read as on.
$g3_payload = ['name' => 'G3 veřejný server', 'type' => 'vps', 'target' => '', 'category' => 'Test'];
[$g3_code, $g3_created] = api_post($base, 'action=save_monitor', $g3_payload, $cookie_jar);
$g3_id = (int)($g3_created['id'] ?? 0);
check('nový server se uloží', $g3_code, 200);
[, $g3_l1] = api_get($base, 'action=monitors&scope=public');
check_false('nový server na veřejné stránce není', in_array($g3_id, $g3_ids($g3_l1), true));
api_post($base, 'action=save_monitor', $g3_payload + ['id' => $g3_id, 'is_public' => true], $cookie_jar);
[, $g3_l2] = api_get($base, 'action=monitors&scope=public');
check_true('vlastník ho na stránku dá', in_array($g3_id, $g3_ids($g3_l2), true));
api_post($base, 'action=save_monitor', $g3_payload + ['id' => $g3_id], $cookie_jar);
[, $g3_l3] = api_get($base, 'action=monitors&scope=public');
check_true('uložení bez přepínače volbu nezmění', in_array($g3_id, $g3_ids($g3_l3), true));
api_post($base, 'action=save_monitor', $g3_payload + ['id' => $g3_id, 'is_public' => null], $cookie_jar);
[, $g3_l4] = api_get($base, 'action=monitors&scope=public');
check_false('null vrátí rozhodnutí typu (server zase skrytý)', in_array($g3_id, $g3_ids($g3_l4), true));
[$g3_bad_code, $g3_bad] = api_post($base, 'action=save_monitor', $g3_payload + ['id' => $g3_id, 'is_public' => 'false'], $cookie_jar);
check('"false" jako text se odmítne', [$g3_bad_code, $g3_bad['error'] ?? null, $g3_bad['invalidKeys'] ?? null], [400, 'invalid_switch', ['is_public']]);
// A change of the type is no choice about the public page. Nobody had made
// one, so the column was empty and the default of the NEW type took over.
$g3_change = function (string $from, string $to, array $more = []) use ($pdo, $base, $cookie_jar, $g3_id, $g3_ids): array {
    $pdo->prepare('UPDATE monitors SET type = ?, is_public = NULL WHERE id = ?')->execute([$from, $g3_id]);
    [$code] = api_post($base, 'action=save_monitor', ['id' => $g3_id, 'name' => 'G3 veřejný server', 'type' => $to, 'target' => 'example.com', 'port' => 443, 'category' => 'Test'] + $more, $cookie_jar);
    return [$code, in_array($g3_id, $g3_ids(api_get($base, 'action=monitors&scope=public')[1]), true),
        $pdo->query("SELECT is_public FROM monitors WHERE id = {$g3_id}")->fetchColumn()];
};
check('skrytý server se změnou typu nezveřejní', $g3_change('vps', 'port'), [200, false, 0]);
check('a veřejný port změnou typu nezmizí', $g3_change('port', 'vps'), [200, true, 1]);
check('co s typem přijde, platí', [$g3_change('port', 'vps', ['is_public' => false]), $g3_change('vps', 'port', ['is_public' => null])], [[200, false, 0], [200, true, null]]);
check('bez změny typu zůstává volba na typu', $g3_change('vps', 'vps'), [200, false, null]);
$pdo->prepare("DELETE FROM monitors WHERE id = ?")->execute([$g3_id]);

// Every other public read covers the same set.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at) VALUES (2, 'down', 'Agent routeru neodpovídá', NOW())");
$g3_log = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('Výpadek: Router bez metrik', 'major', 'investigating', 2)");
$g3_inc = (int)$pdo->lastInsertId();
try {
    [, $g3_ev] = api_get($base, 'action=events&monitor_id=2&limit=50');
    check('veřejné události skrytého routeru jsou prázdné', $g3_ev['events'] ?? null, []);
    [, $g3_ev_admin] = api_get_auth($base, 'action=events&monitor_id=2&limit=50', $cookie_jar);
    check_true('admin je vidí', count($g3_ev_admin['events'] ?? []) > 0);
    // The list was empty and beside it stood the last change of the state: a
    // visitor could read whether the home router runs, since when and how fast.
    $g3_was = $pdo->query('SELECT status, last_status_change FROM monitors WHERE id = 2')->fetch();
    $pdo->exec("UPDATE monitors m JOIN monitor_logs l ON l.id = {$g3_log} SET m.status = l.status, m.last_status_change = l.checked_at WHERE m.id = 2");
    [, $g3_sc] = api_get($base, 'action=events&monitor_id=2&limit=50');
    [, $g3_sc_public] = api_get_auth($base, 'action=events&monitor_id=2&limit=50&scope=public', $cookie_jar);
    [, $g3_sc_admin] = api_get_auth($base, 'action=events&monitor_id=2&limit=50', $cookie_jar);
    $pdo->prepare('UPDATE monitors SET status = ?, last_status_change = ? WHERE id = 2')->execute([$g3_was['status'], $g3_was['last_status_change']]);
    check('ani poslední změnu stavu skrytého routeru veřejný pohled neřekne, správci ano',
        [array_key_exists('statusChange', $g3_sc ?? []) ? $g3_sc['statusChange'] : 'chybí',
            array_key_exists('statusChange', $g3_sc_public ?? []) ? $g3_sc_public['statusChange'] : 'chybí', $g3_sc_admin['statusChange']['status'] ?? null],
        [null, null, 'down']);
    [, $g3_du] = api_get($base, 'action=daily_uptime&days=7&scope=public');
    check_false('veřejné denní pásy router nemají', isset($g3_du['series']['2']) || isset($g3_du['series'][2]));
    $g3_inc_mids = fn (?array $p): array => array_map(fn ($r) => (int)($r['monitor_id'] ?? $r['monitorId'] ?? 0), array_merge($p['incidents'] ?? [], $p['manualIncidents'] ?? []));
    [, $g3_inc_anon] = api_get($base, 'action=incidents&scope=public');
    check_false('veřejné incidenty skrytý router nejmenují', in_array(2, $g3_inc_mids($g3_inc_anon), true));
    [, $g3_inc_admin] = api_get_auth($base, 'action=incidents', $cookie_jar);
    check_true('admin incident routeru vidí', in_array(2, $g3_inc_mids($g3_inc_admin), true));
    [$g3_bdg] = api_get($base, 'action=badge&monitor_id=2');
    check('odznak skrytého routeru je pro návštěvníka 404', $g3_bdg, 404);
    [$g3_bdg_admin] = api_get_auth($base, 'action=badge&monitor_id=2', $cookie_jar);
    check('přihlášenému adminovi se ukáže', $g3_bdg_admin, 200);
    [$g3_wdg_code, $g3_wdg_head] = bk_raw_request($base . '/widget.php?id=2');
    [$g3_wdg_target] = api_get($base, 'action=badge&monitor_id=2&type=uptime');
    check('widget skrytého routeru vede na odznak, který je pro návštěvníka 404', [
        $g3_wdg_code, str_contains($g3_wdg_head, 'monitor_id=2&type=uptime'), $g3_wdg_target,
    ], [302, true, 404]);
    [, , $g3_rss] = bk_raw_request($base . '/rss.php');
    check_false('RSS skrytý router nejmenuje', str_contains($g3_rss, 'Router bez metrik'));
} finally {
    $pdo->prepare("DELETE FROM monitor_logs WHERE id = ?")->execute([$g3_log]);
    $pdo->prepare("DELETE FROM incidents WHERE id = ?")->execute([$g3_inc]);
}

// The game portal (BKPepe/bloodkings) reads action=portal_status: anyone may
// call it, so it covers the public set. It used to read api.php with no
// action, which took the first monitor whose type or name said TeamSpeak
// (hidden ones included), printed the last players of a server that was down
// and never filled Discord. Other game monitors are archived for the block,
// so "the first by id" is one of these.
$pg_others = array_map('intval', $pdo->query("SELECT id FROM monitors WHERE archived_at IS NULL
    AND type IN ('teamspeak', 'minecraft', 'discord')")->fetchAll(PDO::FETCH_COLUMN));
$pg_cron = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'last_cron_run'")->fetchColumn();
// A key the answer must carry, null included (?? would read null as missing).
$pg_val = fn (array $entry, string $key): mixed => array_key_exists($key, $entry) ? $entry[$key] : 'chybí';
$pg_set_cron = function (int $ago) use ($pdo): void {
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('last_cron_run', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")
        ->execute([date('Y-m-d H:i:s', time() - $ago)]);
};
try {
    if ($pg_others) {
        $pdo->exec('UPDATE monitors SET archived_at = NOW() WHERE id IN (' . implode(',', $pg_others) . ')');
    }
    $pg_set_cron(30);
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, is_public, last_checked, last_details) VALUES
        (971, 'Interní TeamSpeak', 'teamspeak', 'ts.example.com', 'up', 'Hry', 0, NOW(), '{\"clients_online\":3,\"clients_max\":32}'),
        (972, 'TeamSpeak stránka', 'web', 'https://ts.example.com', 'up', 'Hry', 1, NOW(), NULL),
        (973, 'Minecraft', 'minecraft', 'mc.example.com', 'down', 'Hry', 1, NOW(), '{\"players_online\":4,\"players_max\":20,\"version\":\"Paper 1.21\"}'),
        (974, 'Discord', 'discord', '123456', 'warning', 'Hry', 1, NOW(), '{\"presence_count\":7}')");
    [$pg_code, $pg, $pg_raw] = api_get($base, 'action=portal_status');
    check('portal_status vrací 200', $pg_code, 200);
    check_false('skrytý TeamSpeak nejmenuje', str_contains($pg_raw, 'Interní TeamSpeak'));
    check('web se jménem TeamSpeak není TeamSpeak, hra bez veřejného monitoru nemá stav',
        $pg['teamspeak'] ?? null,
        ['online' => false, 'status' => null, 'checkedAt' => null, 'name' => null, 'clients_online' => null, 'clients_max' => null]);
    check('Minecraft ve výpadku: offline a bez hráčů z doby před ním',
        [$pg['minecraft']['status'] ?? null, $pg['minecraft']['online'] ?? null, $pg_val($pg['minecraft'] ?? [], 'players_online'),
            $pg_val($pg['minecraft'] ?? [], 'players_max'), $pg_val($pg['minecraft'] ?? [], 'version')],
        ['down', false, null, null, null]);
    check_true('a nese čas kontroly', is_string($pg['minecraft']['checkedAt'] ?? null) && strtotime($pg['minecraft']['checkedAt']) !== false);
    check('Discord zhoršený, ale dosažitelný: online s počtem z monitoru, celkový počet nikdo neměří',
        [$pg['discord']['status'] ?? null, $pg['discord']['online'] ?? null, $pg['discord']['online_count'] ?? null, $pg_val($pg['discord'] ?? [], 'total_count')],
        ['warning', true, 7, null]);

    $pdo->exec("UPDATE monitors SET is_public = 1 WHERE id = 971");
    $pdo->exec("UPDATE monitors SET status = 'up', last_details = '{\"players_online\":0}' WHERE id = 973");
    [, $pg2] = api_get($base, 'action=portal_status');
    check('veřejný TeamSpeak ukáže jméno, stav i počet klientů',
        [$pg2['teamspeak']['name'] ?? null, $pg2['teamspeak']['status'] ?? null, $pg2['teamspeak']['online'] ?? null,
            $pg2['teamspeak']['clients_online'] ?? null, $pg2['teamspeak']['clients_max'] ?? null],
        ['Interní TeamSpeak', 'up', true, 3, 32]);
    check('nula hráčů je nula, nezměřené maximum a verze null (ne 20 a ne "")',
        [$pg_val($pg2['minecraft'] ?? [], 'players_online'), $pg_val($pg2['minecraft'] ?? [], 'players_max'), $pg_val($pg2['minecraft'] ?? [], 'version')],
        [0, null, null]);

    // An empty action answers the same, and says it is on its way out.
    [$pg_code, $pg_head, $pg_body] = bk_raw_request($base . '/api.php');
    check('prázdná akce dál odpovídá jako portal_status', [$pg_code, json_decode($pg_body, true)], [200, $pg2]);
    check_true('a hlásí Deprecation s odkazem na portal_status',
        (bool)preg_match('/^Deprecation: @\d+\r?$/mi', $pg_head) && str_contains($pg_head, 'action=portal_status'));
    [, $pg_head] = bk_raw_request($base . '/api.php?action=portal_status');
    check_false('portal_status sám Deprecation nenese', (bool)preg_match('/^Deprecation:/mi', $pg_head));

    // A stopped collector: nobody knows the state, so nothing is online.
    $pg_set_cron(7200);
    [, $pg3] = api_get($base, 'action=portal_status');
    check('bez běžícího sběru je každý stav unknown a nic online',
        [$pg3['teamspeak']['status'] ?? null, $pg3['teamspeak']['online'] ?? null, $pg_val($pg3['teamspeak'] ?? [], 'clients_online'),
            $pg3['discord']['status'] ?? null, $pg3['discord']['online'] ?? null],
        ['unknown', false, null, 'unknown', false]);
} finally {
    $pdo->exec("DELETE FROM monitors WHERE id IN (971, 972, 973, 974)");
    if ($pg_others) {
        $pdo->exec('UPDATE monitors SET archived_at = NULL WHERE id IN (' . implode(',', $pg_others) . ')');
    }
    if ($pg_cron === false) {
        $pdo->exec("DELETE FROM settings WHERE key_name = 'last_cron_run'");
    } else {
        $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'last_cron_run'")->execute([$pg_cron]);
    }
}

// A red strip day never says "100 %". A failed check answered 30 s later is
// 0.035 % of the day. Rounded half-up to one decimal it was 100.0, and the
// strip printed "1 z 1441 kontrol selhalo (100 % dostupnost)" on a red cell.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES
            (181, 'Den s krátkým výpadkem', 'web', 'https://example.net', 'up', 'Test'),
            (182, 'Čistý den', 'web', 'https://example.org', 'up', 'Test')");
$rd_from = strtotime('yesterday 00:00:00');
$rd_to = strtotime('today 00:00:00');
$rd_rows = [];
for ($t = $rd_from; $t < $rd_to; $t += 60) {
    $rd_rows[] = sprintf("(181, '%s', 100, '%s')", $t === $rd_from + 720 * 60 ? 'down' : 'up', date('Y-m-d H:i:s', $t));
    $rd_rows[] = sprintf("(182, 'up', 100, '%s')", date('Y-m-d H:i:s', $t));
}
$rd_rows[] = sprintf("(181, 'up', 100, '%s')", date('Y-m-d H:i:s', $rd_from + 720 * 60 + 30));
try {
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES " . implode(',', $rd_rows));
    // The day as the ten-minute rollup writes it (bk_rollup_daily_uptime_time),
    // limited to these two monitors so the rest of the suite keeps its rows.
    $rd_ins = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    foreach (bk_uptime_segments_for($pdo, $rd_from, $rd_to, [181, 182]) as $rd_mid => $rd_seg) {
        foreach (bk_uptime_by_day($rd_seg['segments'], $rd_seg['from'], $rd_seg['to']) as $rd_day => $rd_sum) {
            if ($rd_sum['measured'] > 0) {
                $rd_ins->execute([$rd_mid, $rd_day, $rd_sum['up'], $rd_sum['down'], $rd_sum['warning'], $rd_sum['silent'], $rd_sum['maintenance'], $rd_sum['unmeasured']]);
            }
        }
    }
    check('souhrn dne: výpadek trval 30 s', (int)$pdo->query("SELECT secs_down FROM uptime_daily WHERE monitor_id = 181 AND day = '" . date('Y-m-d', $rd_from) . "'")->fetchColumn(), 30);
    [$rd_code, $rd_du] = api_get_auth($base, 'action=daily_uptime&days=2', $cookie_jar);
    check('daily_uptime vrací 200', $rd_code, 200);
    $rd_day_of = function (int $mid) use ($rd_du, $rd_from): ?array {
        foreach ($rd_du['series'][(string)$mid] ?? [] as $day) {
            if (($day['date'] ?? '') === date('j.n.', $rd_from)) {
                return $day;
            }
        }
        return null;
    };
    $rd_bad = $rd_day_of(181);
    check('den s 30 s výpadku: červený a 99,9 %, ne 100 (dostal ' . json_encode($rd_bad, JSON_UNESCAPED_UNICODE) . ')',
        [$rd_bad['status'] ?? null, $rd_bad['uptimePct'] ?? null], ['down', 99.9]);
    check_false('a popisek netvrdí 100 % dostupnost', str_contains((string)($rd_bad['detail'] ?? ''), '(100 %'));
    $rd_ok = $rd_day_of(182);
    check('čistý den zůstane zelený a 100 %', [$rd_ok['status'] ?? null, $rd_ok['uptimePct'] ?? null], ['up', 100]);
} finally {
    $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id IN (181, 182)");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (181, 182)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (181, 182)");
}

// An old failure's outage ends at the first 'up' check that really follows it.
// The events list is the newest checks plus the newest failures of any age,
// and the pairing used to take the nearest newer 'up' in that list: for a
// 30-second blip three days ago that was the oldest recent check, so the
// public page showed a three-day outage that ended ten minutes ago.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES
            (183, 'Web s dávným výpadkem', 'web', 'https://example.com/a', 'up', 'Test'),
            (184, 'Web v otevřeném výpadku', 'web', 'https://example.com/b', 'down', 'Test')");
$op_now = time();
$op_blip = $op_now - 3 * 86400;
$op_long = $op_now - 2 * 86400;
$op_ins = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (?, ?, 100, ?)");
$op_at = fn (int $ts): string => date('Y-m-d H:i:s', $ts);
try {
    foreach ([[$op_blip, 'down'], [$op_blip + 30, 'up'], [$op_long, 'down'], [$op_long + 60, 'down'], [$op_long + 180, 'up']] as [$ts, $st]) {
        $op_ins->execute([183, $st, $op_at($ts)]);
    }
    for ($i = 20; $i >= 1; $i--) {
        $op_ins->execute([183, 'up', $op_at($op_now - $i * 60)]);
    }
    foreach ([[$op_now - 7200, 'up'], [$op_now - 3600, 'down'], [$op_now - 3540, 'down']] as [$ts, $st]) {
        $op_ins->execute([184, $st, $op_at($ts)]);
    }
    $op_by_time = function (array $events): array {
        $out = [];
        foreach ($events as $e) {
            if (($e['rawStatus'] ?? '') === 'down') {
                // array_key_exists, not ??: a missing key must not pass for null.
                $out[(string)$e['timeIso']] = [
                    array_key_exists('outageDurationSec', $e) ? $e['outageDurationSec'] : 'chybí',
                    array_key_exists('outageEnd', $e) ? $e['outageEnd'] : 'chybí',
                ];
            }
        }
        return $out;
    };
    [$op_code, $op_ev] = api_get($base, 'action=events&monitor_id=183&limit=10&scope=public');
    check('events veřejně vrací 200', $op_code, 200);
    $op_183 = $op_by_time($op_ev['events'] ?? []);
    check('výpadek před třemi dny trval 30 s a skončil tehdy, ne před deseti minutami',
        $op_183[date('c', $op_blip)] ?? null, [30, date('d.m.Y H:i:s', $op_blip + 30)]);
    check('dva selhané řádky za sebou končí stejnou OK kontrolou',
        [$op_183[date('c', $op_long)] ?? null, $op_183[date('c', $op_long + 60)] ?? null],
        [[180, date('d.m.Y H:i:s', $op_long + 180)], [120, date('d.m.Y H:i:s', $op_long + 180)]]);
    [, $op_open] = api_get($base, 'action=events&monitor_id=184&limit=10&scope=public');
    check('výpadek bez následné OK kontroly je otevřený: konec i délka null',
        array_values($op_by_time($op_open['events'] ?? [])), [[null, null], [null, null]]);
    // The log keeps the reason in Czech. The page asks for it in its own language.
    $pdo->exec("UPDATE monitor_logs SET error_message = 'Port 2222 je zavřený nebo nedostupný: Connection refused (111)'
        WHERE monitor_id = 184 AND status = 'down'");
    $pdo->prepare('UPDATE monitors SET last_status_change = ? WHERE id = 184')->execute([$op_at($op_now - 3600)]);
    $op_said = function (string $lang) use ($base): array {
        [, $answer] = api_get($base, "action=events&monitor_id=184&limit=10&scope=public&lang={$lang}");
        return [$answer['events'][0]['errorMsg'] ?? null, $answer['statusChange']['errorMsg'] ?? null];
    };
    check('důvod výpadku má veřejně jazyk dotazu, v seznamu i u poslední změny stavu', [$op_said('cs'), $op_said('en')],
        [array_fill(0, 2, 'Port je zavřený nebo nedostupný'), array_fill(0, 2, 'The port is closed or unreachable')]);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (183, 184)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (183, 184)");
}

// Several locations check in the same second, so "after the failure" is a
// later second or the same second written later (a higher id). A failure
// answered by another location within its own second ended then (0 s). An
// 'up' written before the failure in that second does not end it - the next
// one, a second later, does.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES
            (191, 'Web měřený z více míst', 'web', 'https://example.com/tie', 'up', 'Test')");
$ts_at = time() - 2 * 86400;
$ts_ins = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, checked_from) VALUES (191, ?, 100, ?, ?)");
try {
    foreach ([
        [$ts_at, 'down', 'Praha'], [$ts_at, 'up', 'Frankfurt'],
        [$ts_at + 600, 'up', 'Frankfurt'], [$ts_at + 600, 'down', 'Praha'], [$ts_at + 601, 'up', 'Praha'],
    ] as [$ts, $st, $loc]) {
        $ts_ins->execute([$st, $op_at($ts), $loc]);
    }
    for ($i = 10; $i >= 1; $i--) {
        $ts_ins->execute(['up', $op_at($op_now - $i * 60), 'Praha']);
    }
    [$ts_code, $ts_ev] = api_get($base, 'action=events&monitor_id=191&limit=10&scope=public');
    check('events se dvěma místy vrací 200', $ts_code, 200);
    $ts_191 = $op_by_time($ts_ev['events'] ?? []);
    check('výpadek, na který jiné místo odpovědělo OK v téže sekundě, skončil tehdy: 0 s',
        $ts_191[date('c', $ts_at)] ?? null, [0, date('d.m.Y H:i:s', $ts_at)]);
    check('OK zapsané v téže sekundě před výpadkem ho neukončí, konec je OK o sekundu později',
        $ts_191[date('c', $ts_at + 600)] ?? null, [1, date('d.m.Y H:i:s', $ts_at + 601)]);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 191");
    $pdo->exec("DELETE FROM monitors WHERE id = 191");
}

// The public headline "30 days" figure is the mean of the monitors' figures.
// One second of outage in 29 days is 99.999 for that monitor. With three
// perfect ones the mean is 99.99975, which rounded at three decimals printed
// 100 on the public page over a month with an outage in it.
$av_saved = $pdo->query("SELECT id, is_public FROM monitors")->fetchAll();
$av_ins = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured)
                         VALUES (?, ?, ?, ?, 0, 0, 0, 0)");
try {
    $pdo->exec("UPDATE monitors SET is_public = 0");
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, is_public, last_checked) VALUES
                (185, 'Měsíc s jednou sekundou výpadku', 'web', 'https://example.com/c', 'up', 'Test', 1, NOW()),
                (186, 'Čistý měsíc A', 'web', 'https://example.com/d', 'up', 'Test', 1, NOW()),
                (187, 'Čistý měsíc B', 'web', 'https://example.com/e', 'up', 'Test', 1, NOW()),
                (188, 'Čistý měsíc C', 'web', 'https://example.com/f', 'up', 'Test', 1, NOW())");
    for ($age = 1; $age <= 29; $age++) {
        $av_day = date('Y-m-d', strtotime("-{$age} day", strtotime('today')));
        $av_ins->execute([185, $av_day, $age === 10 ? 86399 : 86400, $age === 10 ? 1 : 0]);
        foreach ([186, 187, 188] as $av_mid) {
            $av_ins->execute([$av_mid, $av_day, 86400, 0]);
        }
    }
    [, $av_win] = api_get($base, 'action=uptime_windows&scope=public');
    check('monitor s 1 s výpadku za 29 dní: 99,999, ne 100', $av_win['windows']['185']['d30'] ?? null, 99.999);
    [, $av_ps] = api_get($base, 'action=public_status');
    check('souhrn 30 dní na veřejné stránce: 99,999, ne 100 (dostal ' . json_encode($av_ps['uptimePercent'] ?? null) . ')',
        $av_ps['uptimePercent'] ?? null, 99.999);
} finally {
    $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id IN (185, 186, 187, 188)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (185, 186, 187, 188)");
    $av_restore = $pdo->prepare("UPDATE monitors SET is_public = ? WHERE id = ?");
    foreach ($av_saved as $av_row) {
        $av_restore->execute([$av_row['is_public'], $av_row['id']]);
    }
}

// The rest of the places that print an availability. Five seconds of outage
// in 30 days is 99.9998 % and one failed check among 20 001 is 99.995 %. The
// badge, the SLA report's mean, the regions, the asset SLA and the e-mail
// digest rounded both to 100, as did the two legacy pages (old addresses since
// D1). Only these two monitors are active meanwhile, so the means and the
// digest contain nothing else.
$fs_saved = $pdo->query("SELECT id, archived_at FROM monitors")->fetchAll();
$pdo->exec("INSERT INTO assets (name) VALUES ('Stroj s pěti sekundami výpadku')");
$fs_asset = (int)$pdo->lastInsertId();
$fs_day = strtotime('-3 day', strtotime('today'));
$fs_clear_caches = function () use ($pdo): void {
    $pdo->exec("DELETE FROM settings WHERE key_name LIKE 'regions\\_cache\\_%'");
};
try {
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, category, is_public, last_checked, asset_id) VALUES
                   (189, 'Pět sekund výpadku', 'web', 'https://example.com/g', 'up', 'Test', 1, NOW(), ?),
                   (190, 'Čistý web', 'web', 'https://example.com/h', 'up', 'Test', 1, NOW(), ?)")
        ->execute([$fs_asset, $fs_asset]);
    $fs_ins = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured)
                             VALUES (?, ?, ?, ?, 0, 0, 0, 0)");
    for ($age = 1; $age <= 29; $age++) {
        $fs_d = date('Y-m-d', strtotime("-{$age} day", strtotime('today')));
        $fs_ins->execute([189, $fs_d, $age === 3 ? 86395 : 86400, $age === 3 ? 5 : 0]);
        $fs_ins->execute([190, $fs_d, 86400, 0]);
    }
    // The same day in the check log: one failed check among 20 001, all from one location.
    $fs_rows = [];
    for ($i = 0; $i < 20001; $i++) {
        $fs_rows[] = sprintf("(189, '%s', 100, '%s', 'Zkušební region')", $i === 10000 ? 'down' : 'up', date('Y-m-d H:i:s', $fs_day + 3600 + $i * 4));
        if (count($fs_rows) === 2000 || $i === 20000) {
            $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, checked_from) VALUES " . implode(',', $fs_rows));
            $fs_rows = [];
        }
    }
    // The monthly mail names the best and the worst location once there are two.
    $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, checked_from) VALUES (190, 'up', 100, ?, 'Druhý region')")
        ->execute([date('Y-m-d H:i:s', $fs_day + 3600)]);
    $fs_clear_caches();

    [, , $fs_badge] = api_get($base, 'action=badge&monitor_id=189&type=uptime');
    check_true('odznak dostupnosti: 99,99 %, ne 100,00 % (dostal ' . json_encode(preg_match('/[0-9,.]+ %/', $fs_badge, $fs_m) ? $fs_m[0] : $fs_badge) . ')',
        str_contains($fs_badge, '99,99 %') && !str_contains($fs_badge, '100,00 %'));

    [, $fs_sla] = api_get_auth($base, 'action=sla_report&days=30', $cookie_jar);
    check('SLA report: průměr 99,999, ne 100 (dostal ' . json_encode($fs_sla['overallUptime'] ?? null) . ')', $fs_sla['overallUptime'] ?? null, 99.999);

    [, $fs_reg] = api_get_auth($base, 'action=regions&days=7', $cookie_jar);
    $fs_region = array_values(array_filter($fs_reg['regions'] ?? [], fn ($r) => ($r['location'] ?? null) === 'Zkušební region'))[0] ?? [];
    check('místa měření: jedna selhaná kontrola z 20 001 je 99,99 %, ne 100', $fs_region['successRate'] ?? null, 99.99);

    $fs_weekly = bk_with_email_lang('cs', fn (): string => render_digest_html(bk_test_digest($pdo, 'weekly')));
    check('týdenní digest: monitor s výpadkem 99.99 %, ne 100 %',
        preg_match('/Pět sekund výpadku<\/td><td[^>]*>([^<]*)</u', $fs_weekly, $fs_m) ? $fs_m[1] : null, '99,99 %');
    check('týdenní digest: místo měření 99.99 %, ne 100 %',
        preg_match('/Zkušební region<\/td><td[^>]*>([^<]*)</u', $fs_weekly, $fs_m) ? $fs_m[1] : null, '99,99 %');
    $fs_monthly = bk_with_email_lang('cs', fn (): string => render_digest_html(bk_test_digest($pdo, 'monthly')));
    check_true('měsíční digest: den s výpadkem 99.99 %, ne 100 %',
        str_contains($fs_monthly, date('d.m.', $fs_day) . ' &middot; 99,99 %') && !str_contains($fs_monthly, date('d.m.', $fs_day) . ' &middot; 100 %'));
    check_true('měsíční digest: místo měření 99.99 %, ne 100 %',
        str_contains($fs_monthly, 'Zkušební region &middot; 99,99 %') && !str_contains($fs_monthly, 'Zkušební region &middot; 100 %'));
} finally {
    $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id IN (189, 190)");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN (189, 190)");
    $pdo->exec("DELETE FROM monitors WHERE id IN (189, 190)");
    $pdo->prepare("DELETE FROM assets WHERE id = ?")->execute([$fs_asset]);
    $fs_restore = $pdo->prepare("UPDATE monitors SET archived_at = ? WHERE id = ?");
    foreach ($fs_saved as $fs_row) {
        $fs_restore->execute([$fs_row['archived_at'], $fs_row['id']]);
    }
    $fs_clear_caches();
}

// R277: a warning is an answered check. Counted as a failure, ten checks with
// one slow answer read 90 % next to "0 selhání".
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES (9277, 'R277', 'web', 'https://example.com/r277', 'up', 'Test')");
    $sr_rows = [];
    for ($i = 1; $i <= 10; $i++) {
        $sr_rows[] = sprintf("(9277, '%s', 120, NOW() - INTERVAL %d MINUTE, 'R277 region')", $i === 5 ? 'warning' : 'up', $i);
    }
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, checked_from) VALUES " . implode(',', $sr_rows));
    $fs_clear_caches();
    [, $sr_reg] = api_get_auth($base, 'action=regions&days=7', $cookie_jar);
    $sr_region = array_values(array_filter($sr_reg['regions'] ?? [], fn ($r) => ($r['location'] ?? null) === 'R277 region'))[0] ?? [];
    check('místa měření: varování je zodpovězená kontrola, ne selhání', [(float)($sr_region['successRate'] ?? 0), $sr_region['downChecks'] ?? null], [100.0, 0]);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9277");
    $pdo->exec("DELETE FROM monitors WHERE id = 9277");
    $fs_clear_caches();
}

// R253: an agent's own report and a heartbeat's ping are no checks made from a
// place, and the public map listed "Agent" and "Heartbeat" as two.
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES (9253, 'R253', 'web', 'https://example.com/r253', 'up', 'Test')");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, checked_from) VALUES
        (9253, 'up', 80, NOW() - INTERVAL 3 MINUTE, 'R253 region'),
        (9253, 'up', NULL, NOW() - INTERVAL 2 MINUTE, 'Agent'),
        (9253, 'up', NULL, NOW() - INTERVAL 1 MINUTE, 'Heartbeat')");
    $fs_clear_caches();
    $r253_places = fn (?array $rg): array => array_column($rg['regions'] ?? [], 'location');
    [, $r253_admin] = api_get_auth($base, 'action=regions&days=7', $cookie_jar);
    [, $r253_public] = api_get($base, 'action=regions&days=7');
    check('místa měření: agent ani heartbeat nejsou místo, skutečné místo ano', [
        in_array('R253 region', $r253_places($r253_admin), true),
        array_values(array_intersect(['Agent', 'Heartbeat'], $r253_places($r253_admin))),
        array_values(array_intersect(['Agent', 'Heartbeat'], $r253_places($r253_public))),
    ], [true, [], []]);
    // A place that stopped measuring stands in the public list for a month.
    $r253_row = array_values(array_filter($r253_public['regions'] ?? [], fn (array $r): bool => $r['location'] === 'R253 region'))[0] ?? [];
    $r253_at = (string)$pdo->query("SELECT MAX(checked_at) FROM monitor_logs WHERE monitor_id = 9253 AND checked_from = 'R253 region'")->fetchColumn();
    check('veřejné místo říká, kdy se z něj naposledy měřilo, i s pásmem', [array_keys($r253_row), $r253_row['lastSeenIso'] ?? null],
        [['location', 'country', 'successRate', 'lastSeenIso'], date('c', (int)strtotime($r253_at))]);
    // The digest's table of places reads the same rows.
    $r253_digest = array_column(bk_test_digest($pdo, 'weekly')['regions'], 'name');
    check('souhrn e-mailem: agent ani heartbeat mezi místy měření nejsou',
        [in_array('R253 region', $r253_digest, true), array_values(array_intersect(['Agent', 'Heartbeat'], $r253_digest))], [true, []]);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9253");
    $pdo->exec("DELETE FROM monitors WHERE id = 9253");
    $fs_clear_caches();
}

// A remote place measures its own distance. One check in six came from the
// Cloudflare Worker, so every chart and average of the response was a mix that
// changed whenever the Worker ran elsewhere or stopped. They count the checks
// from the hosting now, and action=regions has the places side by side.
$tp_saved = $pdo->query("SELECT id, archived_at FROM monitors")->fetchAll();
try {
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, is_public, last_checked, created_at) VALUES
                (9302, 'Dvě místa', 'web', 'https://example.com/tp', 'up', 'Test', 1, NOW(), NOW() - INTERVAL 40 DAY),
                (9303, 'Jiný web', 'web', 'https://example.com/tq', 'up', 'Test', 1, NOW(), NOW() - INTERVAL 40 DAY)");
    $tp_log = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_from, source, checked_at) VALUES (?, ?, ?, ?, ?, NOW() - INTERVAL ? MINUTE)");
    // 50 ms from the hosting and 40 ms the day before, both times 300 ms from
    // the other place, whose failed check waited eight seconds.
    foreach ([[5, 50], [15, 50], [25, 50], [1500, 40], [1510, 40], [1520, 40]] as [$tp_min, $tp_ms]) {
        $tp_log->execute([9302, 'up', $tp_ms, 'Praha, CZ', 'cron', $tp_min]);
    }
    foreach ([[10, 'up', 300], [20, 'down', 8000], [1505, 'up', 300]] as [$tp_min, $tp_status, $tp_ms]) {
        $tp_log->execute([9302, $tp_status, $tp_ms, 'Tokio, JP', 'probe', $tp_min]);
    }
    $tp_log->execute([9303, 'up', 50, 'Brno, CZ', 'cron', 5]);
    $fs_clear_caches();
    $tp_get = fn (string $query): array => (array)api_get_auth($base, $query, $cookie_jar)[1];
    $tp_values = fn (array $points): array => array_map(fn (array $p): int => (int)$p[1], $points);
    $tp_distinct = function (array $values): array {
        $values = array_values(array_unique(array_filter($values, fn ($v): bool => $v !== null)));
        sort($values);
        return $values;
    };
    $tp_batch = $tp_get('action=metric_series_batch&monitor_id=9302&period=24h')['series']['response_time'] ?? [];
    $tp_heat = $tp_get('action=metric_heatmap&monitor_id=9302&metric=response_time&days=3')['days'] ?? [];
    $tp_days = fn (): array => $tp_distinct(array_column($tp_get('action=daily_uptime&days=3')['series'][9302] ?? [], 'avgMs'));
    $tp_sla = array_column($tp_get('action=sla_report&days=30')['monitors'] ?? [], null, 'id')[9302] ?? [];
    check('odezva se počítá jen z hostingu: graf, dávka grafů, předchozí období, mřížka hodin, dny, percentily, veřejný průměr', [
        $tp_values($tp_get('action=metric_series&monitor_id=9302&metric=response_time&period=24h')['points'] ?? []),
        $tp_values($tp_batch['points'] ?? []), (float)($tp_batch['previousAvg'] ?? 0),
        [$tp_distinct(array_merge(...array_column($tp_heat, 'hours'))), array_sum(array_merge(...array_column($tp_heat, 'samples')))],
        $tp_days(), [$tp_sla['p50Ms'] ?? null, $tp_sla['p99Ms'] ?? null],
        api_get($base, 'action=public_status')[1]['avgLatencyMs'] ?? null,
    ], [[50, 50, 50], [50, 50, 50], 40.0, [[40, 50], 6], [40, 50], [40, 50], 50]);

    bk_rollup_daily_uptime($pdo, 3);
    check('a stejně i uložené denní souhrny, které kontroly odjinud dál počítají do dostupnosti', [
        array_map('floatval', $pdo->query("SELECT DISTINCT avg_response_ms FROM uptime_daily WHERE monitor_id = 9302 ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN)),
        array_map('intval', $pdo->query("SELECT SUM(checks_total), SUM(checks_down) FROM uptime_daily WHERE monitor_id = 9302")->fetch(PDO::FETCH_NUM)),
        $tp_days(),
    ], [[40.0, 50.0], [9, 1], [40, 50]]);
    $tp_row = fn (): array => $pdo->query('SELECT * FROM monitors WHERE id = 9302')->fetch();
    check('zdraví nedostane srážku za vzdálenost jiného místa', array_column(array_filter(
        bk_health_for_monitors($pdo, [$tp_row()], false)[9302]['deductions'] ?? [], fn (array $d): bool => $d['kind'] === 'latency_high'), 'kind'), []);

    $tp_places = fn (string $jar, string $of = '&monitor_id=9302'): array => array_map(
        fn (array $r): array => [$r['location'], $r['avgResponseMs'] === null ? null : (int)$r['avgResponseMs'], $r['checks'], $r['downChecks']],
        api_get_auth($base, "action=regions&days=7{$of}", $jar)[1]['regions'] ?? []);
    check('místa jednoho monitoru mají každé svou odezvu, čekání neúspěšné kontroly odezva není', $tp_places($cookie_jar),
        [['Praha, CZ', 45, 6, 0], ['Tokio, JP', 300, 3, 1]]);
    check('a do společného přehledu míst se neuloží', array_column($tp_places($cookie_jar, ''), 0), ['Praha, CZ', 'Tokio, JP', 'Brno, CZ']);
    check('odpověď řekne, o kterém monitoru je', [$tp_get('action=regions&days=7&monitor_id=9302')['monitorId'] ?? null, array_key_exists('monitorId', $tp_get('action=regions&days=7'))], [9302, false]);
    $pdo->exec("INSERT INTO users (username, password_hash, email, role) VALUES ('tp_cizi', 'x', 'tp@example.test', 'user')");
    [$tp_other] = $rs_session(null, (int)$pdo->lastInsertId(), 'tp_cizi', [], 'user');
    check('místa cizího monitoru nedostane nikdo, ani na veřejný dotaz', [
        api_get($base, 'action=regions&days=7&monitor_id=9302')[0], api_get($base, 'action=regions&days=7&monitor_id=9302&scope=public')[0],
        api_get_auth($base, 'action=regions&days=7&monitor_id=9302', $tp_other)[0], api_get_auth($base, 'action=regions&days=7&monitor_id=9302', $cookie_jar)[0],
    ], [401, 401, 404, 200]);
    $pdo->exec('UPDATE monitors SET archived_at = NOW() WHERE id = 9302');
    check('místa archivovaného monitoru zůstanou čitelná', count($tp_places($cookie_jar)), 2);
    $pdo->exec('UPDATE monitors SET archived_at = NULL WHERE id = 9302');

    // The trend and the unusual value: 50 ms for a month, and in its last days
    // another place joined. Nothing changed.
    $pdo->exec('DELETE FROM monitor_logs WHERE monitor_id = 9302');
    $pdo->exec('DELETE FROM uptime_daily WHERE monitor_id = 9302');
    foreach (range(2, 28) as $tp_day) {
        $tp_log->execute([9302, 'up', 50, 'Praha, CZ', 'cron', $tp_day * 1440]);
        if ($tp_day <= 6) {
            $tp_log->execute([9302, 'up', 300, 'Tokio, JP', 'probe', $tp_day * 1440 + 5]);
        }
    }
    $tp_says = fn (array $insights): array => array_values(preg_grep('/atence/u', array_column($insights, 'text')));
    check('místo, které přibylo, není zhoršení odezvy', $tp_says(bk_get_forecast_insights($pdo, $tp_row())), []);
    $tp_log->execute([9302, 'up', 90, 'Praha, CZ', 'cron', 0]);
    check('a neobvyklou hodnotu neschová', $tp_says(bk_get_anomaly_insights($pdo, $tp_row())), ['Neobvyklá latence: 90 ms.']);
    $tp_trend = function (float $older, float $newer) use ($pdo, $tp_says, $tp_row): array {
        $pdo->exec('REPLACE INTO uptime_daily (monitor_id, day, avg_response_ms) VALUES '
            . implode(', ', array_map(fn (int $i): string => "(9302, CURDATE() - INTERVAL {$i} DAY, " . ($i > 6 ? $older : $newer) . ')', range(0, 13))));
        return $tp_says(bk_get_forecast_insights($pdo, $tp_row()));
    };
    check('rozdíl pod 5 ms není trend, i když je to třetina', [$tp_trend(2, 2.7), $tp_trend(20, 24.9), $tp_trend(20, 25)],
        [[], [], ['Latence se za posledních 14 dní zvýšila přibližně o 25 %.']]);
} finally {
    $pdo->exec('DELETE FROM uptime_daily WHERE monitor_id IN (9302, 9303)');
    $pdo->exec('DELETE FROM monitor_logs WHERE monitor_id IN (9302, 9303)');
    $pdo->exec('DELETE FROM monitors WHERE id IN (9302, 9303)');
    $pdo->exec("DELETE FROM users WHERE username = 'tp_cizi'");
    $tp_restore = $pdo->prepare('UPDATE monitors SET archived_at = ? WHERE id = ?');
    foreach ($tp_saved as $tp_old) {
        $tp_restore->execute([$tp_old['archived_at'], $tp_old['id']]);
    }
    $fs_clear_caches();
}

// A failed check another location answered OK within the same second has no
// outage second of its own: the day's rollup says 0 s of down and the 30-day
// figure is exactly 100. The strip marks that day red, so the digest row must
// not read 100 either.
$zs_saved = $pdo->query("SELECT id, archived_at FROM monitors")->fetchAll();
try {
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, is_public, last_checked) VALUES
                (192, 'Selhání v téže sekundě', 'web', 'https://example.com/zs', 'up', 'Test', 1, NOW())");
    $zs_ins = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, checks_up, checks_down, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured)
                             VALUES (192, ?, ?, ?, 86400, 0, 0, 0, 0, 0)");
    for ($age = 1; $age <= 29; $age++) {
        $zs_ins->execute([date('Y-m-d', strtotime("-{$age} day", strtotime('today'))), $age === 3 ? 3 : 1, $age === 3 ? 1 : 0]);
    }
    $zs_log = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at, checked_from) VALUES (192, ?, 100, ?, ?)");
    foreach ([[3600, 'up', 'Praha'], [3660, 'down', 'Praha'], [3660, 'up', 'Frankfurt'], [3720, 'up', 'Praha']] as [$zs_off, $zs_st, $zs_loc]) {
        $zs_log->execute([$zs_st, date('Y-m-d H:i:s', $fs_day + $zs_off), $zs_loc]);
    }
    $fs_clear_caches();

    $zs_weekly = bk_with_email_lang('cs', fn (): string => render_digest_html(bk_test_digest($pdo, 'weekly')));
    check('týdenní digest: selhání bez vlastní sekundy výpadku 99.99 %, ne 100 %',
        preg_match('/Selhání v téže sekundě<\/td><td[^>]*>([^<]*)</u', $zs_weekly, $zs_m) ? $zs_m[1] : null, '99,99 %');
} finally {
    $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id = 192");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 192");
    $pdo->exec("DELETE FROM monitors WHERE id = 192");
    $zs_restore = $pdo->prepare("UPDATE monitors SET archived_at = ? WHERE id = ?");
    foreach ($zs_saved as $zs_row) {
        $zs_restore->execute([$zs_row['archived_at'], $zs_row['id']]);
    }
    $fs_clear_caches();
}

// =======================================================================
// One overall verdict for public_status and the fleet badge (W1-B4).
//
// Both said "healthy" / "vše online" unless something was down: a degraded
// monitor, an unknown one and a stopped collector read as all-clear, and
// lastUpdated fell back to "now" when nothing had been measured.
// =======================================================================
$b4_saved = $pdo->query("SELECT id, status, last_checked, maintenance FROM monitors")->fetchAll();
$b4_cron = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'last_cron_run'")->fetchColumn();
$b4_set_cron = function (int $ago) use ($pdo): void {
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('last_cron_run', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")
        ->execute([date('Y-m-d H:i:s', time() - $ago)]);
};
$b4_badge = function () use ($base): string {
    [, , $svg] = api_get($base, 'action=badge');
    return $svg;
};
try {
    $pdo->exec("UPDATE monitors SET status = 'up', maintenance = 0, last_checked = NOW()");
    $b4_set_cron(60);
    [, $b4_ok] = api_get($base, 'action=public_status');
    check('vše běží a sběr je čerstvý: healthy', $b4_ok['status'] ?? null, 'healthy');
    check_true('odznak flotily: vše online', str_contains($b4_badge(), 'vše online'));
    check_true('lastUpdated je skutečná poslední kontrola', is_string($b4_ok['lastUpdated'] ?? null));
    // R3: /app/public judges the list action=monitors gives it, a ?page=
    // selection included - the list has to say whether cron is running.
    [, $b4_list_ok] = api_get($base, 'action=monitors&scope=public');
    check('veřejný seznam při čerstvém sběru: collectionFresh true', $b4_list_ok['collectionFresh'] ?? 'chybí', true);

    $pdo->exec("UPDATE monitors SET status = 'warning' WHERE id = 1");
    [, $b4_warn] = api_get($base, 'action=public_status');
    check('jeden zhoršený monitor: degraded', $b4_warn['status'] ?? null, 'degraded');
    check('a souhrn ho počítá', $b4_warn['warningMonitors'] ?? null, 1);
    $b4_warn_svg = $b4_badge();
    check_false('odznak flotily s varováním netvrdí „vše online“', str_contains($b4_warn_svg, 'vše online'));
    check_true('ale „zhoršeno“', str_contains($b4_warn_svg, 'zhoršeno'));

    // Work planned for tomorrow is no maintenance today: an outage before it
    // read "údržba" in the headline, on the badges and in the list of servers.
    $b4_was = $pdo->query('SELECT maintenance_start, maintenance_end FROM monitors WHERE id = 1')->fetch();
    $b4_window = function (string $status, int $from) use ($pdo, $base): array {
        $pdo->prepare('UPDATE monitors SET status = ?, maintenance = 1, maintenance_start = ?, maintenance_end = ? WHERE id = 1')
            ->execute([$status, date('Y-m-d H:i:s', time() + $from), date('Y-m-d H:i:s', time() + $from + 86400)]);
        [, $answer] = api_get($base, 'action=public_status');
        [, , $one] = api_get($base, 'action=badge&monitor_id=1');
        [, , $all] = api_get($base, 'action=badge');
        $word = fn (string $svg): ?string => preg_match_all('~<text[^>]*>([^<]*)</text>~', $svg, $m) ? end($m[1]) : null;
        return [$answer['status'] ?? null, $answer['downMonitors'] ?? null, $answer['maintenanceMonitors'] ?? null, $word($one), $word($all)];
    };
    check('výpadek před naplánovanou údržbou je výpadek, v souhrnu i na odznacích', $b4_window('down', 86400), ['down', 1, 0, 'výpadek', 'výpadek (1)']);
    check('běžící služba před ní běží', $b4_window('up', 86400), ['healthy', 0, 0, 'online', 'vše online']);
    check('jakmile začne, je to údržba', $b4_window('down', -60), ['maintenance', 0, 1, 'údržba', 'údržba']);
    $pdo->prepare('UPDATE monitors SET maintenance = 0, maintenance_start = ?, maintenance_end = ? WHERE id = 1')
        ->execute([$b4_was['maintenance_start'], $b4_was['maintenance_end']]);

    $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 1");
    $b4_set_cron(7200);
    [, $b4_stale] = api_get($base, 'action=public_status');
    check('zastavený sběr: unknown, ne healthy', $b4_stale['status'] ?? null, 'unknown');
    [, $b4_list_stale] = api_get($base, 'action=monitors&scope=public');
    check('veřejný seznam při zastaveném sběru: collectionFresh false', $b4_list_stale['collectionFresh'] ?? 'chybí', false);
    check_true('odznak flotily: neznámý', str_contains($b4_badge(), 'neznámý'));

    $b4_set_cron(60);
    $pdo->exec("UPDATE monitors SET status = 'maintenance' WHERE id = 1");
    [, $b4_maint] = api_get($base, 'action=public_status');
    check('údržba: maintenance', $b4_maint['status'] ?? null, 'maintenance');

    $pdo->exec("UPDATE monitors SET status = 'unknown', last_checked = NULL");
    [, $b4_none] = api_get($base, 'action=public_status');
    check('nic nezměřeno: lastUpdated null, ne „teď“', array_key_exists('lastUpdated', $b4_none ?? []) ? $b4_none['lastUpdated'] : 'chybí', null);
    check('a verdikt unknown', $b4_none['status'] ?? null, 'unknown');

    // Nodes: unknown and maintenance keep their own words (were "offline").
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, is_public, last_checked) VALUES (171, 'B4 uzel', 'vps', '', 'maintenance', 'Test', 1, NOW())");
    [, $b4_nodes] = api_get($base, 'action=public_status');
    $b4_node = array_values(array_filter($b4_nodes['nodes'] ?? [], fn ($n) => $n['name'] === 'B4 uzel'))[0] ?? [];
    check('uzel v údržbě je maintenance, ne offline', $b4_node['status'] ?? null, 'maintenance');
    $pdo->prepare("UPDATE monitors SET status = 'up', maintenance = 1, maintenance_start = ? WHERE id = 171")->execute([date('Y-m-d H:i:s', time() + 86400)]);
    [, $b4_nodes] = api_get($base, 'action=public_status');
    check('uzel s údržbou naplánovanou na zítra je dnes online', array_column($b4_nodes['nodes'] ?? [], 'status', 'name')['B4 uzel'] ?? null, 'online');
    check_false('web mezi uzly není (dřív tam byl kvůli last_details)', in_array('Testovací web', array_column($b4_nodes['nodes'] ?? [], 'name'), true));
} finally {
    $pdo->exec("DELETE FROM monitors WHERE id = 171");
    $b4_restore = $pdo->prepare("UPDATE monitors SET status = ?, last_checked = ?, maintenance = ? WHERE id = ?");
    foreach ($b4_saved as $b4_row) {
        $b4_restore->execute([$b4_row['status'], $b4_row['last_checked'], $b4_row['maintenance'], $b4_row['id']]);
    }
    if ($b4_cron === false) {
        $pdo->exec("DELETE FROM settings WHERE key_name = 'last_cron_run'");
    } else {
        $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'last_cron_run'")->execute([$b4_cron]);
    }
}

// =======================================================================
// Windows longer than 30 days read the daily rollup (W1-B2).
//
// The raw logs are kept for 30 days: "Rok" counted a month of rows under a
// one-year label, and response_time at 1y drew the last 24 hours. A monitor
// with 21 rolled-up days 40-60 days ago and a few checks today.
// =======================================================================
$b2_day = fn (int $ago): string => date('Y-m-d', strtotime('-' . $ago . ' day', strtotime('today')));
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at) VALUES (170, 'B2 dlouhé okno', 'web', 'https://example.org', 'up', 'Test', DATE_SUB(NOW(), INTERVAL 70 DAY))");
$b2_ins = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up, checks_down, checks_warning, avg_response_ms,
    secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured) VALUES (170, ?, 288, 276, 12, 0, ?, 82800, 3600, 0, 0, 0, 0)");
for ($b2_ago = 40; $b2_ago <= 60; $b2_ago++) {
    $b2_ins->execute([$b2_day($b2_ago), 100 + $b2_ago]);
}
// Today's checks stay on today: at 00:05 "ten minutes ago" is yesterday, a
// day with no rollup row, and the year's count below lost a check.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES
    (170, 'up', 90, GREATEST(DATE_SUB(NOW(), INTERVAL 10 MINUTE), TIMESTAMP(CURDATE()))),
    (170, 'up', 95, GREATEST(DATE_SUB(NOW(), INTERVAL 5 MINUTE), TIMESTAMP(CURDATE()))), (170, 'up', 99, NOW())");
try {
    [, $b2_uw] = api_get_auth($base, 'action=uptime_windows', $cookie_jar);
    $b2_row = $b2_uw['windows']['170'] ?? ($b2_uw['windows'][170] ?? []);
    check('30 dní: jen dnešek, 100 %', $b2_row['d30'] ?? null, 100);
    check_true('90 dní čte denní souhrny a liší se od 30 dní (dostal ' . json_encode($b2_row['d90'] ?? null) . ')', is_numeric($b2_row['d90'] ?? null) && $b2_row['d90'] < 99 && $b2_row['d90'] > 90);
    check('okno 90 dní řekne, od kdy má data', $b2_row['since'] ?? null, $b2_day(60));
    check('a kde okno začíná', $b2_uw['windowStart'] ?? null, ['d7' => $b2_day(6), 'd30' => $b2_day(29), 'd90' => $b2_day(89)]);

    [, $b2_year] = api_get_auth($base, 'action=sla_report&days=365', $cookie_jar);
    $b2_sla = array_values(array_filter($b2_year['monitors'] ?? [], fn ($m) => (int)$m['id'] === 170))[0] ?? [];
    check('rok: okno začíná před 364 dny', $b2_year['windowStart'] ?? null, $b2_day(364));
    check('rok: řádek řekne, od kdy má data', $b2_sla['since'] ?? null, $b2_day(60));
    check_true('rok: souhrn nezačíná později než nejstarší řádek', is_string($b2_year['since'] ?? null) && $b2_year['since'] <= $b2_day(60));
    check('rok: počet kontrol je z denních souhrnů, ne z měsíce logů', $b2_sla['totalChecks'] ?? null, 21 * 288 + 3);
    check('rok: výpadky kontrol taky', $b2_sla['downChecks'] ?? null, 21 * 12);
    check('percentily odezvy řeknou, že pokrývají 30 dní', $b2_year['percentileDays'] ?? null, 30);
    [, $b2_month] = api_get_auth($base, 'action=sla_report&days=30', $cookie_jar);
    $b2_sla30 = array_values(array_filter($b2_month['monitors'] ?? [], fn ($m) => (int)$m['id'] === 170))[0] ?? [];
    check('30 dní: kontroly z logů jako dřív', $b2_sla30['totalChecks'] ?? null, 3);

    [, $b2_rt] = api_get_auth($base, 'action=metric_series&monitor_id=170&metric=response_time&period=1y', $cookie_jar);
    check('odezva za rok: denní rozlišení', $b2_rt['resolution'] ?? null, 'daily');
    check('odezva za rok: 21 denních bodů, ne posledních 24 h', count($b2_rt['points'] ?? []), 21);
    $b2_first = $b2_rt['points'][0] ?? [null, null];
    check('první bod je nejstarší den se souhrnem', [$b2_first[0], (float)$b2_first[1]], [strtotime($b2_day(60) . ' 00:00:00'), 160.0]);
    $b2_band = $b2_rt['dailyRange'][0] ?? [];
    check('souhrn odezvy nemá min/max, pás se nevymýšlí',
        [array_key_exists('min', $b2_band) ? $b2_band['min'] : 'chybí', array_key_exists('max', $b2_band) ? $b2_band['max'] : 'chybí'], [null, null]);
    [, $b2_rt90] = api_get_auth($base, 'action=metric_series&monitor_id=170&metric=response_time&period=90d', $cookie_jar);
    check('odezva za 90 dní: stejné dny', count($b2_rt90['points'] ?? []), 21);
    [, $b2_prev] = api_get_auth($base, 'action=metric_series&monitor_id=170&metric=response_time&period=90d&previous=1', $cookie_jar);
    check('předchozí okno 90 dní je o periodu zpět (prázdné)', $b2_prev['points'] ?? null, []);
    [$b2_batch_code, $b2_batch] = api_get_auth($base, 'action=metric_series_batch&monitor_id=170&period=1y', $cookie_jar);
    check('dávka grafů rok odmítne místo 24 h', [$b2_batch_code, $b2_batch['error'] ?? null], [400, 'period_unsupported']);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 170");
    $pdo->exec("DELETE FROM uptime_daily WHERE monitor_id = 170");
    $pdo->exec("DELETE FROM monitors WHERE id = 170");
}

// =======================================================================
// The report of a calendar month (sla_report and daily_uptime with month=).
//
// A month that is over stands on the daily rollup and on the incidents, which
// are kept, and not on the checks, which are not. Its first and its last day
// count, the day before it and the day after it do not.
// =======================================================================
$mr_month = date('Y-m', strtotime('-1 day', strtotime(date('Y-m-01'))));
$mr_first = $mr_month . '-01';
$mr_last = date('Y-m-t', strtotime($mr_first));
$mr_before = date('Y-m-d', strtotime('-1 day', strtotime($mr_first)));
$mr_after = date('Y-m-d', strtotime('+1 day', strtotime($mr_last)));
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at) VALUES
    (1701, 'Měsíc: krajní dny', 'web', 'https://m1701.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY),
    (1702, 'Měsíc: přibyl po něm', 'web', 'https://m1702.example.test', 'up', 'Test', NOW()),
    (1703, 'Měsíc: obnovený', 'web', 'https://m1703.example.test', 'up', 'Test', NOW()),
    (1704, 'Měsíc: zavřený ručně', 'web', 'https://m1704.example.test', 'down', 'Test', NOW() - INTERVAL 400 DAY),
    (1705, 'Měsíc: dávný výpadek', 'web', 'https://m1705.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY),
    (1706, 'Měsíc: pořád dole', 'web', 'https://m1706.example.test', 'down', 'Test', NOW() - INTERVAL 400 DAY),
    (1707, 'Měsíc: cizí slova', 'web', 'https://m1707.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY),
    (1708, 'Okno: dlouhý incident', 'web', 'https://m1708.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY),
    (1709, 'Měsíc: návrat o půlnoci', 'web', 'https://m1709.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY)");
$mr_day = $pdo->prepare("INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up, checks_down, checks_warning, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured)
    VALUES (1701, ?, ?, ?, ?, 0, ?, ?, 0, 0, 0, 0)");
foreach ([[$mr_before, 1, 1, 36000], [$mr_first, 10, 1, 600], [$mr_month . '-15', 20, 2, 60], [$mr_last, 40, 4, 1200], [$mr_after, 1, 1, 36000]] as [$mr_on, $mr_checks, $mr_failed, $mr_secs]) {
    $mr_day->execute([$mr_on, $mr_checks, $mr_checks - $mr_failed, $mr_failed, 86400 - $mr_secs, $mr_secs]);
}
// A day from before the rollup in time: it knows its checks and nothing else.
$pdo->exec("INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up, checks_down, checks_warning) VALUES (1703, '{$mr_month}-10', 100, 90, 10, 0)");
// A check of the last day that is still in the logs: the rollup has counted it.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (1701, 'up', 80, '{$mr_last} 12:00:00')");
// And today's outage, which only the logs know.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, checked_at) VALUES (1704, 'down', NOW() - INTERVAL 2 SECOND), (1704, 'up', NOW() - INTERVAL 1 SECOND)");
$mr_incident = function (int $mid, string $from, ?string $to, array $lines = [], string $status = 'resolved') use ($pdo): void {
    $pdo->prepare("INSERT INTO incidents (title, impact, status, monitor_id, created_at, resolved_at) VALUES ('Měsíční test', 'major', ?, ?, ?, ?)")
        ->execute([$status, $mid, $from, $to]);
    $id = (int)$pdo->lastInsertId();
    foreach ($lines as [$at, $message, $automatic]) {
        $pdo->prepare("INSERT INTO incident_updates (incident_id, status, message, automatic, created_at) VALUES (?, 'investigating', ?, ?, ?)")
            ->execute([$id, $message, $automatic, $at]);
    }
};
$mr_fell = 'Automaticky detekován výpadek. Důvod: HTTP 503';
$mr_back = 'Monitor je opět dostupný - incident uzavřen automaticky.';
$mr_hand = '[admin] Incident uzavřen ručně. Monitor byl v tu chvíli stále nedostupný.';
try {
    // Over a second before the month, across its start, inside, closed without
    // the time of it (in the month and before it), across its end, after it.
    $mr_incident(1701, "{$mr_before} 10:00:00", "{$mr_before} 23:59:59");
    $mr_incident(1701, "{$mr_before} 22:00:00", null);
    $mr_incident(1701, "{$mr_before} 23:00:00", "{$mr_first} 01:00:00", [["{$mr_before} 23:00:00", $mr_fell, 1], ["{$mr_first} 01:00:00", $mr_back, 1]]);
    $mr_incident(1701, "{$mr_month}-10 10:00:00", "{$mr_month}-10 10:20:00", [["{$mr_month}-10 10:00:00", $mr_fell, 1], ["{$mr_month}-10 10:20:00", $mr_back, 1]]);
    $mr_incident(1701, "{$mr_month}-12 10:00:00", null);
    $mr_incident(1701, "{$mr_last} 23:30:00", "{$mr_after} 00:30:00", [["{$mr_last} 23:30:00", $mr_fell, 1], ["{$mr_after} 00:30:00", $mr_back, 1]]);
    $mr_incident(1701, "{$mr_after} 00:00:00", "{$mr_after} 02:00:00", [["{$mr_after} 00:00:00", $mr_fell, 1], ["{$mr_after} 02:00:00", $mr_back, 1]]);
    // One outage in two records, closed by hand while it lasted and opened
    // again. The lines from before incident_updates.automatic have NULL there.
    $mr_incident(1703, "{$mr_month}-10 10:00:00", "{$mr_month}-10 10:05:00", [["{$mr_month}-10 10:00:00", $mr_fell, null], ["{$mr_month}-10 10:05:00", $mr_hand, null]]);
    $mr_incident(1703, "{$mr_month}-10 10:10:00", "{$mr_month}-10 10:30:00", [["{$mr_month}-10 10:10:00", 'Incident znovu otevřen, monitor je stále nedostupný.', null], ["{$mr_month}-10 10:30:00", $mr_back, null]]);
    // Closed by hand while it lasted, nobody wrote of the return, and it fell again later.
    $mr_incident(1704, "{$mr_month}-20 10:00:00", "{$mr_month}-20 10:05:00", [["{$mr_month}-20 10:00:00", $mr_fell, 1], ["{$mr_month}-20 10:05:00", $mr_hand, 1]]);
    $mr_incident(1704, "{$mr_after} 05:00:00", "{$mr_after} 06:00:00", [["{$mr_after} 05:00:00", $mr_fell, 1], ["{$mr_after} 06:00:00", $mr_back, 1]]);
    // The same long before the month: nothing says that it reached into it.
    $mr_incident(1705, "{$mr_before} 03:00:00", "{$mr_before} 03:05:00", [["{$mr_before} 03:00:00", $mr_fell, 1], ["{$mr_before} 03:05:00", $mr_hand, 1]]);
    // Down since before the month until now.
    $mr_incident(1706, "{$mr_before} 04:00:00", null, [["{$mr_before} 04:00:00", $mr_fell, 1]], 'investigating');
    // Back in the first second of the month, and in the first one after it.
    $mr_incident(1709, "{$mr_before} 22:00:00", "{$mr_first} 00:00:00", [["{$mr_before} 22:00:00", $mr_fell, 1], ["{$mr_first} 00:00:00", $mr_back, 1]]);
    $mr_incident(1709, "{$mr_last} 23:00:00", "{$mr_after} 00:00:00", [["{$mr_last} 23:00:00", $mr_fell, 1], ["{$mr_after} 00:00:00", $mr_back, 1]]);
    // The app's sentence in somebody's own words is no outage.
    $mr_incident(1707, "{$mr_month}-08 10:00:00", "{$mr_month}-08 11:00:00", [["{$mr_month}-08 10:00:00", $mr_fell, 0]]);

    [$mr_code, $mr] = api_get_auth($base, "action=sla_report&month={$mr_month}", $cookie_jar);
    $mr_rows = array_column($mr['monitors'] ?? [], null, 'id');
    check('měsíc: od prvního do posledního', [$mr_code, $mr['month'] ?? null, $mr['windowStart'] ?? null, $mr['windowEnd'] ?? null, $mr['days'] ?? null],
        [200, $mr_month, $mr_first, $mr_last, (int)substr($mr_last, -2)]);
    $mr_a = $mr_rows[1701] ?? [];
    check('měsíc: oba krajní dny se počítají, den před ním a po něm ne',
        [$mr_a['outageMinutes'] ?? null, $mr_a['measuredMinutes'] ?? null, $mr_a['totalChecks'] ?? null, $mr_a['downChecks'] ?? null, $mr_a['since'] ?? null],
        [31, 3 * 1440, 70, 7, $mr_first]);
    check('měsíc: procento je z týchž dnů', $mr_a['uptimePercent'] ?? null, round((3 * 86400 - 1860) / (3 * 86400) * 100, 3));
    check('měsíc: percentily nemá, ani dokud kontroly posledních dnů ještě jsou', [$mr['percentileDays'] ?? null, array_key_exists('p50Ms', $mr_a) ? $mr_a['p50Ms'] : 'chybí'], [0, null]);
    check('měsíc: incidenty, které do něj zasáhly, i ten přes první a přes poslední půlnoc', $mr_a['incidentCount'] ?? null, 4);
    check('měsíc: kdo přibyl až po něm, ve výkazu není, obnovený se starými daty ano', [isset($mr_rows[1702]), isset($mr_rows[1703])], [false, true]);
    check('měsíc: den jen s počty kontrol se přizná', [$mr_rows[1703]['approxDays'] ?? null, $mr_rows[1703]['uptimePercent'] ?? null, $mr_a['approxDays'] ?? null], [1, 90, 0]);
    check('měsíc: monitor bez měření nemá procento, ne 100', array_key_exists('uptimePercent', $mr_rows[1704] ?? []) ? $mr_rows[1704]['uptimePercent'] : 'chybí', null);

    $mr_out = function (int $mid) use ($mr_rows): array {
        $row = $mr_rows[$mid] ?? ['lastOutage' => 'chybí'];
        $last = $row['lastOutage'];
        return is_array($last) ? [$last['start'], $last['end'], $last['durationSec'], $last['resolved'], $last['source'], $last['reason'], $row['mttrSec']] : [$last];
    };
    $mr_cz = fn (string $day, string $time): string => date('d.m.Y', strtotime($day)) . ' ' . $time;
    check('měsíc: poslední výpadek skončil až po něm a má svůj konec, doba obnovení je průměr těch dvou, které skončily v něm', $mr_out(1701),
        [$mr_cz($mr_last, '23:30:00'), $mr_cz($mr_after, '00:30:00'), 3600, true, 'incident', 'HTTP 503', (7200 + 1200) / 2]);
    check('měsíc: jeden výpadek ve dvou záznamech trvá od pádu do návratu', $mr_out(1703),
        [$mr_cz("{$mr_month}-10", '10:00:00'), $mr_cz("{$mr_month}-10", '10:30:00'), 1800, true, 'incident', 'HTTP 503', 1800]);
    check('měsíc: záznam zavřený ručně nemá změřený konec', $mr_out(1704), [$mr_cz("{$mr_month}-20", '10:00:00'), null, null, true, 'incident', 'HTTP 503', null]);
    check('měsíc: výpadek, o kterém se neví, že do něj došel, mu nepatří', $mr_out(1705), [null]);
    $mr_still = $mr_out(1706);
    check_true('měsíc: výpadek, který trvá dodnes, běží od svého začátku (dostal ' . json_encode($mr_still[2] ?? null) . ')', ($mr_still[2] ?? 0) > 86400);
    unset($mr_still[2]);
    check('měsíc: a není vyřešený', array_values($mr_still), [$mr_cz($mr_before, '04:00:00'), null, false, 'incident', 'HTTP 503', null]);
    check('měsíc: věta napsaná člověkem výpadek není', $mr_out(1707), [null]);
    check('měsíc: návrat v jeho první vteřině je jeho, v první po něm už ne', $mr_out(1709),
        [$mr_cz($mr_last, '23:00:00'), $mr_cz($mr_after, '00:00:00'), 3600, true, 'incident', 'HTTP 503', 7200]);

    // The strip over the same days.
    [$mr_du_code, $mr_du] = api_get_auth($base, "action=daily_uptime&month={$mr_month}", $cookie_jar);
    $mr_strip = $mr_du['series']['1701'] ?? [];
    check('proužek měsíce má jeho dny', [$mr_du_code, count($mr_strip), $mr_strip[0]['day'] ?? null, end($mr_strip)['day'] ?? null], [200, (int)substr($mr_last, -2), $mr_first, $mr_last]);
    check('a dohromady tolik výpadku co výkaz', array_sum(array_column($mr_strip, 'downMin')), $mr_a['outageMinutes'] ?? null);
    check('den, kdy se neměřilo, zůstane bez dat', $mr_strip[1]['status'] ?? null, 'nodata');
    [$mr_anon] = api_get($base, "action=daily_uptime&month={$mr_month}");
    [$mr_anon_days] = api_get($base, 'action=daily_uptime&days=30');
    check('měsíc jen po přihlášení, posledních třicet dní vidí každý', [$mr_anon, $mr_anon_days], [401, 200]);

    // What cannot be reported on.
    $mr_next = date('Y-m', strtotime('+32 day', strtotime(date('Y-m-01'))));
    foreach (["={$mr_next}", '=2026-13', '=2026-1', '=', '[]=2026-01'] as $mr_bad) {
        $mr_said = array_map(fn (string $a): array => [($r = api_get_auth($base, "action={$a}&month{$mr_bad}", $cookie_jar))[0], $r[1]['error'] ?? null], ['sla_report', 'daily_uptime']);
        check("month{$mr_bad} není měsíc, za který jde vydat výkaz", $mr_said, [[400, 'month_unknown'], [400, 'month_unknown']]);
    }

    // The month that runs is a window like any other: the same days, the same numbers.
    $mr_pick = fn (?array $r): array => [array_intersect_key($r ?? [], array_flip(['days', 'windowStart', 'windowEnd', 'percentileDays', 'since', 'firstMonth', 'currentMonth'])),
        array_map(fn (array $m): array => [$m['id'], $m['totalChecks'], $m['downChecks'], $m['incidentCount'], $m['since'], $m['p50Ms'], $m['p95Ms'], $m['mttrSec'], $m['lastOutage']['start'] ?? null], $r['monitors'] ?? [])];
    [, $mr_runs] = api_get_auth($base, 'action=sla_report&month=' . date('Y-m'), $cookie_jar);
    [, $mr_window] = api_get_auth($base, 'action=sla_report&days=' . date('j'), $cookie_jar);
    check('běžící měsíc dá totéž co stejně dlouhé okno', $mr_pick($mr_runs), $mr_pick($mr_window));
    check('jen se jmenuje', [$mr_runs['month'] ?? null, array_key_exists('month', $mr_window ?? []) ? $mr_window['month'] : 'chybí'], [date('Y-m'), null]);
    $mr_oldest = $pdo->query("SELECT DATE_FORMAT(MIN(u.day), '%Y-%m') FROM uptime_daily u JOIN monitors m ON m.id = u.monitor_id
        WHERE m.archived_at IS NULL AND m.type NOT IN ('node', 'probe')")->fetchColumn();
    check('výkaz řekne, od kterého měsíce do kterého jde vybírat', [$mr['firstMonth'] ?? null, $mr['currentMonth'] ?? null], [$mr_oldest, date('Y-m')]);

    // The windows go by the same rules: an incident that began before counts
    // while it lasted, an outage that was over before does not belong there,
    // and a row of maintenance is not a check.
    $mr_incident(1708, date('Y-m-d H:i:s', time() - 40 * 86400), date('Y-m-d H:i:s', time() - 5 * 86400));
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, checked_at) VALUES
        (1708, 'up', NOW() - INTERVAL 14410 MINUTE), (1708, 'down', NOW() - INTERVAL 14400 MINUTE), (1708, 'up', NOW() - INTERVAL 14390 MINUTE),
        (1708, 'maintenance', NOW()), (1708, 'maintenance', NOW()), (1708, 'up', NOW()), (1708, 'warning', NOW())");
    $mr_seen = function (int $days) use ($base, $cookie_jar): array {
        [, $r] = api_get_auth($base, "action=sla_report&days={$days}", $cookie_jar);
        $m = array_column($r['monitors'] ?? [], null, 'id')[1708] ?? [];
        return [$m['incidentCount'] ?? null, ($m['lastOutage'] ?? null) !== null, $m['totalChecks'] ?? null];
    };
    check('okno tří dnů: incident ani výpadek do něj nesahá a údržba není kontrola', $mr_seen(3), [0, false, 2]);
    check('okno třiceti dnů: incident z doby před ním ano, i s výpadkem', array_slice($mr_seen(30), 0, 2), [1, true]);
} finally {
    $pdo->exec("DELETE FROM incidents WHERE title = 'Měsíční test'");
    $pdo->exec('DELETE FROM monitor_logs WHERE monitor_id BETWEEN 1701 AND 1709');
    $pdo->exec('DELETE FROM uptime_daily WHERE monitor_id BETWEEN 1701 AND 1709');
    $pdo->exec('DELETE FROM monitors WHERE id BETWEEN 1701 AND 1709');
}

// =======================================================================
// The time to recovery is the mean of the outages that ended in the period,
// as the incidents have them. It was the length of the last one alone, as the
// checks saw it, so it ended with a maintenance window and a silent router
// had none.
// =======================================================================
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, created_at) VALUES
        (1711, 'Obnovení: tři krátké', 'web', 'https://m1711.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY),
        (1712, 'Obnovení: přes údržbu', 'web', 'https://m1712.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY),
        (1713, 'Obnovení: router mlčel', 'openwrt', '10.0.17.13', 'up', 'Test', NOW() - INTERVAL 400 DAY),
        (1714, 'Obnovení: router mlčí', 'openwrt', '10.0.17.14', 'down', 'Test', NOW() - INTERVAL 400 DAY),
        (1715, 'Obnovení: před dvěma měsíci', 'web', 'https://m1715.example.test', 'up', 'Test', NOW() - INTERVAL 400 DAY)");
    $pdo->exec("INSERT INTO users (username, password_hash, email, role) VALUES ('rt_ctenar', 'x', 'rt@example.test', 'user')");
    $rt_user = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO monitor_users (user_id, monitor_id) SELECT {$rt_user}, id FROM monitors WHERE id BETWEEN 1711 AND 1715");
    [$rt_jar] = $rs_session(null, $rt_user, 'rt_ctenar', [], 'user');
    $rt_now = time();
    $rt_at = fn (int $ago): string => date('Y-m-d H:i:s', $rt_now - $ago);
    foreach ([[1711, 10, 600], [1711, 5, 1200], [1711, 2, 300], [1712, 4, 7200], [1713, 4, 1800], [1715, 60, 4500]] as [$rt_mid, $rt_days, $rt_secs]) {
        [$rt_from, $rt_to] = [$rt_at($rt_days * 86400), $rt_at($rt_days * 86400 - $rt_secs)];
        $mr_incident($rt_mid, $rt_from, $rt_to, [[$rt_from, $mr_fell, 1], [$rt_to, $mr_back, 1]]);
    }
    $mr_incident(1714, $rt_at(7200), null, [[$rt_at(7200), $mr_fell, 1]], 'investigating');
    $rt_log = $pdo->prepare('INSERT INTO monitor_logs (monitor_id, status, checked_at) VALUES (?, ?, ?)');
    foreach ([[1711, 2, ['up' => -60, 'down' => 0]], [1711, 2, ['up' => 240]], [1712, 4, ['up' => -60, 'down' => 0, 'maintenance' => 3600]], [1712, 4, ['up' => 7200]]] as [$rt_mid, $rt_days, $rt_rows]) {
        foreach ($rt_rows as $rt_status => $rt_offset) {
            $rt_log->execute([$rt_mid, $rt_status, $rt_at($rt_days * 86400 - $rt_offset)]);
        }
    }
    $rt_report = function (int $days) use ($base, $rt_jar): array {
        [, $r] = api_get_auth($base, "action=sla_report&days={$days}", $rt_jar);
        $rows = array_map(fn (array $m): array => $m['lastOutage'] === null ? [$m['mttrSec'], null]
            : [$m['mttrSec'], $m['lastOutage']['source'], $m['lastOutage']['resolved'] ? $m['lastOutage']['durationSec'] : 'trvá'], $r['monitors'] ?? []);
        return [array_combine(array_column($r['monitors'] ?? [], 'id'), $rows), $r['overallMttrSec'] ?? null];
    };
    check('doba obnovení za 30 dní: průměr výpadků, i s časem údržby a s mlčením routeru, celkem průměr všech, ne průměr průměrů', $rt_report(30), [
        [1711 => [700, 'checks', 240], 1712 => [7200, 'checks', 3600], 1713 => [1800, 'incident', 1800], 1714 => [null, 'incident', 'trvá'], 1715 => [null, null]], 2220]);
    check('za 90 dní i výpadek, jehož kontroly už jsou smazané', $rt_report(90), [
        [1711 => [700, 'checks', 240], 1712 => [7200, 'checks', 3600], 1713 => [1800, 'incident', 1800], 1714 => [null, 'incident', 'trvá'], 1715 => [4500, 'incident', 4500]], 2600]);
    check('za tři dny jen to, co v nich skončilo', $rt_report(3), [
        [1711 => [300, 'checks', 240], 1712 => [null, null], 1713 => [null, null], 1714 => [null, 'incident', 'trvá'], 1715 => [null, null]], 300]);
    check('za dnešek nic neskončilo, a to není nula', [$rt_report(1)[0][1711], $rt_report(1)[1]], [[null, null], null]);
} finally {
    $pdo->exec("DELETE FROM incidents WHERE title = 'Měsíční test'");
    $pdo->exec('DELETE FROM monitor_logs WHERE monitor_id BETWEEN 1711 AND 1715');
    $pdo->exec("DELETE FROM users WHERE username = 'rt_ctenar'");
    $pdo->exec('DELETE FROM monitors WHERE id BETWEEN 1711 AND 1715');
}
// Where the counting of checks passes from the rollup to the logs.
$pdo->beginTransaction();
try {
    $pdo->exec('DELETE FROM uptime_daily');
    $mr_from = fn (): string => bk_uptime_counted_from($pdo, $b2_day(9), $b2_day(0));
    check('bez souhrnů se kontroly počítají z logů od začátku okna', $mr_from(), $b2_day(9));
    $pdo->exec("INSERT INTO uptime_daily (monitor_id, day, checks_total) VALUES (1, '{$b2_day(4)}', 5), (1, '{$b2_day(2)}', 0), (1, '{$b2_day(0)}', 5)");
    check('po výpadku cronu ode dne za posledním souhrnem', $mr_from(), $b2_day(3));
    $pdo->exec("INSERT INTO uptime_daily (monitor_id, day, checks_total) VALUES (1, '{$b2_day(1)}', 5)");
    check('jinak jen dnešek', $mr_from(), $b2_day(0));
} finally {
    $pdo->rollBack();
}

// =======================================================================
// Insights in the findings feed: no cap of eight, one cache per language
// (W1-B6).
//
// The Insights page reads the server's findings. The list stopped at eight,
// and one cache served whichever language filled it first to everybody.
// The dashboard_insights action that read the cache first is gone (D8).
// =======================================================================
$b6_items = fn (string $word): array => array_map(fn ($i) => ['monitorId' => 1, 'monitorName' => 'Testovací web',
    'kind' => 'trend', 'severity' => 'warning', 'text' => "{$word} {$i}", 'detail' => ''], range(1, 10));
bk_kv_cache_put($pdo, 'dashboard_insights_cache_cs', $b6_items('Česky'));
bk_kv_cache_put($pdo, 'dashboard_insights_cache_en', $b6_items('English'));
// The feed sorts one device's findings of one severity by key, a hash of the text.
$b6_titles = function (?array $answer): array {
    $titles = array_map(fn ($f) => (string)($f['title'] ?? ''),
        array_values(array_filter($answer['findings'] ?? [], fn ($f) => ($f['source'] ?? '') === 'insight')));
    sort($titles, SORT_NATURAL);
    return $titles;
};
try {
    [, $b6_cs] = api_get_auth($base, 'action=findings&limit=500&lang=cs', $cookie_jar);
    check('postřehy ve zjištěních: všech deset z české cache, žádný strop osmi', $b6_titles($b6_cs),
        array_map(fn ($i) => "Česky {$i}", range(1, 10)));
    [, $b6_en] = api_get_auth($base, 'action=findings&limit=500&lang=en', $cookie_jar);
    check('anglicky se čte anglická cache', $b6_titles($b6_en), array_map(fn ($i) => "English {$i}", range(1, 10)));
    // What the trends say of a monitor that is switched off waits with it.
    $b6_state = $pdo->query('SELECT status FROM monitors WHERE id = 1')->fetchColumn();
    $pdo->exec("UPDATE monitors SET status = 'paused' WHERE id = 1");
    $b6_off = $b6_titles(api_get_auth($base, 'action=findings&limit=500&lang=cs', $cookie_jar)[1]);
    $pdo->prepare('UPDATE monitors SET status = ? WHERE id = 1')->execute([$b6_state]);
    check('k pozastavenému monitoru postřehy nejsou', $b6_off, []);
    [, $b6_wo] = api_get_auth($base, 'action=websites_overview', $cookie_jar);
    check('přehled webů nese mez upozornění na certifikát', $b6_wo['sslAlertDays'] ?? null, 14);
    // Neither D8 action has a caller in the app. Both are unknown now.
    [$b6_gone] = api_get_auth($base, 'action=dashboard_insights&lang=cs', $cookie_jar);
    [$b6_assign] = api_post($base, 'action=assign_preset', ['presetId' => 0, 'monitorIds' => [1]], $cookie_jar);
    check('dashboard_insights a assign_preset jsou neznámé akce', [$b6_gone, $b6_assign], [400, 400]);
} finally {
    $pdo->exec("DELETE FROM settings WHERE key_name IN ('dashboard_insights_cache_cs', 'dashboard_insights_cache_en')");
}
