<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * Telegram, what an alert says on every channel, sending a digest.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// The chat of an account in Telegram (telegram.php).
//
// Against an API that speaks TLS on this machine and logs every request
// (fixtures/telegram_api.php), from the code in the profile to the messages in
// the chat.
// =======================================================================
$tg_state = (string)tempnam(sys_get_temp_dir(), 'bk_test_tg');
[$tg_process, $tg_port, $tg_log, $tg_pipes] = bk_test_tls_server($bk_test_tls['trusted'], 'telegram_api', $tg_state);
/** What people wrote to the bot since, and what it answers instead of doing its work. */
$tg_play = fn (array $updates = [], array $answers = []) => file_put_contents($tg_state, json_encode(['updates' => $updates, 'answers' => $answers]));
/** What reached it since the last question: the method and what matters of it. */
$tg_asked = function () use ($tg_log): array {
    $asked = array_map(fn (array $row): array => [$row[1], ...match ($row[1]) {
        'getUpdates' => [$row[2]['offset'] ?? null],
        'sendMessage' => [$row[2]['chat_id'], strtok($row[2]['text'], "\n")],
        default => [],
    }], bk_test_tls_asked($tg_log));
    file_put_contents($tg_log, '');
    return $asked;
};
$tg_refuses = fn (int $code, string $why): array => [$code, ['ok' => false, 'error_code' => $code, 'description' => $why]];
$tg_id = 100;
/** One message to the bot. */
$tg_wrote = function (string $text, int $chat = 777000111, ?int $at = null, string $type = 'private') use (&$tg_id): array {
    return ['update_id' => ++$tg_id, 'message' => ['message_id' => $tg_id, 'date' => $at ?? time(), 'text' => $text,
        'chat' => ['id' => $chat, 'type' => $type, 'first_name' => 'Jana', 'username' => 'jana_n']]];
};
$tg_jar = (string)tempnam(sys_get_temp_dir(), 'bk_test_tg');
$tg_settings = $pdo->query("SELECT key_name, key_value FROM settings WHERE key_name IN ('telegram_bot_token', 'telegram_chat_id')")->fetchAll(PDO::FETCH_KEY_PAIR);
$tg_user = 0;
try {
    api_post($base, 'action=save_user', ['username' => 'telegram_test', 'email' => 'telegram@example.com', 'role' => 'user', 'password' => 'TelegramHeslo123!', 'monitorIds' => [1]], $cookie_jar);
    $tg_user = (int)$pdo->query("SELECT id FROM users WHERE username = 'telegram_test'")->fetchColumn();
    $pdo->exec("UPDATE users SET email_lang = 'en' WHERE id = {$tg_user}");
    [, $tg_login] = api_post($base, 'action=login', ['username' => 'telegram_test', 'password' => 'TelegramHeslo123!'], $tg_jar, '');
    $tg_do = fn (string $what, array $with = []): array => array_slice(api_post($base, "action=telegram_{$what}", $with, $tg_jar, (string)($tg_login['csrfToken'] ?? '')), 0, 2);
    $tg_profile = fn (): array => api_get_auth($base, 'action=my_profile', $tg_jar)[1]['telegram'] ?? [];
    $tg_row = fn (string $what): array => $pdo->query("SELECT {$what} FROM users WHERE id = {$tg_user}")->fetch(PDO::FETCH_NUM);
    check_true('zkušební Telegram naslouchá a účet se přihlásil', $tg_port > 0 && ($tg_login['success'] ?? false));

    // --- The bot itself is of no use ---
    bk_setting_set($pdo, 'telegram_bot_token', null);
    bk_setting_set($pdo, 'telegram_chat_id', null);
    $tg_none = ['bot' => false, 'name' => null, 'linkedAt' => null, 'notifications' => true, 'waitsUntil' => null, 'shared' => false, 'last' => null];
    check('bez bota profil řekne, že není', $tg_profile(), $tg_none);
    check('a propojit nejde', $tg_do('link_start'), [200, ['telegram' => $tg_none, 'url' => null, 'problem' => 'no_bot']]);
    bk_setting_set($pdo, 'telegram_bot_token', '123:abc');
    check('Telegram neodpovídá', $tg_do('link_start')[1]['problem'] ?? null, 'no_answer');
    file_put_contents($bk_test_telegram_api, "https://localhost:{$tg_port}");
    $tg_play([], ['getMe' => $tg_refuses(401, 'Unauthorized')]);
    check('špatný token', $tg_do('link_start')[1]['problem'] ?? null, 'token');
    $tg_play([], ['getWebhookInfo' => [200, ['ok' => true, 'result' => ['url' => 'https://jinde.example.test/hook']]]]);
    check('zprávy bota čte někdo jiný, a jeho nastavení se nikdo nedotkne', [$tg_do('link_start')[1]['problem'] ?? null, $tg_asked()],
        ['taken', [['getMe'], ['getMe'], ['getWebhookInfo']]]);
    check('z nezdaru žádný kód nezůstane', $tg_row('telegram_link_hash, telegram_link_expires'), [null, null]);

    // --- The code ---
    $tg_play();
    /** A new code of the account. */
    $tg_link = function () use ($tg_do, $tg_asked): string {
        $url = (string)($tg_do('link_start')[1]['url'] ?? '');
        $tg_asked();
        return preg_match('~^https://t\.me/bk_test_bot\?start=([0-9a-f]{32})$~D', $url, $code) === 1 ? $code[1] : '';
    };
    $tg_code = $tg_link();
    check('odkaz otevře bota s kódem a v databázi je jen jeho otisk na čtvrt hodiny', [strlen($tg_code), $tg_row('telegram_link_hash, telegram_link_expires > NOW() + INTERVAL 880 SECOND, telegram_link_expires <= NOW() + INTERVAL 900 SECOND')],
        [32, [hash('sha256', $tg_code), 1, 1]]);
    [$code, $tg_answer] = $tg_do('link_check');
    check('nikdo Start nestiskl: čeká se', [$code, $tg_answer['telegram']['name'] ?? null, isset($tg_answer['telegram']['waitsUntil']), $tg_answer['problem'], $tg_asked()], [200, null, true, null, [['getUpdates', null]]]);
    $tg_play([$tg_wrote('Ahoj, kdo jsi?'), $tg_wrote("/start {$tg_code}", -100200, null, 'supergroup'), $tg_wrote('/start ' . str_repeat('0', 32)), $tg_wrote("/start {$tg_code} a")]);
    check('cizí zpráva, skupina ani jiný kód nic nepropojí a bot na ně nemluví', [$tg_do('link_check')[1]['telegram']['name'] ?? null, $tg_asked()],
        [null, [['getUpdates', null], ['getUpdates', $tg_id + 1]]]);

    $tg_play([$tg_wrote("/start {$tg_code}")]);
    [$code, $tg_answer] = $tg_do('link_check');
    check('Start s kódem: propojeno, i s tím, s kým', [$code, array_diff_key($tg_answer['telegram'] ?? [], ['linkedAt' => 1]), abs(time() - (int)strtotime((string)($tg_answer['telegram']['linkedAt'] ?? ''))) < 60],
        [200, array_diff_key(['bot' => true, 'name' => 'Jana (@jana_n)'] + $tg_none, ['linkedAt' => 1]), true]);
    check('nejdřív se uloží chat a bot pozdraví, až potom se zpráva potvrdí', $tg_asked(),
        [['getUpdates', null], ['sendMessage', '777000111', '<b>✅ Telegram is linked to the account telegram_test</b>'], ['getUpdates', $tg_id + 1]]);
    check('audit: kdo a s kým, bez adresy toho, kdo se zrovna ptal', $pdo->query("SELECT action, description, actor_username, target_id, ip_address, user_agent FROM audit_log ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM),
        ['telegram_linked', 'Jana (@jana_n)', 'telegram_test', $tg_user, null, null]);
    check('číslo chatu aplikace nedostane, ani správce v seznamu účtů', [str_contains(api_get_auth($base, 'action=my_profile', $tg_jar)[2], '777000111'), str_contains(api_get_auth($base, 'action=users', $cookie_jar)[2], '777000111')], [false, false]);
    $tg_play([$tg_wrote("/start {$tg_code}", 666)]);
    check('když nikdo nečeká, Telegramu se nikdo na nic neptá', [$tg_do('link_check')[1]['telegram']['name'] ?? null, $tg_asked()], ['Jana (@jana_n)', []]);

    // --- Another chat, and codes that came late ---
    $tg_used = $tg_code;
    $tg_code = $tg_link();
    $tg_play([$tg_wrote("/start {$tg_used}", 666), $tg_wrote("/start {$tg_code}", 777000222)]);
    $tg_do('link_check');
    check('použitý kód neplatí, nový přepojí a starý chat se to dozví', [$tg_row('telegram_chat_id'), array_slice($tg_asked(), 1, 2)], [[777000222], [
        ['sendMessage', '777000111', '<b>🔌 Telegram is no longer linked to the account telegram_test</b>'], ['sendMessage', '777000222', '<b>✅ Telegram is linked to the account telegram_test</b>']]]);
    foreach ([
        'stisknutý včas a přečtený až po konci platí' => [-60, time() - 90, 333],
        'stisknutý po konci neplatí' => [-60, time() - 30, 777000222],
        'hodiny serveru jdou pozadu: platí podle nich' => [60, time() + 3600, 333],
    ] as $tg_what => [$tg_ends, $tg_pressed, $tg_chat]) {
        $pdo->exec("UPDATE users SET telegram_chat_id = 777000222 WHERE id = {$tg_user}");
        $tg_code = $tg_link();
        $pdo->exec("UPDATE users SET telegram_link_expires = NOW() + INTERVAL {$tg_ends} SECOND WHERE id = {$tg_user}");
        $tg_play([$tg_wrote("/start {$tg_code}", 333, $tg_pressed)]);
        $tg_do('link_check');
        check("kód {$tg_what}", $tg_row('telegram_chat_id'), [$tg_chat]);
    }
    $pdo->exec("UPDATE users SET telegram_link_expires = NOW() - INTERVAL 130 SECOND WHERE id = {$tg_user}");
    $tg_asked();
    $tg_do('link_check');
    check('na dávno propadlý kód se už nikdo neptá', $tg_asked(), []);

    // --- One reader at a time, and what it is refused ---
    $tg_code = $tg_link();
    $tg_play([$tg_wrote("/start {$tg_code}", 777000111)]);
    $tg_other = new PDO("mysql:host={$db_host};port={$db_port};dbname={$db_name}", $db_user, $db_pass);
    $tg_other->query("SELECT GET_LOCK('bk_telegram:{$db_name}', 0)")->fetchColumn();
    check('když zprávy zrovna čte někdo jiný, nečte je nikdo druhý', [$tg_do('link_check')[1]['problem'], $tg_asked()], [null, []]);
    unset($tg_other);
    foreach (['taken' => $tg_refuses(409, "Conflict: can't use getUpdates method while webhook is active"), 'token' => $tg_refuses(401, 'Unauthorized'), 'no_answer' => $tg_refuses(502, 'Bad Gateway')] as $tg_problem => $tg_refusal) {
        $tg_play(json_decode((string)file_get_contents($tg_state), true)['updates'], ['getUpdates' => $tg_refusal]);
        check("odmítnuté čtení řekne proč: {$tg_problem}", $tg_do('link_check')[1]['problem'], $tg_problem);
    }
    // The profile may be closed by then, so cron links as well.
    $tg_play(json_decode((string)file_get_contents($tg_state), true)['updates']);
    exec(escapeshellarg(PHP_BINARY) . ' -d openssl.cafile=' . escapeshellarg($bk_test_tls['trusted_ca']) . ' -r '
        . escapeshellarg('require ' . var_export($root . '/bootstrap.php', true) . '; echo json_encode(bk_telegram_collect($pdo, time()));') . ' 2>&1', $tg_cron, $tg_cron_code);
    check('propojí i cron, bez otevřeného profilu', [$tg_cron_code, end($tg_cron), $tg_row('telegram_chat_id, telegram_name, telegram_link_hash')], [0, 'null', [777000111, 'Jana (@jana_n)', null]]);
    $tg_cron_src = (string)file_get_contents($root . '/cron.php');
    check('v cronu má čtení vlastní try, ať nic po něm nespadne', preg_match('/^try \{\n    bk_telegram_collect\(\$pdo, time\(\)\);\n\} catch \(Throwable \$e\) \{$/m', $tg_cron_src), 1);

    // --- The switch, the test and what the last message says ---
    $tg_play();
    $tg_asked();
    check('vypínač vypne a zapne', [$tg_do('switch', ['enabled' => false])[1]['telegram']['notifications'] ?? null, $tg_row('telegram_notifications'), $tg_do('switch', ['enabled' => true])[1]['telegram']['notifications'] ?? null], [false, [0], true]);
    check('a nic jiného nebere', [$tg_do('switch')[0], $tg_do('switch', ['enabled' => 'ne'])[0], $tg_row('telegram_notifications')], [400, 400, [1]]);
    check('zkušební zpráva dorazí v řeči účtu', [$tg_do('test')[1]['telegram']['last']['result'] ?? null, $tg_asked()], ['sent', [['sendMessage', '777000111', '<b>🧪 Test message for the account telegram_test</b>']]]);
    $tg_play([], ['sendMessage' => $tg_refuses(403, 'Forbidden: bot was blocked by the user')]);
    $tg_last = $tg_do('test')[1]['telegram']['last'] ?? [];
    check('odmítnutá řekne proč, i při dalším načtení profilu', [$tg_last['result'] ?? null, $tg_last['reason'] ?? null, $tg_profile()['last'] ?? null], ['failed', 'Forbidden: bot was blocked by the user', $tg_last]);
    for ($i = 0; $i < 3; $i++) {
        bk_log_notification($pdo, 1, 'down', 'telegram', '777000111', false, 'Forbidden: bot was blocked by the user', 'alert', delivery: 'failed');
    }
    check('a správce v protokolu vidí, komu zprávy nedocházejí', array_values(array_filter(api_get_auth($base, 'action=notification_health', $cookie_jar)[1]['problems'] ?? [],
        fn (array $problem): bool => $problem['channel'] === 'telegram'))[0]['username'] ?? null, 'telegram_test');
    bk_log_notification($pdo, 1, 'down', 'telegram', '-100200', true, null, 'alert', delivery: 'sent');
    bk_log_notification($pdo, 1, 'down', 'sms', '777000111', true, null, 'alert', delivery: 'sent');
    check('ve výpisu odchozích zpráv stojí u vlastního chatu jméno účtu, u jiného příjemce ne',
        array_map(fn (array $row): array => [$row['recipient'], $row['account']], array_slice(api_get_auth($base, 'action=notification_log&monitor_id=1&limit=3', $cookie_jar)[1]['entries'] ?? [], 0, 3)),
        [['777000111', null], ['-100200', null], ['777000111', 'telegram_test']]);
    bk_setting_set($pdo, 'telegram_chat_id', '777000111');
    check('společný chat je tentýž: profil to řekne', $tg_profile()['shared'] ?? null, true);
    check('zkouška společného chatu opakuje slova Telegramu', str_contains((string)(api_post($base, 'action=test_notification', ['channel' => 'telegram'], $cookie_jar)[1]['message'] ?? ''), 'bot was blocked by the user'), true);
    check('a v protokolu odchozích zpráv stojí, kterému chatu', $pdo->query("SELECT recipient, delivery, error_message FROM notification_log WHERE kind = 'test' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM),
        ['777000111', 'failed', 'Forbidden: bot was blocked by the user']);
    bk_setting_set($pdo, 'telegram_chat_id', null);

    // --- Its column in the subscriptions ---
    $tg_subs = fn (): array => api_get_auth($base, 'action=get_subscriptions', $tg_jar)[1]['subscriptions'][0] ?? [];
    $tg_save = function (array $changes, array $hidden = []) use ($base, $tg_jar, $tg_login, $tg_subs, $pdo, $tg_user): array {
        $shown = array_diff_key($tg_subs(), ['id' => 1, 'name' => 1, 'type' => 1], $hidden);
        api_post($base, 'action=save_subscriptions', ['subscriptions' => [$changes + ['id' => 1, 'shown' => $shown] + $shown]], $tg_jar, (string)($tg_login['csrfToken'] ?? ''));
        return array_keys(array_filter(array_column(bk_alert_audience($pdo, [1]), 'monitors', 'id')[$tg_user][1] ?? []));
    };
    check('účet s chatem má v odběrech i Telegram, zatím vypnutý jako ostatní', $tg_subs(), ['id' => 1, 'name' => $tg_subs()['name'] ?? '', 'type' => 'web', 'email' => 0, 'sms' => 0, 'whatsapp' => 0, 'telegram' => 0]);
    check('jen Telegram', $tg_save(['telegram' => 1]), ['telegram']);
    check('k němu e-mail', $tg_save(['email' => 1]), ['email', 'telegram']);
    $pdo->exec("UPDATE user_subscriptions SET telegram_notifications = NULL WHERE user_id = {$tg_user}");
    check('odběr z doby před Telegramem ho má zapnutý', $tg_subs()['telegram'] ?? null, 1);
    check('a odškrtnutý e-mail ho nevypne', $tg_save(['email' => 0]), ['telegram']);
    check('odškrtnutý Telegram ano', $tg_save(['telegram' => 0]), []);

    // --- What it hears of a machine that is back ---
    // The machine was silent for two hours and is down. Its first report says
    // that the service does not run, so the server does, whether the alert
    // waits for the end of the report or not. A router says it in a request of
    // its own after the report.
    $tg_play();
    $tg_alerts = $pdo->query("SELECT key_name, key_value FROM settings WHERE key_name IN ('alert_grouping', 'alert_confirm_failures')")->fetchAll(PDO::FETCH_KEY_PAIR);
    bk_setting_set($pdo, 'alert_confirm_failures', '1');
    $tg_agent = fn (array $says): int => bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode($says + ['agent_key' => 'tg-agent-key']))[0];
    foreach (['vps 1' => 'Server', 'vps 0' => 'Server', 'openwrt 1' => 'Router', 'openwrt 0' => 'Router'] as $tg_case => $tg_machine) {
        [$tg_type, $tg_grouped] = explode(' ', $tg_case);
        bk_setting_set($pdo, 'alert_grouping', $tg_grouped);
        $pdo->exec("INSERT INTO assets (name) VALUES ('Telegram stroj')");
        $tg_asset = (int)$pdo->lastInsertId();
        $pdo->exec("INSERT INTO monitors (name, type, target, status, asset_id, agent_key, last_status_change, last_checked, last_details) VALUES
            ('Stroj', '{$tg_type}', 'stroj.example.test', 'down', {$tg_asset}, 'tg-agent-key', NOW() - INTERVAL 1 HOUR, NOW() - INTERVAL 2 HOUR, '" . json_encode(['agent_last_seen' => time() - 7200]) . "'),
            ('Hlas', 'agent_service', 'ts3server', 'up', {$tg_asset}, NULL, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 2 HOUR, NULL)");
        $tg_ids = $pdo->query("SELECT id FROM monitors WHERE asset_id = {$tg_asset} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tg_ids as $tg_monitor) {
            $pdo->exec("INSERT INTO monitor_users (user_id, monitor_id) VALUES ({$tg_user}, {$tg_monitor})");
            $pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, telegram_notifications) VALUES ({$tg_user}, {$tg_monitor}, 1)");
        }
        $tg_asked();
        $tg_codes = [$tg_agent(['cpu' => 5.0, 'ram' => 30.0, 'hdd' => 40.0] + ($tg_type === 'vps' ? ['processes' => ['sshd']] : []))];
        if ($tg_type === 'openwrt') {
            $tg_codes[] = $tg_agent(['service_check_results' => [['monitor_id' => (int)$tg_ids[1], 'running' => false, 'detail' => 'ts3server']]]);
        }
        $tg_heard = array_column(array_column(array_filter(bk_test_tls_asked($tg_log), fn (array $row): bool => $row[1] === 'sendMessage'), 2), 'text');
        check("stroj se po výpadku vrátil bez služby ({$tg_case}): zpráva o ní ví, že běží", [array_unique($tg_codes), count($tg_heard), str_contains($tg_heard[0] ?? '', 'Stroj'),
            explode("\n", $tg_heard[1] ?? '')[2] ?? null], [[200], 2, true, "{$tg_machine} Stroj is running, but this service isn't. It has to be restarted directly on the " . strtolower($tg_machine) . '.']);
        $tg_ids = implode(',', $tg_ids);
        $pdo->exec("DELETE FROM incident_updates WHERE incident_id IN (SELECT id FROM incidents WHERE monitor_id IN ({$tg_ids}))");
        foreach (['notification_log', 'monitor_events', 'monitor_logs', 'incidents', 'vps_metrics', 'process_samples', 'alert_queue', 'monitor_users', 'user_subscriptions'] as $tg_table) {
            $pdo->exec("DELETE FROM {$tg_table} WHERE monitor_id IN ({$tg_ids})");
        }
        $pdo->exec("DELETE FROM monitors WHERE id IN ({$tg_ids})");
        $pdo->exec("DELETE FROM assets WHERE id = {$tg_asset}");
    }
    foreach (['alert_grouping', 'alert_confirm_failures'] as $tg_name) {
        bk_setting_set($pdo, $tg_name, $tg_alerts[$tg_name] ?? null);
    }

    // --- The way back ---
    $tg_play();
    $tg_asked();
    [$code, $tg_answer] = $tg_do('unlink');
    check('odpojení: chat se zapomene a dozví se to', [$code, $tg_answer['telegram']['name'] ?? null, $tg_row('telegram_chat_id, telegram_name, telegram_linked_at'), $tg_asked()],
        [200, null, [null, null, null], [['sendMessage', '777000111', '<b>🔌 Telegram is no longer linked to the account telegram_test</b>']]]);
    check('podruhé už není co', [$tg_do('unlink')[0], $tg_do('test')[0], $tg_asked()], [200, 409, []]);
    check('audit: odpojil ho účet sám', $pdo->query("SELECT action, actor_username FROM audit_log ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM), ['telegram_unlinked', 'telegram_test']);
    check('bez chatu sloupec Telegramu v odběrech není', array_key_exists('telegram', $tg_subs()), false);
    $tg_save(['email' => 1], ['telegram' => 1]);
    check('odběr uložený bez něj o něm nic neříká, takže po propojení píše', $pdo->query("SELECT email_notifications, telegram_notifications FROM user_subscriptions WHERE user_id = {$tg_user}")->fetch(PDO::FETCH_NUM), [1, null]);
    // Without a session, or as a link, none of it does anything.
    foreach (['link_start', 'link_check', 'unlink', 'switch', 'test'] as $tg_what) {
        check("telegram_{$tg_what}: jen přihlášený a jen POST", [api_post($base, "action=telegram_{$tg_what}", [], (string)tempnam(sys_get_temp_dir(), 'bk_test_tg'), '')[0], api_get_auth($base, "action=telegram_{$tg_what}", $tg_jar)[0]], [403, 405]);
    }
} finally {
    if (is_resource($tg_process)) {
        proc_terminate($tg_process);
        proc_close($tg_process);
    }
    foreach (['telegram_bot_token', 'telegram_chat_id'] as $tg_name) {
        bk_setting_set($pdo, $tg_name, $tg_settings[$tg_name] ?? null);
    }
    $pdo->exec("DELETE FROM notification_log WHERE recipient IN ('777000111', '777000222')");
    api_post($base, 'action=delete_user', ['id' => $tg_user], $cookie_jar);
    array_map(fn (string $file): bool => @unlink($file), [$tg_state, $tg_log, $tg_jar, $bk_test_telegram_api]);
}

// =======================================================================
// What one alert looks like on every channel.
//
// Outages that come together go out in one message (below). An outage that
// comes alone keeps the message it had before that, so its exact words are
// here: every channel, every row of the outgoing log and the incident. When
// one of these checks fails, a single alert has changed.
// =======================================================================
/**
 * Copies of $entries in a namespace of their own, where nothing can be sent
 * and date() reads $GLOBALS['bk_test_now']. The five functions that talk to
 * the network are replaced there. They write down what they were given, by
 * channel, in $GLOBALS['bk_test_sent'], and take it all, or none of it while
 * $GLOBALS['bk_test_refused'] is true. A mail with $GLOBALS['bk_test_breaks']
 * in its subject ends in an exception.
 *
 * Every function between an entry and a replaced one is copied as well. It is
 * found by its calls, so one that a later change puts in between is covered
 * too and does not get to the real sender. An entry is copied in any case.
 *
 * @param list<string> $entries
 * @return string the prefix to call the copies by, as bk_test_load_pinned() has it
 */
function bk_test_load_alerts(string $root, array $entries): string {
    $ns = 'BkTestAlerts';
    eval(<<<'PHP'
        namespace BkTestAlerts;
        function date(string $format, ?int $at = null): string {
            return \date($format, $at ?? $GLOBALS['bk_test_now']);
        }
        /** Whether the channel took it, and in the globals what its sender leaves there for the log. */
        function took(string $sender, array $taken, array $refused): bool {
            foreach ($GLOBALS['bk_test_refused'] ? $refused : $taken as $what => $value) {
                $GLOBALS["last_{$sender}_{$what}"] = $value;
            }
            return !$GLOBALS['bk_test_refused'];
        }
        function bk_deliver_email($to, $subject, $html, array $headers = []): bool {
            if (isset($GLOBALS['bk_test_breaks']) && \str_contains($subject, $GLOBALS['bk_test_breaks'])) {
                throw new \RuntimeException('The mail library failed');
            }
            $GLOBALS['bk_test_sent']['email'][] = [$to, $subject, $html, $headers];
            return took('mail', ['delivery' => 'sent', 'method' => 'smtp', 'reply' => '250 ok', 'error' => ''],
                ['delivery' => 'failed', 'method' => null, 'reply' => null, 'error' => 'Mailbox full']);
        }
        function send_sms($phone, $text): bool {
            $GLOBALS['bk_test_sent']['sms'][] = [$phone, $text];
            return took('sms', ['error' => null], ['error' => 'Twilio HTTP 400']);
        }
        function bk_callmebot_request(string $url): array {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            $GLOBALS['bk_test_sent']['whatsapp'][] = [$query['phone'], $query['text'], $query['apikey']];
            [$code, $body] = $GLOBALS['bk_test_refused'] ? [209, ''] : [200, 'Message queued'];
            return ['code' => $code, 'body' => $body, 'errno' => 0, 'error' => '', 'sent' => true];
        }
        function bk_telegram_request(string $url, array $params): array {
            $GLOBALS['bk_test_sent']['telegram'][] = [$url, $params];
            [$code, $body] = $GLOBALS['bk_test_refused'] ? [403, '{"ok":false,"description":"Forbidden: bot was blocked by the user"}'] : [200, '{"ok":true}'];
            return ['code' => $code, 'body' => $body, 'errno' => 0, 'error' => '', 'sent' => true];
        }
        function send_webhook_post($url, $payload_json): bool {
            preg_match('/discord|slack|pushover|pagerduty/', $url, $channel);
            $GLOBALS['bk_test_sent'][$channel[0] ?? $url][] = [$url, json_decode($payload_json, true)];
            // Slack does not refuse, it gives no answer.
            return took('webhook', ['delivery' => 'sent', 'error' => null], $channel === ['slack']
                ? ['delivery' => 'unknown', 'error' => 'Operation timed out'] : ['delivery' => 'failed', 'error' => 'HTTP 403']);
        }
        PHP);
    $source = implode("\n", array_map('file_get_contents', glob($root . '/*.php') ?: []));
    preg_match_all('/^function (\w+)\s*\(.*?^}/ms', $source, $found);
    $code = array_combine($found[1], $found[0]);
    $leads = array_fill_keys(['date', 'bk_deliver_email', 'send_sms', 'bk_callmebot_request', 'bk_telegram_request', 'send_webhook_post'], true);
    $copy = function (string $name) use (&$copy, &$leads, $code, $entries, $ns, $root): bool {
        if (!isset($leads[$name]) && isset($code[$name])) {
            // True until it is known, for functions that call each other.
            $leads[$name] = true;
            preg_match_all('/\b\w+(?=\()/', $code[$name], $calls);
            $leads[$name] = in_array(true, array_map($copy, array_diff(array_unique($calls[0]), [$name])), true);
            if ($leads[$name] || in_array($name, $entries, true)) {
                eval("namespace {$ns}; use Closure, DateTimeImmutable, DateTimeZone, Exception, InvalidArgumentException, PDO, PDOException, PDOStatement, RuntimeException, Throwable; "
                    . str_replace('__DIR__', var_export($root, true), $code[$name]));
            }
        }
        return $leads[$name] ?? false;
    };
    array_map($copy, $entries);
    return $ns . '\\';
}

$pin_ns = bk_test_load_alerts($root, ['trigger_notifications', 'bk_alert_flush', 'bk_alerts_held', 'send_digest_report', 'bk_digest_cron', 'bk_release_tell']);
$pin_settings = $GLOBALS['system_settings'];
$pin_proxy = getenv('https_proxy');
$pin_sql_mode = $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
// Some servers read "text" in double quotes as the name of a column. A query
// that uses them fails there after the alerts were claimed, and none goes out.
$pdo->exec("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',ANSI_QUOTES')");
$pdo->beginTransaction();
try {
    // Should a message still get around the copies, it ends at a closed port of this machine.
    putenv('https_proxy=http://127.0.0.1:1');
    // The alerts of an agent are switched off, which must not silence an outage.
    $pin_bare = ['smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_user' => 'pin@example.test', 'smtp_pass' => 'x', 'email_lang' => 'en', 'agent_notifications_enabled' => '0'];
    $pin_full = $pin_bare + ['site_url' => 'https://status.example.test', 'site_title' => 'Stav & služby', 'sms_gateway_type' => 'twilio',
        'discord_webhook_url' => 'https://discord.example.test/shared', 'slack_webhook_url' => 'https://slack.example.test/shared',
        'telegram_bot_token' => 'shared', 'telegram_chat_id' => '-1001', 'pushover_user_key' => 'po-user', 'pushover_api_token' => 'po-token',
        'pagerduty_routing_key' => 'pd-key'];
    $GLOBALS['system_settings'] = $pin_full;
    $GLOBALS['bk_test_refused'] = false;

    $pin_monitor = function (array $with = []) use ($pdo): array {
        $with += ['name' => 'web_api <test>', 'type' => 'web', 'target' => 'https://web.example.test', 'port' => 8443, 'status' => 'up', 'sms_notifications' => 1];
        $pdo->prepare('INSERT INTO monitors SET ' . implode(' = ?, ', array_keys($with)) . ' = ?')->execute(array_values($with));
        return $pdo->query('SELECT * FROM monitors WHERE id = ' . $pdo->lastInsertId())->fetch(PDO::FETCH_ASSOC);
    };
    $pin_web = $pin_monitor();
    // Nobody but these three: an administrator, a user, and one whose
    // subscription outlived the access. The rollback returns the others.
    $pdo->exec("UPDATE users SET role = 'user'");
    foreach (['spravce' => ['admin', 'cs', 1], 'user' => ['user', 'en', 2], 'byvaly' => ['user', 'cs', 3]] as $pin_name => [$pin_role, $pin_lang, $pin_n]) {
        $pdo->prepare('INSERT INTO users SET username = ?, password_hash = ?, email = ?, role = ?, email_lang = ?, phone = ?, whatsapp_apikey = ?, sms_notifications = 1, whatsapp_notifications = 1')
            ->execute(["pin_{$pin_name}", 'x', "{$pin_name}@example.test", $pin_role, $pin_lang, "+42000000000{$pin_n}", "key{$pin_n}"]);
        $pin_user = (int)$pdo->lastInsertId();
        if ($pin_role !== 'admin') {
            $pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, email_notifications, sms_notifications, whatsapp_notifications) VALUES ({$pin_user}, {$pin_web['id']}, 1, 1, 1)");
        }
        if ($pin_name === 'user') {
            $pdo->exec("INSERT INTO monitor_users (monitor_id, user_id) VALUES ({$pin_web['id']}, {$pin_user})");
        }
    }
    // Two visitors who confirmed, the first with a language the mails do not
    // have, so Czech, and one who has not confirmed yet.
    $pdo->exec('DELETE FROM public_subscribers');
    $pdo->exec("INSERT INTO public_subscribers (email, lang, confirmed_at, unsubscribe_token) VALUES ('navstevnik@example.test', 'de', NOW(), 'token1'),
        ('visitor@example.test', 'en', NOW(), 'token2'), ('nepotvrzeny@example.test', 'cs', NULL, 'token3')");

    $pin_at = '2027-03-04 05:06:07';
    /**
     * Raises alerts ten seconds apart from $pin_at on and lets them go. Returns
     * what went out by channel and the new rows of the log, a message about
     * several monitors with the numbers of all of them.
     */
    $pin_raise = function (array $alerts, mixed ...$flush) use ($pdo, $pin_ns, &$pin_at): array {
        $GLOBALS['bk_test_sent'] = [];
        $GLOBALS['bk_test_now'] = strtotime($pin_at);
        $last = (int)$pdo->query('SELECT MAX(id) FROM notification_log')->fetchColumn();
        foreach ($alerts as [$monitor, $status, $reason]) {
            ($pin_ns . 'trigger_notifications')($pdo, $monitor, $status, $reason);
            // A message says when the state changed, not when it was sent.
            $GLOBALS['bk_test_now'] += 10;
        }
        ($pin_ns . 'bk_alert_flush')($pdo, ...$flush);
        return [$GLOBALS['bk_test_sent'], $pdo->query("SELECT CONCAT_WS(' ', COALESCE(monitor_id, (SELECT GROUP_CONCAT(g.monitor_id ORDER BY g.monitor_id SEPARATOR '+')
                FROM notification_log_monitors g WHERE g.log_id = n.id)), status, channel, recipient, kind, ok, delivery, method, provider_reply, error_message, subject)
            FROM notification_log n WHERE id > {$last} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)];
    };
    /** One alert, and with it the incidents of its monitor. */
    $pin_alert = function (array $monitor, string $status, ?string $reason) use ($pdo, $pin_raise): array {
        return [...$pin_raise([[$monitor, $status, $reason]]),
            $pdo->query("SELECT CONCAT_WS(' | ', i.title, i.impact, i.status, IF(i.resolved_at IS NULL, 'open', 'closed'), u.status, u.message)
                FROM incidents i LEFT JOIN incident_updates u ON u.incident_id = i.id WHERE i.monitor_id = {$monitor['id']} ORDER BY u.id")->fetchAll(PDO::FETCH_COLUMN)];
    };
    $pin_log = fn (int $id, string $status, array $rows): array => array_map(fn (string $row): string => "{$id} {$status} {$row}", $rows);
    /** An alert mail as people see it: to whom, subject, the colour of its bar, label and boxes, words. The hash is for the rest, the markup. */
    $pin_read = function (array $mail): array {
        [$to, $subject, $html, $headers] = $mail;
        preg_match_all('/#\w{6}(?=; (?:overflow|margin-bottom|padding))/', $html, $accent);
        return [$to, $subject, array_values(array_unique($accent[0])), trim((string)preg_replace('/\s*\n\s*/', "\n", html_entity_decode(strip_tags($html)))), $headers, md5($html)];
    };
    $pin_letter = ['cs' => <<<'TXT'
        Stav & služby
        Stav & služby
        %s
        Upozorňujeme na změnu stavu vašeho monitorovaného serveru/služby.
        Název: web_api <test>
        Typ: WEB
        Cíl: https://web.example.test
        Čas změny: 04.03.2027 05:06:07%s
        Systém bude nadále monitorovat tuto službu a obdržíte další upozornění, jakmile se její stav změní.
        Tento e-mail odeslal monitoring automaticky.
        TXT, 'en' => <<<'TXT'
        Stav & služby
        Stav & služby
        %s
        We're notifying you about a status change on your monitored server/service.
        Name: web_api <test>
        Type: WEB
        Target: https://web.example.test
        Changed at: 04.03.2027 05:06:07%s
        The system will keep monitoring this service and you will receive another notification once its status changes.
        The monitoring sent this email automatically.
        TXT];
    $pin_visitors = ['navstevnik@example.test' => ['token1', '<p>%s</p><p><a href="https://status.example.test/app/public">Aktuální stav všech služeb: Stav &amp; služby</a></p>'
            . '<p style="color:#888;font-size:12px"><a href="https://status.example.test/app/unsubscribe?token=token1">Odhlásit odběr těchto upozornění</a></p>'],
        'visitor@example.test' => ['token2', '<p>%s</p><p><a href="https://status.example.test/app/public">Current status of all services: Stav &amp; služby</a></p>'
            . '<p style="color:#888;font-size:12px"><a href="https://status.example.test/app/unsubscribe?token=token2">Unsubscribe from these notifications</a></p>']];

    // The words of each alert, by channel.
    $pin_why = 'HTTP 500 z https://web.example.test/public_status, místo <html> přišlo „Chyba serveru“ a odpověď trvala 12,4 s, obvykle trvá 0,3 s';
    $pin_opened = ' | investigating | Automaticky detekován výpadek. Důvod: ' . $pin_why;
    foreach ([
        'down' => ['jeden výpadek', $pin_why, '#c1121f',
            'cs' => ['🔴 DOWN (Výpadek): web_api <test>', 'DOWN (Výpadek)', "\nPopis/Chyba: {$pin_why}", '2ac0df3734f5162248cfa5fcade03184'],
            'en' => ['🔴 DOWN (Outage): web_api <test>', 'DOWN (Outage)', "\nDescription/Error: {$pin_why}", '584fdd33b1418d4cc1ef67471a3a15dc'],
            'public' => ['navstevnik@example.test' => ['Výpadek: web_api <test>', 'Služba web_api &lt;test&gt; je mimo provoz. Pracujeme na tom.'],
                'visitor@example.test' => ['Outage: web_api <test>', 'The service web_api &lt;test&gt; is down. We are on it.']],
            'sms' => '🔴 Monitor web_api <test> je DOWN (Výpadek). Čas: 04.03.2027 05:06:07. Chyba: HTTP 500 z https://web.example.test/public_status, místo <html> přišlo „Chyba serveru“ a odpověď tr…',
            'discord' => [15073280, "**Monitor:** web_api <test>\n**Status:** DOWN (Výpadek)\n**Čas:** 04.03.2027 05:06:07\n**Detaily:** {$pin_why}"],
            'slack' => "🔴 *Blood Kings Alert*:\n*Monitor:* web_api &lt;test&gt;\n*Status:* DOWN (Výpadek)\n*Čas:* 04.03.2027 05:06:07\n*Detaily:* " . str_replace('<html>', '&lt;html&gt;', $pin_why),
            'telegram' => "🔴 *Blood Kings Alert*:\n*Monitor:* web\_api <test>\n*Status:* DOWN (Výpadek)\n*Čas:* 04.03.2027 05:06:07\n*Detaily:* "
                . 'HTTP 500 z https://web.example.test/public\_status, místo <html> přišlo „Chyba serveru“ a odpověď trvala 12,4 s, obvykle trvá 0,3 s',
            'push' => [1, "🔴 Monitor web_api <test> je DOWN (Výpadek). {$pin_why}"],
            'pager' => ['trigger', 'error'],
            'incident' => ["Výpadek: web_api <test> | major | investigating | open{$pin_opened}"]],
        'maintenance' => ['jedna údržba', 'Výměna disku (do 05.03.2027 06:00)', '#f39c12',
            'cs' => ['⚠️ ÚDRŽBA (Plánovaná odstávka): web_api <test>', 'ÚDRŽBA (Plánovaná odstávka)', "\nPopis/Chyba: Výměna disku (do 05.03.2027 06:00)", '297abf98173aa3dcd01d319ad6ade5d0'],
            'en' => ['⚠️ MAINTENANCE (Scheduled downtime): web_api <test>', 'MAINTENANCE (Scheduled downtime)', "\nDescription/Error: Výměna disku (do 05.03.2027 06:00)", '89da0fcd3ea2b0d3d9cd31aa923f5cc4'],
            'public' => [],
            'sms' => '⚠️ Monitor web_api <test> byl přepnut do režimu plánované údržby. Důvod: Výměna disku (do 05.03.2027 06:00)',
            'discord' => [15965202, "**Monitor:** web_api <test>\n**Status:** ÚDRŽBA (Plánovaná odstávka)\n**Čas:** 04.03.2027 05:06:07\n**Detaily:** Výměna disku (do 05.03.2027 06:00)"],
            'slack' => "⚠️ *Blood Kings Alert*:\n*Monitor:* web_api &lt;test&gt;\n*Status:* ÚDRŽBA (Plánovaná odstávka)\n*Čas:* 04.03.2027 05:06:07\n*Detaily:* Výměna disku (do 05.03.2027 06:00)",
            'telegram' => "⚠️ *Blood Kings Alert*:\n*Monitor:* web\_api <test>\n*Status:* ÚDRŽBA (Plánovaná odstávka)\n*Čas:* 04.03.2027 05:06:07\n*Detaily:* Výměna disku (do 05.03.2027 06:00)",
            'push' => [0, '⚠️ Monitor web_api <test> je ÚDRŽBA (Plánovaná odstávka). Výměna disku (do 05.03.2027 06:00)'],
            'pager' => null,
            'incident' => ["Výpadek: web_api <test> | major | investigating | open{$pin_opened}"]],
        // A check that passes gives no reason.
        'up' => ['jeden návrat', null, '#1ec773',
            'cs' => ['🟢 ONLINE (Zpět v provozu): web_api <test>', 'ONLINE (Zpět v provozu)', '', '1a0e77dbbebad7e69fb2935fccefd15d'],
            'en' => ['🟢 ONLINE (Back up): web_api <test>', 'ONLINE (Back up)', '', 'c63488dd76bdfb6278a1982a93089173'],
            'public' => ['navstevnik@example.test' => ['Obnoveno: web_api <test>', 'Služba web_api &lt;test&gt; je zpět v provozu.'],
                'visitor@example.test' => ['Recovered: web_api <test>', 'The service web_api &lt;test&gt; is back up.']],
            'sms' => '🟢 Monitor web_api <test> je ONLINE (Zpět v provozu). Čas: 04.03.2027 05:06:07.',
            'discord' => [3066993, "**Monitor:** web_api <test>\n**Status:** ONLINE (Zpět v provozu)\n**Čas:** 04.03.2027 05:06:07"],
            'slack' => "🟢 *Blood Kings Alert*:\n*Monitor:* web_api &lt;test&gt;\n*Status:* ONLINE (Zpět v provozu)\n*Čas:* 04.03.2027 05:06:07",
            'telegram' => "🟢 *Blood Kings Alert*:\n*Monitor:* web\_api <test>\n*Status:* ONLINE (Zpět v provozu)\n*Čas:* 04.03.2027 05:06:07",
            'push' => [0, '🟢 Monitor web_api <test> je ONLINE (Zpět v provozu).'],
            'pager' => ['resolve', 'info'],
            'incident' => ["Výpadek: web_api <test> | major | resolved | closed{$pin_opened}",
                'Výpadek: web_api <test> | major | resolved | closed | resolved | Monitor je opět dostupný - incident uzavřen automaticky.']],
    ] as $pin_status => $pin) {
        [$pin_label, $pin_reason, $pin_colour] = $pin;
        [$pin_sent, $pin_rows, $pin_incident] = $pin_alert($pin_web, $pin_status, $pin_reason);
        foreach (['cs' => ['správci česky', 'spravce@example.test'], 'en' => ['uživateli anglicky', 'user@example.test']] as $pin_lang => [$pin_who, $pin_to]) {
            [$pin_subject, $pin_state, $pin_error, $pin_hash] = $pin[$pin_lang];
            check("{$pin_label}: e-mail {$pin_who}", $pin_read($pin_sent['email'][$pin_lang === 'cs' ? 0 : 1] ?? ['', '', '', []]),
                [$pin_to, $pin_subject, [$pin_colour], sprintf($pin_letter[$pin_lang], $pin_state, $pin_error), [], $pin_hash]);
        }
        // The public mail says which service and what happened, never why.
        $pin_public = [];
        foreach ($pin['public'] as $pin_to => [$pin_subject, $pin_sentence]) {
            [$pin_token, $pin_page] = $pin_visitors[$pin_to];
            $pin_public[] = [$pin_to, $pin_subject, sprintf($pin_page, $pin_sentence), ['List-Unsubscribe' => "<https://status.example.test/app/unsubscribe?token={$pin_token}>"]];
        }
        check("{$pin_label}: e-maily veřejným odběratelům", array_slice($pin_sent['email'] ?? [], 2), $pin_public);
        $pin_wanted = [
            'sms' => [['+420000000001', $pin['sms']], ['+420000000002', $pin['sms']]],
            'whatsapp' => [['420000000001', $pin['sms'], 'key1'], ['420000000002', $pin['sms'], 'key2']],
            'discord' => [['https://discord.example.test/shared', ['embeds' => [['title' => 'Blood Kings Status Alert', 'description' => $pin['discord'][1], 'color' => $pin['discord'][0]]]]]],
            'slack' => [['https://slack.example.test/shared', ['text' => $pin['slack']]]],
            'telegram' => [[BK_TELEGRAM_API . '/botshared/sendMessage', ['chat_id' => '-1001', 'text' => $pin['telegram'], 'parse_mode' => 'Markdown']]],
            'pushover' => [['https://api.pushover.net/1/messages.json', ['token' => 'po-token', 'user' => 'po-user', 'title' => 'Blood Kings Alert: web_api <test>',
                'message' => $pin['push'][1], 'priority' => $pin['push'][0]]]],
        ];
        if ($pin['pager'] !== null) {
            $pin_wanted['pagerduty'] = [['https://events.pagerduty.com/v2/enqueue', ['routing_key' => 'pd-key', 'event_action' => $pin['pager'][0],
                'payload' => ['summary' => $pin['push'][1], 'severity' => $pin['pager'][1], 'source' => 'Blood Kings Monitoring'], 'dedup_key' => "bk-monitor-{$pin_web['id']}"]]];
        }
        foreach ($pin_wanted as $pin_channel => $pin_messages) {
            check("{$pin_label}: {$pin_channel}", $pin_sent[$pin_channel] ?? null, $pin_messages);
        }
        check("{$pin_label}: jiným kanálem nešlo nic", array_diff_key($pin_sent, $pin_wanted, ['email' => 1]), []);
        check("{$pin_label}: řádky v protokolu zpráv", $pin_rows, $pin_log($pin_web['id'], $pin_status, [
            "email spravce@example.test alert 1 sent smtp 250 ok {$pin['cs'][0]}", 'sms +420000000001 alert 1 sent', 'whatsapp +420000000001 alert 1 sent Message queued',
            "email user@example.test alert 1 sent smtp 250 ok {$pin['en'][0]}", 'sms +420000000002 alert 1 sent', 'whatsapp +420000000002 alert 1 sent Message queued',
            ...array_map(fn (array $mail): string => "email {$mail[0]} subscriber_broadcast 1 sent smtp 250 ok {$mail[1]}", $pin_public),
            'discord alert 1 sent', 'slack alert 1 sent', 'telegram -1001 alert 1 sent', 'pushover alert 1 sent',
            ...($pin['pager'] === null ? [] : ["pagerduty {$pin['pager'][0]} alert 1 sent"])]));
        check("{$pin_label}: incident", $pin_incident, $pin['incident']);
    }

    // A server that reports again adds a word to its recovery. The site has
    // no title in the settings from here on.
    unset($GLOBALS['system_settings']['site_title']);
    [$pin_sent] = $pin_alert($pin_web, 'up', 'Server opět komunikuje.');
    check('poznámku k návratu mají všechny kanály kromě SMS a WhatsApp', array_map(
        fn (array $messages): bool => str_contains((string)json_encode($messages[0], JSON_UNESCAPED_UNICODE), 'Server opět komunikuje.'), $pin_sent),
        ['email' => true, 'sms' => false, 'whatsapp' => false, 'discord' => true, 'slack' => true, 'telegram' => true, 'pushover' => true, 'pagerduty' => true]);
    check_true('web bez názvu se veřejným odběratelům představí jako Blood Kings Monitoring', str_contains($pin_sent['email'][2][2] ?? '', 'služeb: Blood Kings Monitoring</a>'));
    check('správci jako Blood Kings Status a poznámka k návratu není v e-mailu chyba', preg_match_all('/^(?:Blood Kings Status|Popis: Server opět komunikuje\.)$/m', $pin_read($pin_sent['email'][0])[3]), 3);

    // What a person switched off, or has no number or address for, does not
    // come. In the log theirs are the rows after the administrator's three and
    // before the last seven. The user has no language of their own now, the
    // global one is English too, and the SMS goes through the other gateway.
    $GLOBALS['system_settings']['sms_gateway_type'] = 'smsbrana';
    $pin_switches = $pdo->prepare("UPDATE user_subscriptions s JOIN users u ON u.id = s.user_id SET u.email_lang = NULL,
        s.email_notifications = ?, s.sms_notifications = ?, s.whatsapp_notifications = ?, u.phone = ?, u.email = ? WHERE u.username = 'pin_user'");
    $pin_mail = 'email user@example.test alert 1 sent smtp 250 ok 🔴 DOWN (Outage): web_api <test>';
    foreach ([
        'všechno, ale bez čísla' => [[1, 1, 1, null, 'user@example.test'], [$pin_mail, 'whatsapp alert 0 failed No CallMeBot key or phone number for this recipient.']],
        'všechno, ale bez adresy' => [[1, 1, 1, '+420000000002', ''], ['sms +420000000002 alert 1 sent', 'whatsapp +420000000002 alert 1 sent Message queued']],
        'jen e-mail' => [[1, 0, 0, '+420000000002', 'user@example.test'], [$pin_mail]],
        'jen SMS' => [[0, 1, 0, '+420000000002', 'user@example.test'], ['sms +420000000002 alert 1 sent']],
        'jen WhatsApp' => [[0, 0, 1, '+420000000002', 'user@example.test'], ['whatsapp +420000000002 alert 1 sent Message queued']],
        'zase všechno' => [[1, 1, 1, '+420000000002', 'user@example.test'], [$pin_mail, 'sms +420000000002 alert 1 sent', 'whatsapp +420000000002 alert 1 sent Message queued']],
    ] as $pin_label => [$pin_set, $pin_theirs]) {
        $pin_switches->execute($pin_set);
        check("co má uživatel u monitoru zapnuté: {$pin_label}", array_slice($pin_alert($pin_web, 'down', 'HTTP 500')[1], 3, -7), $pin_log($pin_web['id'], 'down', $pin_theirs));
    }

    $GLOBALS['bk_test_refused'] = true;
    [, $pin_rows, $pin_incident] = $pin_alert($pin_web, 'down', 'HTTP 500');
    $GLOBALS['bk_test_refused'] = false;
    check('nový výpadek otevře nový incident, další zprávy o něm už žádný', array_slice($pin_incident, 2),
        ['Výpadek: web_api <test> | major | investigating | open | investigating | Automaticky detekován výpadek. Důvod: HTTP 500']);
    check('co kanál nevezme, je v protokolu jako neodeslané nebo nepotvrzené, i s důvodem', $pin_rows, $pin_log($pin_web['id'], 'down', [
        'email spravce@example.test alert 0 failed Mailbox full 🔴 DOWN (Výpadek): web_api <test>', 'sms +420000000001 alert 0 failed Twilio HTTP 400',
        'whatsapp +420000000001 alert 0 failed CallMeBot 209: Quota exceeded or banned',
        'email user@example.test alert 0 failed Mailbox full 🔴 DOWN (Outage): web_api <test>', 'sms +420000000002 alert 0 failed Twilio HTTP 400',
        'whatsapp +420000000002 alert 0 failed CallMeBot 209: Quota exceeded or banned',
        'email navstevnik@example.test subscriber_broadcast 0 failed Mailbox full Výpadek: web_api <test>',
        'email visitor@example.test subscriber_broadcast 0 failed Mailbox full Outage: web_api <test>',
        'discord alert 0 failed HTTP 403', 'slack alert 0 unknown Operation timed out', 'telegram -1001 alert 0 failed Forbidden: bot was blocked by the user',
        'pushover alert 0 failed HTTP 403', 'pagerduty trigger alert 0 failed HTTP 403']));

    // The own chat of an account, in the language of its reader. Whoever lost
    // the access hears nothing there either.
    $pdo->exec("UPDATE users SET telegram_chat_id = CASE username WHEN 'pin_spravce' THEN 501 WHEN 'pin_user' THEN 502 ELSE 503 END WHERE username LIKE 'pin\\_%'");
    /** What went to each chat, its first line and whether it is the shared kind of message. */
    $pin_chats = fn (array $sent): array => array_map(fn (array $m): array => [str_replace(BK_TELEGRAM_API, '', $m[0]), $m[1]['chat_id'], strtok($m[1]['text'], "\n"), $m[1]['parse_mode']], $sent['telegram'] ?? []);
    $pin_own = [['/botshared/sendMessage', '501', '<b>🔴 DOWN (Výpadek): web_api &lt;test&gt;</b>', 'HTML'], ['/botshared/sendMessage', '502', '<b>🔴 DOWN (Outage): web_api &lt;test&gt;</b>', 'HTML']];
    $pin_group = ['/botshared/sendMessage', '-1001', '🔴 *Blood Kings Alert*:', 'Markdown'];
    [$pin_sent, $pin_rows] = $pin_alert($pin_web, 'down', 'HTTP 500 <b>');
    check('vlastní chat: správci česky, uživateli anglicky, bývalému nic, a skupině jako dřív', $pin_chats($pin_sent), [...$pin_own, $pin_group]);
    check('vlastní chat: celá zpráva', $pin_sent['telegram'][1][1]['text'] ?? null, "<b>🔴 DOWN (Outage): web_api &lt;test&gt;</b>\nHTTP 500 &lt;b&gt;\n04.03.2027 05:06:07\nhttps://status.example.test/app/infrastructure/{$pin_web['id']}");
    check('vlastní chat: v protokolu má každý svůj řádek', array_values(preg_grep('/ telegram /', $pin_rows)), $pin_log($pin_web['id'], 'down', ['telegram 501 alert 1 sent', 'telegram 502 alert 1 sent', 'telegram -1001 alert 1 sent']));
    // The same bot into the same chat: once is enough, whether it is the shared
    // address or the monitor's own, and it is the reader's own message that
    // comes. Where the alert goes elsewhere, the own chat must still hear it.
    $pin_moved = function (?string $token, ?string $chat) use ($pdo, $pin_web): array {
        $pdo->prepare('UPDATE monitors SET telegram_bot_token = ?, telegram_chat_id = ? WHERE id = ?')->execute([$token, $chat, $pin_web['id']]);
        return $pin_web;
    };
    $GLOBALS['system_settings']['telegram_chat_id'] = '501';
    check('vlastní chat je i společný: správci jedna zpráva, a to jeho', $pin_chats($pin_alert($pin_web, 'down', 'HTTP 500')[0]), $pin_own);
    $GLOBALS['bk_test_refused'] = true;
    check('když ji Telegram odmítne, zkusí to i společná', $pin_chats($pin_alert($pin_web, 'down', 'HTTP 500')[0]), [...$pin_own, ['/botshared/sendMessage', '501'] + $pin_group]);
    $GLOBALS['bk_test_refused'] = false;
    $pin_other = $pin_monitor(['name' => 'Bez odběru', 'target' => 'https://bez.example.test', 'port' => null, 'status' => 'down']);
    $pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, telegram_notifications) SELECT id, {$pin_other['id']}, 0 FROM users WHERE username = 'pin_spravce'");
    check('o čem se v něm účet slyšet nechce, řekne tam společná zpráva, a o ničem jiném', array_map(fn (array $m): array => [$m[1]['chat_id'], $m[1]['parse_mode'], str_contains($m[1]['text'], 'web'), str_contains($m[1]['text'], 'Bez odběru')],
        $pin_raise([[$pin_web, 'down', 'HTTP 500'], [$pin_other, 'down', 'HTTP 500']])[0]['telegram'] ?? []), [['501', 'HTML', true, false], ['502', 'HTML', true, false], ['501', 'Markdown', false, true]]);
    $pdo->exec("DELETE FROM monitors WHERE id = {$pin_other['id']}");
    $pdo->exec("UPDATE users SET telegram_chat_id = 501 WHERE username = 'pin_user'");
    check('dva účty se stejným chatem: jedna zpráva', $pin_chats($pin_alert($pin_web, 'down', 'HTTP 500')[0]), [$pin_own[0]]);
    $pdo->exec("UPDATE users SET telegram_chat_id = 502 WHERE username = 'pin_user'");
    // After the quiet hours one monitor may have two kinds of news in one
    // message. What an agent says is for administrators, so for anybody else
    // it is the shared message that says it there.
    $GLOBALS['system_settings'] = ['telegram_chat_id' => '502', 'quiet_hours_enabled' => '1', 'agent_notifications_enabled' => '1'] + $pin_full;
    $pin_raise([[$pin_web, 'latency_degraded', 'Odezva 2 s'], [$pin_web, 'storage_warning', 'Disk sda']]);
    $pin_at = '2027-03-04 08:00:00';
    check('ráno dvě zprávy o jednom monitoru: co účet slyšet nemá, řekne do jeho chatu ta společná', array_map(fn (array $m): array => [$m[1]['chat_id'], $m[1]['parse_mode'], str_contains($m[1]['text'], 'Odezva 2 s'), str_contains($m[1]['text'], 'Disk sda')],
        $pin_raise([], 0, true)[0]['telegram'] ?? []), [['501', 'HTML', true, true], ['502', 'HTML', true, false], ['502', 'Markdown', false, true]]);
    $pin_at = '2027-03-04 05:06:07';
    $GLOBALS['system_settings'] = ['telegram_chat_id' => '501'] + $pin_full;
    check('monitor má svou skupinu: do vlastního chatu píše dál', $pin_chats($pin_alert($pin_moved('own', '-2002'), 'down', 'HTTP 500')[0]),
        [...$pin_own, ['/botown/sendMessage', '-2002'] + $pin_group]);
    $GLOBALS['system_settings']['telegram_chat_id'] = '-1001';
    check('monitor píše přímo do vlastního chatu správce: jedna zpráva, a to jeho', $pin_chats($pin_alert($pin_moved(null, '501'), 'down', 'HTTP 500')[0]), $pin_own);
    $pin_moved(null, null);
    $pdo->exec("UPDATE users SET telegram_notifications = 0 WHERE username = 'pin_spravce'");
    $pdo->exec("UPDATE user_subscriptions s JOIN users u ON u.id = s.user_id SET s.telegram_notifications = 0 WHERE u.username = 'pin_user'");
    check('vypnuto v profilu i u monitoru: jen skupina', $pin_chats($pin_alert($pin_web, 'down', 'HTTP 500')[0]), [$pin_group]);
    $pdo->exec("UPDATE users SET telegram_chat_id = NULL, telegram_notifications = 1 WHERE username LIKE 'pin\\_%'");

    // The monitor's own address wins, channel by channel. These two are not on
    // the public page and nobody subscribed to them.
    foreach ([
        'Discord, Slack i Telegram' => [['discord_webhook_url' => 'https://discord.example.test/own', 'slack_webhook_url' => 'https://slack.example.test/own',
            'telegram_bot_token' => 'own', 'telegram_chat_id' => '-2002'],
            ['https://discord.example.test/own', 'https://slack.example.test/own', BK_TELEGRAM_API . '/botown/sendMessage', '-2002']],
        'jen Slack' => [['slack_webhook_url' => 'https://slack.example.test/own', 'port' => null],
            ['https://discord.example.test/shared', 'https://slack.example.test/own', BK_TELEGRAM_API . '/botshared/sendMessage', '-1001']],
    ] as $pin_label => [$pin_own, $pin_addresses]) {
        [$pin_sent] = $pin_alert($pin_monitor($pin_own + ['is_public' => 0]), 'down', 'HTTP 500');
        check("vlastní adresa monitoru místo společné: {$pin_label}", [...array_column($pin_sent['discord'] ?? [], 0), ...array_column($pin_sent['slack'] ?? [], 0),
            ...array_column($pin_sent['telegram'] ?? [], 0), ...array_column(array_column($pin_sent['telegram'] ?? [], 1), 'chat_id')], $pin_addresses);
        check("a mimo veřejnou stránku a bez odběrů dostane e-mail jen správce: {$pin_label}", array_column($pin_sent['email'] ?? [], 0), ['spravce@example.test']);
    }
    // The last one has no port.
    check_true('cíl bez portu je v e-mailu jen adresa', str_contains($pin_read($pin_sent['email'][0] ?? ['', '', '', []])[3], "\nCíl: https://web.example.test\n"));
    // TeamSpeak's column holds the ServerQuery port, and nobody joins there.
    [$pin_sent] = $pin_alert($pin_monitor(['type' => 'teamspeak', 'target' => 'ts.example.test:9988', 'port' => 10011, 'is_public' => 0]), 'down', 'Neodpovídá');
    check_true('u TeamSpeaku je v e-mailu hlasový port z cíle, ne ServerQuery', str_contains($pin_read($pin_sent['email'][0] ?? ['', '', '', []])[3], "\nCíl: ts.example.test:9988\n"));

    $GLOBALS['system_settings'] = $pin_bare + ['telegram_bot_token' => 'half', 'pushover_user_key' => 'half'];
    foreach (['down' => 'Outage', 'up' => 'Recovered'] as $pin_status => $pin_word) {
        [$pin_sent, $pin_rows] = $pin_alert($pin_web, $pin_status, 'HTTP 500');
        check("co není nastavené, nebo jen napůl, se nezkouší, a bez adresy webu nejde nic veřejným odběratelům: {$pin_status}", [array_map('count', $pin_sent), array_slice($pin_rows, 4)],
            [['email' => 2, 'whatsapp' => 2], $pin_log($pin_web['id'], $pin_status, ['email subscriber_broadcast 0 failed Not sent to subscribers: '
                . "the site address (site_url) is missing in the settings, the links would lead to localhost. {$pin_word}: web_api <test>"])]);
    }

    // --- What to do on the server ----------------------------------------
    // The agent says that its broker does not run, so the server does. Of the
    // TeamSpeak, checked from outside, nobody knows anything of the kind yet.
    $GLOBALS['system_settings'] = $pin_full;
    $pdo->exec("INSERT INTO assets (name) VALUES ('Stroj')");
    $ad_host = ['asset_id' => (int)$pdo->lastInsertId(), 'port' => null, 'is_public' => 1];
    $ad_now = $pdo->query('SELECT NOW()')->fetchColumn();
    $ad_server = $pin_monitor($ad_host + ['name' => 'Stroj <01>', 'type' => 'vps', 'target' => 'stroj01', 'last_details' => json_encode(['agent_last_seen' => time() - 60])]);
    $ad_broker = $pin_monitor($ad_host + ['name' => 'Broker', 'type' => 'agent_service', 'target' => 'mosquitto', 'status' => 'down', 'last_status_change' => $ad_now, 'last_checked' => $ad_now]);
    $ad_voice = $pin_monitor($ad_host + ['name' => 'Hlas', 'type' => 'teamspeak', 'target' => 'hlas.example.test', 'status' => 'down', 'last_status_change' => $ad_now, 'last_checked' => $ad_now]);
    $ad_hears = function (string $who, array ...$monitors) use ($pdo): void {
        foreach ($monitors as $monitor) {
            $pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, email_notifications, sms_notifications, whatsapp_notifications) SELECT id, {$monitor['id']}, 1, 1, 1 FROM users WHERE username = 'pin_{$who}'");
            $pdo->exec("INSERT INTO monitor_users (user_id, monitor_id) SELECT id, {$monitor['id']} FROM users WHERE username = 'pin_{$who}'");
        }
    };
    $ad_hears('user', $ad_broker, $ad_voice);
    $pdo->exec("UPDATE users SET telegram_chat_id = CASE username WHEN 'pin_spravce' THEN 501 ELSE 502 END WHERE username IN ('pin_spravce', 'pin_user')");
    /** The advice in each e-mail and in each chat, with who it went to, and the channels that say anything of it beside those. */
    $ad_said = function (array $sent): array {
        $said = [];
        foreach ($sent['email'] ?? [] as [$to, , $html]) {
            $said[$to] = preg_match_all('/<strong>(?:Co s tím|What to do):<\/strong> ([^<]+)<br>/u', $html, $found) ? array_map('html_entity_decode', $found[1]) : [];
        }
        foreach ($sent['telegram'] ?? [] as [, $message]) {
            $said[$message['chat_id']] = array_map('html_entity_decode', array_values(preg_grep('/^(?:Server|Router) /', explode("\n", $message['text']))));
        }
        $rest = [array_filter($sent['email'] ?? [], fn (array $m): bool => str_contains($m[0], 'vstevnik') || str_contains($m[0], 'visitor')),
            array_filter($sent['telegram'] ?? [], fn (array $m): bool => $m[1]['chat_id'] === '-1001'), array_diff_key($sent, ['email' => 1, 'telegram' => 1])];
        return array_filter($said) + ['jinde' => preg_match('/Stroj|restart|běží|running/u', (string)json_encode($rest, JSON_UNESCAPED_UNICODE))];
    };
    $ad_cs = 'běží, ale tahle služba ne. Je potřeba ji restartovat přímo na serveru.';
    $ad_en = "is running, but this service isn't. It has to be restarted directly on the server.";
    [$sent] = $pin_raise([[$ad_broker, 'down', 'mosquitto']]);
    check('služba pod agentem: co s tím ví e-mail a vlastní chat, uživatel bez jména serveru a jiný kanál nic', [$ad_said($sent), array_keys($sent)], [
        ['spravce@example.test' => ["Server Stroj <01> {$ad_cs}"], 'user@example.test' => ["Server {$ad_en}"], '501' => ["Server Stroj <01> {$ad_cs}"], '502' => ["Server {$ad_en}"], 'jinde' => 0],
        ['email', 'sms', 'whatsapp', 'telegram', 'discord', 'slack', 'pushover', 'pagerduty']]);
    check('a že jde o službu serveru, kterého se zpráva netýká, nikdo další nedostane', [array_column($sent['email'], 0), str_contains((string)json_encode($sent['email'][1], JSON_UNESCAPED_UNICODE), 'Stroj')],
        [['spravce@example.test', 'user@example.test', 'navstevnik@example.test', 'visitor@example.test'], false]);
    check('kontrola zvenku nic neví a nic neříká', $ad_said($pin_raise([[$ad_voice, 'down', 'Timeout']])[0]), ['jinde' => 0]);
    check('obě služby v jedné zprávě: rada jen u té, o které se ví', $ad_said($pin_raise([[$ad_voice, 'down', 'Timeout'], [$ad_broker, 'down', 'mosquitto']])[0]), [
        'spravce@example.test' => ["Server Stroj <01> {$ad_cs}"], 'user@example.test' => ["Server {$ad_en}"], '501' => ["Server Stroj <01> {$ad_cs}"], '502' => ["Server {$ad_en}"], 'jinde' => 0]);
    $GLOBALS['system_settings']['telegram_chat_id'] = '501';
    check('i když má správce za svůj chat ten společný', $ad_said($pin_raise([[$ad_broker, 'down', 'mosquitto']])[0])['501'] ?? null, ["Server Stroj <01> {$ad_cs}"]);
    $GLOBALS['system_settings']['telegram_chat_id'] = '-1001';
    $ad_itself = fn (string $since): array => [$pdo->exec("UPDATE monitors SET restart_service = 'mosquitto', last_status_change = NOW() - INTERVAL {$since} WHERE id = {$ad_broker['id']}"),
        array_keys($ad_said($pin_raise([[$ad_broker, 'down', 'mosquitto']])[0]))];
    check('kterou monitoring restartuje sám, o té radí až po hodině, kdy to nepomohlo', [$ad_itself('0 MINUTE'), $ad_itself('2 HOUR')], [[1, ['jinde']], [1, ['spravce@example.test', 'user@example.test', 501, 502, 'jinde']]]);
    $pdo->exec("UPDATE monitors SET restart_service = NULL WHERE id = {$ad_broker['id']}");
    check('u návratu žádná rada není', $ad_said($pin_raise([[$ad_broker, 'up', null]])[0]), ['jinde' => 0]);
    $ad_hears('user', $ad_server);
    check('kdo se dozvídá i o serveru, má v radě jeho jméno', $ad_said($pin_raise([[$ad_broker, 'down', 'mosquitto']])[0])['user@example.test'] ?? null, ["Server Stroj <01> {$ad_en}"]);
    // The server's own outage. Its reason says what to check when it is silent.
    $ad_own = function (int $heard, string $reason) use ($pdo, $ad_server, $ad_said, $pin_raise): array {
        $pdo->prepare("UPDATE monitors SET status = 'down', last_status_change = NOW(), last_details = ? WHERE id = ?")
            ->execute([json_encode(['agent_last_seen' => time() - $heard]), $ad_server['id']]);
        return $ad_said($pin_raise([[$ad_server, 'down', $reason]])[0])['spravce@example.test'] ?? [];
    };
    check('výpadek samotného serveru: že běží, když mu jen chybí proces, a jinak nic navíc', [$ad_own(60, 'Chybí běžící proces: nginx'), $ad_own(7200, 'Agent serveru neodpovídá')],
        [['Server běží, jen mu chybí hlídaný proces. Je potřeba ho spustit přímo na serveru.'], []]);
    // The agent has gone silent and its server is down.
    $pdo->prepare("UPDATE monitors SET status = 'down', last_details = ? WHERE id = ?")->execute([json_encode(['agent_last_seen' => time() - 7200]), $ad_server['id']]);
    $pdo->exec("UPDATE monitors SET last_checked = NOW() - INTERVAL 2 HOUR, last_status_change = NOW() - INTERVAL 1 HOUR WHERE id IN ({$ad_server['id']}, {$ad_broker['id']}, {$ad_voice['id']})");
    check('služba serveru, který je celý dole: že je dole s ním', $ad_said($pin_raise([[$ad_voice, 'down', 'Timeout']])[0])['spravce@example.test'] ?? null,
        ['Server Stroj <01> má výpadek, a s ním i tahle služba. Nejdřív je potřeba zprovoznit server.']);
    $pdo->exec("UPDATE users SET telegram_chat_id = NULL WHERE username LIKE 'pin\\_%'");
    $pdo->exec("UPDATE monitors SET status = 'up' WHERE id IN ({$ad_server['id']}, {$ad_broker['id']}, {$ad_voice['id']})");

    // --- Alerts that come together ---------------------------------------
    // One message per receiver, and in it only what that receiver is to hear.
    $pin_errors = ini_set('error_log', '/dev/null');
    $GLOBALS['system_settings'] = ['agent_notifications_enabled' => '1'] + $pin_full;
    $together_say = function (string $status, array $monitors) use ($pdo): void {
        $pdo->exec("UPDATE monitors SET status = '{$status}' WHERE id IN (" . implode(',', array_column($monitors, 'id')) . ')');
    };
    $shop = $pin_monitor(['name' => 'E-shop', 'target' => 'https://shop.example.test', 'port' => null]);
    $forum = $pin_monitor(['name' => 'Fórum & <wiki>', 'target' => 'https://forum.example.test', 'port' => null]);
    $router = $pin_monitor(['name' => 'Router_doma', 'type' => 'openwrt', 'target' => 'router.example.test', 'port' => null]);
    $game = $pin_monitor(['name' => 'Herní server', 'type' => 'port', 'target' => 'game.example.test', 'port' => 27015, 'discord_webhook_url' => 'https://discord.example.test/own']);
    $pin_uid = fn (string $name): int => (int)$pdo->query("SELECT id FROM users WHERE username = 'pin_{$name}'")->fetchColumn();
    // The user hears about the shop everywhere and about the forum by e-mail.
    // The former user still has a subscription to the shop.
    $pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, email_notifications, sms_notifications, whatsapp_notifications) VALUES
        ({$pin_uid('user')}, {$shop['id']}, 1, 1, 1), ({$pin_uid('user')}, {$forum['id']}, 1, 0, 0), ({$pin_uid('byvaly')}, {$shop['id']}, 1, 1, 1)");
    $pdo->exec("INSERT INTO monitor_users (monitor_id, user_id) VALUES ({$shop['id']}, {$pin_uid('user')}), ({$forum['id']}, {$pin_uid('user')})");
    $all = "{$shop['id']}+{$forum['id']}+{$router['id']}+{$game['id']}";

    $together_say('down', [$shop, $forum, $router, $game]);
    [$sent, $rows] = $pin_raise([[$shop, 'down', 'HTTP 503'], [$forum, 'down', 'HTTP 500 <html> & „chyba“'],
        [$router, 'down', 'Agent *_neodpovídá_ déle než 50 minut'], [$game, 'down', '']]);
    $mail = array_map($pin_read, $sent['email'] ?? []);
    check('spolu: správci přijde jeden e-mail o všech čtyřech', array_slice($mail[0] ?? [], 0, 5), ['spravce@example.test',
        '🔴 DOWN (Výpadek): E-shop, Fórum & <wiki>, Router_doma, Herní server', ['#c1121f'], <<<'TXT'
        Stav & služby
        Stav & služby
        DOWN (Výpadek)
        U více sledovaných serverů a služeb se najednou stejně změnil stav. Celkem: 4.
        Název: E-shop
        Typ: WEB
        Cíl: https://shop.example.test
        Čas změny: 04.03.2027 05:06:07
        Popis/Chyba: HTTP 503
        Název: Fórum & <wiki>
        Typ: WEB
        Cíl: https://forum.example.test
        Čas změny: 04.03.2027 05:06:17
        Popis/Chyba: HTTP 500 <html> & „chyba“
        Název: Router_doma
        Typ: OPENWRT
        Cíl: router.example.test
        Čas změny: 04.03.2027 05:06:27
        Popis/Chyba: Agent *_neodpovídá_ déle než 50 minut
        Název: Herní server
        Typ: PORT
        Cíl: game.example.test:27015
        Čas změny: 04.03.2027 05:06:37
        Systém je bude sledovat dál a ozve se, jakmile se jejich stav změní.
        Tento e-mail odeslal monitoring automaticky.
        TXT, []]);
    check('spolu: uživateli jeden e-mail o dvou, které smí vidět, ve své řeči', array_slice($mail[1] ?? [], 0, 4), ['user@example.test',
        '🔴 DOWN (Outage): E-shop, Fórum & <wiki>', ['#c1121f'], <<<'TXT'
        Stav & služby
        Stav & služby
        DOWN (Outage)
        Several monitored servers and services have changed their status in the same way at the same time. Total: 2.
        Name: E-shop
        Type: WEB
        Target: https://shop.example.test
        Changed at: 04.03.2027 05:06:07
        Description/Error: HTTP 503
        Name: Fórum & <wiki>
        Type: WEB
        Target: https://forum.example.test
        Changed at: 04.03.2027 05:06:17
        Description/Error: HTTP 500 <html> & „chyba“
        The system will keep monitoring them and will notify you once their status changes.
        The monitoring sent this email automatically.
        TXT]);
    // The router is not on the public page.
    check('spolu: veřejným odběratelům jeden e-mail o veřejných, bez důvodu', array_map(fn (array $m): array => [$m[0], $m[1], strip_tags(strtok($m[2], '/'))], array_slice($sent['email'], 2)), [
        ['navstevnik@example.test', 'Výpadek: E-shop, Fórum & <wiki>, Herní server', 'Mimo provoz jsou služby: E-shop, Fórum &amp; &lt;wiki&gt;, Herní server. Pracujeme na tom.'],
        ['visitor@example.test', 'Outage: E-shop, Fórum & <wiki>, Herní server', 'These services are down: E-shop, Fórum &amp; &lt;wiki&gt;, Herní server. We are on it.']]);
    $shop_alone = '🔴 Monitor E-shop je DOWN (Výpadek). Čas: 04.03.2027 05:06:07. Chyba: HTTP 503';
    check('spolu: SMS jen názvy a čas, uživateli s jediným monitorem dnešní zpráva', $sent['sms'] ?? null, [
        ['+420000000001', '🔴 DOWN (Výpadek): E-shop, Fórum & <wiki>, Router_doma, Herní server. Čas: 04.03.2027 05:06:07.'], ['+420000000002', $shop_alone]]);
    check('spolu: WhatsApp', $sent['whatsapp'] ?? null, [
        ['420000000001', "🔴 DOWN (Výpadek)\nMonitory: 4\nČas: 04.03.2027 05:06:07\n• E-shop: HTTP 503\n• Fórum & <wiki>: HTTP 500 <html> & „chyba“\n"
            . "• Router_doma: Agent *_neodpovídá_ déle než 50 minut\n• Herní server", 'key1'], ['420000000002', $shop_alone, 'key2']]);
    check('spolu: na společný Discord tři, na vlastní dnešní zpráva o jednom', array_map(fn (array $m): array => [$m[0], $m[1]['embeds'][0]], $sent['discord'] ?? []), [
        ['https://discord.example.test/shared', ['title' => 'Blood Kings Status Alert', 'description' => "**Status:** DOWN (Výpadek)\n**Monitory:** 3\n**Čas:** 04.03.2027 05:06:07\n"
            . "• **E-shop:** HTTP 503\n• **Fórum & <wiki>:** HTTP 500 <html> & „chyba“\n• **Router_doma:** Agent *_neodpovídá_ déle než 50 minut", 'color' => 15073280]],
        ['https://discord.example.test/own', ['title' => 'Blood Kings Status Alert', 'description' => "**Monitor:** Herní server\n**Status:** DOWN (Výpadek)\n**Čas:** 04.03.2027 05:06:37", 'color' => 15073280]]]);
    check('spolu: Slack, znaky jeho značek přepsané', array_column($sent['slack'] ?? [], 1), [['text' => "🔴 *Blood Kings Alert*:\n*Status:* DOWN (Výpadek)\n*Monitory:* 4\n*Čas:* 04.03.2027 05:06:07\n"
        . "• *E-shop:* HTTP 503\n• *Fórum &amp; &lt;wiki&gt;:* HTTP 500 &lt;html&gt; &amp; „chyba“\n• *Router_doma:* Agent *_neodpovídá_ déle než 50 minut\n• *Herní server*"]]);
    check('spolu: Telegram, znaky jeho značek s lomítkem', array_column(array_column($sent['telegram'] ?? [], 1), 'text'), ["🔴 *Blood Kings Alert*:\n*Status:* DOWN (Výpadek)\n*Monitory:* 4\n"
        . "*Čas:* 04.03.2027 05:06:07\n• *E-shop:* HTTP 503\n• *Fórum & <wiki>:* HTTP 500 <html> & „chyba“\n• *Router\_doma:* Agent \*\_neodpovídá\_ déle než 50 minut\n• *Herní server*"]);
    check('spolu: Pushover jedna hlasitá', array_map(fn (array $m): array => [$m[1]['title'], $m[1]['priority'], strtok($m[1]['message'], "\n")], $sent['pushover'] ?? []),
        [['Blood Kings Alert: E-shop, Fórum & <wiki>, Router_doma, Herní server', 1, '🔴 DOWN (Výpadek)']]);
    check('spolu: PagerDuty dál po monitorech, každý má svůj incident', array_map(fn (array $m): array => [$m[1]['event_action'], $m[1]['dedup_key'], $m[1]['payload']['summary']], $sent['pagerduty'] ?? []), [
        ['trigger', "bk-monitor-{$shop['id']}", '🔴 Monitor E-shop je DOWN (Výpadek). HTTP 503'], ['trigger', "bk-monitor-{$forum['id']}", '🔴 Monitor Fórum & <wiki> je DOWN (Výpadek). HTTP 500 <html> & „chyba“'],
        ['trigger', "bk-monitor-{$router['id']}", '🔴 Monitor Router_doma je DOWN (Výpadek). Agent *_neodpovídá_ déle než 50 minut'], ['trigger', "bk-monitor-{$game['id']}", '🔴 Monitor Herní server je DOWN (Výpadek).']]);
    $some = "{$shop['id']}+{$forum['id']}";
    check('spolu: v protokolu je za každou zprávu jeden řádek a u něj všechny její monitory', $rows, [
        "{$all} down email spravce@example.test alert 1 sent smtp 250 ok 🔴 DOWN (Výpadek): E-shop, Fórum & <wiki>, Router_doma, Herní server",
        "{$all} down sms +420000000001 alert 1 sent", "{$all} down whatsapp +420000000001 alert 1 sent Message queued",
        "{$some} down email user@example.test alert 1 sent smtp 250 ok 🔴 DOWN (Outage): E-shop, Fórum & <wiki>",
        "{$shop['id']} down sms +420000000002 alert 1 sent", "{$shop['id']} down whatsapp +420000000002 alert 1 sent Message queued",
        "{$some}+{$game['id']} down email navstevnik@example.test subscriber_broadcast 1 sent smtp 250 ok Výpadek: E-shop, Fórum & <wiki>, Herní server",
        "{$some}+{$game['id']} down email visitor@example.test subscriber_broadcast 1 sent smtp 250 ok Outage: E-shop, Fórum & <wiki>, Herní server",
        "{$some}+{$router['id']} down discord alert 1 sent", "{$game['id']} down discord alert 1 sent", "{$all} down slack alert 1 sent", "{$all} down telegram -1001 alert 1 sent",
        "{$all} down pushover alert 1 sent", ...array_map(fn (array $m): string => "{$m['id']} down pagerduty trigger alert 1 sent", [$shop, $forum, $router, $game])]);
    check('spolu: incident má dál každý monitor svůj', $pdo->query("SELECT monitor_id FROM incidents WHERE monitor_id IN ({$shop['id']}, {$forum['id']}, {$router['id']}, {$game['id']}) ORDER BY monitor_id")->fetchAll(PDO::FETCH_COLUMN),
        array_column([$shop, $forum, $router, $game], 'id'));

    // A newer release can wait, so it goes out by e-mail alone, whatever channels there are.
    $GLOBALS['system_settings']['update_state'] = '{"newest":"v0.1.8-alpha"}';
    $GLOBALS['bk_test_sent'] = [];
    $un_last = (int)$pdo->query('SELECT MAX(id) FROM notification_log')->fetchColumn();
    check('nová verze: jen e-mailem a jen správci', [($pin_ns . 'bk_release_tell')($pdo, 'v0.1.7-alpha', (int)strtotime('2027-03-04 09:00:00')),
        array_map(fn (array $sent): array => array_map(fn (array $m): array => [$m[0], $m[1]], $sent), $GLOBALS['bk_test_sent']),
        $pdo->query("SELECT CONCAT_WS(' ', status, channel, recipient, kind, ok, delivery) FROM notification_log WHERE id > {$un_last} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)],
        ['v0.1.8-alpha', ['email' => [['spravce@example.test', '📦 Vyšla nová verze monitoringu: v0.1.8-alpha']]], ['update_available email spravce@example.test admin_notice 1 sent']]);
    unset($GLOBALS['system_settings']['update_state']);

    // Two come back and two do not. Who hears about those as well is told,
    // or the message would read as "everything runs again".
    $together_say('up', [$shop, $forum]);
    $back = [[$shop, 'up', null], [$forum, 'up', null]];
    /** What each receiver is told is still down. */
    $still = function (array $sent): array {
        $found = [];
        foreach ($sent as $channel => $messages) {
            foreach ($messages as $message) {
                $said = '';
                array_walk_recursive($message, function (mixed $part) use (&$said): void { $said .= "\n{$part}"; });
                $found[$channel . (str_starts_with($message[0], 'https') ? '' : " {$message[0]}")] =
                    preg_match('/(?:Dál nejde|Still down):\**\s([^\n<]+?)\.?(?=\n|<|$)/u', $said, $names) ? $names[1] : null;
            }
        }
        return $found;
    };
    [$sent] = $pin_raise($back);
    check('návrat dvou ze čtyř: kdo o zbylých smí vědět, dozví se, že nejdou', $still($sent), [
        'email spravce@example.test' => 'Herní server, Router_doma', 'email user@example.test' => null,
        'email navstevnik@example.test' => 'Herní server', 'email visitor@example.test' => 'Herní server',
        'sms +420000000001' => 'Herní server, Router_doma', 'sms +420000000002' => null,
        'whatsapp 420000000001' => 'Herní server, Router_doma', 'whatsapp 420000000002' => null,
        'discord' => 'Router_doma', 'slack' => 'Herní server, Router_doma', 'telegram' => 'Herní server, Router\_doma',
        'pushover' => 'Herní server, Router_doma', 'pagerduty' => null]);
    // To the user only the shop comes back this time, and a message about one
    // monitor keeps its words.
    $together_say('down', [$forum]);
    $together_say('up', [$router]);
    $told = $still($pin_raise([[$shop, 'up', null], [$router, 'up', null]])[0]);
    check('komu se vrátil jediný, má dnešní zprávu, i když mu jiný dál nejde', [$told['email spravce@example.test'], $told['email user@example.test']],
        ['Fórum &amp; &lt;wiki&gt;, Herní server', null]);
    // In the middle of a long run the rest has not been checked yet, so
    // nothing is said about it.
    check('dokud nejstarší nečeká minutu, mezi monitory se nic neposílá', $pin_raise($back, 60), [[], []]);
    $GLOBALS['bk_alerts_waiting'] = array_map(fn (float $since): float => $since - 60, $GLOBALS['bk_alerts_waiting']);
    [$sent] = $pin_raise([], 60);
    check('po minutě jde, co se nasbíralo, a o zbytku nic netvrdí', [array_keys(array_filter($still($sent))), count($sent['email'] ?? [])], [[], 4]);

    /** Subjects of the administrator's mails. */
    $subjects = fn (array $sent): array => array_column(array_filter($sent['email'] ?? [], fn (array $m): bool => $m[0] === 'spravce@example.test'), 1);
    check('kdo spadl, vrátil se a spadl znovu, má zprávy ve stejném pořadí', $subjects($pin_raise([
        [$shop, 'down', 'HTTP 503'], [$forum, 'down', 'HTTP 503'], [$shop, 'up', null], [$forum, 'up', null], [$shop, 'down', 'HTTP 503']])[0]),
        ['🔴 DOWN (Výpadek): E-shop, Fórum & <wiki>', '🟢 ONLINE (Zpět v provozu): E-shop, Fórum & <wiki>', '🔴 DOWN (Výpadek): E-shop']);

    // Two disks of one router stay two messages, two routers are one. The
    // user hears about neither: it is an agent's inside.
    $cabin = $pin_monitor(['name' => 'Router na chatě', 'type' => 'openwrt', 'target' => 'cabin.example.test', 'port' => null]);
    $pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, email_notifications) VALUES ({$pin_uid('user')}, {$router['id']}, 1), ({$pin_uid('user')}, {$cabin['id']}, 1)");
    $pdo->exec("INSERT INTO monitor_users (monitor_id, user_id) VALUES ({$router['id']}, {$pin_uid('user')}), ({$cabin['id']}, {$pin_uid('user')})");
    [$sent] = $pin_raise([[$router, 'storage_failing', 'Disk sda'], [$router, 'storage_failing', 'Disk sdb']]);
    check('dva disky jednoho routeru: dvě zprávy, každá se svým důvodem, jen správci', array_map(fn (array $m): array => [$m[0], $m[1], preg_match('/Disk sd./', $m[2], $disk) ? $disk[0] : null], $sent['email'] ?? []), [
        ['spravce@example.test', '💽 DISK SELHÁVÁ: Router_doma', 'Disk sda'], ['spravce@example.test', '💽 DISK SELHÁVÁ: Router_doma', 'Disk sdb']]);
    // The name of the page at PagerDuty: of a game server the agent has its own, so that its return does not close an outage.
    foreach ([['routeru', $router, ''], ['webu', $shop, '-agent']] as [$whose, $monitor, $own]) {
        [$sent] = $pin_raise([[$monitor, 'agent_offline', ''], [$monitor, 'agent_online', '']]);
        check("agent {$whose}, který zmlkl a vrátil se: dvě zprávy, také jen správci", [array_unique(array_column($sent['email'] ?? [], 0)), $subjects($sent)],
            [['spravce@example.test'], ["🔴 VPS AGENT NEAKTIVNÍ: {$monitor['name']}", "🟢 VPS AGENT ZASE HLÁSÍ: {$monitor['name']}"]]);
        check("a PagerDuty dostane u agenta {$whose} stránku, kterou zase zavře",
            array_map(fn (array $m): array => [$m[1]['event_action'], $m[1]['dedup_key']], $sent['pagerduty'] ?? []), [['trigger', "bk-monitor-{$monitor['id']}{$own}"], ['resolve', "bk-monitor-{$monitor['id']}-agent"]]);
    }
    // A router's response is what its agent measured, a website's is a check's.
    $slow_to = fn (array $monitor, string $status = 'latency_degraded'): array => array_column($pin_raise([[$monitor, $status, 'Odezva 2 s']])[0]['email'] ?? [], 0);
    check('pomalé připojení routeru také, pomalý web i uživateli', [$slow_to($router), $slow_to($shop)], [['spravce@example.test'], ['spravce@example.test', 'user@example.test']]);
    check('a jejich návrat stejně', [$slow_to($router, 'latency_recovered'), $slow_to($shop, 'latency_recovered')],
        [['spravce@example.test'], ['spravce@example.test', 'user@example.test']]);
    $GLOBALS['system_settings']['agent_notifications_enabled'] = '0';
    check('bez upozornění z agentů přijde jen pomalý web', [$slow_to($router), $slow_to($shop)], [[], ['spravce@example.test', 'user@example.test']]);
    unset($GLOBALS['system_settings']['agent_notifications_enabled']);
    [$sent] = $pin_raise([[$router, 'storage_failing', 'Disk sda'], [$router, 'storage_failing', 'Disk sdb'], [$cabin, 'storage_failing', 'Disk sdc'], [$cabin, 'wan_lost', '']]);
    check('disky dvou routerů: jedna zpráva, tři řádky, a jiná událost zvlášť', [$subjects($sent), array_map(fn (array $m): string => $m[1]['embeds'][0]['description'], $sent['discord'] ?? [])], [
        ['💽 DISK SELHÁVÁ: Router_doma, Router na chatě', '🔌 PRIMÁRNÍ PŘIPOJENÍ (WAN) VÝPADEK: Router na chatě'],
        ["**Status:** DISK SELHÁVÁ\n**Monitory:** 2\n**Čas:** 04.03.2027 05:06:07\n• **Router_doma:** Disk sda\n• **Router_doma:** Disk sdb\n• **Router na chatě:** Disk sdc",
            "**Monitor:** Router na chatě\n**Status:** PRIMÁRNÍ PŘIPOJENÍ (WAN) VÝPADEK\n**Čas:** 04.03.2027 05:06:37"]]);

    // One bot in two rooms.
    $rooms = array_map(fn (string $room): array => $pin_monitor(['name' => "Web {$room}", 'telegram_bot_token' => 'own', 'telegram_chat_id' => $room]), ['-2001', '-2002']);
    [$sent] = $pin_raise(array_map(fn (array $m): array => [$m, 'down', ''], $rooms));
    check('jeden bot a dvě místnosti: v každé jen její monitor', array_map(fn (array $m): array => [$m[1]['chat_id'], strtok($m[1]['text'], "\n"), strtok("\n")], $sent['telegram'] ?? []),
        [['-2001', '🔴 *Blood Kings Alert*:', '*Monitor:* Web -2001'], ['-2002', '🔴 *Blood Kings Alert*:', '*Monitor:* Web -2002']]);

    // Sixty of them. A list that is too long ends at a whole line and says how
    // many are left. Every service has its limit, the names are at theirs.
    $crowd = [];
    for ($i = 1; $i <= 60; $i++) {
        $crowd[] = [$pin_monitor(['name' => mb_substr("Web *{$i}* " . str_repeat('ř_', 60), 0, 100), 'port' => null]), 'down', str_repeat('_[důvod] ', 60)];
    }
    /** $begin is what each line of the list begins with. */
    $sixty = function (string $what, array $sent, array $rows, string $begin): void {
        foreach (['discord' => 4096, 'slack' => 4096, 'telegram' => 4096, 'whatsapp' => 1024, 'pushover' => 1024] as $channel => $limit) {
            $text = $channel === 'whatsapp' ? $sent['whatsapp'][0][1] : ($sent[$channel][0][1]['embeds'][0]['description'] ?? $sent[$channel][0][1]['text'] ?? $sent[$channel][0][1]['message']);
            // Telegram counts what is left of the text without its markup.
            $plain = $channel === 'telegram' ? (string)preg_replace('/\\\\([_*`\[])/', '$1', $text) : $text;
            preg_match('/\n… a ještě (\d+)$/u', $text, $left);
            $lines = substr_count($text, "\n{$begin} ");
            check("{$what}: {$channel} se vejde do limitu a přizná, kolik chybí", [mb_strlen($plain) <= $limit, $lines > 2, $lines + (int)($left[1] ?? 0)], [true, true, 60]);
        }
        check("{$what}: Telegram má na každém řádku značky v páru", array_filter(explode("\n", $sent['telegram'][0][1]['text']),
            fn (string $line): bool => preg_match_all('/(?<!\\\\)\*/', $line) % 2 !== 0 || preg_match('/(?<!\\\\)[_`\[]/', $line) === 1), []);
        check("{$what}: název Pushoveru i SMS zůstanou krátké", [mb_strlen($sent['pushover'][0][1]['title']) <= 250, mb_strlen($sent['sms'][0][1]) <= 210,
            str_ends_with($sent['email'][0][1], ' (+59)')], [true, true, true]);
        $html = $sent['email'][0][2];
        check("{$what}: v e-mailu je padesát popsaných a deset jmenovaných", [substr_count($html, 'Cíl:'), substr_count((string)strstr($html, 'A ještě:'), 'Web *'), strlen($html) < 100000], [50, 10, true]);
        check("{$what}: v protokolu je u zprávy všech šedesát", substr_count(strtok($rows[0], ' '), '+'), 59);
    };
    $sixty('šedesát najednou', ...[...$pin_raise($crowd), '•']);

    // --- The queue -------------------------------------------------------
    $queued = fn (): array => $pdo->query('SELECT monitor_id, status, tries FROM alert_queue ORDER BY id')->fetchAll(PDO::FETCH_NUM);
    check('co odešlo, ve frontě nezůstalo', $queued(), []);
    $both = [[$shop, 'down', 'HTTP 503'], [$forum, 'down', 'HTTP 500']];
    $GLOBALS['system_settings']['alert_grouping'] = '0';
    check('vypnuté seskupení: každý monitor hned a zvlášť', $subjects($pin_raise($both, 3600)[0]), ['🔴 DOWN (Výpadek): E-shop', '🔴 DOWN (Výpadek): Fórum & <wiki>']);
    unset($GLOBALS['system_settings']['alert_grouping']);
    check('co se do fronty nedostane, jde hned', $subjects($pin_raise([[$shop, str_repeat('x', 33), 'Stav, který se nevejde']], 3600)[0]), ['🔴 DOWN (Výpadek): E-shop']);

    // The database is away for a moment. The checks go on, and the alert waits
    // for the next flush.
    ($pin_ns . 'trigger_notifications')($pdo, $shop, 'down', 'HTTP 503');
    ($pin_ns . 'bk_alert_flush')(new class extends PDO {
        public function __construct() {}
        public function prepare(string $query, array $options = []): PDOStatement|false {
            throw new PDOException('MySQL server has gone away');
        }
    });
    check('databáze na chvíli neodpoví: kontroly jdou dál a upozornění odejde příště', $subjects($pin_raise([])[0]), ['🔴 DOWN (Výpadek): E-shop']);

    // What a process that died has left behind. The status tells the rows
    // apart, only cron takes those of others.
    $leave = $pdo->prepare('INSERT INTO alert_queue (monitor_id, status, reason, occurred_at, created_at, batch, claimed_at, tries)
        VALUES (?, ?, ?, ?, NOW() - INTERVAL ? MINUTE, ?, NOW() - INTERVAL ? MINUTE, ?)');
    foreach (['down' => [1, null, null], 'wan_lost' => [3, null, null], 'maintenance' => [30, 'died', 9], 'ssl_expiring' => [30, 'died', 11]] as $status => [$age, $batch, $claimed]) {
        $leave->execute([$shop['id'], $status, 'Po pádu', '2027-03-04 05:00:00', $age, $batch, $claimed, 0]);
    }
    check('cizí řádky fronty nechá hlášení agenta být', [$pin_raise([]), count($queued())], [[[], []], 4]);
    [$sent] = $pin_raise([[$forum, 'down', 'HTTP 500']], 0, true);
    check('cron vezme i nevyzvednuté po dvou minutách a rozdělané po deseti, s časem změny', [$subjects($sent), str_contains($sent['email'][0][2], '04.03.2027 05:00:00')],
        [['🔌 PRIMÁRNÍ PŘIPOJENÍ (WAN) VÝPADEK: E-shop', '🔒 SSL CERTIFIKÁT BRZY VYPRŠÍ: E-shop', '🔴 DOWN (Výpadek): Fórum & <wiki>'], true]);
    check('a mladší nechá tomu, kdo na nich ještě může pracovat', $queued(), [[$shop['id'], 'down', 0], [$shop['id'], 'maintenance', 0]]);
    $pdo->exec('DELETE FROM alert_queue');

    // The other way round: cron took them from a process that was only slow.
    ($pin_ns . 'trigger_notifications')($pdo, $shop, 'down', 'HTTP 503');
    $pdo->exec("UPDATE alert_queue SET batch = 'cron', claimed_at = NOW()");
    check('co si mezitím vzal cron, pomalý proces neposílá podruhé', [$pin_raise([]), count($queued())], [[[], []], 1]);
    $pdo->exec('DELETE FROM alert_queue');

    // The sending of the outage ends in an error every time. The recovery
    // after it still goes out, and the third try is the last one.
    $GLOBALS['bk_test_breaks'] = 'DOWN (Výpadek): E-shop, Fórum';
    [$sent] = $pin_raise([...$both, [$router, 'up', null]]);
    check('chyba u jedné zprávy nezastaví další', [$subjects($sent), $queued()], [['🟢 ONLINE (Zpět v provozu): Router_doma'], [[$shop['id'], 'down', 1], [$forum['id'], 'down', 1]]]);
    foreach ([2, 3] as $try) {
        $pdo->exec('UPDATE alert_queue SET claimed_at = NOW() - INTERVAL 11 MINUTE');
        $pin_raise([], 0, true);
        check("a zkusí se znovu, pokus {$try}", array_column($queued(), 2), [$try, $try]);
    }
    $pdo->exec('UPDATE alert_queue SET claimed_at = NOW() - INTERVAL 11 MINUTE');
    [$sent, $rows] = $pin_raise([[$router, 'down', 'Agent mlčí']], 0, true);
    unset($GLOBALS['bk_test_breaks']);
    check('počtvrté už ne: v protokolu je, že se neodeslala a o čem byla', [array_slice($rows, 0, 1), $queued()], [["{$some} down none alert 0 failed "
        . 'Sending it ended in an error three times and will not be tried again. The error log of the server says what happened. 🔴 DOWN (Outage): E-shop, Fórum & <wiki>'], []]);
    check('a nová zpráva stejného druhu odejde bez ní', $subjects($sent), ['🔴 DOWN (Výpadek): Router_doma']);
    check('kanály se podle ní nehodnotí, žádný za to nemůže', array_filter(bk_notification_problems(bk_notification_health_rows($pdo)['rows']), fn (array $p): bool => $p['channel'] === 'none'), []);

    // Archived or deleted while it waited.
    $gone = $pin_monitor(['name' => 'Smazaný web']);
    foreach ([$forum, $gone] as $monitor) {
        ($pin_ns . 'trigger_notifications')($pdo, $monitor, 'down', 'HTTP 503');
    }
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$forum['id']}");
    $pdo->exec("DELETE FROM monitors WHERE id = {$gone['id']}");
    check('monitor mezitím v archivu nebo smazaný: žádná zpráva a prázdná fronta', [$pin_raise([]), $queued()], [[[], []], []]);
    $pdo->exec("UPDATE monitors SET archived_at = NULL WHERE id = {$forum['id']}");
    bk_log_notification($pdo, $shop['id'], 'down', 'slack', null, false, str_repeat('Požadavek odmítnut ', 20));
    $long = (string)$pdo->query('SELECT error_message FROM notification_log WHERE id = (SELECT MAX(id) FROM notification_log)')->fetchColumn();
    check('důvod delší než sloupec se zkrátí na celé znaky, zpráva v protokolu nechybí', [mb_strlen($long), str_starts_with($long, 'Požadavek odmítnut Pož'), mb_substr($long, -1)], [255, true, '…']);
    bk_log_notification($pdo, [$shop['id'], $gone['id'], $forum['id']], 'down', 'slack', null, true);
    check('a v protokolu zprávy, která odešla, zbudou ostatní', $pdo->query('SELECT monitor_id FROM notification_log_monitors
        WHERE log_id = (SELECT MAX(id) FROM notification_log) ORDER BY monitor_id')->fetchAll(PDO::FETCH_COLUMN), [$shop['id'], $forum['id']]);

    // The same through cron: the sites of one hosting in one run of checks.
    require_once $root . '/cron_check.php';
    $hosting = array_map(fn (int $n): array => $pin_monitor(['name' => "Web {$n}", 'type' => 'port', 'port' => 80]), range(1, 5));
    $run = function (string $result, ?int $slow = null) use ($pdo, $pin_ns, $hosting): array {
        $GLOBALS['bk_test_sent'] = [];
        $rows = $pdo->query('SELECT * FROM monitors WHERE id IN (' . implode(',', array_column($hosting, 'id')) . ') ORDER BY id')->fetchAll();
        ob_start();
        bk_cron_check_all($pdo, $rows, function (array $m) use ($result, $slow): array {
            if ($m['name'] === "Web {$slow}") {
                $GLOBALS['bk_alerts_waiting'] = array_map(fn (float $since): float => $since - 61, $GLOBALS['bk_alerts_waiting']);
            }
            return ['status' => $result, 'response_time' => $result === 'up' ? 5.0 : null, 'error' => $result === 'up' ? null : 'Spojení odmítnuto'];
        }, $pin_ns . 'trigger_notifications', $pin_ns . 'bk_alert_flush');
        ob_end_clean();
        return $GLOBALS['bk_test_sent'];
    };
    $run('up');
    check('cron: pět webů hostingu spadne a vrátí se, dvě zprávy', [$subjects($run('down')), $subjects($run('up'))],
        [['🔴 DOWN (Výpadek): Web 1, Web 2, Web 3, Web 4, Web 5'], ['🟢 ONLINE (Zpět v provozu): Web 1, Web 2, Web 3, Web 4, Web 5']]);
    check('cron: v běhu delším než minuta se na konec nečeká', $subjects($run('down', 3)), ['🔴 DOWN (Výpadek): Web 1, Web 2, Web 3', '🔴 DOWN (Výpadek): Web 4, Web 5']);
    $leave->execute([$router['id'], 'wan_lost', 'Po pádu', '2027-03-04 05:00:00', 3, null, null, 0]);
    // Before the first check: a hosting that ends every long run after half a minute never lets one reach its end.
    $first = null;
    $GLOBALS['bk_test_sent'] = [];
    ob_start();
    bk_cron_check_all($pdo, [$hosting[0]], function () use (&$first, $subjects): array {
        $first ??= $subjects($GLOBALS['bk_test_sent']);
        return ['status' => 'down', 'response_time' => null, 'error' => 'Spojení odmítnuto'];
    }, $pin_ns . 'trigger_notifications', $pin_ns . 'bk_alert_flush');
    ob_end_clean();
    check('cron: co po sobě nechal ukončený běh, odejde dřív, než ten další začne kontrolovat', $first, ['🔌 PRIMÁRNÍ PŘIPOJENÍ (WAN) VÝPADEK: Router_doma']);
    $asked = [];
    ob_start();
    bk_cron_check_all($pdo, $hosting, fn (): array => ['status' => 'down', 'response_time' => null, 'error' => 'Spojení odmítnuto'],
        fn () => null, function (PDO $p, int $after, bool $adopt = false) use (&$asked): void { $asked[] = [$after, $adopt]; });
    ob_end_clean();
    check('cron: cizí zprávy bere na začátku a na konci, mezi monitory posílá jen svoje, které čekají minutu', $asked, [[0, true], ...array_fill(0, 5, [60, false]), [0, true]]);

    // --- Quiet hours -----------------------------------------------------
    $late = strtotime('2027-03-04 23:00');
    check('tiché hodiny nejsou, dokud je někdo nezapne', bk_quiet_until($late), null);
    $GLOBALS['system_settings']['quiet_hours_enabled'] = '1';
    check('zapnuté jsou od deseti večer do sedmi ráno', date('j. n. G:i', (int)bk_quiet_until($late)), '5. 3. 7:00');
    foreach ([
        ['22', '7', ['2027-03-04 21:59:59' => null, '2027-03-04 22:00' => '2027-03-05 07:00', '2027-03-05 00:00' => '2027-03-05 07:00',
            '2027-03-05 06:59:59' => '2027-03-05 07:00', '2027-03-05 07:00' => null, '2027-03-05 12:00' => null,
            // The nights when the clock is put forward and back.
            '2027-03-27 23:00' => '2027-03-28 07:00', '2027-10-30 23:00' => '2027-10-31 07:00']],
        ['1', '5', ['2027-03-04 00:59' => null, '2027-03-04 01:00' => '2027-03-04 05:00', '2027-03-04 04:59' => '2027-03-04 05:00',
            '2027-03-04 05:00' => null, '2027-03-04 23:00' => null]],
        ['22', '0', ['2027-03-04 21:59' => null, '2027-03-04 23:59' => '2027-03-05 00:00', '2027-03-05 00:00' => null]],
        ['0', '06', ['2027-03-04 23:59' => null, '2027-03-05 00:00' => '2027-03-05 06:00', '2027-03-05 06:00' => null]],
        ['22', '2', ['2027-03-28 01:59' => '2027-03-28 03:00', '2027-03-28 03:00' => null]],
        // No hours at all, so nothing waits.
        ...array_map(fn (array $wrong): array => [...$wrong, ['2027-03-04 07:30' => null, '2027-03-04 23:00' => null, '2027-03-05 03:00' => null]],
            [['7', '7'], ['23', '23'], ['0', '00'], ['22', '24'], ['-1', '7'], ['22', '7:00'], ['večer', '7']]),
    ] as [$from, $to, $times]) {
        [$GLOBALS['system_settings']['quiet_hours_from'], $GLOBALS['system_settings']['quiet_hours_to']] = [$from, $to];
        $until = array_map(fn (string $at): ?int => bk_quiet_until((int)strtotime($at)), array_keys($times));
        check("tiché hodiny od {$from} do {$to}", array_map(fn (?int $end): ?string => $end === null ? null : date('Y-m-d H:i', $end), $until), array_values($times));
    }
    // A message about a domain or a new release waits for the reminder's hour
    // and for the end of the quiet hours. At 22 they never met on any day.
    $notice_hours = function (string $hour, string $from, string $to): array {
        ['daily_reminder_hour' => $GLOBALS['system_settings']['daily_reminder_hour'], 'quiet_hours_from' => $GLOBALS['system_settings']['quiet_hours_from'],
            'quiet_hours_to' => $GLOBALS['system_settings']['quiet_hours_to']] = ['daily_reminder_hour' => $hour, 'quiet_hours_from' => $from, 'quiet_hours_to' => $to];
        $open = array_values(array_filter(range(0, 23), fn (int $at): bool => bk_daily_notice_due('2027-03-03', (int)strtotime("2027-03-04 {$at}:00"))));
        return $open === [] ? [] : [$open[0], $open[count($open) - 1], count($open)];
    };
    check('zpráva, která čeká na hodinu připomínky i na konec tichých hodin, má každý den kdy odejít: od, do a kolik hodin', [
        $notice_hours('8', '22', '7'), $notice_hours('21', '22', '7'), $notice_hours('22', '22', '7'), $notice_hours('23', '22', '7'), $notice_hours('3', '22', '7'),
        $notice_hours('12', '8', '20'), $notice_hours('8', '7', '7'), $notice_hours('nesmysl', '22', '7'),
    ], [[8, 21, 14], [21, 21, 1], [7, 21, 15], [7, 21, 15], [7, 21, 15], [20, 23, 4], [8, 23, 16], [8, 21, 14]]);
    check('a ten den jen jednou', bk_daily_notice_due('2027-03-04', (int)strtotime('2027-03-04 12:00')), false);
    unset($GLOBALS['system_settings']['quiet_hours_from'], $GLOBALS['system_settings']['quiet_hours_to'], $GLOBALS['system_settings']['daily_reminder_hour']);
    // A new status has to choose: here, or among those that wait.
    check('v tichých hodinách jde hned výpadek, návrat, agent, připojení, záloha, selhávající disk, firewall, napájení a spadlá služba',
        array_values(array_diff(array_keys(BK_ALERT_STATUSES), BK_ALERT_QUIET_STATUSES, ['quiet_hours'])),
        ['down', 'up', 'agent_offline', 'agent_online', 'lte_backup_lost', 'lte_backup_restored', 'wan_lost', 'wan_restored', 'storage_failing', 'firewall_disabled', 'firewall_restored',
            'ups_on_battery', 'ups_power_back', 'service_failed', 'service_restored']);
    check('a nečeká nic, co volá člověka z PagerDuty, ani stav, který nikdo nezná', array_filter(BK_ALERT_QUIET_STATUSES,
        fn (string $status): bool => bk_pagerduty_action($status) !== null || !isset(BK_ALERT_STATUSES[$status])), []);

    $held = fn (): ?array => ($pin_ns . 'bk_alerts_held')($pdo);
    $slow = [[$shop, 'latency_degraded', 'Odezva 2 s'], [$forum, 'latency_degraded', 'Odezva 3 s'], [$router, 'vps_warning', 'Vytížení CPU dosáhlo 97%.']];
    $slow_sent = ['🐢 POMALÁ ODEZVA: E-shop, Fórum & <wiki>', '⚠️ VPS METRIKY - VAROVÁNÍ: Router_doma'];
    $slow_rows = [[$shop['id'], 'latency_degraded', 0], [$forum['id'], 'latency_degraded', 0], [$router['id'], 'vps_warning', 0]];
    $morning = ['🌙 BĚHEM TICHÝCH HODIN: E-shop, Fórum & <wiki>, Router_doma'];
    $pin_at = '2027-03-04 21:59:00';
    check('večer před nimi jde varování hned', [$subjects($pin_raise($slow, 0, true)[0]), $queued(), $held()], [$slow_sent, [], null]);
    $pin_at = '2027-03-04 23:00:00';
    [$sent, $rows] = $pin_raise([...$slow, [$shop, 'down', 'HTTP 503'], [$router, 'firewall_disabled', ''], [$forum, 'neznamy_stav', '']], 0, true);
    check('v noci jde hned jen to, co nepočká', $subjects($sent), ['🔴 DOWN (Výpadek): E-shop', '🛡️ PRAVIDLA FIREWALLU NEJSOU NAČTENÁ: Router_doma', '🔴 DOWN (Výpadek): Fórum & <wiki>']);
    check('a o varováních se nedozví žádný kanál', array_filter($rows, fn (string $row): bool => preg_match('/latency|vps_/', $row) === 1), []);
    check('varování čekají ve frontě', $queued(), $slow_rows);
    check('a odchozí zprávy říkají kolik, čeho a do kdy', $held(), ['count' => 3, 'untilIso' => '2027-03-05T07:00:00+01:00',
        'monitors' => [['id' => $shop['id'], 'name' => 'E-shop'], ['id' => $forum['id'], 'name' => 'Fórum & <wiki>'], ['id' => $router['id'], 'name' => 'Router_doma']]]);
    $pin_raise([[$shop, 'latency_recovered', '']], 0, true);
    check('dvě upozornění jednoho monitoru jsou dvě, jeho jméno jednou', [$held()['count'] ?? null, count($held()['monitors'] ?? [])], [4, 3]);
    $pdo->exec("DELETE FROM alert_queue WHERE status = 'latency_recovered'");
    $pdo->exec('UPDATE alert_queue SET created_at = NOW() - INTERVAL 3 HOUR');
    $pin_at = '2027-03-05 06:59:59';
    check('do konce je nevezme ani cron, i když čekají hodiny', [$subjects($pin_raise([], 0, true)[0]), $queued()], [[], $slow_rows]);
    $pin_at = '2027-03-05 07:00:00';
    check('po konci je hlášení agenta nechá cronu, ten už do kdy neříká', [$pin_raise([]), $queued(), $held()['untilIso'] ?? null], [[[], []], $slow_rows, null]);
    [$sent] = $pin_raise([], 0, true);
    check('a cron je pošle v jedné zprávě, s časem, kdy se to stalo', [$subjects($sent), str_contains($sent['email'][0][2] ?? '', '04.03.2027 23:00:00'), $queued(), $held()], [$morning, true, [], null]);

    // They end while cron is still checking.
    $pin_at = '2027-03-05 06:59:55';
    check('konec uprostřed běhu: na další se nečeká', $subjects($pin_raise([$slow[0]], 0, true)[0]), ['🐢 POMALÁ ODEZVA: E-shop']);
    // Switched off at two in the morning, and hours that make no sense.
    foreach ([['quiet_hours_enabled', '0'], ['quiet_hours_to', '22']] as [$key, $value]) {
        $pin_at = '2027-03-04 23:00:00';
        $pin_raise($slow, 0, true);
        $was = $GLOBALS['system_settings'];
        $GLOBALS['system_settings'][$key] = $value;
        $pin_at = '2027-03-05 02:00:00';
        check("{$key} = {$value} ve dvě ráno: co čekalo, jde s dalším během", [$subjects($pin_raise([], 0, true)[0]), $queued()], [$morning, []]);
        $GLOBALS['system_settings'] = $was;
    }
    $pin_at = '2027-03-04 23:00:00';
    $GLOBALS['system_settings']['alert_grouping'] = '0';
    check('čekají i s vypnutým seskupením a výpadek jde hned', [$subjects($pin_raise([$slow[0], [$shop, 'down', 'HTTP 503']], 3600)[0]), $queued()],
        [['🔴 DOWN (Výpadek): E-shop'], [$slow_rows[0]]]);
    unset($GLOBALS['system_settings']['alert_grouping']);
    $pdo->exec('DELETE FROM alert_queue');
    check('co se nedá uložit, jde i v noci hned', [$subjects($pin_raise([[$shop, 'latency_degraded', str_repeat('x', 70000)]], 3600)[0]), $queued()],
        [['🐢 POMALÁ ODEZVA: E-shop'], []]);
    // Raised before the hours by a process that died: the alert is late already.
    $leave->execute([$router['id'], 'vps_warning', 'Po pádu', '2027-03-04 21:58:00', 3, null, null, 0]);
    check('co mělo odejít ještě večer, na ráno nečeká', $subjects($pin_raise([], 0, true)[0]), ['⚠️ VPS METRIKY - VAROVÁNÍ: Router_doma']);
    $pin_raise([$slow[0], $slow[1]], 0, true);
    $pdo->exec("UPDATE alert_queue SET batch = 'cron', claimed_at = NOW() WHERE monitor_id = {$forum['id']}");
    $leave->execute([$router['id'], 'down', '', '2027-03-04 23:00:00', 0, null, null, 0]);
    check('co se právě posílá a co jen čeká na konec běhu, mezi čekajícími není', $held()['monitors'] ?? null, [['id' => $shop['id'], 'name' => 'E-shop']]);
    $pdo->exec("DELETE FROM alert_queue WHERE monitor_id != {$shop['id']}");
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$shop['id']}");
    check('co čeká k monitoru, který šel do archivu, se nepočítá ani neodešle', [$held(), $pin_at = '2027-03-05 07:00:00', $pin_raise([], 0, true), $queued()], [null, '2027-03-05 07:00:00', [[], []], []]);
    $pdo->exec("UPDATE monitors SET archived_at = NULL WHERE id = {$shop['id']}");

    // One message about what waited, whatever it is and however it is about
    // one monitor or more. The user hears nothing of an agent's inside.
    /** Holds alerts at night, sends them in the morning together with $fresh. */
    $overnight = function (array $alerts, array $fresh = []) use ($pin_raise, &$pin_at): array {
        $pin_at = '2027-03-04 23:00:00';
        $pin_raise($alerts, 0, true);
        $pin_at = '2027-03-05 07:00:00';
        return $pin_raise($fresh, 0, true);
    };
    $pin_at = '2027-03-04 22:58:30';
    $pin_raise([[$shop, 'latency_degraded', 'Odezva 2 s']], 0, true);
    $pin_at = '2027-03-05 05:30:00';
    $pin_raise([[$forum, 'ssl_expiring', 'Vyprší za 9 dní <html> & *víc*'], [$router, 'vps_warning', ''], [$shop, 'latency_recovered', 'Odezva je zase 120 ms']], 0, true);
    $pin_at = '2027-03-05 07:00:00';
    [$sent, $rows] = $pin_raise([], 0, true);
    $mail = array_map($pin_read, $sent['email'] ?? []);
    check('ráno: správci jeden e-mail, u každého upozornění jeho stav, čas a barva', array_slice($mail[0] ?? [], 0, 4), ['spravce@example.test',
        '🌙 BĚHEM TICHÝCH HODIN: E-shop, Fórum & <wiki>, Router_doma', ['#f39c12', '#1ec773'], <<<'TXT'
        Stav & služby
        Stav & služby
        BĚHEM TICHÝCH HODIN
        Na sledovaných serverech a službách se během tichých hodin něco změnilo. Nespěchalo to, proto zpráva přichází až teď. Upozornění celkem: 4.
        Název: E-shop
        Stav: POMALÁ ODEZVA
        Typ: WEB
        Cíl: https://shop.example.test
        Čas změny: 04.03.2027 22:58:30
        Popis/Chyba: Odezva 2 s
        Název: Fórum & <wiki>
        Stav: SSL CERTIFIKÁT BRZY VYPRŠÍ
        Typ: WEB
        Cíl: https://forum.example.test
        Čas změny: 05.03.2027 05:30:00
        Popis/Chyba: Vyprší za 9 dní <html> & *víc*
        Název: Router_doma
        Stav: VPS METRIKY - VAROVÁNÍ
        Typ: OPENWRT
        Cíl: router.example.test
        Čas změny: 05.03.2027 05:30:10
        Název: E-shop
        Stav: ODEZVA ZPĚT V NORMÁLU
        Typ: WEB
        Cíl: https://shop.example.test
        Čas změny: 05.03.2027 05:30:20
        Popis: Odezva je zase 120 ms
        Systém je bude sledovat dál a ozve se, jakmile se jejich stav změní.
        Tento e-mail odeslal monitoring automaticky.
        TXT]);
    preg_match_all('/Alerts in total: .*|^(?:Name|Status): .*/m', $mail[1][3] ?? '', $said);
    check('ráno: uživateli jen to, co smí slyšet, ve své řeči', [$mail[1][0] ?? null, $mail[1][1] ?? null, $said[0]], ['user@example.test', '🌙 DURING QUIET HOURS: E-shop, Fórum & <wiki>', ['Alerts in total: 3.',
        'Name: E-shop', 'Status: SLOW RESPONSE', 'Name: Fórum & <wiki>', 'Status: SSL CERTIFICATE EXPIRING SOON', 'Name: E-shop', 'Status: RESPONSE BACK TO NORMAL']]);
    check('ráno: veřejným odběratelům nic', count($mail), 2);
    check('ráno: v SMS jen názvy a počet', $sent['sms'] ?? null, [['+420000000001', '🌙 BĚHEM TICHÝCH HODIN: E-shop, Fórum & <wiki>, Router_doma. Upozornění: 4.'],
        ['+420000000002', '🌙 BĚHEM TICHÝCH HODIN: E-shop. Upozornění: 2.']]);
    $lines = fn (string $bold, callable $escape): string => "\n🐢 22:58 {$bold}E-shop:{$bold} POMALÁ ODEZVA. Odezva 2 s"
        . "\n🔒 05:30 {$bold}" . $escape('Fórum & <wiki>') . ":{$bold} SSL CERTIFIKÁT BRZY VYPRŠÍ. " . $escape('Vyprší za 9 dní <html> & *víc*')
        . "\n⚠️ 05:30 {$bold}" . $escape('Router_doma') . ":{$bold} VPS METRIKY - VAROVÁNÍ\n🟢 05:30 {$bold}E-shop:{$bold} ODEZVA ZPĚT V NORMÁLU. Odezva je zase 120 ms";
    $as_is = fn (string $text): string => $text;
    $head = "Monitory: 3\nUpozornění: 4\nČas: 04.03.2027 22:58 až 05.03.2027 05:30";
    check('ráno: WhatsApp, za každé upozornění řádek', $sent['whatsapp'] ?? null, [['420000000001', "🌙 BĚHEM TICHÝCH HODIN\n{$head}" . $lines('', $as_is), 'key1'],
        ['420000000002', "🌙 BĚHEM TICHÝCH HODIN\nMonitory: 1\nUpozornění: 2\nČas: 04.03.2027 22:58 až 05.03.2027 05:30"
            . "\n🐢 22:58 E-shop: POMALÁ ODEZVA. Odezva 2 s\n🟢 05:30 E-shop: ODEZVA ZPĚT V NORMÁLU. Odezva je zase 120 ms", 'key2']]);
    check('ráno: Discord oranžově', array_map(fn (array $m): array => [$m[0], $m[1]['embeds'][0]], $sent['discord'] ?? []), [['https://discord.example.test/shared', ['title' => 'Blood Kings Status Alert',
        'description' => "**Status:** BĚHEM TICHÝCH HODIN\n" . preg_replace('/^(.*?:)/m', '**$1**', $head) . $lines('**', $as_is), 'color' => 15965202]]]);
    check('ráno: Slack i Telegram, se svými značkami', [array_column(array_column($sent['slack'] ?? [], 1), 'text'), array_column(array_column($sent['telegram'] ?? [], 1), 'text')],
        array_map(fn (callable $escape): array => ["🌙 *Blood Kings Alert*:\n*Status:* BĚHEM TICHÝCH HODIN\n" . preg_replace('/^(.*?:)/m', '*$1*', $head) . $lines('*', $escape)],
            [fn (string $text): string => strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']), fn (string $text): string => strtr($text, ['_' => '\_', '*' => '\*'])]));
    check('ráno: Pushover potichu a PagerDuty nic', [array_map(fn (array $m): array => [$m[1]['title'], $m[1]['priority'], $m[1]['message']], $sent['pushover'] ?? []), $sent['pagerduty'] ?? []],
        [[['Blood Kings Alert: E-shop, Fórum & <wiki>, Router_doma', 0, "🌙 BĚHEM TICHÝCH HODIN\n{$head}" . $lines('', $as_is)]], []]);
    $three = "{$some}+{$router['id']}";
    check('ráno: v protokolu řádek za každou zprávu, u něj její monitory', $rows, [
        "{$three} quiet_hours email spravce@example.test alert 1 sent smtp 250 ok 🌙 BĚHEM TICHÝCH HODIN: E-shop, Fórum & <wiki>, Router_doma",
        "{$three} quiet_hours sms +420000000001 alert 1 sent", "{$three} quiet_hours whatsapp +420000000001 alert 1 sent Message queued",
        "{$some} quiet_hours email user@example.test alert 1 sent smtp 250 ok 🌙 DURING QUIET HOURS: E-shop, Fórum & <wiki>",
        "{$shop['id']} quiet_hours sms +420000000002 alert 1 sent", "{$shop['id']} quiet_hours whatsapp +420000000002 alert 1 sent Message queued",
        ...array_map(fn (string $channel): string => "{$three} quiet_hours {$channel} alert 1 sent", ['discord', 'slack', 'telegram -1001', 'pushover'])]);

    // Who hears only one of them reads the usual words, as if nothing had held it.
    [$sent, $rows] = $overnight([[$router, 'vps_warning', 'Vytížení CPU dosáhlo 97%.'], [$shop, 'latency_degraded', 'Odezva 2 s'], [$game, 'latency_degraded', 'Odezva 4 s']]);
    check('kdo má slyšet jediné z nich, má ho v běžné podobě', [array_map(fn (array $m): array => [$m[0], $m[1]], $sent['email'] ?? []), $sent['sms'][1] ?? null,
        array_map(fn (array $m): string => $m[1]['embeds'][0]['description'], $sent['discord'] ?? [])], [
        [['spravce@example.test', '🌙 BĚHEM TICHÝCH HODIN: Router_doma, E-shop, Herní server'], ['user@example.test', '🐢 SLOW RESPONSE: E-shop']],
        ['+420000000002', '🐢 Monitor E-shop je POMALÁ ODEZVA. Čas: 04.03.2027 23:00:10. Důvod: Odezva 2 s'],
        ["**Status:** BĚHEM TICHÝCH HODIN\n**Monitory:** 2\n**Upozornění:** 2\n**Čas:** 04.03.2027 23:00\n⚠️ 23:00 **Router_doma:** VPS METRIKY - VAROVÁNÍ. Vytížení CPU dosáhlo 97%."
            . "\n🐢 23:00 **E-shop:** POMALÁ ODEZVA. Odezva 2 s",
            "**Monitor:** Herní server\n**Status:** POMALÁ ODEZVA\n**Čas:** 04.03.2027 23:00:20\n**Detaily:** Odezva 4 s"]]);
    check('a v protokolu jeho vlastní stav', array_values(preg_grep('/ (?:email user@|sms \+420000000002|discord)/', $rows)), [
        "{$shop['id']} latency_degraded email user@example.test alert 1 sent smtp 250 ok 🐢 SLOW RESPONSE: E-shop",
        "{$shop['id']} latency_degraded sms +420000000002 alert 1 sent", "{$shop['id']}+{$router['id']} quiet_hours discord alert 1 sent", "{$game['id']} latency_degraded discord alert 1 sent"]);
    $alone = [[$shop, 'latency_recovered', 'Odezva je zase 120 ms']];
    $GLOBALS['system_settings']['quiet_hours_enabled'] = '0';
    $pin_at = '2027-03-04 23:00:00';
    $at_once = $pin_raise($alone);
    $GLOBALS['system_settings']['quiet_hours_enabled'] = '1';
    check('co čekalo samo, přijde všemi sedmi kanály slovo od slova, jako by nečekalo', [$overnight($alone), count($at_once[0])], [$at_once, 7]);
    $inside = [[$router, 'vps_warning', 'CPU'], [$cabin, 'storage_warning', 'Disk sda'], [$cabin, 'storage_warning', 'Disk sdb']];
    $to = fn (array $sent): array => array_column($sent['email'] ?? [], 0);
    check('samé vnitřnosti agentů: jen správci', $to($overnight($inside)[0]), ['spravce@example.test']);
    check('ani mezi ostatními: kdo nemá slyšet nic z toho, prázdnou zprávu nedostane', $to($overnight([...$inside, [$game, 'latency_degraded', 'Odezva 4 s']])[0]), ['spravce@example.test']);
    $GLOBALS['system_settings']['agent_notify_admin_only'] = '0';
    check('když je mají slyšet všichni, i uživateli', $to($overnight($inside)[0]), ['spravce@example.test', 'user@example.test']);
    unset($GLOBALS['system_settings']['agent_notify_admin_only']);
    $GLOBALS['system_settings']['alert_grouping'] = '0';
    check('s vypnutým seskupením je ráno také jen jedna', $subjects($overnight($slow)[0]), $morning);
    unset($GLOBALS['system_settings']['alert_grouping']);
    $fresh = [[$shop, 'down', 'HTTP 503'], [$forum, 'up', null]];
    $fresh_sent = ['🔴 DOWN (Výpadek): E-shop', '🟢 ONLINE (Zpět v provozu): Fórum & <wiki>'];
    check('co se stalo až ráno, jde první', $subjects($overnight($slow, $fresh)[0]), [...$fresh_sent, ...$morning]);
    $GLOBALS['bk_test_breaks'] = 'TICHÝCH HODIN';
    check('a chyba u té noční ho nezdrží', [$subjects($overnight($slow, $fresh)[0]), array_column($queued(), 2)], [$fresh_sent, [1, 1, 1]]);
    unset($GLOBALS['bk_test_breaks']);
    $pdo->exec("UPDATE alert_queue SET claimed_at = NOW() - INTERVAL 11 MINUTE, tries = 3");
    $given_up = 'none alert 0 failed Sending it ended in an error three times and will not be tried again. The error log of the server says what happened.';
    check('po třech pokusech je v protokolu, že noční zpráva neodešla', $pin_raise([], 0, true), [[], ["{$three} quiet_hours {$given_up} 🌙 DURING QUIET HOURS: E-shop, Fórum & <wiki>, Router_doma"]]);
    $pin_at = '2027-03-04 23:00:00';
    $pin_raise([$slow[0]], 0, true);
    $pdo->exec('UPDATE alert_queue SET tries = 3');
    $pin_at = '2027-03-05 07:00:00';
    check('a jediné upozornění tam má svůj stav', $pin_raise([], 0, true)[1], ["{$shop['id']} latency_degraded {$given_up} 🐢 SLOW RESPONSE: E-shop"]);
    $sixty('šedesát přes noc', ...[...$overnight(array_map(fn (array $alert): array => [$alert[0], 'latency_degraded', $alert[2]], $crowd)), '🐢']);
    unset($GLOBALS['system_settings']['quiet_hours_enabled']);
    $pin_at = '2027-03-04 05:06:07';

    // The process read the list of the archive before this monitor got there,
    // so its row has to be enough. Then the other way round.
    bk_archived_monitor_ids($pdo, true);
    $pin_archived = $pin_monitor(['archived_at' => '2027-01-01 00:00:00']);
    check('monitor v archivu: žádná zpráva, řádek ani incident', $pin_alert($pin_archived, 'down', 'HTTP 500'), [[], [], []]);
    bk_archived_monitor_ids($pdo, true);
    check('ani když se do něj dostal až po načtení monitoru', $pin_alert(['archived_at' => null] + $pin_archived, 'down', 'HTTP 500'), [[], [], []]);
    check('kdo přišel o přístup nebo odběr nepotvrdil, nedostal za celou dobu nic', $pdo->query("SELECT channel, recipient FROM notification_log
        WHERE recipient IN ('byvaly@example.test', '+420000000003', 'nepotvrzeny@example.test')")->fetchAll(), []);
} finally {
    $pdo->rollBack();
    $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($pin_sql_mode));
    $GLOBALS['system_settings'] = $pin_settings;
    putenv($pin_proxy === false ? 'https_proxy' : "https_proxy={$pin_proxy}");
    ini_set('error_log', (string)($pin_errors ?? ini_get('error_log')));
    unset($GLOBALS['bk_test_sent'], $GLOBALS['bk_test_refused'], $GLOBALS['bk_test_breaks'], $GLOBALS['bk_test_now'], $GLOBALS['bk_alerts_waiting']);
    // Both remember the monitors for the whole process.
    bk_archived_monitor_ids($pdo, true);
    bk_public_monitor_ids($pdo, true);
}

// =======================================================================
// Sending a digest, with the same replaced senders.
//
// Cron asks for it again in a minute while it hears that nobody got it, so a
// failure behind a mail that went must not read that way. And the next digest
// is compared with what this one stores, so this one has to have gone.
// =======================================================================
// A trigger ends a transaction, so it comes before it. It refuses only while
// this connection asks for it.
$pdo->exec("CREATE TRIGGER sd_store_fail BEFORE INSERT ON settings FOR EACH ROW
            BEGIN IF @sd_fail = 1 AND NEW.key_name LIKE 'digest_snapshot_%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sd test'; END IF; END");
$sd_log = (string)tempnam(sys_get_temp_dir(), 'bk-digest-');
$sd_errors = (string)ini_get('error_log');
$pdo->beginTransaction();
try {
    putenv('https_proxy=http://127.0.0.1:1');
    ini_set('error_log', $sd_log);
    $GLOBALS['system_settings'] = ['smtp_host' => '127.0.0.1', 'smtp_port' => '1', 'smtp_user' => 'sd@example.test', 'smtp_pass' => 'x', 'email_lang' => 'cs'];
    $GLOBALS['bk_test_refused'] = false;
    $pdo->exec("UPDATE users SET role = 'user'");
    foreach (['cs', 'en'] as $sd_lang) {
        $pdo->exec("INSERT INTO users (username, password_hash, email, role, email_lang) VALUES ('sd_{$sd_lang}', 'x', '{$sd_lang}@example.test', 'admin', '{$sd_lang}')");
    }
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->exec("UPDATE incidents SET status = 'resolved' WHERE status <> 'resolved'");
    // The events of the other blocks are data, some of them in Czech.
    $pdo->exec('DELETE FROM monitor_events');
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, last_status_change, created_at) VALUES (9730, 'Forum', 'web', 'https://sd.example.test', 'down', NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 3 DAY)");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status) VALUES (9730, 'down')");
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, last_details) VALUES (9731, 'Router', 'openwrt', 'sd.example.test', 'up', ?)")->execute([json_encode([
        'agent_version' => '0.1.17', 'agent_last_seen' => time(), 'agent_type' => 'openwrt', 'wan_up' => true,
        'filesystems' => [['mount' => '/srv', 'fstype' => 'ext4', 'total_kb' => 1048576, 'used_pct' => 99.0, 'avail_kb' => 10485]]])]);
    bk_archived_monitor_ids($pdo, true);
    /** Sends one as cron or the button does. What it says, how many of how many mails, and what is stored for the next: the base of comparison and the told items of the router. */
    $sd_send = function (bool $scheduled, string $period = 'weekly') use ($pdo, $pin_ns): array {
        $GLOBALS['bk_test_sent'] = [];
        $GLOBALS['bk_test_now'] = time();
        $pdo->exec("DELETE FROM settings WHERE key_name LIKE 'digest_snapshot_%'");
        $pdo->exec('DELETE FROM router_rec_state WHERE monitor_id = 9731');
        $counts = ['sent' => 0, 'total' => 0];
        $went = ($pin_ns . 'send_digest_report')($pdo, $period, $counts, $scheduled);
        return [$went, "{$counts['sent']}/{$counts['total']}", $pdo->query("SELECT key_name FROM settings WHERE key_name LIKE 'digest_snapshot_%'")->fetchAll(PDO::FETCH_COLUMN),
            $pdo->query('SELECT rule_id FROM router_rec_state WHERE monitor_id = 9731 AND active = 1')->fetchAll(PDO::FETCH_COLUMN)];
    };
    check('týdenní z cronu: odešel, uloží základ srovnání i sdělené položky', $sd_send(true), [true, '2/2', ['digest_snapshot_weekly'], ['fs_nearly_full']]);
    // The first digest after an update. Up to 0.1.5 a failed request of a
    // probe was an incident in the score, so that base is no measure for this
    // one. What else is in it means what it did.
    $sd_base = static function (array $rules) use ($pdo): array {
        bk_setting_set($pdo, 'digest_snapshot_weekly', (string)json_encode(['score' => 40, 'availability' => 90.5, 'regions' => []] + $rules));
        // One closed day, so that there is a figure to compare.
        $pdo->exec('INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up, secs_up) VALUES (9730, CURDATE() - INTERVAL 2 DAY, 288, 288, 86400)');
        $data = bk_test_digest($pdo, 'weekly');
        $pdo->exec('DELETE FROM uptime_daily WHERE monitor_id = 9730');
        return [$data['score_prev'], $data['trend_score'] !== null, $data['trend_availability'] !== null];
    };
    $sd_kept = (array)json_decode((string)$pdo->query("SELECT key_value FROM settings WHERE key_name = 'digest_snapshot_weekly'")->fetchColumn(), true);
    check('základ od starší verze: skóre se s ním nesrovná, dostupnost ano', [$sd_base([]), $sd_base(['score_rules' => 2])], [[null, false, true], [null, false, true]]);
    check('základ od téhle verze: srovná se i skóre', $sd_base(array_intersect_key($sd_kept, ['score_rules' => 0])), [40, true, true]);
    $sd_mails = array_map(fn (array $mail): array => [$mail[1], html_entity_decode(strip_tags($mail[2]))], array_column($GLOBALS['bk_test_sent']['email'], null, 0));
    $sd_says = fn (string $to, array $words): array => array_map(fn (string $w): bool => str_contains(implode(' ', $sd_mails[$to] ?? []), $w), $words);
    $sd_cs = ['Týdenní infrastrukturní report', 'Něco teď vyžaduje vaši pozornost.', 'Forum je mimo provoz od ', 'Infrastruktura vyžaduje pozornost'];
    $sd_en = ['Weekly Infrastructure Report', 'Something needs your attention now.', 'Forum has been down since ', 'The infrastructure needs attention'];
    check('český příjemce má celý e-mail česky', [$sd_says('cs@example.test', [$sd_cs[0], $sd_cs[2]]), array_filter($sd_says('cs@example.test', $sd_en))], [[true, true], []]);
    check('anglický anglicky, i s větami z dat', [$sd_says('en@example.test', [$sd_en[0], $sd_en[2]]), array_filter($sd_says('en@example.test', $sd_cs)),
        preg_match_all('/\S*[ěščřžýáíéúůťďňó]\S*/ui', implode(' ', $sd_mails['en@example.test'] ?? ['chybí']), $sd_words) ? $sd_words[0] : []], [[true, true], [], []]);
    check('tlačítkem: odešel, ale příští se srovná s posledním z cronu', $sd_send(false), [true, '2/2', [], ['fs_nearly_full']]);
    check('měsíční z cronu: svůj základ srovnání a routery nechá týdennímu', $sd_send(true, 'monthly'), [true, '2/2', ['digest_snapshot_monthly'], []]);
    $GLOBALS['bk_test_refused'] = true;
    check('nikdo ho nedostal: neodešel a nic neuloží', $sd_send(true), [false, '0/2', [], []]);
    $GLOBALS['bk_test_refused'] = false;
    $GLOBALS['bk_test_breaks'] = 'Weekly';
    check('jeden e-mail skončí výjimkou: druhý odešel a souhrn se neposílá znovu', $sd_send(true), [true, '1/2', ['digest_snapshot_weekly'], ['fs_nearly_full']]);
    unset($GLOBALS['bk_test_breaks']);
    file_put_contents($sd_log, '');
    $pdo->exec('SET @sd_fail = 1');
    check('základ srovnání nejde uložit: e-maily odešly, takže odešel', $sd_send(true), [true, '2/2', [], ['fs_nearly_full']]);
    check_true('a selhání je v logu', str_contains((string)file_get_contents($sd_log), 'The base of the next comparison was not stored'));
    $pdo->exec('SET @sd_fail = NULL');
    // Cron at a server that refuses. It used to try every minute until noon.
    unset($GLOBALS['system_settings']['last_weekly_digest_sent'], $GLOBALS['system_settings']['last_weekly_digest_try']);
    $sd_cron = function (string $at, bool $refused) use ($pdo, $pin_ns): array {
        $GLOBALS['bk_test_now'] = (int)strtotime($at);
        $GLOBALS['bk_test_sent'] = [];
        $GLOBALS['bk_test_refused'] = $refused;
        return [count(($pin_ns . 'bk_digest_cron')($pdo, $GLOBALS['bk_test_now'])), count($GLOBALS['bk_test_sent']['email'] ?? []), $GLOBALS['system_settings']['last_weekly_digest_sent'] ?? ''];
    };
    check('cron: odmítnutý souhrn zkusí znovu za hodinu, ne za minutu, a co odešlo, znovu nejde', array_map(fn (array $run): array => $sd_cron(...$run), [
        ['2026-12-28 08:00', true], ['2026-12-28 08:01', true], ['2026-12-28 09:00', false], ['2026-12-28 09:01', false], ['2026-12-28 10:05', false],
    ]), [[1, 2, ''], [0, 0, ''], [1, 2, '2026-53'], [0, 0, '2026-53'], [0, 0, '2026-53']]);
} finally {
    $pdo->rollBack();
    $pdo->exec('SET @sd_fail = NULL');
    $pdo->exec('DROP TRIGGER IF EXISTS sd_store_fail');
    $GLOBALS['system_settings'] = $pin_settings;
    putenv($pin_proxy === false ? 'https_proxy' : "https_proxy={$pin_proxy}");
    ini_set('error_log', $sd_errors);
    unlink($sd_log);
    unset($GLOBALS['bk_test_sent'], $GLOBALS['bk_test_refused'], $GLOBALS['bk_test_breaks'], $GLOBALS['bk_test_now']);
    bk_archived_monitor_ids($pdo, true);
}
