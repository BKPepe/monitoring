<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * heartbeats, the feed, the escalation, new monitors and the long metric series.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// 8. Heartbeat - the whole flow from creation through the signal to evaluation
// =======================================================================
//
// The evaluation itself has database-free tests (run_tests.php). Here the
// point is what can only be verified for real: that the token truly appears,
// that a signal can be sent to it over HTTP, that it gets written, and above
// all that it leaks to nobody unauthenticated.
if (!empty($cookie_jar)) {
    [$code, $hb_created] = api_post($base, 'action=save_monitor', [
        'id' => 0,
        'name' => 'Noční záloha (test)',
        'type' => 'heartbeat',
        // The target is deliberately not sent - a heartbeat has none.
        'heartbeat_interval' => 3600,
        'heartbeat_grace' => 300,
    ], $cookie_jar);
    check('heartbeat monitor jde založit bez cíle', $code, 200);
    $hb_id = (int)($hb_created['id'] ?? 0);
    check_true('heartbeat monitor dostal id', $hb_id > 0);

    // The interval is the one thing a heartbeat makes no sense without.
    [$code_bad] = api_post($base, 'action=save_monitor', [
        'id' => 0,
        'name' => 'Heartbeat bez intervalu',
        'type' => 'heartbeat',
    ], $cookie_jar);
    check('heartbeat bez intervalu je odmítnut', $code_bad, 400);

    if ($hb_id > 0) {
        [$code, $info] = api_get_auth($base, 'action=heartbeat_info&monitor_id=' . $hb_id, $cookie_jar);
        check('heartbeat_info vrací 200', $code, 200);
        $hb_token = (string)($info['token'] ?? '');
        check_true('token má tvar 48 hex znaků', (bool)preg_match('/^[0-9a-f]{48}$/', $hb_token));
        check('nový heartbeat je unknown, ne down', $info['state'] ?? null, 'unknown');
        // array_key_exists, not ?? - the operator would declare NULL a missing key
        // and the test would pass even if the endpoint did not send the field at all.
        check_true('bez signálu je čas posledního signálu null', array_key_exists('lastSignalAt', $info) && $info['lastSignalAt'] === null);
        check('interval se uložil v sekundách', $info['intervalSecs'] ?? null, 3600);

        // The token must not leave without login - whoever has it can send signals
        // for us and the monitor glows green while the backup has long stopped.
        [$anon_code] = api_get($base, 'action=heartbeat_info&monitor_id=' . $hb_id);
        check_true('heartbeat_info bez přihlášení je odmítnut', in_array($anon_code, [401, 403], true));

        // The token must not appear in the regular monitor list either.
        [, $mon_list, $mon_raw] = api_get_auth($base, 'action=monitors', $cookie_jar);
        check_true('token není v seznamu monitorů', $hb_token !== '' && !str_contains($mon_raw, $hb_token));

        // The edit form saves interval and grace back, so the list has to carry
        // them - without them it saved its own 60/5 minutes over the job's.
        $hb_by_id = array_column($mon_list['monitors'] ?? [], null, 'id');
        check('seznam pro admina nese interval heartbeatu v sekundách', $hb_by_id[$hb_id]['heartbeatIntervalSecs'] ?? null, 3600);
        check('a toleranci v sekundách', $hb_by_id[$hb_id]['heartbeatGraceSecs'] ?? null, 300);
        $hb_web = $hb_by_id[1] ?? [];
        check_true('monitor jiného typu má interval null', array_key_exists('heartbeatIntervalSecs', $hb_web) && $hb_web['heartbeatIntervalSecs'] === null);

        // --- The signal intake itself -----------------------------------
        [$hb_code, $hb_res] = hb_ping($base, $hb_token);
        check('signál s platným tokenem vrací 200', $hb_code, 200);
        check_true('odpověď potvrzuje přijetí', ($hb_res['ok'] ?? false) === true);

        [$code, $info2] = api_get_auth($base, 'action=heartbeat_info&monitor_id=' . $hb_id, $cookie_jar);
        check_true('po signálu je znám čas posledního signálu', !empty($info2['lastSignalAt']));
        check('po čerstvém signálu je stav up', $info2['state'] ?? null, 'up');
        check('výsledek je ok', $info2['lastResult'] ?? null, 'ok');

        // --- A reported failure -----------------------------------------
        [$hb_code] = hb_ping($base, $hb_token, 'status=fail&msg=' . rawurlencode('tar skončil kódem 2'));
        check('signál o selhání vrací 200', $hb_code, 200);

        [, $info3] = api_get_auth($base, 'action=heartbeat_info&monitor_id=' . $hb_id, $cookie_jar);
        check('ohlášené selhání sráží stav na down', $info3['state'] ?? null, 'down');
        check('výsledek je fail', $info3['lastResult'] ?? null, 'fail');
        check_true('zpráva od úlohy se uložila', str_contains((string)($info3['lastMessage'] ?? ''), 'tar'));

        // --- An invalid token must reveal nothing -----------------------
        [$bad_code] = hb_ping($base, str_repeat('a', 48));
        check('neznámý token vrací 404', $bad_code, 404);
        [$bad_code2] = hb_ping($base, 'nesmysl');
        check('token špatného tvaru vrací taky 404', $bad_code2, 404);

        // --- Token rotation ---------------------------------------------
        // A new token stops every job's address, so a link must not do it.
        $hb_stored = fn (): string => (string)$pdo->query("SELECT heartbeat_token FROM monitors WHERE id = {$hb_id}")->fetchColumn();
        $hb_audits = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'heartbeat_token_regenerated' AND target_id = {$hb_id}")->fetchColumn();
        [$rot_code] = api_get_auth($base, 'action=heartbeat_info&monitor_id=' . $hb_id . '&regenerate=1', $cookie_jar);
        check('výměna tokenu přes GET se odmítne a token zůstane', [$rot_code, $hb_stored()], [405, $hb_token]);
        [$rot_code] = api_post($base, 'action=heartbeat_info&monitor_id=' . $hb_id . '&regenerate=1', [], $cookie_jar, '');
        check('výměna tokenu bez CSRF se odmítne a token zůstane', [$rot_code, $hb_stored()], [403, $hb_token]);
        [$rot_code] = api_post($base, 'action=heartbeat_info&monitor_id=' . $hb_id . '&regenerate=1', [], $jar3);
        check('běžný uživatel token nevymění', [in_array($rot_code, [401, 403], true), $hb_stored()], [true, $hb_token]);
        [, $hb_plain] = api_post($base, 'action=heartbeat_info&monitor_id=' . $hb_id, [], $cookie_jar);
        check('POST bez regenerate jen čte', [$hb_plain['token'] ?? null, $hb_audits()], [$hb_token, 0]);
        [$rot_code, $info4] = api_post($base, 'action=heartbeat_info&monitor_id=' . $hb_id . '&regenerate=1', [], $cookie_jar);
        check('výměna tokenu přes POST projde', $rot_code, 200);
        check_true('regenerate vyrobí jiný token', ($info4['token'] ?? '') !== $hb_token);
        check('a nový token vrátí i uloží', $info4['token'] ?? null, $hb_stored());
        check('a zapíše se do auditu, s monitorem', [$hb_audits(),
            $pdo->query("SELECT description FROM audit_log WHERE action = 'heartbeat_token_regenerated' AND target_id = {$hb_id}")->fetchColumn()],
            [1, 'Noční záloha (test)']);
        [$old_code] = hb_ping($base, $hb_token);
        check('starý token po výměně přestane platit', $old_code, 404);

        api_post($base, 'action=delete_monitor', ['id' => $hb_id], $cookie_jar);
    }
}

// =======================================================================
// 9. The RSS feed - a subscription instead of waiting for a visit
// =======================================================================
//
// The feed is public, so it is tested without login. The last check matters
// most: a hidden page must not hand out via RSS anything it will not show on
// the web - otherwise guessing a slug would bypass visibility.
// Without incidents the feed would be empty and the tests below would pass
// even if items were never generated. One closed and one ongoing.
$pdo->exec("INSERT INTO incidents (id, title, impact, status, monitor_id, created_at, resolved_at)
            VALUES (901, 'Výpadek: Testovací web', 'major', 'resolved', 1,
                    DATE_SUB(NOW(), INTERVAL 3 HOUR), DATE_SUB(NOW(), INTERVAL 2 HOUR))");
$pdo->exec("INSERT INTO incidents (id, title, impact, status, monitor_id, created_at)
            VALUES (902, 'Výpadek: Router bez metrik', 'critical', 'investigating', 2,
                    DATE_SUB(NOW(), INTERVAL 20 MINUTE))");

// The feed covers the public set (W1-G3). The router is put on it for the
// item checks below and taken off again for the one that says it drops out.
$pdo->exec("UPDATE monitors SET is_public = 1 WHERE id = 2");
$rss_ch = curl_init($base . '/rss.php');
curl_setopt_array($rss_ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HEADER => true]);
$rss_raw = (string)curl_exec($rss_ch);
$pdo->exec("UPDATE monitors SET is_public = NULL WHERE id = 2");
[, , $rss_hidden_body] = bk_raw_request($base . '/rss.php');
check_false('incident routeru mimo veřejnou stránku v kanálu není', str_contains($rss_hidden_body, 'incident-902-opened'));
check_true('incident webu v kanálu zůstává', str_contains($rss_hidden_body, 'incident-901-opened'));
// XML has no way to write a control character, and readers refused the whole feed.
$pdo->exec("UPDATE incidents SET title = CONCAT('Výpadek: ', CHAR(27 USING utf8mb4), 'Testovací web') WHERE id = 901");
$rss_control = @simplexml_load_string(bk_raw_request($base . '/rss.php')[2]);
check('řídicí znak v názvu kanál nerozbije',
    $rss_control === false ? 'není to XML' : str_contains((string)$rss_control->asXML(), "Výpadek: \u{FFFD}Testovací web"), true);
$pdo->exec("UPDATE incidents SET title = 'Výpadek: Testovací web' WHERE id = 901");
// Readers and caches keep the feed, so its links must not follow a forged
// Host: they start at bk_link_origin(), here the server's own name.
[, , $rss_forged_body] = bk_raw_request($base . '/rss.php', ['Host: evil.example']);
check_true('podvržený Host se do odkazů v RSS nedostane',
    str_contains($rss_forged_body, '<link>http://127.0.0.1') && !str_contains($rss_forged_body, 'evil.example'));
$rss_code = (int)curl_getinfo($rss_ch, CURLINFO_RESPONSE_CODE);
$rss_ctype = (string)curl_getinfo($rss_ch, CURLINFO_CONTENT_TYPE);
$rss_body = substr($rss_raw, curl_getinfo($rss_ch, CURLINFO_HEADER_SIZE));

check('RSS kanál vrací 200', $rss_code, 200);
check_true('RSS má správný Content-Type', str_contains($rss_ctype, 'application/rss+xml'));

// XML validity is verified by a parser, not substring search: an unescaped
// character in a monitor name breaks the feed in a way `str_contains` misses.
$prev_errors = libxml_use_internal_errors(true);
$rss_xml = simplexml_load_string($rss_body);
libxml_use_internal_errors($prev_errors);
check_true('RSS je platné XML', $rss_xml !== false);
if ($rss_xml !== false) {
    check_true('kanál má titulek', isset($rss_xml->channel->title) && (string)$rss_xml->channel->title !== '');
    check_true('kanál má odkaz na sebe (atom:self)', str_contains($rss_body, 'rel="self"'));
    // The status page is /app/public. index.php is an old address since D1.
    check('kanál odkazuje na stavovou stránku v /app', (string)$rss_xml->channel->link, $base . '/app/public');
    $rss_item_links = [];
    foreach ($rss_xml->channel->item as $item) {
        $rss_item_links[] = (string)$item->link;
    }
    check('a položky na ni také', array_values(array_unique($rss_item_links)), [$base . '/app/public']);

    $guids = [];
    $titles = [];
    $pub_dates = [];
    foreach ($rss_xml->channel->item as $item) {
        $guids[] = (string)$item->guid;
        $titles[] = (string)$item->title;
        $pub_dates[] = (string)$item->pubDate;
    }

    // Opening and resolution are two items with different guids. If the resolution
    // were merely appended to the original item, the reader would never show it
    // to the subscriber - a guid displayed once is not printed again.
    check_true('uzavřený incident má položku o vzniku', in_array('incident-901-opened', $guids, true));
    check_true('uzavřený incident má položku o vyřešení', in_array('incident-901-resolved', $guids, true));

    // An ongoing incident has no resolution - deriving one from "now" would be
    // an invented value about something that did not happen.
    check_true('probíhající incident má položku o vzniku', in_array('incident-902-opened', $guids, true));
    check_false('probíhající incident nemá vyřešení', in_array('incident-902-resolved', $guids, true));

    check_true('název monitoru je v položce', str_contains($rss_body, 'Testovací web'));
    check_true('každá položka má pubDate', count($pub_dates) === count($guids) && !in_array('', $pub_dates, true));

    // Newest on top - readers take the order from the feed.
    $first_ts = !empty($pub_dates) ? strtotime($pub_dates[0]) : 0;
    $last_ts = !empty($pub_dates) ? strtotime(end($pub_dates)) : 0;
    check_true('položky jsou od nejnovější', $first_ts >= $last_ts);
    check_true('titulek rozlišuje výpadek a vyřešení', count(array_unique($titles)) === count($titles));
}

if (!empty($cookie_jar)) {
    // A hidden page - an anonym must get 404 exactly like a nonexistent slug.
    [$code] = api_post($base, 'action=save_status_page', [
        'id' => 0,
        'title' => 'Skrytá pro RSS',
        'slug' => 'skryta-rss',
        'isPublic' => false,
        'monitorIds' => [1],
    ], $cookie_jar);
    check('skrytou stránku jde založit', $code, 200);

    $hidden_ch = curl_init($base . '/rss.php?page=skryta-rss');
    curl_setopt_array($hidden_ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $hidden_body = (string)curl_exec($hidden_ch);
    $hidden_code = (int)curl_getinfo($hidden_ch, CURLINFO_RESPONSE_CODE);
    check('RSS skryté stránky je pro anonyma 404', $hidden_code, 404);
    check_true('RSS skryté stránky nevydá žádný kanál', !str_contains($hidden_body, '<rss'));

    // And a public page must serve the feed, otherwise the test above would
    // pass even with every slugged feed broken.
    api_post($base, 'action=save_status_page', [
        'id' => 0,
        'title' => 'Veřejná pro RSS',
        'slug' => 'verejna-rss',
        'isPublic' => true,
        'monitorIds' => [1],
    ], $cookie_jar);

    $pub_ch = curl_init($base . '/rss.php?page=verejna-rss');
    curl_setopt_array($pub_ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $pub_body = (string)curl_exec($pub_ch);
    $pub_code = (int)curl_getinfo($pub_ch, CURLINFO_RESPONSE_CODE);
    check('RSS veřejné stránky vrací 200', $pub_code, 200);
    check_true('RSS veřejné stránky nese název stránky', str_contains($pub_body, 'Veřejná pro RSS'));
    check_true('a odkazuje na tu stránku v /app', str_contains($pub_body, '<link>' . $base . '/app/public?page=verejna-rss</link>'));
}

// An install under a subdirectory links to the /app next to its /status.
// The test server serves the root only, so the feed runs in a child. Its
// Host is the server's own name, so bk_link_origin() takes it.
$rss_sub_out = [];
exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('$_SERVER["SCRIPT_NAME"] = "/monitoring/status/rss.php";'
    . '$_SERVER["HTTP_HOST"] = "example.test"; $_SERVER["SERVER_NAME"] = "example.test"; require ' . var_export($root . '/rss.php', true) . ';') . ' 2>&1', $rss_sub_out);
check('instalace v podadresáři: kanál odkazuje na /app vedle svého /status',
    preg_match('~<link>([^<]*)</link>~', implode("\n", $rss_sub_out), $rss_sub_m) ? $rss_sub_m[1] : implode("\n", $rss_sub_out),
    'http://example.test/monitoring/app/public');

// =======================================================================
// 10. Escalation - the safety net for an alert nobody saw
// =======================================================================
//
// The decision logic has database-free tests. This is about the full
// mechanism: what really gets written to the database and above all what
// does NOT when escalation has nowhere to go.
require_once __DIR__ . '/../bootstrap.php';

// An incident for everybody, told with ready sentences: one click says it in
// both languages, sets the state that belongs to it and takes the incident over.
$say_find = function (int $id, bool $public) use ($base, $cookie_jar): array {
    [, $answer] = $public ? api_get($base, 'action=incidents&scope=public') : api_get_auth($base, 'action=incidents', $cookie_jar);
    return [array_column($answer['manualIncidents'] ?? [], null, 'id')[$id] ?? [], $answer];
};
$say_words = fn (array $row): array => array_map(fn (array $u): array => [$u['status'], $u['message'], $u['messageEn'], $u['automatic']], $row['updates'] ?? []);
$say_ready = BK_INCIDENT_SENTENCES;
foreach (['watching', 'solved', 'nic'] as $say_bad) {
    [$say_code] = api_post($base, 'action=create_incident', ['title' => 'Nemá vzniknout', 'sentence' => $say_bad], $cookie_jar);
    check("nový incident nezačne větou {$say_bad}", $say_code, 400);
}
check('a žádný nevznikl', (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE title = 'Nemá vzniknout'")->fetchColumn(), 0);
[$say_code, $say_new] = api_post($base, 'action=create_incident',
    ['title' => 'Výpadek hostingu', 'sentence' => 'provider', 'message' => $say_ready['provider']['en']], $cookie_jar);
$say_id = (int)($say_new['id'] ?? 0);
[$say_row, $say_answer] = $say_find($say_id, false);
check('incident začne hotovou větou, jejím stavem a je převzatý',
    [$say_code, $say_row['status'] ?? null, $say_row['acknowledgedBy'] ?? null, $say_row['onStatusPage'] ?? null, $say_words($say_row)],
    [200, 'identified', 'admin', true, [['identified', '[admin] ' . $say_ready['provider']['cs'], '[admin] ' . $say_ready['provider']['en'], false]]]);
check('správce dostane k incidentům i hotové věty', $say_answer['sentences'] ?? null,
    array_map(fn (string $key): array => ['key' => $key] + $say_ready[$key], array_keys($say_ready)));
[$say_code] = api_post($base, 'action=incident_action', ['id' => $say_id, 'op' => 'note', 'sentence' => 'watching', 'message' => 'Běží, ale pomalu.'], $cookie_jar);
[$say_code2] = api_post($base, 'action=incident_action', ['id' => $say_id, 'op' => 'note', 'message' => 'Vlastní slova.'], $cookie_jar);
[$say_code3] = api_post($base, 'action=incident_action', ['id' => $say_id, 'op' => 'note', 'sentence' => 'nic', 'message' => 'x'], $cookie_jar);
[$say_code4] = api_post($base, 'action=incident_action', ['id' => $say_id, 'op' => 'note', 'message' => '  '], $cookie_jar);
check('přepsaná věta a vlastní slova projdou, neznámá věta a prázdná zpráva ne', [$say_code, $say_code2, $say_code3, $say_code4], [200, 200, 400, 400]);
[$say_code] = api_post($base, 'action=incident_action', ['id' => $say_id, 'op' => 'note', 'sentence' => 'solved'], $cookie_jar);
[$say_row, $say_answer] = $say_find($say_id, true);
check('návštěvník čte věty bez jména, ve svém jazyce, a poslední incident uzavře', [$say_code, $say_row['status'] ?? null, $say_words($say_row)], [200, 'resolved', [
    ['identified', $say_ready['provider']['cs'], $say_ready['provider']['en'], false],
    ['monitoring', 'Běží, ale pomalu.', null, false],
    ['monitoring', 'Vlastní slova.', null, false],
    ['resolved', $say_ready['solved']['cs'], $say_ready['solved']['en'], false],
]]);
check_false('hotové věty veřejná odpověď nenese', array_key_exists('sentences', $say_answer ?? []));
// A page open since before the end must not close it a second time.
$pdo->exec("UPDATE incidents SET resolved_at = '2026-07-10 09:00:00' WHERE id = {$say_id}");
[$say_code] = api_post($base, 'action=incident_action', ['id' => $say_id, 'op' => 'resolve'], $cookie_jar);
[$say_code2] = api_post($base, 'action=incident_action', ['id' => $say_id, 'op' => 'note', 'sentence' => 'looking'], $cookie_jar);
check('uzavřený incident nejde uzavřít znovu ani mu vrátit stav, konec zůstane',
    [$say_code, $say_code2, $pdo->query("SELECT CONCAT(status, ' ', resolved_at) FROM incidents WHERE id = {$say_id}")->fetchColumn()], [409, 409, 'resolved 2026-07-10 09:00:00']);

// Whose incident it is. One opened while the service runs is about something
// else than an outage: a restart in the middle of it closed it with "reachable
// again", and the outage itself left no record.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES (96, 'Čí je incident', 'port', '10.0.0.96', 'up', 'Test')");
$ow_story = fn (int $id): array => [$pdo->query("SELECT status FROM incidents WHERE id = {$id}")->fetchColumn(),
    $pdo->query("SELECT message FROM incident_updates WHERE incident_id = {$id} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)];
$ow_turn = function (string ...$states) use ($pdo): bool {
    foreach ($states as $state) {
        bk_incident_lifecycle($pdo, ['id' => 96, 'name' => 'Čí je incident'], $state, $state === 'down' ? 'Ping bez odpovědi' : '');
    }
    return bk_has_open_incident($pdo, 96);
};
$ow_fell = 'Automaticky detekován výpadek. Důvod: Ping bez odpovědi';
[$ow_code, $ow_new] = api_post($base, 'action=create_incident', ['monitorId' => 96, 'title' => 'Pomalé odpovědi', 'message' => 'Hledáme proč.'], $cookie_jar);
$ow_id = (int)($ow_new['id'] ?? 0);
check('incident nad běžícím monitorem není výpadek a jeho návrat z údržby se kvůli němu nehlásí', [$ow_code, bk_has_open_incident($pdo, 96)], [200, false]);
check('výpadek uprostřed se do něj zapíše jednou a trvá', [$ow_turn('down', 'down'), $ow_story($ow_id)],
    [true, ['investigating', ['[admin] Hledáme proč.', $ow_fell]]]);
check('návrat také, a incident zůstane otevřený tomu, kdo ho otevřel', [$ow_turn('up', 'up'), $ow_story($ow_id)],
    [false, ['investigating', ['[admin] Hledáme proč.', $ow_fell, 'Monitor je opět dostupný.']]]);
check('další výpadek se zapíše znovu a druhý incident nevznikne',
    [$ow_turn('down'), count($ow_story($ow_id)[1]), (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE monitor_id = 96 AND status != 'resolved'")->fetchColumn()], [true, 4, 1]);
$ow_turn('up');
api_post($base, 'action=incident_action', ['id' => $ow_id, 'op' => 'resolve'], $cookie_jar);
// The app's own one closes by itself, also after somebody has written into it.
$ow_turn('down');
$ow_id = (int)$pdo->query("SELECT MAX(id) FROM incidents WHERE monitor_id = 96")->fetchColumn();
api_post($base, 'action=incident_action', ['id' => $ow_id, 'op' => 'note', 'message' => 'Vyměňujeme kabel.'], $cookie_jar);
check('incident výpadku skončí s výpadkem, i když do něj někdo psal', [$ow_turn('up'), $ow_story($ow_id)],
    [false, ['resolved', [$ow_fell, '[admin] Vyměňujeme kabel.', 'Monitor je opět dostupný - incident uzavřen automaticky.']]]);
// One written by hand about an outage that lasts is about that outage.
$pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 96");
[, $ow_new] = api_post($base, 'action=create_incident', ['monitorId' => 96, 'title' => 'Bez proudu', 'message' => 'Čekáme na elektriku.'], $cookie_jar);
$ow_id = (int)($ow_new['id'] ?? 0);
check('incident nad trvajícím výpadkem skončí s ním', [bk_has_open_incident($pdo, 96), $ow_turn('up'), $ow_story($ow_id)],
    [true, false, ['resolved', ['Monitor je v tuto chvíli nedostupný.', '[admin] Čekáme na elektriku.', 'Monitor je opět dostupný - incident uzavřen automaticky.']]]);
$pdo->exec("DELETE FROM incident_updates WHERE incident_id IN (SELECT id FROM incidents WHERE monitor_id = 96)");
$pdo->exec('DELETE FROM incidents WHERE monitor_id = 96');
$pdo->exec('DELETE FROM monitors WHERE id = 96');

// Who writes to the visitors works on it: the escalation has nobody to wake.
$pdo->exec("INSERT INTO incidents (title, impact, status, created_at) VALUES ('Nikdo ho nepřevzal', 'minor', 'investigating', DATE_SUB(NOW(), INTERVAL 40 MINUTE))");
$say_id2 = (int)$pdo->lastInsertId();
$say_due = fn (): bool => bk_escalation_due($pdo->query("SELECT * FROM incidents WHERE id = {$say_id2}")->fetch(), 15)['escalate'];
$say_who = fn (): string => (string)$pdo->query("SELECT acknowledged_by FROM incidents WHERE id = {$say_id2}")->fetchColumn();
$say_before = $say_due();
api_post($base, 'action=incident_action', ['id' => $say_id2, 'op' => 'note', 'sentence' => 'looking'], $cookie_jar);
check('zpráva návštěvníkům incident převezme a eskalace mlčí', [$say_before, $say_due(), $say_who()], [true, false, 'admin']);
$pdo->exec("UPDATE incidents SET acknowledged_by = 'kolega' WHERE id = {$say_id2}");
api_post($base, 'action=incident_action', ['id' => $say_id2, 'op' => 'note', 'sentence' => 'known'], $cookie_jar);
check('kdo ho převzal první, tomu zůstane', $say_who(), 'kolega');
$pdo->exec("DELETE FROM incident_updates WHERE incident_id IN ({$say_id}, {$say_id2})");
$pdo->exec("DELETE FROM incidents WHERE id IN ({$say_id}, {$say_id2})");

// Enrichment borrows from another monitor on the same machine only what the
// viewer may see (bk_visible_monitor_ids). monitor.php printed the borrowed
// processes. /app shows them nowhere, so the gate is checked on
// bk_enrich_monitor_details() itself, under each viewer's session -
// monitor_insights and the findings run the same function.
$ma_before = $pdo->query("SELECT id, asset_id, agent_key, last_details FROM monitors WHERE id IN (1, 2)")->fetchAll();
$pdo->exec("INSERT INTO assets (name) VALUES ('Sdílený stroj')");
$ma_asset = (int)$pdo->lastInsertId();
$pdo->prepare("UPDATE monitors SET asset_id = ? WHERE id IN (1, 2)")->execute([$ma_asset]);
$pdo->prepare("UPDATE monitors SET agent_key = 'test-sibling-key', last_details = ? WHERE id = 2")
    ->execute([json_encode(['agent_last_seen' => time(), 'top_cpu_processes' => [['name' => 'tajny-proces', 'cpu' => 91.0, 'ram_mb' => 12]]])]);
$pdo->exec("INSERT INTO users (username, email, password_hash, role) VALUES ('enrich_tester', 'enrich@example.com', 'x', 'user')");
$ma_uid = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO monitor_users (monitor_id, user_id) VALUES (1, {$ma_uid})");
$ma_enrich = function (array $session) use ($pdo): array {
    $ma_saved = $_SESSION ?? [];
    $_SESSION = $session;
    $ma_mon = $pdo->query("SELECT * FROM monitors WHERE id = 1")->fetch();
    $ma_det = [];
    bk_enrich_monitor_details($pdo, $ma_mon, $ma_det);
    $_SESSION = $ma_saved;
    return array_column($ma_det['top_cpu_processes'] ?? [], 'name');
};
check('uživatel s jedním monitorem si procesy cizího monitoru na stejném stroji nepůjčí',
    $ma_enrich(['admin_logged_in' => true, 'admin_id' => $ma_uid, 'admin_role' => 'user']), []);
check('admin si je půjčí', $ma_enrich(['admin_logged_in' => true, 'admin_id' => 1, 'admin_role' => 'admin']), ['tajny-proces']);
$ma_restore = $pdo->prepare("UPDATE monitors SET asset_id = ?, agent_key = ?, last_details = ? WHERE id = ?");
foreach ($ma_before as $row) {
    $ma_restore->execute([$row['asset_id'], $row['agent_key'], $row['last_details'], (int)$row['id']]);
}
$pdo->prepare("DELETE FROM assets WHERE id = ?")->execute([$ma_asset]);
$pdo->exec("DELETE FROM monitor_users WHERE user_id = {$ma_uid}");
$pdo->exec("DELETE FROM users WHERE id = {$ma_uid}");

// Preset thresholds actually apply. bk_effective_threshold had tests but
// NO production caller - the preset editor offered thresholds while the
// alerts/tips/bands read only the monitor's value.
$pdo->exec("INSERT INTO metric_presets (id, name, cpu_threshold) VALUES (77, 'Tvrdší CPU limit', 70)");
$pdo->exec("UPDATE monitors SET preset_id = 77, cpu_threshold = 90, ram_threshold = 95 WHERE id = 2");
$thr_row = $pdo->query("SELECT * FROM monitors WHERE id = 2")->fetch();
$thr_eff = bk_monitor_thresholds($pdo, $thr_row);
check('preset práh přebíjí hodnotu monitoru', $thr_eff['cpu'], 70);
check('preset bez RAM prahu nechá hodnotu monitoru', $thr_eff['ram'], 95);
$thr_eff_nopdo = bk_monitor_thresholds(null, $thr_row);
check('bez PDO zůstává hodnota monitoru (žádný pád)', $thr_eff_nopdo['cpu'], 90);

// And here end-to-end over HTTP: the chart band (metric_detail) must draw the
// preset's limit - the very one agent_api actually alerts at.
[, $thr_detail] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=cpu', $cookie_jar);
check('metric_detail kreslí pásmo podle presetu', $thr_detail['thresholds']['critical'] ?? null, 70);

// "6 ms proti čemu a na čem?" - detail metriky musí umět pojmenovat cíl měření
// i místo, odkud se měří. Neznámé zůstává null, nikdy vymyšlená lokalita.
check('metric_detail vrací cíl měření', $thr_detail['monitor']['target'] ?? null, '10.0.0.1');
check_true('práh warning je označený jako odvozený', ($thr_detail['thresholdsDerived']['warning'] ?? null) === true);

// Predpoved zaplneni: cislo, ktere doted mel jen text insightu, takze odznak
// "Plno za X dni" nemel co zobrazit. Chybejici predpoved = klic chybi, ne nula.
$pdo->exec("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key = 'hdd'");
for ($i = 13; $i >= 0; $i--) {
    $day = date('Y-m-d', time() - $i * 86400);
    $val = 60 + (13 - $i) * 2; // roste o dve procenta denne
    $pdo->exec("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples)
                VALUES (2, '{$day}', 'hdd', {$val}, {$val}, {$val}, 10)
                ON DUPLICATE KEY UPDATE avg_val = VALUES(avg_val), min_val = VALUES(min_val), max_val = VALUES(max_val)");
}
// Somebody still measures it: the days count from now.
$pdo->exec('INSERT INTO vps_metrics (monitor_id, hdd_usage) VALUES (2, 86)');
$hdd_now = (int)$pdo->lastInsertId();
[, $batch] = api_get_auth($base, 'action=metric_series_batch&monitor_id=2&period=24h', $cookie_jar);
$pdo->exec("DELETE FROM vps_metrics WHERE id = {$hdd_now}");
$hdd_series = $batch['series']['hdd'] ?? null;
check_true('rostoucí disk dostane predikci zaplnění', is_array($hdd_series) && isset($hdd_series['daysToFull']));
check_true('a je to kladný počet dní', ($hdd_series['daysToFull'] ?? 0) > 0 && ($hdd_series['daysToFull'] ?? 0) <= 90);
$pdo->exec("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key = 'hdd'");
[, $batch2] = api_get_auth($base, 'action=metric_series_batch&monitor_id=2&period=24h', $cookie_jar);
check_true(
    'bez růstu se predikce nevrací vůbec',
    !array_key_exists('daysToFull', $batch2['series']['hdd'] ?? [])
);
// "%d" made 1 of "1,100": a response that grew twelve times was "up by 1 %".
require_once $root . '/lang.php';
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES (9650, 'Pomalý web', 'web', 'https://web-9650.test', 'up', 'Test')");
$pdo->exec('INSERT INTO uptime_daily (monitor_id, day, avg_response_ms) VALUES '
    . implode(', ', array_map(fn (int $i): string => "(9650, CURDATE() - INTERVAL {$i} DAY, " . ($i > 6 ? 10 : 120) . ')', range(0, 13))));
check('odezva dvanáctkrát delší je o 1100 % delší', array_column(bk_get_forecast_insights($pdo, ['id' => 9650]), 'text'),
    ['Latence se za posledních 14 dní zvýšila přibližně o 1100 %.']);
$pdo->exec('DELETE FROM uptime_daily WHERE monitor_id = 9650');
$pdo->exec('DELETE FROM monitors WHERE id = 9650');
check_true('a critical jako nastavený', ($thr_detail['thresholdsDerived']['critical'] ?? null) === false);
check_true('klíč port je přítomen', array_key_exists('port', $thr_detail['monitor'] ?? []));
check_true('klíč checkedFrom je přítomen', array_key_exists('checkedFrom', $thr_detail['monitor'] ?? []));
// array_key_exists, ne ?? - ten by null pod testem zaměnil za fallback.
check_true(
    'bez zapsané lokality zůstává checkedFrom null',
    array_key_exists('checkedFrom', $thr_detail['monitor'] ?? []) && $thr_detail['monitor']['checkedFrom'] === null
);
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_from, checked_at)
            VALUES (2, 'up', 5, 'Praha, CZ', NOW())");
// Only the metrics the SERVER measures may claim a vantage point. CPU is
// measured by the agent about its own machine. Handing back cron's own label
// would claim the router's processor was measured from the hosting.
[, $cf_cpu] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=cpu', $cookie_jar);
check_true(
    'u metriky od agenta zůstává checkedFrom null',
    array_key_exists('checkedFrom', $cf_cpu['monitor'] ?? []) && $cf_cpu['monitor']['checkedFrom'] === null
);
[, $cf_detail] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=response_time', $cookie_jar);
check('u odezvy se lokalita vrátí', $cf_detail['monitor']['checkedFrom'] ?? null, 'Praha, CZ');
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_from, source, checked_at) VALUES (2, 'up', 90, 'Tokio, JP', 'probe', NOW())");
[, $cf_probe] = api_get_auth($base, 'action=metric_detail&monitor_id=2&metric=response_time', $cookie_jar);
check('a novější řádek regionální sondy ji nepřepíše', $cf_probe['monitor']['checkedFrom'] ?? null, 'Praha, CZ');
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 2");
$pdo->exec("UPDATE monitors SET preset_id = NULL, cpu_threshold = 90, ram_threshold = 95 WHERE id = 2");
$pdo->exec("DELETE FROM metric_presets WHERE id = 77");

// bk_setting_set() replaces the hand-written settings upserts. The row must
// be what those upserts stored, NULL and '' included, and get_setting() in
// the same request must see it: before, it
// answered the value read at the start of the request (a cron run with an
// empty ip_loc_local looked the location up again for every monitor).
$sw_row = function (string $key) use ($pdo) {
    $stmt = $pdo->prepare("SELECT key_value FROM settings WHERE key_name = ?");
    $stmt->execute([$key]);
    $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
    return $rows === [] ? 'bez řádku' : $rows[0];
};
$sw_keys = ['bk_test_sw_old', 'bk_test_sw_new'];
try {
    $sw_old = $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE key_value = ?");
    $sw_same = [];
    foreach (['stará', 'nová', '', null, '1', '{"at":1767225600,"data":{"a":"ě"}}', '🇨🇿 Praha, CZ'] as $sw_v) {
        $sw_old->execute(['bk_test_sw_old', $sw_v, $sw_v]);
        bk_setting_set($pdo, 'bk_test_sw_new', $sw_v);
        $sw_same[] = [$sw_row('bk_test_sw_old'), $sw_row('bk_test_sw_new')];
    }
    check('zápis nastavení uloží totéž co ruční upsert, NULL i prázdný řetězec',
        $sw_same, [['stará', 'stará'], ['nová', 'nová'], ['', ''], [null, null], ['1', '1'],
            ['{"at":1767225600,"data":{"a":"ě"}}', '{"at":1767225600,"data":{"a":"ě"}}'], ['🇨🇿 Praha, CZ', '🇨🇿 Praha, CZ']]);
    check('get_setting hned po zápisu vrátí novou hodnotu, ne tu ze začátku požadavku',
        [get_setting('bk_test_sw_new', 'výchozí'), $GLOBALS['system_settings']['bk_test_sw_new'] ?? 'chybí'],
        ['🇨🇿 Praha, CZ', '🇨🇿 Praha, CZ']);
    bk_setting_set($pdo, 'bk_test_sw_new', null);
    check('uložené NULL čte get_setting jako nenastavené (výchozí hodnota)',
        [get_setting('bk_test_sw_new', 'výchozí'), array_key_exists('bk_test_sw_new', $GLOBALS['system_settings'])],
        ['výchozí', true]);

    // A write that fails throws and leaves the snapshot as it was.
    $sw_dead = new class ('mysql:') extends PDO {
        public function __construct(string $dsn) {}
        public function prepare(string $query, array $options = []): PDOStatement|false {
            throw new PDOException('zápis selhal');
        }
    };
    bk_setting_set($pdo, 'bk_test_sw_new', 'uložená');
    try {
        bk_setting_set($sw_dead, 'bk_test_sw_new', 'neuložená');
        $sw_threw = false;
    } catch (PDOException $e) {
        $sw_threw = true;
    }
    check('nepovedený zápis vyhodí výjimku a v paměti nechá uloženou hodnotu',
        [$sw_threw, get_setting('bk_test_sw_new', 'výchozí'), $sw_row('bk_test_sw_new')], [true, 'uložená', 'uložená']);
} finally {
    $pdo->prepare("DELETE FROM settings WHERE key_name IN (?, ?)")->execute($sw_keys);
    foreach ($sw_keys as $sw_k) {
        unset($GLOBALS['system_settings'][$sw_k]);
    }
}

// bk_kv_cache_get/put/clear: the five caches kept in settings, one envelope
// ({at, data}), each with the lifetime BK_KV_CACHES gives it, and one clear.
// They used to read, check and write their rows by hand, and the archive's
// own list of keys had left health_cache_public out.
$kv_rows = fn (): array => $pdo->query("SELECT key_name FROM settings
    WHERE key_name LIKE 'findings%' OR key_name LIKE 'health%' OR key_name LIKE 'dashboard_insights%'
       OR key_name LIKE 'regions%' OR key_name LIKE 'websites_overview%' OR key_name LIKE 'bk_test_kv%'
    ORDER BY key_name")->fetchAll(PDO::FETCH_COLUMN);
$kv_entry = fn (int $age, array $data): string => (string)json_encode(['at' => time() - $age, 'data' => $data]);
try {
    bk_kv_cache_clear($pdo);
    bk_kv_cache_put($pdo, 'findings_summary_abc', ['total' => 3]);
    $kv_put = bk_kv_cache_get('findings_summary_abc');
    check('uložená položka cache se přečte i se svým časem',
        [$kv_put['data'] ?? null, abs(($kv_put['at'] ?? 0) - time()) <= 10], [['total' => 3], true]);
    // findings_summary_ lives 60 s, websites_overview_cache 600 s.
    bk_setting_set($pdo, 'findings_summary_old', $kv_entry(60, ['total' => 1]));
    // Ten seconds inside the limit: a loaded CI runner can lose a second or two
    // between this write and the read below. The one at the limit only gets older.
    bk_setting_set($pdo, 'findings_summary_young', $kv_entry(50, ['total' => 1]));
    bk_setting_set($pdo, 'websites_overview_cache', $kv_entry(590, ['monitors' => []]));
    check('položka stará jako životnost své cache se nepoužije, o trochu mladší ano',
        [bk_kv_cache_get('findings_summary_old'), bk_kv_cache_get('findings_summary_young')['data'] ?? null,
            bk_kv_cache_get('websites_overview_cache')['data'] ?? null],
        [null, ['total' => 1], ['monitors' => []]]);
    // An answer kept in an older shape is computed again, not served.
    bk_setting_set($pdo, 'dashboard_insights_cache_cs', (string)json_encode(['at' => time(), 'v' => 2, 'insights' => [['text' => 'x']]]));
    bk_setting_set($pdo, 'dashboard_insights_cache_en', '{nečitelné');
    bk_setting_set($pdo, 'health_cache_public', $kv_entry(0, ['network' => ['score' => 80]]));
    check('starý tvar, nečitelný JSON a data, která volající odmítne, cache nevrátí', [
        bk_kv_cache_get('dashboard_insights_cache_cs'), bk_kv_cache_get('dashboard_insights_cache_en'),
        bk_kv_cache_get('health_cache_public', fn (array $d): bool => is_array($d['network']['deductions'] ?? null)),
    ], [null, null, null]);

    // A key or prefix of no listed cache is a mistake in the caller, not a miss.
    $kv_refused = [];
    foreach ([
        fn () => bk_kv_cache_get('bk_test_kv_jina'),
        fn () => bk_kv_cache_put($pdo, 'bk_test_kv_jina', ['a' => 1]),
        fn () => bk_kv_cache_clear($pdo, ['regions_']),
    ] as $kv_call) {
        try {
            $kv_call();
            $kv_refused[] = false;
        } catch (InvalidArgumentException $e) {
            $kv_refused[] = true;
        }
    }
    check('klíč ani prefix mimo BK_KV_CACHES cache nepřijme', $kv_refused, [true, true, true]);

    // One cache by its prefix, from the table and from this request's
    // snapshot. '_' is a character of the prefix there, not LIKE's wildcard.
    bk_setting_set($pdo, 'findingsXsummaryXabc', 'jiný klíč');
    bk_setting_set($pdo, 'regions_cache_7d', $kv_entry(0, ['regions' => []]));
    bk_kv_cache_clear($pdo, ['findings_summary_']);
    check('smazání podle prefixu vezme jen tu jednu cache, z tabulky i z paměti', [
        $kv_rows(), array_key_exists('findings_summary_young', $GLOBALS['system_settings']),
        array_key_exists('regions_cache_7d', $GLOBALS['system_settings']),
    ], [['dashboard_insights_cache_cs', 'dashboard_insights_cache_en', 'findingsXsummaryXabc', 'health_cache_public',
        'regions_cache_7d', 'websites_overview_cache'], false, true]);
    bk_kv_cache_clear($pdo);
    check('smazání bez prefixu vezme všech pět cache a nic jiného',
        [$kv_rows(), array_key_exists('health_cache_public', $GLOBALS['system_settings'])], [['findingsXsummaryXabc'], false]);

    // A write that fails is logged, and the caller's answer goes out anyway.
    $kv_dead = new class ('mysql:') extends PDO {
        public function __construct(string $dsn) {}
        public function prepare(string $query, array $options = []): PDOStatement|false {
            throw new PDOException('zápis selhal');
        }
    };
    $kv_log = (string)tempnam(sys_get_temp_dir(), 'bk_kv_log');
    $kv_log_prev = ini_set('error_log', $kv_log);
    bk_kv_cache_put($kv_dead, 'regions_cache_30d', ['regions' => []]);
    ini_set('error_log', (string)$kv_log_prev);
    check('nezapsaná cache se zaloguje, nevyhodí a nic nepředstírá', [
        str_contains((string)file_get_contents($kv_log), '[cache] regions_cache_30d not stored: zápis selhal'),
        bk_kv_cache_get('regions_cache_30d'),
    ], [true, null]);
    @unlink($kv_log);
} finally {
    $pdo->exec("DELETE FROM settings WHERE key_name = 'findingsXsummaryXabc'");
    unset($GLOBALS['system_settings']['findingsXsummaryXabc']);
    bk_kv_cache_clear($pdo);
}

// =======================================================================
// bk_monitor_create(): one way to create a monitor on every path - its
// device in the same transaction, an agent_key, BK_DEFAULT_THRESHOLDS. Five
// INSERTs had columns and defaults of their own: admin.php's import stored
// RAM 90 and disk 95 (R240, the form is gone with D1), and a failed or refused
// save elsewhere left an empty device behind.
// =======================================================================
$mc_assets = fn (): int => (int)$pdo->query("SELECT COUNT(*) FROM assets")->fetchColumn();
$mc_row = function (int $id) use ($pdo): array {
    $stmt = $pdo->prepare("SELECT m.status, m.agent_key, m.cpu_threshold, m.ram_threshold, m.hdd_threshold, m.heartbeat_token,
        m.asset_id, m.is_public, a.name AS asset_name FROM monitors m LEFT JOIN assets a ON a.id = m.asset_id WHERE m.id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch() ?: [];
};
$mc_limits = fn (array $r): array => [(int)($r['cpu_threshold'] ?? -1), (int)($r['ram_threshold'] ?? -1), (int)($r['hdd_threshold'] ?? -1)];
$mc_setup = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'setup_completed'")->fetchColumn();
try {
    $mc_web = bk_monitor_create($pdo, ['name' => 'MC web', 'type' => 'web', 'target' => 'https://mc.example.org']);
    $mc_r = $mc_row($mc_web['id']);
    check('nový monitor: unknown, klíč agenta, výchozí prahy a vlastní zařízení pojmenované po sobě', [
        $mc_r['status'] ?? null, (bool)preg_match('/^[0-9a-f]{32}$/', (string)($mc_r['agent_key'] ?? '')),
        ($mc_r['agent_key'] ?? null) === $mc_web['agent_key'], $mc_limits($mc_r),
        array_key_exists('heartbeat_token', $mc_r) ? $mc_r['heartbeat_token'] : 'chybí',
        $mc_r['asset_name'] ?? null, (int)($mc_r['asset_id'] ?? 0) === $mc_web['asset_id'],
    ], ['unknown', true, true, [90, 95, 90], null, 'MC web', true]);
    $mc_hb = bk_monitor_create($pdo, ['name' => 'MC heartbeat', 'type' => 'heartbeat', 'target' => '', 'heartbeat_interval' => 3600, 'cpu_threshold' => 70],
        $mc_web['asset_id']);
    $mc_r = $mc_row($mc_hb['id']);
    check('heartbeat dostane token, zadané zařízení se použije a zadaný práh platí', [
        (bool)preg_match('/^[0-9a-f]{48}$/', (string)($mc_r['heartbeat_token'] ?? '')), $mc_hb['asset_id'], $mc_limits($mc_r),
    ], [true, $mc_web['asset_id'], [70, 95, 90]]);
    $mc_named = bk_monitor_create($pdo, ['name' => 'MC jméno', 'type' => 'web', 'target' => 'https://mc2.example.org'], null, 'MC zařízení');
    check('nové zařízení může nést jiné jméno než monitor', $mc_row($mc_named['id'])['asset_name'] ?? null, 'MC zařízení');

    $mc_before = $mc_assets();
    try {
        bk_monitor_create($pdo, ['name' => 'MC zlý sloupec', 'type' => 'web', 'name) VALUES (1); --' => 1]);
        $mc_refused = false;
    } catch (InvalidArgumentException $e) {
        $mc_refused = true;
    }
    check('jméno sloupce mimo [a-z0-9_] se odmítne dřív, než se cokoli zapíše', [$mc_refused, $mc_assets() - $mc_before], [true, 0]);

    // A failed monitors INSERT takes its new device back, and leaves no
    // transaction open behind it.
    $pdo->exec("CREATE TRIGGER mc_create_fail BEFORE INSERT ON monitors FOR EACH ROW
                BEGIN IF NEW.name LIKE 'MC selže%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mc test'; END IF; END");
    $pdo->exec("CREATE TRIGGER mc_update_fail BEFORE UPDATE ON monitors FOR EACH ROW
                BEGIN IF NEW.name = 'MC selže úprava' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'mc test'; END IF; END");
    $mc_before = $mc_assets();
    try {
        bk_monitor_create($pdo, ['name' => 'MC selže', 'type' => 'web', 'target' => 'https://mc3.example.org']);
        $mc_threw = false;
    } catch (PDOException $e) {
        $mc_threw = true;
    }
    check('nezdařený INSERT vyhodí výjimku a nové zařízení vezme zpět', [$mc_threw, $mc_assets() - $mc_before, $pdo->inTransaction()], [true, 0, false]);
    // In the caller's transaction it is a part of that one.
    $pdo->beginTransaction();
    $mc_in = bk_monitor_create($pdo, ['name' => 'MC v transakci', 'type' => 'web', 'target' => 'https://mc4.example.org']);
    $mc_open = $pdo->inTransaction();
    $pdo->rollBack();
    check('v transakci volajícího nic sám nepotvrdí', [
        $mc_open, (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE id = {$mc_in['id']}")->fetchColumn(),
        (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE id = {$mc_in['asset_id']}")->fetchColumn(),
    ], [true, 0, 0]);

    // save_monitor: a refused save, a failed one and a failed edit leave no device behind.
    $mc_before = $mc_assets();
    [$mc_c1] = api_post($base, 'action=save_monitor', ['name' => 'MC heartbeat bez intervalu', 'type' => 'heartbeat', 'new_asset_name' => 'MC sirotek'], $cookie_jar);
    [$mc_c2] = api_post($base, 'action=save_monitor', ['name' => 'MC selže přes API', 'type' => 'web', 'target' => 'https://mc5.example.org',
        'new_asset_name' => 'MC sirotek'], $cookie_jar);
    [$mc_c3] = api_post($base, 'action=save_monitor', ['id' => $mc_named['id'], 'name' => 'MC selže úprava', 'type' => 'web',
        'target' => 'https://mc2.example.org', 'new_asset_name' => 'MC sirotek'], $cookie_jar);
    check('odmítnuté, nezdařené i nezdařená úprava nenechají prázdné zařízení', [$mc_c1, $mc_c2, $mc_c3, $mc_assets() - $mc_before], [400, 500, 500, 0]);
    [$mc_c4, $mc_saved] = api_post($base, 'action=save_monitor', ['name' => 'MC přes API', 'type' => 'web', 'target' => 'https://mc6.example.org',
        'new_asset_name' => 'MC nové zařízení', 'is_public' => false], $cookie_jar);
    $mc_r = $mc_row((int)($mc_saved['id'] ?? 0));
    check('save_monitor: nové zařízení, výchozí prahy i přepínač jdou s řádkem', [$mc_c4, $mc_r['asset_name'] ?? null, $mc_limits($mc_r),
        isset($mc_r['is_public']) ? (int)$mc_r['is_public'] : null], [200, 'MC nové zařízení', [90, 95, 90], 0]);
    [$mc_c5] = api_post($base, 'action=save_monitor', ['id' => $mc_named['id'], 'name' => 'MC jméno', 'type' => 'web',
        'target' => 'https://mc2.example.org', 'new_asset_name' => 'MC přesun'], $cookie_jar);
    check('úprava s novým zařízením monitor do něj přesune', [$mc_c5, $mc_row($mc_named['id'])['asset_name'] ?? null], [200, 'MC přesun']);

    // The discovery import without a discovering monitor: a device of its own.
    [$mc_c6, $mc_imp] = api_post($base, 'action=import_discovered_service', ['name' => 'MC objevená služba', 'type' => 'web',
        'target' => 'https://mc7.example.org'], $cookie_jar);
    $mc_r = $mc_row((int)($mc_imp['id'] ?? 0));
    check('import objevené služby: vlastní zařízení, výchozí prahy, assetId v odpovědi', [$mc_c6, $mc_r['asset_name'] ?? null, $mc_limits($mc_r),
        (int)($mc_imp['assetId'] ?? 0) === (int)($mc_r['asset_id'] ?? -1)], [200, 'MC objevená služba', [90, 95, 90], true]);

} finally {
    $pdo->exec("DROP TRIGGER IF EXISTS mc_create_fail");
    $pdo->exec("DROP TRIGGER IF EXISTS mc_update_fail");
    $mc_gone = $pdo->query("SELECT DISTINCT asset_id FROM monitors WHERE name LIKE 'MC %' AND asset_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec("DELETE FROM monitors WHERE name LIKE 'MC %'");
    $pdo->exec("DELETE FROM assets WHERE name LIKE 'MC %'");
    // The digest of a later block lists the events by name.
    $pdo->exec("DELETE FROM monitor_events WHERE monitor_name LIKE 'MC %'");
    foreach ($mc_gone as $mc_asset) {
        $pdo->prepare("DELETE FROM assets WHERE id = ? AND NOT EXISTS (SELECT 1 FROM monitors WHERE asset_id = ?)")->execute([$mc_asset, $mc_asset]);
    }
    if ($mc_setup === false) {
        $pdo->exec("DELETE FROM settings WHERE key_name = 'setup_completed'");
    } else {
        $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'setup_completed'")->execute([$mc_setup]);
    }
}


// Settings load once at startup into the `$system_settings` global (db.php)
// and get_setting() reads from there. A database write alone therefore changes
// nothing - fine in cron, which starts with fresh values, but the test changes
// settings at runtime and must refresh the global itself.
$set_setting = function (string $key, string $value) use ($pdo) {
    $stmt = $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
    $stmt->execute([$key, $value]);
    $GLOBALS['system_settings'] = get_settings($pdo);
};

$pdo->exec("INSERT INTO incidents (id, title, impact, status, monitor_id, created_at)
            VALUES (910, 'Výpadek: nepřevzatý', 'major', 'investigating', 1, DATE_SUB(NOW(), INTERVAL 40 MINUTE))");
$pdo->exec("INSERT INTO incidents (id, title, impact, status, monitor_id, created_at, acknowledged_at, acknowledged_by)
            VALUES (911, 'Výpadek: převzatý', 'major', 'investigating', 1, DATE_SUB(NOW(), INTERVAL 40 MINUTE), DATE_SUB(NOW(), INTERVAL 35 MINUTE), 'admin')");

$esc_state = fn(int $id) => $pdo->query("SELECT escalated_at FROM incidents WHERE id = {$id}")->fetchColumn();

// --- Disabled escalation does nothing ---
$set_setting('escalation_enabled', '0');
$res = bk_process_escalations($pdo);
check('vypnutá eskalace nic nekontroluje', $res['checked'], 0);
check_true('a nic neorazítkuje', $esc_state(910) === null);

// --- Enabled, but without a channel ---
// The stamp must not be set: the incident would look escalated and never speak
// up once a channel was added. A silent failure exactly where the safety net
// fungovat.
$set_setting('escalation_enabled', '1');
$set_setting('escalation_after_mins', '15');
$set_setting('escalation_webhook_url', '');
$res = bk_process_escalations($pdo);
check_true('bez kanálu se incident započítá jako čekající', $res['skipped_no_channel'] >= 1);
// R102: a stored 0 left the switch on and nothing ever overdue.
$set_setting('escalation_after_mins', '0');
$res = bk_process_escalations($pdo);
check_true('uložená nula eskalaci tiše nevypne', $res['skipped_no_channel'] >= 1);
$set_setting('escalation_after_mins', '15');
foreach (['0', '', '-5', '1.5', 'hodina'] as $ea_bad) {
    [$ea_code, $ea_res] = api_post($base, 'action=save_settings', ['settings' => ['escalation_after_mins' => $ea_bad]], $cookie_jar);
    check("save_settings odmítne lhůtu '{$ea_bad}'", [$ea_code, $ea_res['invalidKeys'] ?? null, $pdo->query("SELECT key_value FROM settings WHERE key_name = 'escalation_after_mins'")->fetchColumn()],
        [400, ['escalation_after_mins'], '15']);
}
// A comma ended the goal at 99, and a word instead of a number was a 0.
$nm_save = function (string $key, string $value) use ($base, $cookie_jar, $pdo): array {
    [$code, $res] = api_post($base, 'action=save_settings', ['settings' => [$key => $value]], $cookie_jar);
    return [$code, $res['invalidKeys'] ?? null, $pdo->query('SELECT key_value FROM settings WHERE key_name = ' . $pdo->quote($key))->fetchColumn()];
};
/** Puts the row back as it was, also when there was none. */
$nm_back = function (string $key, string|false $value) use ($pdo, $set_setting): void {
    $value !== false ? $set_setting($key, $value) : $pdo->prepare('DELETE FROM settings WHERE key_name = ?')->execute([$key]);
};
[$nm_goal, $nm_days] = array_map(fn (string $key): string|false => $pdo->query("SELECT key_value FROM settings WHERE key_name = '{$key}'")->fetchColumn(), ['sla_goal_pct', 'process_history_days']);
check('cíl dostupnosti s čárkou se uloží celý', $nm_save('sla_goal_pct', ' 99,95 '), [200, null, '99.95']);
check('a co číslo není nebo není procento, se odmítne', array_map(fn (string $v): array => $nm_save('sla_goal_pct', $v), ['devadesát', '99,95 %', '0', '101', '99,']),
    array_fill(0, 5, [400, ['sla_goal_pct'], '99.95']));
check('prázdný je výchozí', $nm_save('sla_goal_pct', ''), [200, null, '']);
// One stored before the save knew the comma counts too: the report allowed
// more than seven hours of outage where the goal allows twenty minutes.
check('uložený s čárkou platí celý, co není procento, je výchozí', array_map(function (string $stored) use ($set_setting, $base, $cookie_jar): array {
    $set_setting('sla_goal_pct', $stored);
    [, $res] = api_get_auth($base, 'action=sla_report', $cookie_jar);
    return [$res['slaGoal'] ?? null, bk_sla_goal()];
}, ['99,5', '99.5', 'devadesát', '0']), [[99.5, 99.5], [99.5, 99.5], [99.95, 99.95], [99.95, 99.95]]);
$nm_back('sla_goal_pct', $nm_goal);
$set_setting('process_history_days', '30');
check('historii procesů nesmaže slovo ani číslo s jednotkou', array_map(fn (string $v): array => $nm_save('process_history_days', $v), ['třicet', '30 dní', '30,5', '-1', '9999999']),
    array_fill(0, 5, [400, ['process_history_days'], '30']));
check('nula ji vypne, to se smí', $nm_save('process_history_days', '0'), [200, null, '0']);
$nm_back('process_history_days', $nm_days);
check('bez kanálu se nic neodešle', $res['escalated'], 0);
check_true('bez kanálu incident zůstává neorazítkovaný', $esc_state(910) === null);

// The quiet hours are two different hours of the day. A save that leaves one
// out counts with what is stored.
$qh_save = function (array $settings) use ($base, $cookie_jar, $pdo): array {
    [$code, $res] = api_post($base, 'action=save_settings', ['settings' => array_combine(array_map(fn (string $key): string => "quiet_hours_{$key}", array_keys($settings)), $settings)], $cookie_jar);
    return [$code, $res['invalidKeys'] ?? [], $pdo->query("SELECT key_name, key_value FROM settings WHERE key_name LIKE 'quiet!_hours!_%' ESCAPE '!'")->fetchAll(PDO::FETCH_KEY_PAIR)];
};
$pdo->exec("DELETE FROM settings WHERE key_name LIKE 'quiet!_hours!_%' ESCAPE '!'");
foreach (['24', '-1', '', '7:00', '7.5', 'ráno'] as $qh_bad) {
    check("tiché hodiny do '{$qh_bad}' se neuloží", $qh_save(['enabled' => '1', 'from' => '22', 'to' => $qh_bad]), [400, ['quiet_hours_to'], []]);
}
check('ani s přepínačem bez hodnoty', $qh_save(['enabled' => '']), [400, ['quiet_hours_enabled'], []]);
check('ani od nesmyslu, i když se nezapínají', $qh_save(['from' => 'x']), [400, ['quiet_hours_from'], []]);
$qh_same = ['quiet_hours_from', 'quiet_hours_to'];
check('ani od stejné do stejné', $qh_save(['enabled' => '1', 'from' => '7', 'to' => '07']), [400, $qh_same, []]);
check('ani když druhá z nich je výchozí', $qh_save(['enabled' => '1', 'from' => '7']), [400, $qh_same, []]);
check('vypnuté stejné být můžou', $qh_save(['enabled' => '0', 'from' => '7', 'to' => '7'])[0], 200);
check('ale pak nejdou zapnout', $qh_save(['enabled' => '1'])[1], $qh_same);
check('platné se uloží', $qh_save(['enabled' => '1', 'from' => '23', 'to' => '6']), [200, [], ['quiet_hours_enabled' => '1', 'quiet_hours_from' => '23', 'quiet_hours_to' => '6']]);
$pdo->exec("DELETE FROM settings WHERE key_name LIKE 'quiet!_hours!_%' ESCAPE '!'");

// The privacy page: nothing until the settings name the operator and a contact
// a visitor can use, then both, and the limits the clean-ups really read.
$pv_of = function () use ($base): mixed {
    [, $cfg] = api_get($base, 'action=ui_config');
    return array_key_exists('privacy', $cfg ?? []) ? $cfg['privacy'] : 'chybí';
};
$pv_save = fn (array $settings): array => api_post($base, 'action=save_settings', ['settings' => $settings], $cookie_jar);
// What links the page: the sign-in form and the app through action=session,
// and the confirmation mail, which this process renders itself.
$pv_links = function () use ($base, $pdo): array {
    [, $session] = api_get($base, 'action=session');
    $GLOBALS['system_settings'] = get_settings($pdo);
    $mails = array_map(fn (string $lang): string => bk_with_email_lang($lang, fn (): string => bk_public_sub_confirm_mail('abc', 'https://status.example.com')[1]), ['cs', 'en']);
    return [$session['privacy'] ?? 'chybí', array_map(fn (string $body): int => substr_count($body, 'https://status.example.com/app/privacy'), $mails)];
};
check('soukromí: bez nastavení stránka není a nic na ni nevede', [$pv_of(), $pv_links()], [null, [false, [0, 0]]]);
foreach ([['privacy_contact', 'javascript:alert(1)'], ['privacy_contact', 'jana'], ['privacy_policy_url', 'example.com/zasady']] as [$pv_key, $pv_bad]) {
    [$pv_code, $pv_res] = $pv_save(['privacy_operator' => 'Jana Nováková', $pv_key => $pv_bad]);
    check("save_settings odmítne {$pv_key} '{$pv_bad}' a neuloží nic", [$pv_code, $pv_res['invalidKeys'] ?? null,
        (int)$pdo->query("SELECT COUNT(*) FROM settings WHERE key_name LIKE 'privacy!_%' ESCAPE '!'")->fetchColumn()], [400, [$pv_key], 0]);
}
check('soukromí: samotný provozovatel nestačí', [$pv_save(['privacy_operator' => 'Jana Nováková'])[0], $pv_of()], [200, null]);
check('soukromí: s kontaktem nese obojí i lhůty úklidu',
    [$pv_save(['privacy_contact' => 'soukromi@example.com', 'privacy_policy_url' => 'https://example.com/zasady'])[0], $pv_of()],
    [200, [
        'operator' => 'Jana Nováková', 'contact' => 'soukromi@example.com', 'policyUrl' => 'https://example.com/zasady',
        'keeps' => ['signupIpHours' => 1, 'unconfirmedDays' => 7, 'logAddressDays' => 30, 'logDays' => 180, 'auditDays' => 90,
            'measurementDays' => 30, 'programDays' => 30, 'speedtestDays' => 400, 'diskDays' => 730, 'eventDays' => 365],
    ]]);
check('soukromí: vede na ni přihlášení i potvrzovací e-mail', $pv_links(), [true, [1, 1]]);
check('soukromí: vymazaný kontakt stránku zase sundá', [$pv_save(['privacy_contact' => ''])[0], $pv_of()], [200, null]);
$pdo->exec("DELETE FROM settings WHERE key_name LIKE 'privacy!_%' ESCAPE '!'");
$GLOBALS['system_settings'] = get_settings($pdo);

// R7: a failed lookup used to answer "Praha, CZ", and that went into every row.
$loc_proxy = getenv('http_proxy');
putenv('http_proxy=http://127.0.0.1:1');
check('nedostupná geolokace nic nevymyslí', detect_server_location(), null);
putenv($loc_proxy === false ? 'http_proxy' : "http_proxy={$loc_proxy}");
$loc_asked = 0;
$loc_ok = function () use (&$loc_asked): ?string {
    $loc_asked++;
    return '🇩🇪 Frankfurt, DE (Example)';
};
$loc_fail = function () use (&$loc_asked): ?string {
    $loc_asked++;
    return null;
};
bk_setting_set($pdo, 'cron_location', 'Ruční místo');
bk_setting_set($pdo, 'ip_loc_local', '');
check('ručně nastavená lokalita má přednost a nikoho se neptá', [bk_check_location($pdo, $loc_ok), $loc_asked], ['Ruční místo', 0]);
bk_setting_set($pdo, 'cron_location', 'AUTO');
bk_setting_set($pdo, 'ip_loc_local', '🇨🇿 Praha, CZ');
check('dřív vymyšlená Praha se bere jako neznámá', [bk_known_hub_location(), bk_check_location($pdo, $loc_ok), $loc_asked, get_setting('ip_loc_local')],
    ['', '🇩🇪 Frankfurt, DE (Example)', 1, '🇩🇪 Frankfurt, DE (Example)']);
check('zjištěná lokalita se už znovu nezjišťuje', [bk_check_location($pdo, $loc_ok), $loc_asked], ['🇩🇪 Frankfurt, DE (Example)', 1]);
bk_setting_set($pdo, 'ip_loc_local', '');
check('selhání dá štítek, který regiony vynechávají, a nic neuloží', [bk_check_location($pdo, $loc_fail), get_setting('ip_loc_local', '')], ['Main Server', '']);
$loc_asked = 0;
check('selhání se v jednom běhu podruhé nezkouší', [bk_check_location($pdo, $loc_fail), $loc_asked], ['Main Server', 0]);
bk_setting_set($pdo, 'cron_location', '');

// --- A channel that refuses ---
// A dead webhook used to get the stamp anyway: the incident never escalated
// again, cron reported it escalated and no log showed the refusal. An unknown
// action on our own test server answers 400, at once and every time.
$esc_rows = fn(string $delivery) => (int)$pdo->query("SELECT COUNT(*) FROM notification_log
    WHERE kind = 'escalation' AND channel = 'escalation_webhook' AND delivery = '{$delivery}'")->fetchColumn();
$set_setting('escalation_webhook_url', $base . '/api.php?action=bk_eskalace_neexistuje');
check_true('na eskalaci čekají aspoň dva incidenty', (int)$pdo->query("SELECT COUNT(*) FROM incidents
    WHERE status != 'resolved' AND acknowledged_at IS NULL AND escalated_at IS NULL
      AND created_at <= DATE_SUB(NOW(), INTERVAL 15 MINUTE)")->fetchColumn() >= 2);
$res = bk_process_escalations($pdo);
check('odmítnutá eskalace se nepočítá jako eskalovaná', $res['escalated'], 0);
check('ale jako selhání, i s důvodem', [$res['failed'], $res['unknown'], $res['error']], [1, 0, 'HTTP 400']);
// Incidents go by id, so the one refused is the RSS seed 902, not 910. The
// log row names it, so a change of order fails here instead of making the
// stamp check below look at an incident nobody tried.
check('v protokolu je odmítnutý incident i důvod',
    $pdo->query("SELECT subject, error_message FROM notification_log
                 WHERE kind = 'escalation' AND delivery = 'failed'")->fetch(PDO::FETCH_NUM),
    ['Výpadek: Router bez metrik', 'HTTP 400']);
check_true('odmítnutý incident razítko nedostane', $esc_state(902) === null);
// After the refusal the rest (910) wait for the next run instead of each
// paying for the same dead URL.
check('odmítnutí je v protokolu jednou za běh', $esc_rows('failed'), 1);
check_true('zbylé incidenty počkají bez razítka na další běh', $esc_state(910) === null);
// The log row is all that shows a dead escalation webhook in /app: the
// delivery health reads its kind, otherwise only cron's output would say so.
$esc_health = function () use ($base, $cookie_jar): array {
    [$code, $nh] = api_get_auth($base, 'action=notification_health', $cookie_jar);
    $p = array_values(array_filter($nh['problems'] ?? [], fn($p) => ($p['channel'] ?? '') === 'escalation_webhook'))[0] ?? [];
    return [$code, $p['state'] ?? null, $p['lastReason'] ?? null];
};
check('odmítající eskalační webhook ukáže stav doručování i s důvodem', $esc_health(), [200, 'failed', 'HTTP 400']);

// --- With a channel ---
// The webhook targets our own test server: what is verified is the database
// write, not delivery to Discord. It is also the retry of the refused run.
$set_setting('escalation_webhook_url', $base . '/api.php?action=ui_config');
$res = bk_process_escalations($pdo);
// A specific incident is checked, not a sum: the database has more open
// incidents (the RSS seed) and a count-based test would crack on every
// test-data change.
check_true('nepřevzatý incident eskaluje', $res['escalated'] >= 1);
check_true('a dostane razítko', $esc_state(910) !== null);
check_true('odmítnutý incident razítko dostane při dalším běhu', $esc_state(902) !== null);
check_true('převzatý incident razítko nedostane', $esc_state(911) === null);
check('bez selhání a bez nejistoty', [$res['failed'], $res['unknown']], [0, 0]);
check_true('přijatá eskalace je v protokolu jako odeslaná', $esc_rows('sent') >= 1);

// --- Repetition ---
$res = bk_process_escalations($pdo);
check('podruhé už se stejný incident neeskaluje', $res['escalated'], 0);

// --- A channel that takes the message and never answers ---
// The first one is stamped as `unknown`, since the endpoint may have posted
// it. The run used to go on, so a stalled endpoint made every further due
// incident sit out the timeout and get a stamp nobody confirmed. The fake
// endpoint reads the request and hangs up without an answer: the same
// verdict as a timeout after the body left, without the 5 s wait.
$pdo->exec("INSERT INTO incidents (id, title, impact, status, monitor_id, created_at)
            VALUES (912, 'Výpadek: bez odpovědi první', 'major', 'investigating', 1, DATE_SUB(NOW(), INTERVAL 30 MINUTE)),
                   (913, 'Výpadek: bez odpovědi druhý', 'major', 'investigating', 1, DATE_SUB(NOW(), INTERVAL 30 MINUTE))");
$esc_silent = proc_open([PHP_BINARY, __DIR__ . '/fixtures/webhook_no_answer_server.php'], [1 => ['pipe', 'w']], $esc_silent_pipes);
$esc_silent_port = is_resource($esc_silent) ? (int)fgets($esc_silent_pipes[1]) : 0;
check_true('webhook bez odpovědi naslouchá', $esc_silent_port > 0);
try {
    $set_setting('escalation_webhook_url', "http://127.0.0.1:{$esc_silent_port}/hook");
    $res = bk_process_escalations($pdo);
    check('bez odpovědi po odeslání se neví: ani eskalováno, ani selhání',
        [$res['escalated'], $res['failed'], $res['unknown']], [0, 0, 1]);
    check_true('nepotvrzený incident razítko dostane, aby neodcházel každou minutu', $esc_state(912) !== null);
    check('nepotvrzené odeslání je v protokolu jednou za běh', $esc_rows('unknown'), 1);
    check_true('zbylé incidenty na mlčící webhook nečekají a počkají na další běh', $esc_state(913) === null);
    check('mlčící eskalační webhook ukáže stav doručování jako nepotvrzený', array_slice($esc_health(), 0, 2), [200, 'unknown']);
} finally {
    if (is_resource($esc_silent)) {
        proc_terminate($esc_silent);
        proc_close($esc_silent);
    }
}
$set_setting('escalation_webhook_url', $base . '/api.php?action=ui_config');
bk_process_escalations($pdo);
check('počkaný incident odejde při dalším běhu, tentokrát potvrzeně',
    $pdo->query("SELECT delivery FROM notification_log
                 WHERE kind = 'escalation' AND subject = 'Výpadek: bez odpovědi druhý'")->fetchAll(PDO::FETCH_COLUMN),
    ['sent']);
check_true('a teprve pak dostane razítko', $esc_state(913) !== null);

$set_setting('escalation_enabled', '0');
$pdo->exec("DELETE FROM incidents WHERE id IN (912, 913)");
// The section on the outgoing message log below counts the rows of monitor 1.
$pdo->exec("DELETE FROM notification_log WHERE kind = 'escalation'");

// =======================================================================
// 11. Endpoints that were missing while calls to them silently fell through
// =======================================================================
//
// api.php used to answer an unknown action with the default service overview
// and a 200, so calling a nonexistent endpoint looked like success. These tests
// guard both: that the guard rejects an unknown action and that the missing
// endpoints really exist and do something.
[$code, $unknown] = api_get($base, 'action=rozhodne_neexistujici_akce');
check('neznámá akce vrací 400, ne tiché 200', $code, 400);
check_true('a řekne, co je špatně', str_contains((string)($unknown['error'] ?? ''), 'Neznámá akce'));
// bk_api_error() and bk_api_json() answer these now: over HTTP the body is
// still exactly the bytes the http_response_code() + echo json_encode() pair sent.
[$code, , $raw] = bk_raw_request($base . '/api.php?action=rozhodne_neexistujici_akce');
check('chyba přes HTTP: bajty stejné jako dřív', [$code, $raw], [400, '{"error":"Neznámá akce „rozhodne_neexistujici_akce\\"."}']);
[$code, , $raw] = bk_raw_request($base . '/api.php?action=incident_action');
check('405 přes HTTP: bajty stejné jako dřív', [$code, $raw], [405, '{"error":"Vyžadován POST."}']);
// These handlers checked the method once more themselves, login and forgot
// password with bodies of their own. The guard at the top of api.php answers
// every GET of them first, so those checks never ran and are gone.
$m4_get = [];
foreach (['login', 'update_profile', 'oauth_link_start', 'oauth_unlink', 'set_password', 'totp_setup', 'totp_confirm', 'totp_disable',
    'totp_recovery_regenerate', 'forgot_password', 'setup'] as $m4_action) {
    [$code, , $raw] = bk_raw_request($base . '/api.php?action=' . $m4_action);
    if ([$code, $raw] !== [405, '{"error":"Vyžadován POST."}']) {
        $m4_get[] = "{$m4_action}: {$code} {$raw}";
    }
}
check('GET na akce, které si metodu hlídaly samy, odmítne už společná stráž', $m4_get, []);
[$code, , $raw] = bk_raw_request($base . '/api.php?action=login', ['Content-Type: application/json'], '{"username":"nikdo_takovy","password":"x"}');
check('špatné heslo přes HTTP: věta pro klienta a kód, podle kterého ji /app řekne česky',
    [$code, $raw], [401, '{"success":false,"message":"Invalid username or password.","code":"bad_credentials"}']);
$pdo->exec("DELETE FROM audit_log WHERE action = 'login_failed' AND actor_username = 'nikdo_takovy'");

// An empty action still answers as action=portal_status (the game portal),
// until the portal asks for it by name.
[$code] = api_get($base, '');
check('prázdná akce dál vrací přehled pro herní portál', $code, 200);

// --- Chart annotations ---------------------------------------------------
if (!empty($cookie_jar)) {
    [$code, $ann] = api_post($base, 'action=save_annotation', [
        'monitor_id' => 1,
        'metric_key' => 'response_time',
        'timestamp' => date('Y-m-d H:i:s'),
        'note' => 'Nasazena nová verze',
    ], $cookie_jar);
    check('poznámka se uloží', $code, 200);
    check_true('a vrátí své id', (int)($ann['id'] ?? 0) > 0);

    // The metric_annotations table stayed empty for years precisely because the
    // endpoint was missing and the note was silently dropped.
    $ann_count = (int)$pdo->query("SELECT COUNT(*) FROM metric_annotations")->fetchColumn();
    check_true('poznámka je opravdu v databázi', $ann_count > 0);

    [$code] = api_post($base, 'action=save_annotation', [
        'monitor_id' => 1,
        'metric_key' => 'response_time',
        'note' => '',
    ], $cookie_jar);
    check('poznámka bez textu je odmítnuta', $code, 400);

    [$code, $ann_list] = api_get_auth($base, 'action=annotations&monitor_id=1&metric=response_time', $cookie_jar);
    check('načtení poznámek vrací 200', $code, 200);
    check_true('a obsahuje uloženou poznámku', str_contains(json_encode($ann_list, JSON_UNESCAPED_UNICODE), 'Nasazena nová verze'));

    // Operational notes are not for the public.
    [, $anon_ann] = api_get($base, 'action=annotations&monitor_id=1&metric=response_time');
    check('anonym poznámky nevidí', $anon_ann['annotations'] ?? null, []);

    [$anon_save_code] = api_post($base, 'action=save_annotation', [
        'monitor_id' => 1, 'metric_key' => 'cpu', 'timestamp' => date('Y-m-d H:i:s'), 'note' => 'pokus',
    ], tempnam(sys_get_temp_dir(), 'bk_anon'));
    check('anonym poznámku neuloží', $anon_save_code, 403);

    // Deleting a note. The whole point of the delete endpoint is that a wrong
    // note can be taken back - a note is a claim, and a false claim next to a
    // chart is worse than no note.
    //
    // The returned id has to be the note's own. It used to be read after
    // bk_audit_log(), so lastInsertId() reported the audit row instead - which
    // stayed invisible for as long as nobody used the id for anything.
    $ann_del_id = (int)($ann['id'] ?? 0);
    $ann_real_id = (int)$pdo->query("SELECT id FROM metric_annotations ORDER BY id DESC LIMIT 1")->fetchColumn();
    check('uložení vrací id poznámky, ne cizího řádku', $ann_del_id, $ann_real_id);

    // Authorisation, not just the CSRF guard: a logged-in non-admin carries a
    // valid token, so this is the only probe that reaches the role check. An
    // anonymous attempt is stopped one layer earlier and proves nothing about
    // the role. The account is created here because the shared one from the
    // user-management block above has been deleted by its own test by now.
    $ann_pw_hash = password_hash('PoznamkyTest123!', PASSWORD_BCRYPT);
    $pdo->prepare("INSERT INTO users (username, email, password_hash, role) VALUES ('ann_tester', 'ann@example.com', ?, 'user')")
        ->execute([$ann_pw_hash]);
    $ann_jar = tempnam(sys_get_temp_dir(), 'bk_test_ann');
    [, $ann_login] = api_post($base, 'action=login', ['username' => 'ann_tester', 'password' => 'PoznamkyTest123!'], $ann_jar, '');
    $ann_user_csrf = (string)($ann_login['csrfToken'] ?? '');
    check_true('běžný uživatel se přihlásí (jinak by test roli nikdy neprověřil)', $ann_user_csrf !== '');
    [$user_del_code] = api_post($base, 'action=delete_annotation', ['id' => $ann_del_id], $ann_jar, $ann_user_csrf);
    check('běžný uživatel poznámku nesmaže', $user_del_code, 403);
    [$user_save_code] = api_post($base, 'action=save_annotation', [
        'monitor_id' => 1, 'metric_key' => 'cpu', 'timestamp' => date('Y-m-d H:i:s'), 'note' => 'nesmí projít',
    ], $ann_jar, $ann_user_csrf);
    check('běžný uživatel poznámku ani nezaloží', $user_save_code, 403);
    @unlink($ann_jar);

    [$anon_del_code] = api_post($base, 'action=delete_annotation', ['id' => $ann_del_id], tempnam(sys_get_temp_dir(), 'bk_anon'));
    check('anonym poznámku nesmaže', $anon_del_code, 403);
    check_true(
        'a poznámka po všech pokusech pořád existuje',
        (int)$pdo->query("SELECT COUNT(*) FROM metric_annotations WHERE id = {$ann_del_id}")->fetchColumn() === 1
    );

    // The account leaves no trace behind - a later test asserts the exact
    // number of accounts, and a leftover here would fail it from a distance.
    $pdo->exec("DELETE FROM users WHERE username = 'ann_tester'");

    [$del_code] = api_post($base, 'action=delete_annotation', ['id' => $ann_del_id], $cookie_jar);
    check('admin poznámku smaže', $del_code, 200);
    check_true(
        'a v databázi po ní nic nezůstalo',
        (int)$pdo->query("SELECT COUNT(*) FROM metric_annotations WHERE id = {$ann_del_id}")->fetchColumn() === 0
    );

    [$del_missing_code] = api_post($base, 'action=delete_annotation', ['id' => 999999], $cookie_jar);
    check('smazání neexistující poznámky vrací 404', $del_missing_code, 404);
}

// --- Metric heatmap (hour x day) -----------------------------------------
//
// The grid must be dense and honest: every one of the requested days, all 24
// hours, and an hour with no sample stays null. A zero there would repaint a
// sleeping agent as an idle server.
[$hm_code, $hm] = api_get_auth($base, 'action=metric_heatmap&monitor_id=1&metric=response_time&days=3', $cookie_jar);
check('metric_heatmap vrací 200', $hm_code, 200);
check_true('vrací mřížku dní', is_array($hm['days'] ?? null));
check('a přesně tolik dní, kolik se žádalo', count($hm['days'] ?? []), 3);
if (!empty($hm['days'])) {
    $hm_first = $hm['days'][0];
    check('každý den má 24 hodin', count($hm_first['hours'] ?? []), 24);
    check('a stejný počet údajů o vzorcích', count($hm_first['samples'] ?? []), 24);
    check_true('den je datum ve tvaru YYYY-MM-DD', (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($hm_first['day'] ?? '')));

    // Honesty: an hour without measurements is null, never 0. Verified against
    // the sample count, which is the server's own record of what it measured.
    $hm_zero_faked = false;
    foreach ($hm['days'] as $hm_day) {
        foreach ($hm_day['hours'] as $hm_i => $hm_val) {
            if (($hm_day['samples'][$hm_i] ?? 0) === 0 && $hm_val !== null) {
                $hm_zero_faked = true;
            }
        }
    }
    check_false('hodina bez vzorků nemá vymyšlenou hodnotu', $hm_zero_faked);

    $hm_days_seen = array_column($hm['days'], 'day');
    check_true('dny jdou vzestupně a nic se neopakuje', $hm_days_seen === array_unique($hm_days_seen) && $hm_days_seen === (function ($d) { sort($d); return $d; })($hm_days_seen));
}

// The window is capped at the raw-sample retention - a longer request must not
// silently answer with a shorter window pretending to be the requested one.
[, $hm_cap] = api_get_auth($base, 'action=metric_heatmap&monitor_id=1&metric=response_time&days=365', $cookie_jar);
check('delší okno než retence se ořízne na 30 dní', count($hm_cap['days'] ?? []), 30);

[, $hm_unknown] = api_get_auth($base, 'action=metric_heatmap&monitor_id=1&metric=neexistujici_metrika', $cookie_jar);
check_true('neznámá metrika se přizná chybou', ($hm_unknown['error'] ?? '') !== '' && ($hm_unknown['days'] ?? null) === []);

// --- Correlations between metrics (metric_correlations) -------------------
//
// Its own monitor with a known shape: CPU rises, iowait rises with it, RAM
// falls against it, and swap never moves. Deliberately not monitor 1 or 2 -
// those carry fixtures other tests assert on, and adding rows there would
// break them from a distance.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category)
            VALUES (90, 'Korelační fixture', 'vps', '10.0.0.90', 'up', 'Test')");
for ($i = 0; $i < 30; $i++) {
    $cpu = 10 + $i * 2;
    $iow = 5 + $i;            // rises with CPU - correlation near +1
    $ram = 90 - $i * 2;       // falls against it - correlation near -1
    // A weak positive one on purpose: with only |r| = 1 values in the fixture,
    // ordering by strength and ordering by signed value look identical, and a
    // test cannot tell a correct sort from a broken one.
    $temp = 40 + $i * 0.4 + ($i % 6) * 6;   // r about +0.48
    $pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, iowait_pct, ram_usage, swap_usage, temperature_c, checked_at)
                VALUES (90, {$cpu}, {$iow}, {$ram}, 0, {$temp}, DATE_SUB(NOW(), INTERVAL " . (30 - $i) . " MINUTE))");
}

[$corr_code, $corr] = api_get_auth($base, 'action=metric_correlations&monitor_id=90&metric=cpu&period=24h', $cookie_jar);
check('metric_correlations vrací 200', $corr_code, 200);
check('a počítá ze všech vzorků', $corr['samples'] ?? 0, 30);
check('kratší období se počítá celé', array_key_exists('cappedDays', $corr) ? $corr['cappedDays'] : 'chybí', null);
// A year was answered from the last 24 hours, because the default of an
// unknown period was a day. Two days back is outside that day.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, iowait_pct, checked_at) VALUES (90, 8, 4, DATE_SUB(NOW(), INTERVAL 2 DAY)), (90, NULL, 4, DATE_SUB(NOW(), INTERVAL 3 DAY))");
$corr_long = array_map(fn (string $of): array => array_intersect_key(api_get_auth($base, "action=metric_correlations&monitor_id=90&metric=cpu&period={$of}", $cookie_jar)[1], ['samples' => 0, 'cappedDays' => 0]), ['24h', '30d', '90d', '1y']);
check('rok se počítá z posledních 30 dní a řekne to, řádky bez té metriky se nepočítají', $corr_long,
    [['samples' => 30, 'cappedDays' => null], ['samples' => 31, 'cappedDays' => null], ['samples' => 31, 'cappedDays' => 30], ['samples' => 31, 'cappedDays' => 30]]);
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 90 AND checked_at < DATE_SUB(NOW(), INTERVAL 1 DAY)");

$by_key = [];
foreach ($corr['correlations'] ?? [] as $c) {
    $by_key[$c['key']] = $c;
}
check_true('metrika rostoucí s cílem má korelaci blízko +1', ($by_key['iowait']['r'] ?? 0) > 0.98);
check_true('metrika klesající proti cíli má korelaci blízko -1', ($by_key['ram']['r'] ?? 0) < -0.98);

// A metric below the top-N cut looked simply absent ("where is IPv4?"), so
// all=1 has to return every comparison there is.
[, $corr_all] = api_get_auth($base, 'action=metric_correlations&monitor_id=90&metric=cpu&period=24h&all=1', $cookie_jar);
check_true(
    'all=1 vrací víc než zkrácený seznam',
    count($corr_all['correlations'] ?? []) >= count($corr['correlations'] ?? [])
);
check_true(
    'a nezamlčí ani jednu porovnávanou metriku',
    count($corr_all['correlations'] ?? []) === (int)($corr_all['total'] ?? -1)
);

// The rule that matters most here: a metric that never moved has no
// correlation to report. A zero would claim the two are unrelated.
check_true('neměnná metrika nemá koeficient', array_key_exists('swap', $by_key) && $by_key['swap']['r'] === null);
check('a přizná, že je konstantní', $by_key['swap']['reason'] ?? '', 'constant');

// Ordering is by strength in either direction, so the strongest relationship
// is the first thing read - a strong negative one must not sink below a weak
// positive one.
$first = $corr['correlations'][0] ?? null;
check_true('nejsilnější vztah je první', $first !== null && abs($first['r'] ?? 0) > 0.98);
check_true('slabší kladná korelace se spočítá', ($by_key['temperature_c']['r'] ?? 0) > 0.3 && ($by_key['temperature_c']['r'] ?? 1) < 0.7);
// The point of ordering by |r|: a strong negative relationship must outrank a
// weak positive one, not sink below it.
$pos_ram = array_search('ram', array_column($corr['correlations'], 'key'), true);
$pos_temp = array_search('temperature_c', array_column($corr['correlations'], 'key'), true);
check_true('silná záporná korelace je před slabou kladnou', $pos_ram !== false && $pos_temp !== false && $pos_ram < $pos_temp);
$r_values = array_map(fn($c) => $c['r'] === null ? -1 : abs($c['r']), $corr['correlations'] ?? []);
$r_sorted = $r_values;
rsort($r_sorted);
check_true('a pořadí je podle síly bez ohledu na znaménko', $r_values === $r_sorted);

// The target must not be correlated with itself, nor with an alias reading
// the same column - a guaranteed 1.0 that says nothing.
check_false('cílová metrika není ve vlastním seznamu', array_key_exists('cpu', $by_key));

[, $corr_rt] = api_get_auth($base, 'action=metric_correlations&monitor_id=90&metric=response_time', $cookie_jar);
check_true(
    'metrika mimo vps_metrics se odmítne s vysvětlením',
    ($corr_rt['error'] ?? '') !== '' && ($corr_rt['correlations'] ?? null) === []
);

// A monitor whose agent never reported anything has no rows to correlate -
// and must not invent a list of zeroes.
[, $corr_empty] = api_get_auth($base, 'action=metric_correlations&monitor_id=1&metric=cpu', $cookie_jar);
check('bez naměřených dat je seznam prázdný', $corr_empty['correlations'] ?? null, []);
check('a přiznaný počet vzorků je nula', $corr_empty['samples'] ?? -1, 0);

// The fixture leaves no trace - later tests count monitors and would fail
// from a distance over a leftover row.
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 90");
$pdo->exec("DELETE FROM monitors WHERE id = 90");

// --- Alert subscriptions of the account ----------------------------------
//
// An administrator is always an alert recipient: without a user_subscriptions
// row the monitor's own switch decides. The form showed that as 0, and saving
// it after ticking one SMS box wrote email=0 for every listed monitor - outage
// e-mails stopped without a word.
$pdo->exec("DELETE FROM user_subscriptions WHERE user_id = 1");
$gsub_wa_before = $pdo->query("SELECT whatsapp_notifications FROM users WHERE id = 1")->fetchColumn();
$pdo->exec("UPDATE users SET whatsapp_notifications = 1 WHERE id = 1");
[$gsub_code, $gsub] = api_get_auth($base, 'action=get_subscriptions', $cookie_jar);
check('get_subscriptions vrací 200', $gsub_code, 200);
$gsub_rows = $gsub['subscriptions'] ?? [];
$gsub_by_id = array_column($gsub_rows, null, 'id');
check('admin bez odběru vidí e-mail, který mu opravdu chodí', $gsub_by_id[1]['email'] ?? null, 1);
check('a u druhého monitoru také', $gsub_by_id[2]['email'] ?? null, 1);
check('SMS ukazuje přepínač monitoru', $gsub_by_id[1]['sms'] ?? null, 0);
check('WhatsApp ukazuje přepínač profilu', $gsub_by_id[1]['whatsapp'] ?? null, 1);
// The alert reads the rule the form shows, here on MySQL: bk_alert_audience()
// gives the administrator exactly these channels for both monitors. The form
// has no Telegram for an account without a chat, and the alert writes to none.
$gsub_channels = fn (int $mid): array => array_intersect_key($gsub_by_id[$mid] ?? [], ['email' => 1, 'sms' => 1, 'whatsapp' => 1, 'telegram' => 1]) + ['telegram' => 0];
$gsub_aud = array_column(bk_alert_audience($pdo, [1, 2]), 'monitors', 'id')[1] ?? [];
check('výstraha čte stejné kanály, jaké formulář ukazuje', [$gsub_aud[1] ?? null, $gsub_aud[2] ?? null],
    [$gsub_channels(1), $gsub_channels(2)]);
// R100: the profile's SMS switch is the account's master switch. Off, the
// alert sends no SMS about a monitor that wants one and whose form row still
// shows the monitor's "yes". On, the monitor decides again.
$r100_before = $pdo->query("SELECT (SELECT sms_notifications FROM users WHERE id = 1), (SELECT sms_notifications FROM monitors WHERE id = 2)")->fetch(PDO::FETCH_NUM);
$pdo->exec("UPDATE monitors SET sms_notifications = 1 WHERE id = 2");
$r100_sms = fn (): ?int => array_column(bk_alert_audience($pdo, [2]), 'monitors', 'id')[1][2]['sms'] ?? null;
$pdo->exec("UPDATE users SET sms_notifications = 0 WHERE id = 1");
check('R100: SMS vypnuté v profilu: výstraha SMS nepošle, i když ji monitor chce', $r100_sms(), 0);
$pdo->exec("UPDATE users SET sms_notifications = 1 WHERE id = 1");
check('R100: SMS zapnuté v profilu: rozhoduje monitor', $r100_sms(), 1);
$pdo->prepare("UPDATE users SET sms_notifications = ? WHERE id = 1")->execute([$r100_before[0]]);
$pdo->prepare("UPDATE monitors SET sms_notifications = ? WHERE id = 2")->execute([$r100_before[1]]);
// A user hears about a monitor only with a subscription AND access to it.
$pdo->prepare("INSERT INTO users (username, email, password_hash, role) VALUES ('aud_tester', 'aud@example.com', ?, 'user')")
    ->execute([password_hash('PrijemciTest123!', PASSWORD_BCRYPT)]);
$aud_uid = (int)$pdo->lastInsertId();
$aud_hears = fn (): bool => in_array($aud_uid, array_column(bk_alert_audience($pdo, [1]), 'id'), true);
$pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, email_notifications) VALUES ({$aud_uid}, 1, 1)");
check_false('odběr bez přístupu k monitoru: o výpadku nic', $aud_hears());
$pdo->exec("INSERT INTO monitor_users (monitor_id, user_id) VALUES (1, {$aud_uid})");
check_true('s přístupem ano', $aud_hears());
$pdo->exec("DELETE FROM user_subscriptions WHERE user_id = {$aud_uid}");
check_false('přístup bez odběru: nic', $aud_hears());
$pdo->exec("DELETE FROM monitor_users WHERE user_id = {$aud_uid}");
$pdo->exec("DELETE FROM users WHERE id = {$aud_uid}");
// The card posts every row back with what it showed. Only monitor 1 changes.
$gsub_save = function (int $sms, int $shown_sms) use ($base, $cookie_jar, $gsub_rows): int {
    $rows = array_map(fn (array $r): array => [
        'shown' => ['email' => $r['email'], 'sms' => $r['id'] === 1 ? $shown_sms : $r['sms'], 'whatsapp' => $r['whatsapp']],
    ] + ($r['id'] === 1 ? ['sms' => $sms] + $r : $r), $gsub_rows);
    [$code] = api_post($base, 'action=save_subscriptions', ['subscriptions' => $rows], $cookie_jar);
    return $code;
};
$gsub_stored = fn (): array => array_map(
    fn (array $r): array => array_map(fn ($v) => $v === null ? null : (int)$v, $r),
    $pdo->query("SELECT monitor_id, email_notifications, sms_notifications, whatsapp_notifications FROM user_subscriptions WHERE user_id = 1 ORDER BY monitor_id")->fetchAll(PDO::FETCH_NUM)
);
$gsub_wa_now = fn (): int => (int)$pdo->query("SELECT COALESCE(s.whatsapp_notifications, u.whatsapp_notifications) FROM users u
                                               LEFT JOIN user_subscriptions s ON s.user_id = u.id AND s.monitor_id = 2 WHERE u.id = 1")->fetchColumn();
// The profile form on the same page switches WhatsApp off while the card
// stays loaded. Comparing with the no-row values at save time pinned
// whatsapp=1 for every monitor.
$pdo->exec("UPDATE users SET whatsapp_notifications = 0 WHERE id = 1");
check('save_subscriptions vrací 200', $gsub_save(1, 0), 200);
check('řádek vznikne jen u změněného monitoru a nese jen SMS', $gsub_stored(), [[1, null, 1, null]]);
check('e-mail o výpadku druhého monitoru adminovi chodí dál',
    (int)$pdo->query("SELECT COALESCE(s.email_notifications, m.email_notifications) FROM monitors m
                      LEFT JOIN user_subscriptions s ON s.user_id = 1 AND s.monitor_id = m.id WHERE m.id = 2")->fetchColumn(), 1);
check('WhatsApp vypnutý v profilu po načtení formuláře se nepřipne', $gsub_wa_now(), 0);
$pdo->exec("UPDATE users SET whatsapp_notifications = 1 WHERE id = 1");
check('a zapnutý zase chodí', $gsub_wa_now(), 1);
$gsub_save(0, 1);
check('návrat k výchozím hodnotám řádek zase zruší', $gsub_stored(), []);
// A bundle from before "shown" posts none. A tab opened before the deploy
// showed the stored row and 0 for a monitor without one, so its unticked
// e-mail was not a choice. Taking the alerts of now as what it showed pinned
// email=0 and whatsapp=0 for every monitor at its first save.
$gsub_old_tab = array_map(fn (array $r): array => [
    'id' => $r['id'], 'name' => $r['name'], 'email' => 0, 'sms' => $r['id'] === 1 ? 1 : 0, 'whatsapp' => 0,
], $gsub_rows);
api_post($base, 'action=save_subscriptions', ['subscriptions' => $gsub_old_tab], $cookie_jar);
check('starý formulář bez „shown“ uloží jen zaškrtnutou SMS', $gsub_stored(), [[1, null, 1, null]]);
check('a e-mail druhého monitoru po uložení starým formulářem chodí dál',
    (int)$pdo->query("SELECT COALESCE(s.email_notifications, m.email_notifications) FROM monitors m
                      LEFT JOIN user_subscriptions s ON s.user_id = 1 AND s.monitor_id = m.id WHERE m.id = 2")->fetchColumn(), 1);
$pdo->exec("DELETE FROM user_subscriptions WHERE user_id = 1");
// The same old bundle whose card loaded after the deploy shows the values of
// now. Posted back unchanged they still pin nothing.
api_post($base, 'action=save_subscriptions', ['subscriptions' => $gsub_rows], $cookie_jar);
check('nezměněný formulář bez „shown“ nic nepřipne', $gsub_stored(), []);
// R209: an archived monitor is not in the form, and saving it deleted the
// account's row for it, so alerts about it stopped once it was restored.
$pdo->exec("INSERT INTO user_subscriptions (user_id, monitor_id, email_notifications, sms_notifications) VALUES (1, 2, 1, 1)");
$pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = 2");
api_post($base, 'action=save_subscriptions', ['subscriptions' => array_values(array_filter($gsub_rows, fn (array $r): bool => $r['id'] !== 2))], $cookie_jar);
$pdo->exec("UPDATE monitors SET archived_at = NULL WHERE id = 2");
check('uložení formuláře nesmaže odběr archivovaného monitoru', $gsub_stored(), [[2, 1, 1, 0]]);
$pdo->exec("DELETE FROM user_subscriptions WHERE user_id = 1");
$pdo->exec("DELETE FROM user_subscriptions WHERE user_id = 1");
$pdo->prepare("UPDATE users SET whatsapp_notifications = ? WHERE id = 1")->execute([$gsub_wa_before]);

// --- Public e-mail subscriptions -----------------------------------------
//
// Double opt-in end-to-end: sign-up stores a row (nothing confirmed), the
// confirmation token flips it, the unsubscribe token deletes it. Tokens are
// injected via SQL - the raw ones live only in e-mails the test cannot read.
[$pss_code, $pss] = api_post($base, 'action=public_subscribe', ['email' => 'navstevnik@example.com', 'lang' => 'cs'], $cookie_jar, '');
check('public_subscribe vrací 200', $pss_code, 200);
// The response carries nothing beyond success. It used to report an
// `emailSent` flag for honesty about delivery, but only a not-yet-subscribed
// address triggers a send, so that flag identified subscribers whenever
// sending failed (2026-08-23 audit). Delivery problems now go to the server
// log, where they belong.
check('odpověď je konstantní a nic neprozrazuje', $pss, ['success' => true]);
$pss_row = $pdo->query("SELECT confirmed_at, confirm_token_hash, unsubscribe_token FROM public_subscribers WHERE email = 'navstevnik@example.com'")->fetch();
check_true('řádek vznikl a čeká na potvrzení', $pss_row !== false && $pss_row['confirmed_at'] === null);
check_true('potvrzovací token je hash, odhlašovací raw', strlen((string)$pss_row['confirm_token_hash']) === 64 && strlen((string)$pss_row['unsubscribe_token']) === 48);

[$pse_code] = api_post($base, 'action=public_subscribe', ['email' => 'neni-email'], $cookie_jar, '');
check('nevalidní adresa je 400', $pse_code, 400);

// Potvrzení: vstříknutý známý token.
$pdo->exec("UPDATE public_subscribers SET confirm_token_hash = '" . hash('sha256', 'test-confirm-token') . "' WHERE email = 'navstevnik@example.com'");
[$psc_code] = api_post($base, 'action=public_subscribe_confirm', ['token' => 'test-confirm-token'], $cookie_jar, '');
check('potvrzení projde', $psc_code, 200);
check_true('a v DB je potvrzeno', $pdo->query("SELECT confirmed_at FROM public_subscribers WHERE email = 'navstevnik@example.com'")->fetchColumn() !== null);
[$psc2_code] = api_post($base, 'action=public_subscribe_confirm', ['token' => 'test-confirm-token'], $cookie_jar, '');
check('použitý potvrzovací token podruhé neprojde', $psc2_code, 400);

// Already-confirmed address: the response must be INDISTINGUISHABLE from a
// fresh signup, or it becomes a one-request membership oracle (2026-08-23
// audit). The comparison is on the WHOLE body on purpose - an earlier fix
// reported a fixed `emailSent:true` for the confirmed case, which merely
// inverted the leak wherever sending fails (CI has no mail server, and it
// caught exactly that). Comparing bodies holds in both environments.
[$pss_fresh_code, $pss_fresh, $pss_fresh_raw] = api_post($base, 'action=public_subscribe', ['email' => 'cerstvy@example.com', 'lang' => 'cs'], $cookie_jar, '');
check('nová adresa vrací 200', $pss_fresh_code, 200);
[$pss2_code, $pss2, $pss2_raw] = api_post($base, 'action=public_subscribe', ['email' => 'navstevnik@example.com', 'lang' => 'cs'], $cookie_jar, '');
check('opakované přihlášení je neutrálních 200', $pss2_code, 200);
check(
    'potvrzená adresa vrací bajtově stejnou odpověď jako čerstvá (žádný oracle)',
    $pss2_raw,
    $pss_fresh_raw
);
// No delivery signal may reach an anonymous caller at all: only the
// not-yet-subscribed path attempts a send, so any such field identifies
// membership as soon as sending breaks.
check_false('odpověď nenese žádný příznak o odeslání', array_key_exists('emailSent', $pss2 ?? []));
$pdo->exec("DELETE FROM public_subscribers WHERE email = 'cerstvy@example.com'");

// Admin přehled + neutrální odhlášení.
[, $psl] = api_get_auth($base, 'action=public_subscribers', $cookie_jar);
check_true('admin vidí odběratele', count(array_filter($psl['subscribers'] ?? [], fn($r) => $r['email'] === 'navstevnik@example.com')) === 1);
[$psl_code] = api_get($base, 'action=public_subscribers');
check('anonym seznam nevidí', $psl_code, 403);

$pdo->exec("UPDATE public_subscribers SET unsubscribe_token = '" . str_pad('testunsub', 48, 'x') . "' WHERE email = 'navstevnik@example.com'");
// Whoever leaves takes the address out of the message log as well, on fresh
// rows too, also from a refusal an older version logged with the address in
// it. The first row is the confirmation the sign-up above really sent. The
// other subscriber and the mail to an account with the same address stay.
$pdo->exec("DELETE FROM notification_log WHERE recipient <> 'navstevnik@example.com' OR recipient IS NULL");
check('přihlášení zapsalo holou adresu', $pdo->query("SELECT kind, recipient FROM notification_log")->fetchAll(PDO::FETCH_NUM),
    [['subscriber_confirm', 'navstevnik@example.com']]);
$pdo->exec("UPDATE notification_log SET error_message = NULL");
$psu_log = $pdo->prepare("INSERT INTO notification_log (status, channel, recipient, ok, error_message, kind) VALUES ('', 'email', ?, 0, ?, ?)");
$psu_log->execute(['navstevnik@example.com', 'odmítnuto: navstevnik@example.com', 'subscriber_broadcast']);
$psu_log->execute(['navstevnik@example.com', null, 'alert']);
$psu_log->execute(['zustava@example.com', null, 'subscriber_broadcast']);
$psu_rows = fn (): array => $pdo->query("SELECT kind, recipient, error_message FROM notification_log ORDER BY id")->fetchAll(PDO::FETCH_NUM);
[$psu_code] = api_post($base, 'action=public_unsubscribe', ['token' => str_pad('testunsub', 48, 'x')], $cookie_jar, '');
check('odhlášení projde', $psu_code, 200);
check('a řádek je pryč', (int)$pdo->query("SELECT COUNT(*) FROM public_subscribers WHERE email = 'navstevnik@example.com'")->fetchColumn(), 0);
check('odhlášený zmizí i z protokolu zpráv, ostatní řádky zůstanou', $psu_rows(), [
    ['subscriber_confirm', 'n…@example.com', null],
    ['subscriber_broadcast', 'n…@example.com', 'odmítnuto: n…@example.com'],
    ['alert', 'navstevnik@example.com', null],
    ['subscriber_broadcast', 'zustava@example.com', null],
]);
// The administrator's "remove" is the same step.
$pdo->exec("INSERT INTO public_subscribers (email, lang, confirmed_at, unsubscribe_token) VALUES ('zustava@example.com', 'cs', NOW(), 'zustava-token')");
$psu_id = (int)$pdo->lastInsertId();
[$psu_del_code] = api_post($base, 'action=delete_public_subscriber', ['id' => $psu_id], $cookie_jar);
check('smazání odběratele správcem projde a zamaskuje jeho řádky', [$psu_del_code, $psu_rows()[3][1] ?? null,
    (int)$pdo->query("SELECT COUNT(*) FROM public_subscribers WHERE id = {$psu_id}")->fetchColumn()], [200, 'z…@example.com', 0]);
$pdo->exec("DELETE FROM notification_log");
[$psu2_code] = api_post($base, 'action=public_unsubscribe', ['token' => str_pad('testunsub', 48, 'x')], $cookie_jar, '');
check('odkaz ze starého mailu nikdy neukáže chybu', $psu2_code, 200);

// Rate limit: pátý zápis z téže IP v hodině projde, šestý ne.
$pdo->exec("DELETE FROM public_subscribers");
for ($ps_i = 1; $ps_i <= 5; $ps_i++) {
    api_post($base, 'action=public_subscribe', ['email' => "flood{$ps_i}@example.com"], $cookie_jar, '');
}
[$ps_flood_code] = api_post($base, 'action=public_subscribe', ['email' => 'flood6@example.com'], $cookie_jar, '');
check('šesté přihlášení z téže IP za hodinu je 429', $ps_flood_code, 429);
$pdo->exec("DELETE FROM public_subscribers");

// Lifecycle (outside review, December 2026). A repeated request stores the
// language it asked in, the confirmation link works 7 days, and cron clears
// the sign-up IP after the rate-limit hour and deletes what nobody confirmed.
api_post($base, 'action=public_subscribe', ['email' => 'jazyk@example.com', 'lang' => 'cs'], $cookie_jar, '');
$pdo->exec("UPDATE public_subscribers SET confirm_sent_at = DATE_SUB(NOW(), INTERVAL 11 MINUTE) WHERE email = 'jazyk@example.com'");
api_post($base, 'action=public_subscribe', ['email' => 'jazyk@example.com', 'lang' => 'en'], $cookie_jar, '');
check('opakovaná žádost po pauze uloží nový jazyk', $pdo->query("SELECT lang FROM public_subscribers WHERE email = 'jazyk@example.com'")->fetchColumn(), 'en');
$pdo->exec("UPDATE public_subscribers SET confirm_token_hash = '" . hash('sha256', 'stary-token') . "', confirm_sent_at = DATE_SUB(NOW(), INTERVAL 8 DAY) WHERE email = 'jazyk@example.com'");
[$ps_old_code] = api_post($base, 'action=public_subscribe_confirm', ['token' => 'stary-token'], $cookie_jar, '');
check('odkaz starší 7 dní odběr nepotvrdí', $ps_old_code, 400);
$pdo->exec("UPDATE public_subscribers SET confirm_sent_at = DATE_SUB(NOW(), INTERVAL 6 DAY) WHERE email = 'jazyk@example.com'");
[$ps_six_code] = api_post($base, 'action=public_subscribe_confirm', ['token' => 'stary-token'], $cookie_jar, '');
check('odkaz ze 6. dne odběr potvrdí', $ps_six_code, 200);
$pdo->exec("DELETE FROM public_subscribers");
$ps_rows = [
    // email, confirmed, IP, sign-up and last confirmation mail (minutes ago)
    ['ip-cerstva@example.com', true, 30, 30],
    ['ip-stara@example.com', true, 120, 120],
    ['nepotvrzena-6@example.com', false, 6 * 1440, 6 * 1440],
    ['nepotvrzena-8@example.com', false, 9 * 1440, 8 * 1440],
    ['potvrzena-stara@example.com', true, 40 * 1440, 40 * 1440],
];
foreach ($ps_rows as $ps_i => [$ps_mail, $ps_confirmed, $ps_created, $ps_sent]) {
    $pdo->prepare("INSERT INTO public_subscribers (email, lang, confirmed_at, unsubscribe_token, created_ip, confirm_sent_at, created_at)
        VALUES (?, 'cs', " . ($ps_confirmed ? 'NOW()' : 'NULL') . ", ?, '192.0.2.10',
        DATE_SUB(NOW(), INTERVAL ? MINUTE), DATE_SUB(NOW(), INTERVAL ? MINUTE))")
        ->execute([$ps_mail, str_pad("lifecycle{$ps_i}", 48, 'x'), $ps_sent, $ps_created]);
}
// One mail to each in the message log, today. The address of the expired one
// goes from there in the same run, the others are still wanted.
$pdo->exec("DELETE FROM notification_log");
$pdo->exec("INSERT INTO notification_log (status, channel, recipient, ok, kind) SELECT '', 'email', email, 1, 'subscriber_confirm' FROM public_subscribers ORDER BY id");
bk_setting_set($pdo, 'last_subscriber_log_mask', date('Y-m-d H:i:s', time() - 3600 - 60));
// The IPs go first, so the row deleted after them counts among the four.
check('úklid odběratelů: 4 IP adresy, 1 nepotvrzený a jeho řádek v protokolu', bk_prune_public_subscribers($pdo),
    ['ips' => 4, 'unconfirmed' => 1, 'masked' => 1]);
check('úklid odběratelů: v protokolu zmizí jen adresa smazaného',
    $pdo->query("SELECT recipient FROM notification_log ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
    ['ip-cerstva@example.com', 'ip-stara@example.com', 'nepotvrzena-6@example.com', 'n…@example.com', 'potvrzena-stara@example.com']);
check(
    'úklid odběratelů: IP zůstane jen u přihlášení z poslední hodiny',
    $pdo->query("SELECT email FROM public_subscribers WHERE created_ip IS NOT NULL ORDER BY email")->fetchAll(PDO::FETCH_COLUMN),
    ['ip-cerstva@example.com']
);
check(
    'úklid odběratelů: nepotvrzený zmizí až po 7 dnech od posledního e-mailu',
    $pdo->query("SELECT email FROM public_subscribers ORDER BY email")->fetchAll(PDO::FETCH_COLUMN),
    ['ip-cerstva@example.com', 'ip-stara@example.com', 'nepotvrzena-6@example.com', 'potvrzena-stara@example.com']
);
// Everybody leaves behind the helper's back. The log waits for the next hour.
$pdo->exec("DELETE FROM public_subscribers");
check('úklid odběratelů: druhé volání už nic nemění, protokol čeká na další hodinu', bk_prune_public_subscribers($pdo),
    ['ips' => 0, 'unconfirmed' => 0, 'masked' => 0]);
bk_setting_set($pdo, 'last_subscriber_log_mask', date('Y-m-d H:i:s', time() - 3600 - 60));
check('úklid odběratelů: za hodinu zmizí zbylé čtyři', bk_prune_public_subscribers($pdo)['masked'], 4);
$pdo->exec("DELETE FROM notification_log");

// --- Forgotten password --------------------------------------------------
//
// The response must be identical for existing and nonexistent e-mails, else the
// form can probe who has an account.
[$code, $fp1] = api_post($base, 'action=forgot_password', ['email' => 'urcite-neexistuje@example.com'], tempnam(sys_get_temp_dir(), 'bk_fp'));
check('žádost o obnovu hesla vrací 200', $code, 200);
[$code, $fp2] = api_post($base, 'action=forgot_password', ['email' => 'admin@bloodkings.eu'], tempnam(sys_get_temp_dir(), 'bk_fp2'));
check('žádost o obnovu se zapíše k účtu, bez jeho adresy', $pdo->query("SELECT a.actor_username = u.username, a.description
    FROM audit_log a JOIN users u ON u.id = a.actor_user_id WHERE a.action = 'password_reset_requested' ORDER BY a.id DESC LIMIT 1")->fetch(PDO::FETCH_NUM), [1, '']);
check('a pro existující účet vrací totéž', $code, 200);
check('odpověď neprozradí, jestli účet existuje', $fp1['message'] ?? 'a', $fp2['message'] ?? 'b');
// To the database `bloodkíngs.eu` equals `bloodkings.eu`. The link went to the
// typed address, so the owner of the first domain could take an account at the
// second.
$fp_ask = fn (string $email): int => api_post($base, 'action=forgot_password', ['email' => $email], tempnam(sys_get_temp_dir(), 'bk_fp3'))[0];
$fp_state = fn (): array => [(int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'password_reset_requested'")->fetchColumn(),
    $pdo->query("SELECT recipient FROM notification_log WHERE kind = 'password_reset' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
    $pdo->query("SELECT password_reset_token_hash FROM users WHERE id = 1")->fetchColumn()];
$fp_later = fn () => $pdo->exec("UPDATE audit_log SET created_at = created_at - INTERVAL 11 MINUTE WHERE action = 'password_reset_requested'");
$fp_later();
$fp_asked = $fp_ask('admin@bloodkíngs.eu');
[$fp_audit, $fp_mails, $fp_token] = $fp_state();
check('odkaz jde na uloženou adresu účtu, ne na podobnou, kterou někdo napsal', [$fp_asked, $fp_audit, $fp_mails], [200, 2, ['admin@bloodkings.eu', 'admin@bloodkings.eu']]);
// Anybody may ask, and each link ended the one before it.
check('další žádost do deseti minut nic nepošle a poslaný odkaz nezruší', [$fp_ask('admin@bloodkings.eu'), $fp_state()], [200, [$fp_audit, $fp_mails, $fp_token]]);
$fp_later();
$fp_ask('admin@bloodkings.eu');
[$fp_audit, $fp_mails, $fp_new_token] = $fp_state();
check('po deseti minutách ano', [$fp_audit, count($fp_mails), $fp_new_token === $fp_token], [3, 3, false]);
$pdo->exec("UPDATE users SET password_reset_token_hash = NULL, password_reset_expires = NULL WHERE id = 1");

// --- Instalace ----------------------------------------------------------
// The suite's own setup created the first account at the start, so the users
// table is not empty and a second install must refuse. It used to return 200
// and create nothing.
[$code, $su] = api_post($base, 'action=setup', [
    'username' => 'druhy_admin', 'email' => 'druhy@example.com', 'password' => 'DostDlouheHeslo1',
], tempnam(sys_get_temp_dir(), 'bk_setup'));
check('setup do neprázdné instalace vrací 409', $code, 409);
check_true('a vysvětlí proč', str_contains((string)($su['error'] ?? ''), 'Instalace už proběhla'));

$user_count_after = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
check('žádný účet navíc nevznikl', $user_count_after, 1);

// --- Stav relace --------------------------------------------------------
if (!empty($cookie_jar)) {
    [, $sess] = api_get_auth($base, 'action=session', $cookie_jar);
    check_true('session hlásí stav instalace', array_key_exists('installed', $sess) && $sess['installed'] === true);
    // The e-mail used to come back hardcoded as admin@bloodkings.eu no matter
    // who was logged in.
    check_true('e-mail je z databáze, ne natvrdo', array_key_exists('email', $sess['user'] ?? []));
}

// --- The audit trail -----------------------------------------------------
if (!empty($cookie_jar)) {
    [$code, $audit] = api_get_auth($base, 'action=user_audit_log&limit=20', $cookie_jar);
    check('auditní protokol vrací 200', $code, 200);
    check_true('a je to pole záznamů', isset($audit['entries']) && is_array($audit['entries']));
    // The admin login happened at the start of the tests, so the record must exist.
    check_true('obsahuje přihlášení', str_contains(json_encode($audit, JSON_UNESCAPED_UNICODE), 'login_success'));

    [$anon_audit_code] = api_get($base, 'action=user_audit_log');
    check('anonym auditní protokol nedostane', $anon_audit_code, 403);
}

// =======================================================================
// 12. The long-term metric series from the daily rollup
// =======================================================================
//
// Raw vps_metrics is pruned after 30 days, so without the rollup "how did
// disk usage grow over half a year" had no answer. The test writes data
// older than a month - exactly what would no longer exist raw.
// First the rollup itself: without it the test below would only verify reads
// from a table nobody fills.
$pdo->exec("DELETE FROM metrics_daily");
// Both samples on ONE day, chosen from the DB's own clock. Offsets from NOW()
// straddle midnight in the database's timezone for an hour every night: at
// 01:20 UTC the "2 hours ago" row lands on the previous day, the aggregate has
// one sample instead of two and the test fails with no code change. Seen in
// this suite twice now, so the day is pinned instead of hoped for.
$sample_day = $pdo->query("SELECT DATE(DATE_SUB(NOW(), INTERVAL 3 HOUR))")->fetchColumn();
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage, checked_at)
            VALUES (2, 10, 50, 70, TIMESTAMP('{$sample_day}', '00:10:00'))");
$pdo->exec("INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage, checked_at)
            VALUES (2, 90, 55, 71, TIMESTAMP('{$sample_day}', '00:20:00'))");

$rolled_metrics = bk_rollup_daily_metrics($pdo, 2);
check_true('agregace zapsala řádky', $rolled_metrics > 0);

$stmt_cpu_row = $pdo->prepare("SELECT min_val, avg_val, max_val, samples FROM metrics_daily
                               WHERE monitor_id = 2 AND metric_key = 'cpu' AND day = ?");
$stmt_cpu_row->execute([$sample_day]);
$cpu_row = $stmt_cpu_row->fetch();
check_true('CPU má agregát za den vzorků', $cpu_row !== false);
if ($cpu_row) {
    // The average alone would hide the spike. Hence min and max are stored too.
    check('minimum sedí', (int)round($cpu_row['min_val']), 10);
    check('maximum sedí', (int)round($cpu_row['max_val']), 90);
    check('průměr sedí', (int)round($cpu_row['avg_val']), 50);
    check('počet vzorků sedí', (int)$cpu_row['samples'], 2);
}

// A metric the agent does not report must not appear as zero.
$swap_rows = (int)$pdo->query("SELECT COUNT(*) FROM metrics_daily WHERE metric_key = 'swap'")->fetchColumn();
check('nezměřená metrika se neagreguje', $swap_rows, 0);

// The 24 metrics of the router release ride along without a line of rollup
// code - but only while their key is in the map AND the column exists. A
// column added to the migration and forgotten in the map is invisible for a
// month, until the raw rows are pruned and nothing can be recomputed.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, wifi_noise_5g, wifi_busy_5g, wifi_6e_unserved, cpu_core_max, wan_errors, wan_link_flaps, agent_run_ms, clock_skew_s, checked_at)
            VALUES (2, -92, 3.5, 1, 40, 4, 2, 4200, 3, TIMESTAMP('{$sample_day}', '00:30:00'))");
$pdo->exec("INSERT INTO vps_metrics (monitor_id, wifi_noise_5g, wifi_busy_5g, wifi_6e_unserved, cpu_core_max, wan_errors, wan_link_flaps, agent_run_ms, clock_skew_s, checked_at)
            VALUES (2, -86, 7.5, 0, 96, 6, 0, 4400, 1, TIMESTAMP('{$sample_day}', '00:40:00'))");
bk_rollup_daily_metrics($pdo, 2);
$router_daily = $pdo->prepare("SELECT metric_key, avg_val, max_val, samples FROM metrics_daily WHERE monitor_id = 2 AND day = ? AND metric_key IN ('wifi_noise_5g', 'wifi_busy_5g', 'wifi_6e_unserved', 'cpu_core_max', 'wan_errors', 'wan_link_flaps', 'agent_run_ms', 'clock_skew_s')");
$router_daily->execute([$sample_day]);
$router_rows = [];
foreach ($router_daily->fetchAll() as $rr) {
    $router_rows[$rr['metric_key']] = $rr;
}
check('metriky routeru se agregují pod svými klíči', count($router_rows), 8);
check('nejhorší šum dne je vidět v maximu', (int)round((float)($router_rows['wifi_noise_5g']['max_val'] ?? 0)), -86);
// A step metric's day is avg x samples: 5 x 2 = 10 errors, not "5".
check('den krokové metriky je průměr × vzorky', [(float)($router_rows['wan_errors']['avg_val'] ?? 0) * (int)($router_rows['wan_errors']['samples'] ?? 0), (int)($router_rows['wan_errors']['samples'] ?? 0)], [10.0, 2]);
// Three-valued: the daily average IS the share of samples on which the answer
// was known, so 1 and 0 average to 0.5 - never "rounded to no".
check('wifi_6e_unserved se průměruje jako podíl času', (float)($router_rows['wifi_6e_unserved']['avg_val'] ?? -1), 0.5);
$pdo->exec("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key IN ('wifi_noise_5g', 'wifi_busy_5g', 'wifi_6e_unserved', 'cpu_core_max', 'wan_errors', 'wan_link_flaps', 'agent_run_ms', 'clock_skew_s')");
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2 AND checked_at IN (TIMESTAMP('{$sample_day}', '00:30:00'), TIMESTAMP('{$sample_day}', '00:40:00'))");

// Agent 0.1.9: the CPU time of the previous run rides the same rollup. An
// older agent's row is NULL and the day counts only measured runs - zeros in
// the average would halve what the agent really costs.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, agent_prev_cpu_ms, checked_at) VALUES
            (2, 190, TIMESTAMP('{$sample_day}', '01:30:00')), (2, 250, TIMESTAMP('{$sample_day}', '01:40:00')),
            (2, NULL, TIMESTAMP('{$sample_day}', '01:50:00'))");
bk_rollup_daily_metrics($pdo, 2);
$cpu_prev_day = $pdo->prepare("SELECT avg_val, max_val, samples FROM metrics_daily WHERE monitor_id = 2 AND day = ? AND metric_key = 'agent_prev_cpu_ms'");
$cpu_prev_day->execute([$sample_day]);
$cpu_prev_row = $cpu_prev_day->fetch() ?: [];
check('CPU čas agenta se agreguje jen z naměřených běhů, NULL staršího agenta není nula',
    [(float)($cpu_prev_row['avg_val'] ?? -1), (float)($cpu_prev_row['max_val'] ?? -1), (int)($cpu_prev_row['samples'] ?? -1)],
    [220.0, 250.0, 2]);
$pdo->exec("DELETE FROM metrics_daily WHERE monitor_id = 2 AND metric_key = 'agent_prev_cpu_ms'");
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2 AND checked_at IN (TIMESTAMP('{$sample_day}', '01:30:00'), TIMESTAMP('{$sample_day}', '01:40:00'), TIMESTAMP('{$sample_day}', '01:50:00'))");

// A repeated run must neither duplicate nor double the counts.
bk_rollup_daily_metrics($pdo, 2);
$stmt_cpu_count = $pdo->prepare("SELECT COUNT(*) FROM metrics_daily
                                 WHERE monitor_id = 2 AND metric_key = 'cpu' AND day = ?");
$stmt_cpu_count->execute([$sample_day]);
check('opakovaná agregace nezaloží druhý řádek', (int)$stmt_cpu_count->fetchColumn(), 1);

// A counter runs since the start of the device. A day and an hour of it were
// its highest total minus its lowest, so a restart drew everything counted
// since the previous one as that day's packets (the review of 27. 12.).
$ct_before = date('Y-m-d', strtotime($sample_day . ' -1 day'));
$ct_row = $pdo->prepare("INSERT INTO vps_metrics (monitor_id, fw_dropped, checked_at) VALUES (2, ?, ?)");
foreach ([["{$ct_before} 23:58:00", 91000], ["{$ct_before} 23:59:00", 91010], ["{$sample_day} 00:00:00", 91030], ["{$sample_day} 00:01:00", 91040],
    ["{$sample_day} 00:03:00", 5], ["{$sample_day} 00:04:00", 25]] as [$ct_at, $ct_total]) {
    $ct_row->execute([$ct_total, $ct_at]);
}
// The check of a game server writes rows between the agent's own.
$pdo->exec("INSERT INTO vps_metrics (monitor_id, ts_clients_online, checked_at) VALUES (2, 3, TIMESTAMP('{$sample_day}', '00:00:30'))");
bk_rollup_daily_metrics($pdo, 2);
bk_rollup_counter_days($pdo, 2);
bk_rollup_counter_days($pdo, 2);
$ct_daily = $pdo->query("SELECT day, metric_key, min_val, avg_val, max_val, samples FROM metrics_daily WHERE monitor_id = 2 AND metric_key LIKE 'fw\\_%' ORDER BY day, metric_key")->fetchAll(PDO::FETCH_ASSOC);
check('den počítadla je součet přírůstků včetně toho přes půlnoc, a pod vlastním klíčem',
    array_map(fn ($r) => [$r['day'], $r['metric_key'], (float)$r['min_val'], (int)round((float)$r['avg_val'] * (int)$r['samples']), (float)$r['max_val'], (int)$r['samples']], $ct_daily),
    [[$ct_before, 'fw_dropped_inc', 10.0, 10, 10.0, 1], [$sample_day, 'fw_dropped_inc', 10.0, 50, 20.0, 3]]);
$ct_old = $pdo->prepare("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples) VALUES (2, DATE_SUB(CURDATE(), INTERVAL ? DAY), 'fw_dropped', ?, ?, ?, 1440)");
foreach ([[43, 50, 100], [42, 100, 250], [41, 0, 300], [40, 300, 420]] as [$ct_ago, $ct_low, $ct_high]) {
    $ct_old->execute([$ct_ago, $ct_low, $ct_low, $ct_high]);
}
[$ct_code, $ct_s] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=fw_dropped&period=90d', $cookie_jar);
check('90 dní: restart nevyrobí špičku a dny z doby před verzí 0.1.6 zůstanou', [$ct_code, array_map(fn ($p) => (float)$p[1], $ct_s['points'] ?? [])], [200, [50.0, 150.0, 120.0, 10.0, 50.0]]);
[$ct_code, $ct_hm] = api_get_auth($base, 'action=metric_heatmap&monitor_id=2&metric=fw_dropped&days=3', $cookie_jar);
$ct_cells = array_column($ct_hm['days'] ?? [], null, 'day');
check('a hodina v mřížce je součet přírůstků', [$ct_code, $ct_cells[$ct_before]['hours'][23] ?? null, $ct_cells[$sample_day]['hours'][0] ?? null, $ct_cells[$sample_day]['samples'][0] ?? null],
    [200, 10, 50, 3]);
$pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = 2 AND (fw_dropped IS NOT NULL OR checked_at = TIMESTAMP('{$sample_day}', '00:00:30'))");

$pdo->exec("DELETE FROM metrics_daily");
for ($d = 400; $d >= 0; $d -= 20) {
    $val = 40 + (400 - $d) / 20;   // pomalu rostoucí zaplnění disku
    $pdo->exec("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples)
                VALUES (2, DATE_SUB(CURDATE(), INTERVAL {$d} DAY), 'hdd', {$val}, {$val}, " . ($val + 5) . ", 1440)");
}

[$code, $year] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=hdd&period=1y', $cookie_jar);
check('roční řada vrací 200', $code, 200);
check_true('a nese body', !empty($year['points']));
check('a přizná, že jde o denní průměry', $year['resolution'] ?? null, 'daily');
check_true('k průměrům je min/max', !empty($year['dailyRange']) && array_key_exists('max', $year['dailyRange'][0]));

// A year must not reach beyond a year - the chart would claim more history than exists.
$oldest = $year['points'][0][0] ?? 0;
check_true('nejstarší bod není starší než rok', $oldest >= time() - 366 * 86400);

// Data older than the raw retention must not sneak into the short window.
[, $day] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=hdd&period=24h', $cookie_jar);
check_false('24h okno denní agregaci nepoužívá', ($day['resolution'] ?? null) === 'daily');

// An empty rollup means an empty series, not invented numbers.
$pdo->exec("DELETE FROM metrics_daily");
[, $empty_year] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=hdd&period=1y', $cookie_jar);
check('bez agregovaných dat je řada prázdná', $empty_year['points'] ?? null, []);
