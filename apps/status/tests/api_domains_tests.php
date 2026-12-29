<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * domains, what a machine says of itself, new releases, answers of websites.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// What a machine says of itself that somebody should hear about
// (agent_alerts.php). The rules have tests of their own in run_tests.php.
// Here is the way of a real report: what of it is remembered, what goes into
// the history and what goes out as a message.
// =======================================================================
$ma_vps = bk_monitor_create($pdo, ['name' => 'Stroj <test>', 'type' => 'vps', 'target' => 'stroj.example.org'], null, 'Stroj <test>');
$ma_game = bk_monitor_create($pdo, ['name' => 'Hra na stroji (test)', 'type' => 'teamspeak', 'target' => 'stroj.example.org'], $ma_vps['asset_id']);
$ma_id = (int)$ma_vps['id'];
try {
    // The queue is emptied as the messages go out, so what came through it is copied.
    $pdo->exec('CREATE TABLE ma_said (id INT AUTO_INCREMENT PRIMARY KEY, monitor_id INT, status VARCHAR(50), reason TEXT)');
    $pdo->exec('CREATE TRIGGER ma_listen AFTER INSERT ON alert_queue FOR EACH ROW INSERT INTO ma_said (monitor_id, status, reason) VALUES (NEW.monitor_id, NEW.status, NEW.reason)');
    $ma_fine = ['uptime' => 400000, 'oom_kills' => 1, 'smart' => 'OK', 'ups_status' => 'OL', 'ups_battery_pct' => 100, 'restart_services' => [['name' => 'nginx', 'state' => 'active']]];
    $ma_bad = ['uptime' => 120, 'oom_kills' => 2, 'smart' => 'WARNING (Disk /dev/sda selhal v SMART)', 'ups_status' => 'OB LB', 'ups_battery_pct' => 9,
        'restart_services' => [['name' => 'nginx', 'state' => 'failed']]];
    $ma_details = fn (): array => json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = {$ma_id}")->fetchColumn(), true) ?: [];
    $ma_change = function (array $change) use ($pdo, $ma_id, $ma_details): void {
        $pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = {$ma_id}")->execute([json_encode($change + $ma_details(), JSON_UNESCAPED_UNICODE)]);
    };
    /** Some seconds after the last report comes the next one. Returns what it wrote into the history and what it said. */
    $ma_report = function (array $report, int $after = 300) use ($pdo, $base, $ma_vps, $ma_id, $ma_details, $ma_change): array {
        $was = $ma_details();
        $moved = [];
        foreach (['agent_last_seen', 'reboot_told_at', 'oom_told_at', 'ups_since'] as $key) {
            if (isset($was[$key])) {
                $moved[$key] = $was[$key] - $after;
            }
        }
        foreach (['services_failed', 'units_failed', 'fs_readonly'] as $key) {
            if (isset($was[$key])) {
                $moved[$key] = array_map(fn (array $row): array => ['since' => $row['since'] - $after] + (isset($row['gone']) ? ['gone' => $row['gone'] - $after] : []) + $row, $was[$key]);
            }
        }
        $ma_change($moved);
        $pdo->exec("UPDATE monitors SET last_status_change = last_status_change - INTERVAL {$after} SECOND WHERE id = {$ma_id}");
        $pdo->exec('DELETE FROM ma_said');
        $last = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM monitor_events')->fetchColumn();
        [$code] = bk_raw_request("{$base}/agent_api.php", ['Content-Type: application/json'], (string)json_encode($report + ['agent_key' => $ma_vps['agent_key'], 'agent_type' => 'bash',
            'version' => '0.1.15', 'cpu' => 5, 'ram' => 20, 'hdd' => 30]));
        return [$code, $pdo->query("SELECT event_type FROM monitor_events WHERE monitor_id = {$ma_id} AND id > {$last} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
            $pdo->query("SELECT status, reason FROM ma_said WHERE monitor_id = {$ma_id} ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR)];
    };

    $ma_report($ma_fine);
    check('stroj v pořádku nemá co říct', $ma_report(['uptime' => 400300] + $ma_fine), [200, [], []]);
    check('restart, paměť, disk a slabá baterie se řeknou hned', $ma_report($ma_bad), [200, ['server_rebooted', 'oom_kill', 'disk_smart_failed', 'ups_on_battery'], [
        'server_rebooted' => 'Server se restartoval (předchozí běh 4 d 15 h, nyní 2 min). Příčinu monitoring nezná. Další restart v příštích 6 hodinách uvidíte jen v historii.',
        'oom_kill' => 'Jádro ukončilo 2 procesy pro nedostatek paměti. Další v příštích 24 hodinách uvidíte jen v historii.',
        'storage_failing' => 'Disk /dev/sda hlásí selhání SMART. Zálohujte data a počítejte s výměnou.',
        'ups_on_battery' => 'Baterie UPS dochází (9 %), server se může brzy vypnout.']]);
    check('spadlá služba s dalším hlášením, ostatní už znovu ne', $ma_report(['uptime' => 420] + $ma_bad),
        [200, ['service_failed'], ['service_failed' => 'Služba nginx skončila chybou a neběží. Restartovat ji můžete v nastavení monitoru na záložce Rozšíření a agent.']]);
    check('a pak je ticho, další ukončený proces jde jen do historie', $ma_report(['uptime' => 720, 'oom_kills' => 3] + $ma_bad), [200, ['oom_kill'], []]);
    $ma_finds = fn (): array => array_values(array_map(fn (array $f): array => [$f['severity'], $f['title']], array_filter(
        (array)(api_get_auth($base, 'action=findings&lang=cs', $cookie_jar)[1]['findings'] ?? null), fn (array $f): bool => $f['monitorId'] === $ma_id && $f['kind'] === 'knowledge_tip_service_failed')));
    check('spadlá služba je i nález v aplikaci', $ma_finds(), [['critical', 'Služba "nginx" skončila chybou a neběží - důvod ukáže její protokol na serveru.']]);
    check('disk a služba jsou zase v pořádku', $ma_report(['uptime' => 1020, 'oom_kills' => 2, 'ups_status' => 'OL CHRG'] + $ma_fine),
        [200, ['disk_smart_ok', 'service_restored'], ['storage_recovered' => 'Disky serveru už žádné selhání nehlásí.', 'service_restored' => 'Služba nginx zase běží.']]);
    check('a napájení, když se vrátilo na déle', $ma_report(['uptime' => 1320, 'oom_kills' => 2] + $ma_fine), [200, ['ups_power_back'], ['ups_power_back' => 'Server je zase napájený ze sítě.']]);
    // A disk that is only too hot: the state is kept, so it is told once, and the tip does not speak of a replacement.
    $ma_disk_tips = fn (): array => array_values(array_map(fn (array $f): array => [$f['severity'], $f['title']], array_filter(
        (array)(api_get_auth($base, 'action=findings&lang=cs', $cookie_jar)[1]['findings'] ?? null), fn (array $f): bool => $f['monitorId'] === $ma_id && str_starts_with((string)$f['kind'], 'knowledge_tip_smart'))));
    $ma_warm = ['smart' => 'WARNING (Disk /dev/nvme0n1 hlásí teplotu mimo své meze)', 'oom_kills' => 2] + $ma_fine;
    check('přehřátý disk serveru se řekne jednou', [$ma_report(['uptime' => 1380] + $ma_warm, 60), $ma_report(['uptime' => 1440] + $ma_warm, 60)],
        [[200, ['disk_temp_critical'], ['storage_warning' => 'Disk /dev/nvme0n1 hlásí teplotu mimo své meze. Zkontrolujte chlazení.']], [200, [], []]]);
    check('a nález mluví o chlazení, ne o výměně', $ma_disk_tips(), [['warning', 'Disk /dev/nvme0n1 hlásí teplotu mimo své meze - zkontrolujte chlazení.']]);
    check('konec přehřátí', [$ma_report(['uptime' => 1500, 'oom_kills' => 2] + $ma_fine, 60), $ma_disk_tips()],
        [[200, ['disk_temp_normal'], ['storage_recovered' => 'Disky serveru už teplotu mimo své meze nehlásí.']], []]);
    check('nález zmizí', $ma_finds(), []);

    // The units of systemd, a disk that turned read-only and the clock.
    $ma_new = fn (array $units, bool $ro, int $uptime): array => ['uptime' => $uptime, 'oom_kills' => 2, 'agent_time' => time() - 40, 'failed_units' => ['total' => count($units), 'units' => $units],
        'filesystems' => [['mount' => '/', 'device' => '/dev/vda1', 'fstype' => 'ext4', 'total_kb' => 9000000, 'used_kb' => 100, 'avail_kb' => 8999900, 'used_pct' => 1, 'ro' => $ro]]] + $ma_fine;
    $ma_tips = function () use ($base, $cookie_jar, $ma_id): array {
        $found = array_column(array_filter((array)(api_get_auth($base, 'action=findings&lang=cs', $cookie_jar)[1]['findings'] ?? null),
            fn (array $f): bool => $f['monitorId'] === $ma_id && in_array($f['kind'], ['knowledge_tip_units_failed', 'knowledge_tip_fs_readonly', 'knowledge_tip_clock_skew'], true)), 'kind');
        sort($found);
        return $found;
    };
    check('co selhalo dřív, než to agent uměl říct, je jen nález', [$ma_report($ma_new(['old.service'], false, 1400)), $ma_tips()],
        [[200, [], []], ['knowledge_tip_clock_skew', 'knowledge_tip_units_failed']]);
    check('nové selhání a disk jen pro čtení počkají na další hlášení', $ma_report($ma_new(['old.service', 'backup.service'], true, 1500)), [200, [], []]);
    check('a pak se řeknou', $ma_report($ma_new(['old.service', 'backup.service'], true, 1600)), [200, ['unit_failed', 'fs_readonly'], [
        'unit_failed' => 'Služba backup.service na serveru selhala. Důvod ukáže systemctl status backup.service. Co hlásit nechcete, napište do IGNORE_UNITS v agent.cfg.',
        'storage_failing' => 'Na oddíl / už nejde zapisovat, je jen pro čtení. Linux to dělá po chybě úložiště. Zálohujte data a podívejte se do protokolu jádra (dmesg).']]);
    check('disk je i nález', $ma_tips(), ['knowledge_tip_clock_skew', 'knowledge_tip_fs_readonly', 'knowledge_tip_units_failed']);
    check('disk je zapisovatelný hned, konec selhání čeká', $ma_report($ma_new([], false, 1700)), [200, ['fs_writable'], ['storage_recovered' => 'Na oddíl / jde zase zapisovat.']]);
    check('konec selhání po deseti minutách', $ma_report(['agent_time' => time()] + $ma_new([], false, 1800), 700), [200, ['unit_restored'], ['unit_restored' => 'Služba backup.service už selhání nehlásí.']]);
    check('nálezy zmizely', $ma_tips(), []);

    // Somebody has heard already.
    $pdo->exec("UPDATE monitors SET status = 'down', last_status_change = NOW() - INTERVAL 100 SECOND WHERE id = {$ma_game['id']}");
    $ma_change(['reboot_told_at' => null]);
    check('restart, za kterého spadla hra a řeklo se to, je jen v historii', $ma_report(['uptime' => 60, 'oom_kills' => 0] + $ma_fine), [200, ['server_rebooted'], []]);
    $pdo->exec("UPDATE monitors SET last_status_change = NOW() - INTERVAL 1 DAY WHERE id = {$ma_game['id']}");
    check('hra, která je dole od včerejška, s ním nesouvisí', array_keys($ma_report(['uptime' => 30, 'oom_kills' => 0] + $ma_fine)[2]), ['server_rebooted']);
    check('další restart za pět minut už jen do historie', $ma_report(['uptime' => 20, 'oom_kills' => 0] + $ma_fine), [200, ['server_rebooted'], []]);
    $ma_change(['reboot_told_at' => null]);
    $pdo->exec("INSERT INTO hosting_starts (asset_id, automatic, requested_at, result) VALUES ({$ma_vps['asset_id']}, 1, NOW() - INTERVAL 100 SECOND, 'accepted')");
    check('restart, při kterém server zapnul panel hostingu, je jen v historii', $ma_report(['uptime' => 10, 'oom_kills' => 0] + $ma_fine), [200, ['server_rebooted'], []]);
    $pdo->exec("DELETE FROM hosting_starts WHERE asset_id = {$ma_vps['asset_id']}");
    foreach ([[90, 'Server opět komunikuje. Mezitím se restartoval.', ['agent_connected', 'server_rebooted']], [9000, 'Server opět komunikuje.', ['agent_connected']]] as [$ma_uptime, $ma_text, $ma_history]) {
        $pdo->exec("UPDATE monitors SET status = 'down', last_status_change = NOW() - INTERVAL 10 MINUTE WHERE id = {$ma_id}");
        $ma_change(['agent_alert_sent' => true, 'reboot_told_at' => null, 'uptime' => 5400]);
        check("návrat serveru po výpadku: {$ma_text}", $ma_report(['uptime' => $ma_uptime, 'oom_kills' => 0] + $ma_fine, 3600), [200, $ma_history, ['up' => $ma_text]]);
    }

    // A monitor that watches the service has its own words for it.
    $pdo->exec("UPDATE monitors SET restart_service = 'nginx' WHERE id = {$ma_game['id']}");
    $ma_down = ['uptime' => 20000, 'oom_kills' => 0, 'restart_services' => $ma_bad['restart_services']] + $ma_fine;
    $ma_report($ma_down);
    check('o službě, jejíž monitor je dole, mluví ten monitor', $ma_report(['uptime' => 21000] + $ma_down, 1000)[2], []);
    $pdo->exec("UPDATE monitors SET restart_service = NULL WHERE id = {$ma_game['id']}");

    // The switch of the agents' alerts, and a window.
    $ma_switch = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'agent_notifications_enabled'")->fetchColumn();
    $ma_set = $pdo->prepare("REPLACE INTO settings (key_name, key_value) VALUES ('agent_notifications_enabled', ?)");
    $ma_set->execute(['0']);
    check('s vypnutými upozorněními z agentů zbude historie', $ma_report(['uptime' => 22000] + $ma_down), [200, ['service_failed'], []]);
    $ma_set->execute([$ma_switch === false ? '1' : (string)$ma_switch]);
    $pdo->exec("UPDATE monitors SET maintenance = 1 WHERE id = {$ma_id}");
    check('v odstávce jde do historie restart a paměť', $ma_report($ma_bad), [200, ['server_rebooted', 'oom_kill'], []]);
    $pdo->exec("UPDATE monitors SET maintenance = 0 WHERE id = {$ma_id}");
    check('po ní se řekne, co je pořád špatně', array_keys($ma_report(['uptime' => 500] + $ma_bad)[2]), ['storage_failing', 'ups_on_battery']);
    check('zprávy odešly a jsou v seznamu odchozích', array_values(array_diff(['server_rebooted', 'oom_kill', 'storage_failing', 'storage_recovered', 'ups_on_battery', 'ups_power_back', 'service_failed',
        'service_restored', 'unit_failed', 'unit_restored'], $pdo->query("SELECT DISTINCT status FROM notification_log WHERE monitor_id = {$ma_id}")->fetchAll(PDO::FETCH_COLUMN))), []);
} finally {
    $pdo->exec('DROP TRIGGER IF EXISTS ma_listen');
    $pdo->exec('DROP TABLE IF EXISTS ma_said');
    foreach ([$ma_game, $ma_vps] as $ma_monitor) {
        api_post($base, 'action=delete_monitor', ['id' => $ma_monitor['id']], $cookie_jar);
    }
}

// =======================================================================
// When the registration of a website's domain ends (domains.php).
//
// The clock, the channels and the registries are the test's: the runs below
// go day by day towards an end in April 2027, across the change to summer
// time. The API, the findings and the report then read the same rows with
// today's date.
// =======================================================================
require_once $root . '/domains.php';
foreach ([
    'https://www.example.cz/shop' => 'example.cz', 'HTTP://Shop.Example.CZ.:8443/' => 'example.cz', 'example.com' => 'example.com',
    'https://a.b.example.com' => 'example.com', 'https://www.cz' => 'www.cz', 'https://www.shop.example.co.uk/' => 'example.co.uk',
    'https://example.com.pl' => 'example.com.pl', 'https://www.me.com' => 'me.com', 'https://net.cz' => 'net.cz', 'https://háčkyčárky.cz' => 'xn--hkyrky-ptac70bc.cz',
    'https://notpages.dev' => 'notpages.dev', 'https://blog.pages.dev' => null, 'https://github.io/x' => null, 'http://router.lan' => null, 'http://nas.local:5000' => null,
    'https://123.myshoptet.com/' => null, 'https://app.up.railway.app' => null, 'http://doma.mooo.com:8443' => null, 'https://www.klub.wz.cz' => null,
    'localhost' => null, 'intranet' => null, '192.0.2.7' => null, 'https://[2001:db8::1]/' => null, 'https://' => null, '' => null, 'https://exa_mple.cz' => null,
] as $dm_target => $dm_expected) {
    check("doména webu {$dm_target}", bk_domain_name((string)$dm_target), $dm_expected);
}
foreach ([[31, 30, null], [30, 30, 30], [15, 30, 30], [14, 30, 14], [8, 30, 14], [7, 30, 7], [2, 30, 7], [1, 30, 1], [0, 30, 1], [-1, 30, -1], [-400, 30, -1],
    [61, 60, null], [60, 60, 60], [15, 14, null], [14, 14, 14], [7, 14, 7], [6, 5, null], [5, 5, 5], [2, 5, 5], [1, 5, 1], [2, 1, null], [1, 1, 1], [0, 1, 1], [-1, 1, -1]] as [$dm_days, $dm_limit, $dm_expected]) {
    check("zbývá dní {$dm_days} při lhůtě {$dm_limit}", bk_domain_step($dm_days, $dm_limit), $dm_expected);
}

// What a registry says. The first two are the answers of rdap.nic.cz and rdap.verisign.com of 25 December 2026, cut to what is read.
$dm_cz = ['objectClassName' => 'domain', 'ldhName' => 'nic.cz', 'status' => ['server transfer prohibited'], 'events' => [
    ['eventAction' => 'registration', 'eventDate' => '1997-10-30T00:00:00+00:00'], ['eventAction' => 'expiration', 'eventDate' => '2027-03-14T23:00:00+00:00'],
    ['eventAction' => 'last changed', 'eventDate' => '2020-11-17T13:25:52+00:00']]];
$dm_com = ['objectClassName' => 'domain', 'ldhName' => 'EXAMPLE.COM', 'status' => ['client delete prohibited', 'client transfer prohibited'], 'events' => [
    ['eventAction' => 'registration', 'eventDate' => '1995-08-14T04:00:00Z'], ['eventAction' => 'expiration', 'eventDate' => '2027-08-13T04:00:00Z'],
    ['eventAction' => 'last update of RDAP database', 'eventDate' => '2026-12-25T03:59:09Z']]];
$dm_reply = fn (mixed $body, int $code = 200, int $errno = 0): array => ['code' => $code, 'body' => is_string($body) ? $body : json_encode($body), 'errno' => $errno];
foreach ([
    'půlnoc v Česku je den podle Česka' => ['nic.cz', $dm_reply($dm_cz), ['ok', '2027-03-15']],
    'jméno velkými písmeny' => ['example.com', $dm_reply($dm_com), ['ok', '2027-08-13']],
    'jméno s tečkou na konci' => ['nic.cz', $dm_reply(['ldhName' => 'nic.cz.'] + $dm_cz), ['ok', '2027-03-15']],
    'prodloužená jen registrem' => ['example.com', $dm_reply(['status' => ['Auto Renew Period', 'client hold']] + $dm_com), ['renewing', '2026-08-13']],
    'v ochranné lhůtě' => ['example.com', $dm_reply(['status' => ['client hold', 'redemption period']] + $dm_com), ['deleted', null]],
    'určená ke smazání, bez dat' => ['nic.cz', $dm_reply(['ldhName' => 'nic.cz', 'status' => ['pending delete']]), ['deleted', null]],
    'smazání se právě vrací' => ['nic.cz', $dm_reply(['status' => ['pending delete', 'pending restore']] + $dm_cz), ['ok', '2027-03-15']],
    'jméno, které registr nezná' => ['nic.cz', $dm_reply('', 404), ['not_found', null]],
    'bez událostí' => ['nic.cz', $dm_reply(['ldhName' => 'nic.cz']), ['no_date', null]],
    'jen konec u registrátora' => ['nic.cz', $dm_reply(['ldhName' => 'nic.cz', 'events' => [['eventAction' => 'registrar expiration', 'eventDate' => '2027-03-14T23:00:00Z'], 'x']]), ['no_date', null]],
    'nečitelné datum' => ['nic.cz', $dm_reply(['ldhName' => 'nic.cz', 'events' => [['eventAction' => 'expiration', 'eventDate' => '2027-99-99T00:00:00Z'], ['eventAction' => 'expiration']]]), ['no_date', null]],
    'datum, které nic neznamená' => ['nic.cz', $dm_reply(['ldhName' => 'nic.cz', 'events' => [['eventAction' => 'expiration', 'eventDate' => '9999-12-31T23:59:59Z']]]), ['no_date', null]],
    'odpověď o jiné doméně' => ['nic.cz', $dm_reply($dm_com), ['no_answer', null]],
    'odpověď bez jména' => ['nic.cz', $dm_reply(['ldhName' => null] + $dm_cz), ['no_answer', null]],
    'webová stránka' => ['nic.cz', $dm_reply('<html>nic.cz</html>'), ['no_answer', null]],
    'text místo objektu' => ['nic.cz', $dm_reply('"nic.cz"'), ['no_answer', null]],
    'přesměrování' => ['nic.cz', $dm_reply($dm_cz, 302), ['no_answer', null]],
    'moc dotazů' => ['nic.cz', $dm_reply($dm_cz, 429), ['no_answer', null]],
    'chyba registru' => ['nic.cz', $dm_reply($dm_cz, 500), ['no_answer', null]],
    'spojení, které se přerušilo' => ['nic.cz', $dm_reply($dm_cz, 200, 18), ['no_answer', null]],
    'nic neodpovědělo' => ['nic.cz', $dm_reply('', 0, 28), ['no_answer', null]],
    'přerušené 404' => ['nic.cz', $dm_reply('', 404, 56), ['no_answer', null]],
] as $dm_what => [$dm_name, $dm_said, $dm_expected]) {
    check("registr: {$dm_what}", bk_domain_verdict($dm_name, $dm_said), $dm_expected);
}
// The same over WHOIS, with the answers of all the registries that are asked so.
$dm_texts = require __DIR__ . '/fixtures/whois_answers.php';
check('každý registr s WHOIS tu má svou odpověď', array_keys($dm_texts), array_keys(BK_DOMAIN_WHOIS));
$dm_read_whois = fn (string $name, string $text): array => bk_domain_verdict($name, bk_domain_whois_read($text));
foreach ($dm_texts as $dm_ending => [$dm_text, $dm_day_said, $dm_nobody]) {
    check("WHOIS .{$dm_ending}: den konce, a jméno, které nikdo nemá", [$dm_read_whois("google.{$dm_ending}", $dm_text), $dm_read_whois("zz-tento-nazev-nikdo-nema-4711.{$dm_ending}", $dm_nobody)],
        [['ok', $dm_day_said], ['not_found', null]]);
}
foreach ([
    'prodloužená jen registrem' => ["Domain Name: a.io\r\nRegistry Expiry Date: 2028-03-01T10:00:00Z\r\nDomain Status: clientHold https://icann.org/epp#clientHold\r\nDomain Status: autoRenewPeriod https://icann.org/epp#autoRenewPeriod\r\n", ['renewing', '2027-03-01']],
    'v ochranné lhůtě' => ["Domain Name: a.io\nRegistry Expiry Date: 2027-03-01T10:00:00Z\nDomain Status: redemptionPeriod https://icann.org/epp#redemptionPeriod\n", ['deleted', null]],
    'určená ke smazání, dva stavy na řádku' => ["Domain: a.io\nStatus: inactive / pendingDelete\n", ['deleted', null]],
    'smazání se právě vrací' => ["Domain: a.io\nStatus: pendingDelete, pendingRestore\nExpires: 2027-03-01\n", ['ok', '2027-03-01']],
    'bez data' => ["Domain: a.io\nStatus: connect\n", ['no_date', null]],
    'datum, které se nedá přečíst' => ["Domain: a.io\nExpiry Date: 16/08/2027\n", ['no_date', null]],
    'odpověď o jiné doméně' => ["Domain: b.io\nExpires: 2027-03-01\n", ['no_answer', null]],
    'odmítnutý dotaz' => ['Requests of this client are not permitted. Please use https://www.nic.ch/whois/ for queries.', ['no_answer', null]],
    'prázdná odpověď' => ['', ['no_answer', null]],
    'text v jiném kódování' => ["Domain: a.io\nStatus: ok\nExpires: 2027-03-01\nRegistrant: Dvo\xF8\xE1k\n", ['ok', '2027-03-01']],
    'slova „not found“ u jiného údaje' => ["Domain: a.io\nExpires: 2027-03-01\nTech contact: not found\n", ['ok', '2027-03-01']],
    'datum u jiné věty než o konci' => ["Domain: a.io\nLast update of WHOIS database: 2026-12-25T08:00:00Z\nCreated: 2003-07-24\n", ['no_date', null]],
] as $dm_what => [$dm_text, $dm_expected]) {
    check("WHOIS: {$dm_what}", $dm_read_whois('a.io', $dm_text), $dm_expected);
}

// The question itself, against a server on this machine: over TLS, without a redirect and without the rest of an endless answer.
[$dm_tls, $dm_tls_port, $dm_tls_log, $dm_tls_pipes] = bk_test_tls_server($bk_test_tls['trusted']);
$dm_ask_for = fn (string $url, string $ca): array => (array)json_decode((string)shell_exec(sprintf('%s -d openssl.cafile=%s -r %s', escapeshellarg(PHP_BINARY),
    escapeshellarg($ca), escapeshellarg('require ' . var_export($root . '/lang.php', true) . '; require ' . var_export($root . '/domains.php', true) . '; $a = bk_domain_fetch(' . var_export($url, true) . '); $a["body"] = [strlen($a["body"]), substr($a["body"], 0, 99)]; echo json_encode($a);'))), true);
$dm_accepts = '{"said":"Accept: application/rdap+json, application/json"}';
check('registr se ptá přes TLS a řekne si o RDAP', $dm_ask_for("https://localhost:{$dm_tls_port}/rdap/short", $bk_test_tls['trusted_ca']), ['code' => 200, 'body' => [strlen($dm_accepts), $dm_accepts], 'errno' => 0]);
check('za přesměrováním nejde', array_slice($dm_ask_for("https://localhost:{$dm_tls_port}/rdap/moved", $bk_test_tls['trusted_ca']), 0, 1), ['code' => 307]);
check('nekonečnou odpověď utne a nepočítá', (fn (array $a): array => [$a['body'][0] <= 1048576 + 65536, $a['errno'] !== 0])($dm_ask_for("https://localhost:{$dm_tls_port}/rdap/long", $bk_test_tls['trusted_ca'])), [true, true]);
$dm_before = count(bk_test_tls_asked($dm_tls_log));
check('cizí certifikát odmítne a nic neřekne', [$dm_ask_for("https://localhost:{$dm_tls_port}/rdap/short", $bk_test_tls['foreign_ca'])['errno'], count(bk_test_tls_asked($dm_tls_log)) - $dm_before], [60, 0]);
check('všechno to byly jednotlivé dotazy GET', array_map(fn (array $asked): array => array_slice($asked, 0, 2), bk_test_tls_asked($dm_tls_log)),
    [['GET', '/rdap/short'], ['GET', '/rdap/moved'], ['GET', '/rdap/long']]);
proc_terminate($dm_tls);
proc_close($dm_tls);
@unlink($dm_tls_log);

// And over WHOIS: one line out, then the text to the end, however it is cut. One without an end does not count.
$dm_whois = proc_open([PHP_BINARY, '-r', <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false), "\n";
foreach ([["Domain: konec-test.sk\r\nValid ", "Until: 2027-04-10\r\n"], [str_repeat("Domain: konec-test.sk\n", 5000)], array_fill(0, 40, "Domain: konec-test.sk\n")] as $parts) {
    $client = stream_socket_accept($server, 10);
    echo json_encode(fgets($client)), "\n";
    foreach ($parts as $part) {
        if (@fwrite($client, $part) === false) {
            break;
        }
        usleep(200000);
    }
    fclose($client);
}
PHP], [1 => ['pipe', 'w']], $dm_whois_pipes);
$dm_whois_at = trim((string)fgets($dm_whois_pipes[1]));
check('dotaz přes WHOIS přečte odpověď celou', bk_domain_verdict('konec-test.sk', bk_domain_fetch("whois://{$dm_whois_at}/konec-test.sk")), ['ok', '2027-04-10']);
check('nekonečnou utne a nepočítá', bk_domain_fetch("whois://{$dm_whois_at}/konec-test.sk"), ['code' => 0, 'body' => '', 'errno' => -1]);
$dm_since = microtime(true);
check('na odpověď, která jen kape, nečeká do konce', [bk_domain_whois($dm_whois_at, 'konec-test.sk', 1)['errno'], microtime(true) - $dm_since < 5], [-1, true]);
check('registr dostane jen jméno a konec řádku', [fgets($dm_whois_pipes[1]), fgets($dm_whois_pipes[1])], [json_encode("konec-test.sk\r\n") . "\n", json_encode("konec-test.sk\r\n") . "\n"]);
proc_close($dm_whois);
check('a kde nikdo neposlouchá, odpověď není', bk_domain_fetch("whois://{$dm_whois_at}/konec-test.sk")['code'], 0);

$dm_shop = bk_monitor_create($pdo, ['name' => 'Obchod <test>', 'type' => 'web', 'target' => 'https://www.konec-test.cz/']);
$dm_mail = bk_monitor_create($pdo, ['name' => 'Webmail (test)', 'type' => 'web', 'target' => 'https://mail.konec-test.cz/']);
$dm_blog = bk_monitor_create($pdo, ['name' => 'Blog (test)', 'type' => 'web', 'target' => 'https://blog-test.com']);
$dm_port = bk_monitor_create($pdo, ['name' => 'Port (test)', 'type' => 'port', 'target' => 'jen-port-test.cz', 'port' => 25]);
$dm_alien = bk_monitor_create($pdo, ['name' => 'Cizí web (test)', 'type' => 'web', 'target' => 'https://cizi-test.org']);
[$dm_a, $dm_b, $dm_c] = [$dm_shop['id'], $dm_mail['id'], $dm_blog['id']];
$dm_settings = $GLOBALS['system_settings'];
$dm_jar = (string)tempnam(sys_get_temp_dir(), 'bk_test_dm');
$dm_user = 0;
$dm_more = [];
try {
    $dm_end = '2027-04-10';
    /** A time so many days before that end. */
    $dm_at = fn (int $days, string $time = '09:00:00'): int => (int)strtotime(date('Y-m-d', (int)strtotime("{$dm_end} -{$days} day")) . " {$time}");
    /** One of the test's domains, or all of them, without the times. */
    $dm_seen = fn (int $now): array => array_map(fn (array $d): array => [$d['state'], $d['endsOn'], $d['days']],
        array_intersect_key(bk_domains($pdo, $now), ['konec-test.cz' => 1, 'blog-test.com' => 1, 'jen-port-test.cz' => 1]));
    $dm_answer = ['attempted' => 1, 'sent' => 1, 'unknown' => 0, 'failed' => 0];
    $dm_out = [];
    // What IANA's list and the registries answer, by address. Whatever is not here gives no answer. No ending of the test has a registry yet.
    $dm_none = [BK_DOMAIN_REGISTRIES => $dm_reply(['services' => [[['test'], ['https://rdap.test/']]]])];
    $dm_net = $dm_none;
    $dm_urls = [];
    $dm_fetch = function (string $url) use (&$dm_net, &$dm_urls): array {
        $dm_urls[] = $url;
        return $dm_net[$url] ?? ['code' => 0, 'body' => '', 'errno' => 28];
    };
    /** Asks as many runs of cron would at $now, and returns the test's domains in the order they were asked about. */
    $dm_ask = function (int $now) use ($pdo, $dm_fetch): array {
        for ($asked = []; ($name = bk_domains_ask($pdo, $now, $dm_fetch)) !== null;) {
            $asked[] = $name;
        }
        return array_values(array_intersect($asked, ['konec-test.cz', 'blog-test.com']));
    };
    /** Cron's turn at $now, with the registries already asked. What it would send is in $dm_out, as [status, priority, subject, HTML, text]. */
    $dm_run = function (int $now) use ($pdo, &$dm_out, &$dm_answer, $dm_ask): array {
        $dm_out = [];
        $dm_ask($now);
        return bk_domains_run($pdo, $now, function (string $status, callable $render, int $priority) use (&$dm_out, &$dm_answer): array {
            $dm_out[] = [$status, $priority, ...bk_with_email_lang('cs', $render)];
            if ($dm_answer === null) {
                throw new RuntimeException('kanál spadl');
            }
            return $dm_answer;
        });
    };
    $dm_row = fn (string $name): ?array => $pdo->query("SELECT ends_on, watched, told, tried_at FROM domains WHERE name = '{$name}'")->fetch(PDO::FETCH_NUM) ?: null;
    $dm_history = fn (): array => $pdo->query("SELECT monitor_id, description FROM monitor_events WHERE event_type = 'domain_warning' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    $dm_forget = fn () => $pdo->exec("DELETE FROM monitor_events WHERE event_type = 'domain_warning'");

    // --- What is known about them ---
    check('dva weby na jedné doméně jsou jedna doména, port žádnou nemá', array_map(fn (array $d): array => array_column($d['monitors'], 'id'),
        array_intersect_key(bk_domains($pdo, $dm_at(40)), ['konec-test.cz' => 1, 'blog-test.com' => 1, 'jen-port-test.cz' => 1])), ['blog-test.com' => [$dm_c], 'konec-test.cz' => [$dm_a, $dm_b]]);
    check('bez data se neví', $dm_seen($dm_at(40)), ['blog-test.com' => ['unknown', null, null], 'konec-test.cz' => ['unknown', null, null]]);
    check('a nikomu se nic nepíše', [$dm_run($dm_at(40)), $dm_out], [[], []]);
    check('datum jde zadat', bk_domain_save($pdo, 'konec-test.cz', $dm_end, true, $dm_at(40)), null);
    foreach ([[40, 'ok'], [31, 'ok'], [30, 'ending'], [13, 'ending'], [1, 'ending'], [0, 'ending'], [-1, 'ended']] as [$dm_days, $dm_state]) {
        check("den {$dm_days} před koncem, těsně po půlnoci i před ní", [$dm_seen($dm_at($dm_days, '00:00:01'))['konec-test.cz'], $dm_seen($dm_at($dm_days, '23:59:59'))['konec-test.cz']],
            [[$dm_state, $dm_end, $dm_days], [$dm_state, $dm_end, $dm_days]]);
    }

    // --- Day by day ---
    $dm_log = [];
    for ($dm_days = 35; $dm_days >= -5; $dm_days--) {
        foreach (['07:59:00', '08:00:00', '08:01:00', '21:00:00'] as $dm_time) {
            $dm_told = $dm_run($dm_at($dm_days, $dm_time));
            if ($dm_told !== [] || $dm_out !== []) {
                $dm_log[] = [$dm_days, $dm_time, $dm_told, count($dm_out)];
            }
        }
    }
    check('správci dostanou zprávu měsíc, dva týdny, týden a den předem a jednou po konci, vždy až od osmi',
        $dm_log, array_map(fn (int $days): array => [$days, '08:00:00', ['konec-test.cz'], 1], [30, 14, 7, 1, -1]));
    check('v historii obou webů je každý krok jednou', $dm_history(), array_merge(...array_map(fn (string $said): array => [[$dm_a, $said], [$dm_b, $said]], [
        'Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 30.', 'Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 14.',
        'Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 7.', 'Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 1.',
        'Registrace domény konec-test.cz měla skončit 10. 4. 2027.'])));
    check('nové datum po prodloužení začíná od začátku', [bk_domain_save($pdo, 'konec-test.cz', '2028-04-10', true, $dm_at(-5)), $dm_row('konec-test.cz'), $dm_run($dm_at(-5))],
        [null, ['2028-04-10', 1, null, null], []]);
    check('a za rok se upozorní znovu', $dm_run((int)strtotime('2028-03-11 08:00:00')), ['konec-test.cz']);
    bk_domain_save($pdo, 'konec-test.cz', $dm_end, true, $dm_at(40));
    $dm_was = $GLOBALS['system_settings'];
    $GLOBALS['system_settings'] = ['quiet_hours_enabled' => '1', 'quiet_hours_to' => '10', 'daily_reminder_hour' => '23'] + $dm_was;
    check('v tichých hodinách zpráva počká na jejich konec, i když do nich padne hodina připomínky', [$dm_run($dm_at(30, '09:59:59')), $dm_run($dm_at(30, '10:00:00'))], [[], ['konec-test.cz']]);
    $GLOBALS['system_settings'] = $dm_was;
    bk_domain_save($pdo, 'konec-test.cz', '2028-04-10', true, $dm_at(-5));

    // --- A message nobody took ---
    $dm_forget();
    bk_domain_save($pdo, 'konec-test.cz', $dm_end, true, $dm_at(40));
    $dm_answer = ['attempted' => 2, 'sent' => 0, 'unknown' => 0, 'failed' => 2];
    check('zpráva, kterou žádný kanál nevzal, se zkusí znovu až za hodinu', [
        [$dm_run($dm_at(30)), count($dm_out)], [$dm_run($dm_at(30) + 60), count($dm_out)], [$dm_run($dm_at(30) + 3599), count($dm_out)], [$dm_run($dm_at(30) + 3600), count($dm_out)]],
        [[[], 1], [[], 0], [[], 0], [[], 1]]);
    $dm_answer = null;
    $dm_broke = null;
    try {
        $dm_run($dm_at(30) + 7200);
    } catch (RuntimeException $dm_broke) {
        // The cron step around it writes it to the log.
    }
    check('ani po pádu se nezkouší každou minutu', [$dm_broke?->getMessage(), $dm_run($dm_at(30) + 7260), count($dm_out)], ['kanál spadl', [], 0]);
    $dm_answer = ['attempted' => 1, 'sent' => 0, 'unknown' => 1, 'failed' => 0];
    check('přijatá zpráva bez potvrzení se počítá, a dost', [$dm_run($dm_at(30) + 10800), $dm_run($dm_at(30) + 14400), $dm_row('konec-test.cz')], [['konec-test.cz'], [], [$dm_end, 1, 30, null]]);
    check('v historii je pokus o jeden krok jednou', array_column($dm_history(), 0), [$dm_a, $dm_b]);
    check('uložení beze změny neposílá totéž znovu', [bk_domain_save($pdo, 'konec-test.cz', $dm_end, true, $dm_at(29)), $dm_run($dm_at(29))], [null, []]);

    // --- What it says ---
    $dm_answer = ['attempted' => 1, 'sent' => 1, 'unknown' => 0, 'failed' => 0];
    $dm_renew = 'Registraci prodloužíte u firmy, přes kterou je doména koupená. ';
    $dm_typed = $dm_renew . 'Pokud už prodloužená je, zadejte na stránce Weby nové datum.';
    $dm_run($dm_at(14));
    check('zpráva o jedné doméně', [count($dm_out), $dm_out[0][0], $dm_out[0][1], $dm_out[0][2], $dm_out[0][4]], [1, 'domain_ending', 0,
        '🌐 Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 14', "🌐 Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 14\n{$dm_typed}"]);
    bk_domain_save($pdo, 'blog-test.com', '2027-04-01', true, $dm_at(14));
    $dm_forget();
    $dm_run($dm_at(7));
    check('dvě domény naráz jsou jedna zpráva', [count($dm_out), $dm_out[0][2], $dm_out[0][4]], [1, '🌐 Pozor na registraci domén: blog-test.com, konec-test.cz',
        "🌐 Pozor na registraci domén: blog-test.com, konec-test.cz\nRegistrace domény blog-test.com měla skončit 1. 4. 2027.\nRegistrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 7.\n{$dm_typed}"]);
    check('v mailu jsou obě věty a rada jednou', [substr_count($dm_out[0][3], 'Registrace domény'), str_contains($dm_out[0][3], 'zbývá dní: 7.'), substr_count($dm_out[0][3], $dm_typed)], [2, true, 1]);
    check('do historie jde každému webu ta jeho', $dm_history(), [[$dm_c, 'Registrace domény blog-test.com měla skončit 1. 4. 2027.'],
        [$dm_a, 'Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 7.'], [$dm_b, 'Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 7.']]);
    $dm_two = fn (string $name): array => ['name' => $name, 'state' => 'ending', 'endsOn' => '2027-04-10', 'days' => 7, 'registry' => 'no_service', 'yearly' => false];
    check('text se do mailu vkládá jako text', str_contains(bk_domain_message([$dm_two('<i>a.cz'), $dm_two('<i>b.cz')])[1], '<i>'), false);

    // --- Nobody watches it ---
    check('bez hlídání se nepíše, datum zůstane', [bk_domain_save($pdo, 'konec-test.cz', $dm_end, false, $dm_at(5)), $dm_seen($dm_at(1))['konec-test.cz'], $dm_run($dm_at(1)), $dm_row('konec-test.cz')],
        [null, ['off', $dm_end, 1], [], [$dm_end, 0, null, null]]);
    check('po dalším zapnutí se řekne, co platí', [bk_domain_save($pdo, 'konec-test.cz', $dm_end, true, $dm_at(1)), $dm_run($dm_at(1))], [null, ['konec-test.cz']]);
    $GLOBALS['system_settings']['domain_alert_days'] = '0';
    check('nula v nastavení vypne všechny', [array_column($dm_seen($dm_at(1)), 0), bk_domain_reasons(bk_domains($pdo, $dm_at(1))), $dm_run($dm_at(-1))], [['off', 'off'], [], []]);
    $GLOBALS['system_settings']['domain_alert_days'] = '60';
    check('delší lhůta upozorní dřív', [$dm_seen($dm_at(60))['konec-test.cz'][0], $dm_seen($dm_at(61))['konec-test.cz'][0]], ['ending', 'ok']);
    $GLOBALS['system_settings'] = $dm_settings;
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$dm_c}");
    check('web v archivu svou doménu nehlídá', [array_keys($dm_seen($dm_at(1))), bk_domain_save($pdo, 'blog-test.com', $dm_end, true, $dm_at(1))], [['konec-test.cz'], 'unknown_domain']);
    $pdo->exec("UPDATE monitors SET archived_at = NULL WHERE id = {$dm_c}");
    $dm_forget();

    // --- The registries know the day ---
    $dm_cz_url = 'https://rdap.test/cz/domain/konec-test.cz';
    $dm_com_url = 'https://rdap.test/com/v1/domain/blog-test.com';
    /** What a registry says about a domain that ends at midnight before the day $ends. */
    $dm_says = fn (string $name, string $ends, string ...$status): array => $dm_reply(['ldhName' => $name, 'status' => $status,
        'events' => [['eventAction' => 'expiration', 'eventDate' => gmdate('Y-m-d\TH:i:s\Z', (int)strtotime($ends))]]]);
    $dm_list = $dm_reply(['services' => ['x', [1], [['org'], ['http://rdap.test/org/']], [['cz'], ['https://rdap.test/cz/']], [['net', 'com'], ['http://rdap.test/com/', 'https://rdap.test/com/v1']]]]);
    $dm_registry = fn (): array => $pdo->query("SELECT name, registry, ends_on, answered_at FROM domains WHERE name IN ('konec-test.cz', 'blog-test.com') ORDER BY name DESC")->fetchAll(PDO::FETCH_NUM);
    $dm_mine = function () use (&$dm_urls, $dm_cz_url, $dm_com_url): array {
        return array_values(array_intersect($dm_urls, [$dm_cz_url, $dm_com_url]));
    };
    $pdo->exec("DELETE FROM domains");
    bk_setting_set($pdo, 'domain_registries', null);

    // One question a run, each domain once a day.
    $dm_net = [BK_DOMAIN_REGISTRIES => $dm_list, $dm_cz_url => $dm_says('konec-test.cz', $dm_end), $dm_com_url => $dm_says('blog-test.com', '2027-09-01')];
    $dm_urls = [];
    $dm_first = bk_domains_ask($pdo, $dm_at(40), $dm_fetch);
    check('jeden běh se zeptá na jednu doménu', [$dm_first !== null, (int)$pdo->query('SELECT COUNT(*) FROM domains')->fetchColumn()], [true, 1]);
    check('dokud se neví o všech, zprávy čekají', [bk_domain_save($pdo, 'konec-test.cz', '2027-03-20', true, $dm_at(40)), bk_domains_run($pdo, $dm_at(40), fn () => throw new RuntimeException('nemá se posílat'))], [null, []]);
    $dm_ask($dm_at(40));
    check('registr řekl obě data, zadané přepsal', $dm_registry(), [['konec-test.cz', 'ok', $dm_end, '2027-03-01 09:00:00'], ['blog-test.com', 'ok', '2027-09-01', '2027-03-01 09:00:00']]);
    check('každého registru se ptal jednou', $dm_mine(), [$dm_com_url, $dm_cz_url]);
    $dm_urls = [];
    check('týž den už nikdo na nikoho, druhý den zase všichni, napřed nejdéle neptaná', [$dm_ask($dm_at(40, '23:59:00')), $dm_mine(), $dm_ask($dm_at(39, '00:00:00')), count($dm_mine())],
        [[], [], ['konec-test.cz', 'blog-test.com'], 2]);
    $pdo->exec("UPDATE domains SET asked_at = asked_at - INTERVAL 1 HOUR WHERE name = 'blog-test.com'");
    check('pořadí je podle otázky, ne podle konce', $dm_ask($dm_at(38)), ['blog-test.com', 'konec-test.cz']);

    // Nobody renews the first one. The registry of the second one extends it on its own.
    $dm_forget();
    $dm_net[$dm_com_url] = $dm_says('blog-test.com', '2027-04-09 06:00');
    $dm_log = [];
    for ($dm_days = 35; $dm_days >= -20; $dm_days--) {
        if ($dm_days === 0) {
            $dm_net[$dm_com_url] = $dm_says('blog-test.com', '2028-04-09 06:00', 'client hold', 'auto renew period');
        } elseif ($dm_days === -6) {
            $dm_net[$dm_com_url] = $dm_reply(['ldhName' => 'BLOG-TEST.COM', 'status' => ['redemption period']]);
        } elseif ($dm_days === -10) {
            $dm_net[$dm_cz_url] = $dm_reply('', 404);
        }
        $dm_urls = [];
        $dm_told = [...$dm_run($dm_at($dm_days)), ...$dm_run($dm_at($dm_days, '20:00:00'))];
        if ($dm_told !== []) {
            $dm_log[] = [$dm_days, implode(' ', $dm_told)];
        }
        if (count($dm_mine()) !== 2) {
            $dm_log[] = [$dm_days, 'otázky: ' . implode(' ', $dm_urls)];
        }
    }
    check('kdy přijdou zprávy: před koncem, po něm a při zrušení, každá jednou', $dm_log, [[31, 'blog-test.com'], [30, 'konec-test.cz'], [15, 'blog-test.com'], [14, 'konec-test.cz'], [8, 'blog-test.com'],
        [7, 'konec-test.cz'], [2, 'blog-test.com'], [1, 'konec-test.cz'], [0, 'blog-test.com'], [-1, 'konec-test.cz'], [-6, 'blog-test.com'], [-10, 'konec-test.cz']]);
    $dm_last = fn (int $monitor): array => array_slice(array_column(array_values(array_filter($dm_history(), fn (array $row): bool => $row[0] === $monitor)), 1), -3);
    check('co se o nich řekne', [$dm_last($dm_a), $dm_last($dm_c)], [
        ['Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 1.', 'Registrace domény konec-test.cz skončila 10. 4. 2027.', 'Registrace domény konec-test.cz je v registru zrušená.'],
        ['Registrace domény blog-test.com končí 9. 4. 2027, zbývá dní: 1.', 'Registrace domény blog-test.com skončila 9. 4. 2027 a registr ji zatím sám prodloužil.', 'Registrace domény blog-test.com je v registru zrušená.']]);

    // Renewed, or extended by the registry and paid later.
    $dm_net[$dm_cz_url] = $dm_says('konec-test.cz', '2028-04-10');
    check('po prodloužení se hlídá nový konec od začátku', [$dm_run($dm_at(-21)), $dm_seen($dm_at(-21))['konec-test.cz'], $dm_row('konec-test.cz')],
        [[], ['ok', '2028-04-10', 345], ['2028-04-10', 1, null, null]]);
    $pdo->exec('DELETE FROM domains');
    $dm_net[$dm_com_url] = $dm_says('blog-test.com', '2028-04-09 06:00', 'auto renew period');
    $dm_ask($dm_at(-1));
    check('u domény, kterou prodloužil jen registr, je konec o rok dřív, než říká', $dm_seen($dm_at(-1))['blog-test.com'], ['renewing', '2027-04-09', -2]);
    check('nové datum od správce znamená, že je zaplaceno', [bk_domain_save($pdo, 'blog-test.com', '2028-04-09', true, $dm_at(-1)), $dm_ask($dm_at(-2)), $dm_seen($dm_at(-2))['blog-test.com'], $dm_registry()[1]],
        [null, ['blog-test.com', 'konec-test.cz'], ['ok', '2028-04-09', 363], ['blog-test.com', 'renewing', '2028-04-09', null]]);
    $dm_net[$dm_com_url] = $dm_says('blog-test.com', '2028-04-09 06:00');
    $dm_ask($dm_at(-3));
    check('a registr to pak potvrdí', $dm_registry()[1], ['blog-test.com', 'ok', '2028-04-09', '2027-04-13 09:00:00']);

    // A registry that is silent, and one that does not know the name.
    $dm_net[$dm_cz_url] = $dm_says('konec-test.cz', $dm_end);
    $dm_ask($dm_at(8));
    unset($dm_net[$dm_cz_url]);
    check('bez odpovědi platí poslední datum a zpráva kvůli ní nečeká', [$dm_run($dm_at(7)), $dm_registry()[0]], [['konec-test.cz'], ['konec-test.cz', 'no_answer', $dm_end, '2027-04-02 09:00:00']]);
    check('nové datum pak nikdo sám nezjistí, a zpráva to neslibuje', $dm_out[0][4], "🌐 Registrace domény konec-test.cz končí 10. 4. 2027, zbývá dní: 7\n{$dm_typed}");
    check('znovu se zeptá až za hodinu', [$dm_ask($dm_at(7) + 3599), $dm_ask($dm_at(7) + 3600), $dm_ask($dm_at(7) + 3660)], [[], ['konec-test.cz'], []]);
    check('mlčící registr konec nepotvrdil', $dm_seen($dm_at(-1))['konec-test.cz'], ['ended', $dm_end, -1]);
    $dm_net[$dm_cz_url] = $dm_reply('', 404);
    foreach ([
        ['ok', true, 404, 'down', 'deleted', 'deleted', 'DNS ji nemá taky'],
        ['no_answer', true, 404, 'down', 'deleted', 'deleted', 'i když registr den předtím mlčel'],
        ['ok', true, 404, 'up', 'not_found', 'deleted', 'web běží, takže až po konci'],
        ['ok', true, 0, 'down', 'not_found', 'deleted', 'DNS mlčí, takže až po konci'],
        ['deleted', true, 0, 'down', 'deleted', 'deleted', 'a zrušená při tom zůstane zrušená'],
        ['ok', true, 200, 'down', 'no_answer', 'ended', 'DNS ji má, takže neodpověděl registr'],
        [null, false, 404, 'down', 'not_found', 'ended', 'překlep v adrese webu'],
    ] as [$dm_before, $dm_was, $dm_code, $dm_status, $dm_after, $dm_over, $dm_what]) {
        $dm_when = $dm_was ? '2027-03-01 09:00:00' : null;
        $pdo->prepare("UPDATE domains SET registry = ?, answered_at = ?, seen_at = ?, asked_at = NULL WHERE name = 'konec-test.cz'")->execute([$dm_before, $dm_when, $dm_when]);
        $pdo->exec("UPDATE monitors SET status = '{$dm_status}' WHERE id = {$dm_b}");
        $dm_net['dns://konec-test.cz'] = $dm_reply('', $dm_code);
        $dm_ask($dm_at(6));
        check("jméno, které registr nezná: {$dm_what}", [$dm_registry()[0][1], $dm_seen($dm_at(6))['konec-test.cz'][0], $dm_seen($dm_at(-1))['konec-test.cz'][0]],
            [$dm_after, $dm_after === 'deleted' ? 'deleted' : 'ending', $dm_over]);
    }
    $dm_log = [];
    foreach (['' => 'ok', 'auto renew period' => 'renewing', 'redemption period' => 'deleted'] as $dm_status => $dm_said) {
        $pdo->exec("DELETE FROM domains WHERE name = 'konec-test.cz'");
        $dm_net[$dm_cz_url] = $dm_says('konec-test.cz', '2028-04-10', $dm_status);
        $dm_ask($dm_at(60));
        $dm_log[$dm_said] = [$dm_registry()[0][1]];
        $dm_net[$dm_cz_url] = $dm_net['dns://konec-test.cz'] = $dm_reply('', 404);
        $dm_ask($dm_at(59));
        $dm_log[$dm_said][] = $dm_registry()[0][1];
    }
    check('kterou měl registr ještě včera a dnes ji nemá nikdo, je zrušená', $dm_log, ['ok' => ['ok', 'deleted'], 'renewing' => ['renewing', 'deleted'], 'deleted' => ['deleted', 'deleted']]);
    unset($dm_net['dns://konec-test.cz']);

    // One that is being deleted long before its day or without it, and one the registry has extended: silence changes neither.
    $pdo->exec('DELETE FROM domains');
    $dm_log = [];
    foreach ([-2 => true, -3 => false, -4 => true] as $dm_days => $dm_talks) {
        $dm_net[$dm_com_url] = $dm_talks ? $dm_reply(['ldhName' => 'blog-test.com', 'status' => ['redemption period']]) : $dm_reply('', 0, 28);
        $dm_net[$dm_cz_url] = $dm_talks ? $dm_says('konec-test.cz', '2028-04-10', 'auto renew period') : $dm_reply('', 0, 28);
        $dm_log[] = [$dm_run($dm_at($dm_days)), array_column($dm_seen($dm_at($dm_days)), 0)];
    }
    check('mlčící registr nevrátí doménu, kterou ruší, a zpráva o ní nepřijde podruhé', $dm_log,
        [[['blog-test.com', 'konec-test.cz'], ['deleted', 'renewing']], [[], ['deleted', 'renewing']], [[], ['deleted', 'renewing']]]);

    // A registry that has the domain and does not say the day. DNS then says when it is gone.
    $dm_net[$dm_cz_url] = $dm_says('konec-test.cz', '2028-04-10');
    $dm_log = [];
    foreach ([-5 => ['redemption period', 404], -6 => ['active', 0], -7 => ['active', 200], -8 => ['active', 404], -9 => [null, 404], -10 => ['active', 200]] as $dm_days => [$dm_status, $dm_code]) {
        $dm_net[$dm_com_url] = $dm_status === null ? $dm_reply('', 0, 28) : $dm_reply(['ldhName' => 'blog-test.com', 'status' => [$dm_status]]);
        $dm_net['dns://blog-test.com'] = $dm_reply('', $dm_code);
        $dm_log[$dm_days] = [$dm_run($dm_at($dm_days)), $dm_registry()[1][1], $dm_seen($dm_at($dm_days))['blog-test.com'][0]];
    }
    check('registr, který den neříká: jestli tam doména je, řekne DNS', $dm_log, [-5 => [[], 'deleted', 'deleted'], -6 => [[], 'deleted', 'deleted'], -7 => [[], 'no_date', 'unknown'],
        -8 => [['blog-test.com'], 'gone', 'gone'], -9 => [[], 'gone', 'gone'], -10 => [[], 'no_date', 'unknown']]);
    $pdo->exec("DELETE FROM domains WHERE name = 'blog-test.com'");
    $dm_net['dns://blog-test.com'] = $dm_reply('', 404);
    check('zaregistrovaná, která v DNS ještě nebyla, nezmizela', [$dm_run($dm_at(-11)), $dm_run($dm_at(-12)), $dm_registry()[1][1]], [[], [], 'no_date']);

    // What an administrator may change next to it.
    $dm_net[$dm_cz_url] = $dm_says('konec-test.cz', $dm_end);
    $dm_ask($dm_at(5));
    $dm_answered = ['konec-test.cz', 'ok', $dm_end, '2027-04-05 09:00:00'];
    check('přepínač datum z registru nemění, ani když přijde s ním', [bk_domain_save($pdo, 'konec-test.cz', null, true, $dm_at(5)), $dm_registry()[0], bk_domain_save($pdo, 'konec-test.cz', $dm_end, true, $dm_at(5)), $dm_registry()[0]],
        [null, $dm_answered, null, $dm_answered]);
    check('zadané platí do další odpovědi', [bk_domain_save($pdo, 'konec-test.cz', '2027-06-01', true, $dm_at(5)), $dm_registry()[0], $dm_ask($dm_at(4)) !== [], $dm_registry()[0]],
        [null, ['konec-test.cz', 'ok', '2027-06-01', null], true, ['konec-test.cz', 'ok', $dm_end, '2027-04-06 09:00:00']]);
    foreach (['deleted' => 'rušená', 'gone' => 'zmizelá'] as $dm_said => $dm_word) {
        $pdo->exec("UPDATE domains SET registry = '{$dm_said}', ends_on = NULL WHERE name = 'blog-test.com'");
        check("{$dm_word} doména je první, i když se její konec neví", $dm_seen($dm_at(4)), ['blog-test.com' => [$dm_said, null, null], 'konec-test.cz' => ['ending', $dm_end, 4]]);
    }
    check('zapomenout ho jde taky', [bk_domain_save($pdo, 'konec-test.cz', '', true, $dm_at(4)), $dm_registry()[0]], [null, ['konec-test.cz', 'ok', null, null]]);
    bk_domain_save($pdo, 'konec-test.cz', null, false, $dm_at(3));
    check('na nehlídanou se registru nikdo neptá', $dm_ask($dm_at(3)), ['blog-test.com']);
    $GLOBALS['system_settings']['domain_alert_days'] = '0';
    check('a když je hlídání vypnuté v nastavení, na žádnou', $dm_ask($dm_at(2)), []);
    $GLOBALS['system_settings'] = $dm_settings;

    // Where the registries are.
    bk_setting_set($pdo, 'domain_registries', null);
    foreach ([
        ['cz', 0, null, [false, 1], 'dokud se seznam nepřečte, neví se'],
        ['cz', 0, $dm_reply('<html>'), [false, 1], 'cizí stránka není seznam'],
        ['cz', 0, $dm_reply(['services' => []]), [false, 1], 'ani prázdný seznam'],
        ['cz', 0, $dm_list, ['https://rdap.test/cz/', 1], 'ze seznamu'],
        ['cz', 29, null, ['https://rdap.test/cz/', 0], 'měsíc se nečte znovu'],
        ['com', 29, $dm_list, ['https://rdap.test/com/v1', 1], 'kvůli nové koncovce ano, a adresa bez šifrování se přeskočí'],
        ['cz', 58, null, ['https://rdap.test/cz/', 0], 'tím se obnovily i ostatní'],
        ['cz', 59, null, ['https://rdap.test/cz/', 1], 'když se po měsíci nepřečte, platí starý'],
        ['org', 59, $dm_list, [null, 1], 'registr jen bez šifrování je žádný'],
        ['eu', 59, $dm_list, [null, 1], 'koncovka, která v seznamu není'],
        ['eu', 60, null, [null, 0], 'a že není, se ví dál'],
        ['sk', 60, null, [false, 1], 'dokud se nepřečte, nejde se ani jinam'],
        ['sk', 60, $dm_list, ['whois://whois.sk-nic.sk', 1], 'kdo v seznamu není, může odpovídat přes WHOIS'],
        ['sk', 90, $dm_reply(['services' => [[['sk'], ['https://rdap.test/sk/']]]]), ['https://rdap.test/sk/', 1], 'a jakmile v něm je, platí seznam'],
    ] as [$dm_ending, $dm_days, $dm_body, $dm_expected, $dm_what]) {
        $dm_read = 0;
        $dm_where = bk_domain_registry($pdo, $dm_ending, $dm_at(0) + $dm_days * 86400, function () use ($dm_body, $dm_reply, &$dm_read): array {
            $dm_read++;
            return $dm_body ?? $dm_reply('', 0, 28);
        });
        check("registr koncovky {$dm_ending} po {$dm_days} dnech: {$dm_what}", [$dm_where, $dm_read], $dm_expected);
    }

    // --- A registry over WHOIS, and those that do not publish the day ---
    $pdo->exec('DELETE FROM domains');
    bk_setting_set($pdo, 'domain_registries', null);
    foreach ([['Slovenský web (test)', 'https://www.konec-test.sk/'], ['Evropský web (test)', 'https://konec-test.eu/'], ['Německý web (test)', 'https://konec-test.de/']] as [$dm_title, $dm_target]) {
        $dm_more[] = bk_monitor_create($pdo, ['name' => $dm_title, 'type' => 'web', 'target' => $dm_target])['id'];
    }
    $dm_known = fn (string $name, int $now): array => [bk_domains($pdo, $now)[$name]['state'], ...$pdo->query("SELECT registry, ends_on, answered_at FROM domains WHERE name = '{$name}'")->fetch(PDO::FETCH_NUM)];
    $dm_net = $dm_none + ['whois://whois.sk-nic.sk/konec-test.sk' => bk_domain_whois_read("Domain: konec-test.sk\nValid Until: {$dm_end}\n"),
        'dns://konec-test.eu' => $dm_reply(''), 'dns://konec-test.de' => $dm_reply('')];
    $dm_dns = function () use (&$dm_urls): array {
        return array_count_values(array_values(preg_grep('~^dns://konec-test\.(sk|eu|de)$~', $dm_urls)));
    };
    $dm_urls = [];
    $dm_ask($dm_at(40));
    check('slovenský registr řekl den přes WHOIS, evropský a německý ho neříkají', [$dm_known('konec-test.sk', $dm_at(40)), $dm_known('konec-test.eu', $dm_at(40)), $dm_known('konec-test.de', $dm_at(40))],
        [['ok', 'ok', $dm_end, '2027-03-01 09:00:00'], ['unknown', 'no_service', null, null], ['unknown', 'no_service', null, null]]);
    check('kde ho registr neřekne, zeptá se aspoň DNS, jestli tam doména je', $dm_dns(), ['dns://konec-test.de' => 1, 'dns://konec-test.eu' => 1]);
    $pdo->exec("DELETE FROM domains WHERE name = 'konec-test.sk'");
    unset($dm_net['whois://whois.sk-nic.sk/konec-test.sk']);
    foreach (['konec-test.eu', 'konec-test.de'] as $dm_name) {
        bk_domain_save($pdo, $dm_name, $dm_end, true, $dm_at(40));
    }
    $dm_urls = [];
    $dm_log = [];
    for ($dm_days = 35; $dm_days >= -5; $dm_days--) {
        if (($dm_told = $dm_run($dm_at($dm_days))) !== []) {
            $dm_log[] = [$dm_days, ...$dm_told];
        }
    }
    check('zadané datum .eu se po výročí posune o rok bez další zprávy, německé ne', $dm_log, [[30, 'konec-test.de', 'konec-test.eu'], [14, 'konec-test.de', 'konec-test.eu'],
        [7, 'konec-test.de', 'konec-test.eu'], [1, 'konec-test.de', 'konec-test.eu'], [-1, 'konec-test.de']]);
    check('posunuté je pořád datum od správce', [$dm_known('konec-test.eu', $dm_at(-5)), $dm_known('konec-test.de', $dm_at(-5))],
        [['ok', 'no_service', '2028-04-10', null], ['ended', 'no_service', $dm_end, null]]);
    check('na DNS se ptá každý den jednou', $dm_dns(), ['dns://konec-test.de' => 41, 'dns://konec-test.eu' => 41]);
    $pdo->exec("DELETE FROM domains WHERE name = 'konec-test.de'");
    $dm_forget();

    /** What DNS and the website say on one day about a domain that was there until then, and what comes of it: [told, state, registry, the day]. */
    $dm_from = function (int $days, int $dns, string $site) use ($pdo, $dm_at, $dm_end, $dm_reply, $dm_more, $dm_run, $dm_known, &$dm_net): array {
        $pdo->exec("DELETE FROM domains WHERE name = 'konec-test.eu'");
        bk_domain_save($pdo, 'konec-test.eu', $dm_end, true, $dm_at(40));
        $pdo->exec("UPDATE domains SET told = 1, registry = 'no_service', seen_at = '2027-03-01 09:00:00' WHERE name = 'konec-test.eu'");
        $dm_net['dns://konec-test.eu'] = $dm_reply('', $dns);
        $pdo->exec("UPDATE monitors SET status = '{$site}' WHERE id = {$dm_more[1]}");
        return [$dm_run($dm_at($days)), ...array_slice($dm_known('konec-test.eu', $dm_at($days)), 0, 3)];
    };
    foreach ([
        [300, 404, 'down', [['konec-test.eu'], 'gone', 'gone', $dm_end], 'zmizet může kdykoli'],
        [3, 404, 'down', [['konec-test.eu'], 'gone', 'gone', $dm_end], 'i před koncem'],
        [3, 404, 'maintenance', [['konec-test.eu'], 'gone', 'gone', $dm_end], 'údržba není běžící web'],
        [3, 404, 'up', [[], 'ending', 'no_service', $dm_end], 'web běží, doména tedy je'],
        [3, 404, 'warning', [[], 'ending', 'no_service', $dm_end], 'běží i ten s varováním'],
        [3, 0, 'down', [[], 'ending', 'no_service', $dm_end], 'mlčící DNS nic neříká'],
        [3, 200, 'down', [[], 'ending', 'no_service', $dm_end], 'nejde jen web'],
        [0, 200, 'up', [[], 'ending', 'no_service', $dm_end], 'v den konce se datum ještě neposouvá'],
        [-1, 200, 'down', [[], 'ok', 'no_service', '2028-04-10'], 'po konci ano, i když web nejde'],
        [-1, 404, 'down', [['konec-test.eu'], 'gone', 'gone', $dm_end], 'po konci zmizela'],
        [-1, 404, 'up', [['konec-test.eu'], 'ended', 'no_service', $dm_end], 'po konci v DNS není, ale web běží'],
        [-1, 0, 'down', [[], 'ended', 'no_answer', $dm_end], 'po konci DNS mlčí, den se ještě ptá'],
        [-2, 0, 'down', [['konec-test.eu'], 'ended', 'no_answer', $dm_end], 'mlčí i druhý den'],
    ] as [$dm_days, $dm_code, $dm_status, $dm_expected, $dm_what]) {
        check("doména .eu {$dm_days} dní před koncem, DNS {$dm_code}, web {$dm_status}: {$dm_what}", $dm_from($dm_days, $dm_code, $dm_status), $dm_expected);
    }
    // One answer that got lost was a message that the registration should have ended.
    $dm_first = $dm_from(-1, 0, 'up');
    $dm_net['dns://konec-test.eu'] = $dm_reply('');
    $dm_urls = [];
    check('ztracenou odpověď DNS napraví další otázka za hodinu, bez jediné zprávy', [$dm_first, $dm_run($dm_at(-1, '09:59:00')), $dm_dns(), $dm_run($dm_at(-1, '10:00:00')), $dm_dns(), $dm_known('konec-test.eu', $dm_at(-1))],
        [[[], 'ended', 'no_answer', $dm_end], [], [], [], ['dns://konec-test.eu' => 1], ['ok', 'no_service', '2028-04-10', null]]);
    bk_domain_store($pdo, 'konec-test.eu', '2025-04-10', null);
    check('kterou nikdo roky nehlídal, se posune rovnou na nejbližší konec', [$dm_run($dm_at(-3)), $dm_known('konec-test.eu', $dm_at(-3))], [[], ['ok', 'no_service', '2028-04-10', null]]);

    /** The same day after day: [state, the day, the subject of a message]. */
    $dm_story = function (string $name, array $days) use ($pdo, $dm_at, $dm_reply, $dm_more, $dm_run, $dm_known, &$dm_net, &$dm_out): array {
        $dm_told = [];
        foreach ($days as $day => [$dns, $site]) {
            $dm_net["dns://{$name}"] = $dm_reply('', $dns);
            $pdo->exec("UPDATE monitors SET status = '{$site}' WHERE id = " . $dm_more[$name === 'konec-test.eu' ? 1 : 2]);
            $dm_run($dm_at($day));
            [$state, , $ends_on] = $dm_known($name, $dm_at($day));
            $dm_told[$day] = [$state, $ends_on, $dm_out[0][2] ?? null];
        }
        return $dm_told;
    };
    $pdo->exec("DELETE FROM domains WHERE name IN ('konec-test.eu', 'konec-test.de')");
    bk_domain_save($pdo, 'konec-test.eu', $dm_end, true, $dm_at(40));
    check('registr ji zruší až po posunu data: řekne se to, a jednou, i když DNS mezitím mlčí', $dm_story('konec-test.eu',
        [1 => [200, 'up'], -1 => [200, 'down'], -2 => [404, 'down'], -3 => [0, 'down'], -4 => [404, 'down'], -5 => [200, 'up'], -6 => [404, 'down']]), [
            1 => ['ending', $dm_end, '🌐 Registrace domény konec-test.eu končí 10. 4. 2027, zbývá dní: 1'], -1 => ['ok', '2028-04-10', null],
            -2 => ['gone', '2028-04-10', '🌐 Registrace domény konec-test.eu je zrušená nebo pozastavená'], -3 => ['gone', '2028-04-10', null], -4 => ['gone', '2028-04-10', null],
            -5 => ['ok', '2028-04-10', null], -6 => ['gone', '2028-04-10', '🌐 Registrace domény konec-test.eu je zrušená nebo pozastavená']]);
    check('a co s tím', $dm_out[0][4], "🌐 Registrace domény konec-test.eu je zrušená nebo pozastavená\nDoména zmizela z DNS. Zavolejte hned firmě, přes kterou byla koupená. Zrušenou jde obnovit jen krátce.");
    check('po nové registraci stačí zadat nové datum', [bk_domain_save($pdo, 'konec-test.eu', '2028-04-16', true, $dm_at(-6)), $dm_run($dm_at(-6, '20:00:00')), $dm_known('konec-test.eu', $dm_at(-6)), $dm_story('konec-test.eu', [-7 => [404, 'down']])],
        [null, [], ['ok', 'no_service', '2028-04-16', null], [-7 => ['gone', '2028-04-16', '🌐 Registrace domény konec-test.eu je zrušená nebo pozastavená']]]);
    $pdo->exec("DELETE FROM domains WHERE name = 'konec-test.de'");
    check('zmizelá se pozná i bez data, ale ne taková, která v DNS nikdy nebyla', $dm_story('konec-test.de',
        [41 => [0, 'down'], 40 => [404, 'down'], 39 => [404, 'down'], 38 => [200, 'up'], 37 => [404, 'down']]), [41 => ['unknown', null, null], 40 => ['unknown', null, null],
            39 => ['unknown', null, null], 38 => ['unknown', null, null], 37 => ['gone', null, '🌐 Registrace domény konec-test.de je zrušená nebo pozastavená']]);
    // Back before its end, and gone once more.
    $pdo->exec("DELETE FROM domains WHERE name = 'konec-test.de'");
    bk_domain_save($pdo, 'konec-test.de', $dm_end, true, $dm_at(40));
    $dm_ends = fn (int $days): array => ['ending', $dm_end, "🌐 Registrace domény konec-test.de končí 10. 4. 2027, zbývá dní: {$days}"];
    $dm_lost = ['gone', $dm_end, '🌐 Registrace domény konec-test.de je zrušená nebo pozastavená'];
    check('která se vrátí před koncem, se hlídá dál, a když zmizí znovu, řekne se to znovu', $dm_story('konec-test.de', [25 => [200, 'up'], 20 => [404, 'down'], 18 => [200, 'up'], 16 => [200, 'up'],
        14 => [200, 'up'], 10 => [404, 'down'], 9 => [200, 'up'], 1 => [200, 'up'], -1 => [404, 'down'], -2 => [200, 'up'], -3 => [200, 'up']]), [
            25 => $dm_ends(25), 20 => $dm_lost, 18 => $dm_ends(18), 16 => ['ending', $dm_end, null], 14 => $dm_ends(14), 10 => $dm_lost, 9 => $dm_ends(9), 1 => $dm_ends(1), -1 => $dm_lost,
            -2 => ['ended', $dm_end, '🌐 Registrace domény konec-test.de měla skončit 10. 4. 2027'], -3 => ['ended', $dm_end, null]]);
    $pdo->exec("DELETE FROM domains WHERE name IN ('konec-test.eu', 'konec-test.de')");
    bk_setting_set($pdo, 'domain_registries', null);
    unset($dm_net[BK_DOMAIN_REGISTRIES]);
    $dm_ask($dm_at(36));
    $dm_net += $dm_none;
    check('ani když se napřed nepřečetl seznam registrů', [$dm_known('konec-test.de', $dm_at(36))[1], $dm_story('konec-test.de', [35 => [404, 'down']]), $dm_known('konec-test.de', $dm_at(35))[1]],
        ['no_answer', [35 => ['unknown', null, null]], 'no_service']);
    bk_domain_save($pdo, 'konec-test.eu', $dm_end, true, $dm_at(40));
    $dm_net['dns://konec-test.eu'] = $dm_reply('');
    $dm_run($dm_at(14));
    check('zpráva o .eu řekne, že se datum posune samo', $dm_out[0][4] ?? null, "🌐 Registrace domény konec-test.eu končí 10. 4. 2027, zbývá dní: 14\n{$dm_renew}Když doména v registru zůstane, datum se po tom dni samo posune o rok.");
    check('které koncovky to jsou, je v odpovědi API', array_intersect_key(array_column((array)(api_get_auth($base, 'action=domains', $cookie_jar)[1]['domains'] ?? []), 'yearly', 'name'),
        ['konec-test.eu' => 1, 'konec-test.sk' => 1, 'konec-test.cz' => 1]), ['konec-test.eu' => true, 'konec-test.cz' => false, 'konec-test.sk' => false]);
    foreach ($dm_more as $dm_monitor) {
        api_post($base, 'action=delete_monitor', ['id' => $dm_monitor], $cookie_jar);
    }
    $dm_more = [];
    $dm_forget();

    // The words.
    $dm_kinds = array_map(fn (string $state): array => ['name' => "{$state}.cz", 'state' => $state, 'endsOn' => '2027-04-10', 'days' => 7, 'registry' => 'ok', 'yearly' => false], ['ending', 'ended', 'expired', 'renewing', 'deleted']);
    check('různé rady v jedné zprávě: u každé to, čeho se týká', explode("\n", bk_with_email_lang('cs', fn (): string => bk_domain_message($dm_kinds)[2])), [
        '🌐 Pozor na registraci domén: ending.cz, ended.cz, expired.cz, renewing.cz, deleted.cz',
        'Registrace domény ending.cz končí 10. 4. 2027, zbývá dní: 7.', 'Registrace domény ended.cz měla skončit 10. 4. 2027.', $dm_renew . 'Nové datum si pak monitoring zjistí sám.',
        'Registrace domény expired.cz skončila 10. 4. 2027.', 'Prodlužte ji hned u firmy, přes kterou je doména koupená, jinak o ni přijdete.',
        'Registrace domény renewing.cz skončila 10. 4. 2027 a registr ji zatím sám prodloužil.',
        'Ověřte u firmy, přes kterou je doména koupená, že je prodloužení zaplacené. Firma ho ještě může zrušit. Potom zadejte na stránce Weby nové datum.',
        'Registrace domény deleted.cz je v registru zrušená.', 'Zavolejte hned firmě, přes kterou byla doména koupená. Obnovit ji jde jen krátce.']);
    $dm_kinds[] = ['name' => 'gone.cz', 'state' => 'gone'] + $dm_kinds[0];
    check('anglicky', array_map(fn (array $domain): string => bk_with_email_lang('en', fn (): string => bk_domain_message([$domain])[0]), $dm_kinds), [
        '🌐 The registration of ending.cz ends on 10. 4. 2027, days left: 7', '🌐 The registration of ended.cz was to end on 10. 4. 2027', '🌐 The registration of expired.cz ended on 10. 4. 2027',
        '🌐 The registration of renewing.cz ended on 10. 4. 2027 and the registry has extended it on its own for now', '🌐 The registration of deleted.cz has been cancelled by the registry',
        '🌐 The registration of gone.cz has been cancelled or suspended']);
    check('závažnost zjištění, a o neznámém až po otázce', array_map(fn (array $r): array => array_column($r, 'severity'), bk_domain_reasons(array_column([...$dm_kinds,
        ['state' => 'unknown', 'registry' => 'no_service', 'name' => 'unknown.cz'] + $dm_kinds[0], ['state' => 'unknown', 'registry' => null, 'name' => 'new.cz'] + $dm_kinds[0],
        ['state' => 'ok', 'name' => 'ok.cz'] + $dm_kinds[0], ['state' => 'off', 'name' => 'off.cz'] + $dm_kinds[0]], null, 'name'))),
        ['ending.cz' => ['warning'], 'ended.cz' => ['warning'], 'expired.cz' => ['critical'], 'renewing.cz' => ['info'], 'deleted.cz' => ['critical'], 'gone.cz' => ['critical'], 'unknown.cz' => ['info']]);
    $dm_forget();

    // --- Through the API, today ---
    $dm_day = fn (string $when): string => date('Y-m-d', (int)strtotime($when));
    $pdo->exec('DELETE FROM domains');
    $dm_net = $dm_none;
    bk_setting_set($pdo, 'domain_registries', null);
    /** The test's domains out of an answer: name => [monitors, state, day, days left, watched]. */
    $dm_listed = function (?array $body): array {
        $mine = array_filter((array)($body['domains'] ?? []), fn (array $d): bool => in_array($d['name'], ['konec-test.cz', 'blog-test.com', 'jen-port-test.cz'], true));
        return array_column(array_map(fn (array $d): array => [$d['name'], [$d['monitorIds'], $d['state'], $d['endsOn'], $d['daysLeft'], $d['watched']]], $mine), 1, 0);
    };
    $dm_get = fn (string $jar): array => api_get_auth($base, 'action=domains', $jar);
    $dm_save = fn (array $body, string $jar): array => api_post($base, 'action=domain_save', $body, $jar);
    [$dm_code, $dm_body] = $dm_get($cookie_jar);
    check('správce vidí obě domény a lhůtu', [$dm_code, $dm_body['alertDays'] ?? null, $dm_listed($dm_body)], [200, 30,
        ['blog-test.com' => [[$dm_c], 'unknown', null, null, true], 'konec-test.cz' => [[$dm_a, $dm_b], 'unknown', null, null, true]]]);
    check('bez účtu nikdo nic', [api_get($base, 'action=domains')[0], api_get($base, 'action=domain_save')[0]], [401, 405]);
    [$dm_code, $dm_body] = $dm_save(['name' => 'konec-test.cz', 'endsOn' => $dm_day('+9 day'), 'watched' => true], $cookie_jar);
    check('uložené datum se vrátí rovnou v odpovědi', [$dm_code, $dm_listed($dm_body)['konec-test.cz'] ?? null], [200, [[$dm_a, $dm_b], 'ending', $dm_day('+9 day'), 9, true]]);
    check('a je v auditu', $pdo->query("SELECT description FROM audit_log WHERE action = 'domain_saved' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'konec-test.cz: ' . $dm_day('+9 day'));
    foreach ([['jina-test.cz', $dm_day('+9 day'), 404], ['', '', 404], ['konec-test.cz', '2027-02-30', 400], ['konec-test.cz', 'zítra', 400], ['konec-test.cz', '1. 3. 2027', 400],
        ['konec-test.cz', $dm_day('-1 day'), 400], ['konec-test.cz', $dm_day('+12 year'), 400]] as [$dm_name, $dm_ends, $dm_expected]) {
        [$dm_code, $dm_body] = $dm_save(['name' => $dm_name, 'endsOn' => $dm_ends, 'watched' => '1'], $cookie_jar);
        check("odmítne se {$dm_name} {$dm_ends}", [$dm_code, !empty($dm_body['error']), $dm_row('konec-test.cz')], [$dm_expected, true, [$dm_day('+9 day'), 1, null, null]]);
    }
    check('datum v krajních mezích ne', [$dm_save(['name' => 'konec-test.cz', 'endsOn' => $dm_day('today'), 'watched' => '1'], $cookie_jar)[0],
        $dm_save(['name' => 'konec-test.cz', 'endsOn' => $dm_day('+11 year'), 'watched' => '1'], $cookie_jar)[0]], [200, 200]);
    $pdo->exec("UPDATE domains SET ends_on = '{$dm_day('-3 day')}' WHERE name = 'konec-test.cz'");
    check('u domény po konci jde hlídání vypnout i zapnout, i když je její datum minulé', [
        $dm_listed($dm_save(['name' => 'konec-test.cz', 'endsOn' => $dm_day('-3 day'), 'watched' => '0'], $cookie_jar)[1])['konec-test.cz'] ?? null,
        $dm_listed($dm_save(['name' => 'konec-test.cz', 'endsOn' => $dm_day('-3 day'), 'watched' => '1'], $cookie_jar)[1])['konec-test.cz'] ?? null],
        [[[$dm_a, $dm_b], 'off', $dm_day('-3 day'), -3, false], [[$dm_a, $dm_b], 'ended', $dm_day('-3 day'), -3, true]]);
    check('přepínač jde uložit i bez data, a to zůstane', [$dm_listed($dm_save(['name' => 'konec-test.cz', 'watched' => '0'], $cookie_jar)[1])['konec-test.cz'] ?? null,
        $pdo->query("SELECT description FROM audit_log WHERE action = 'domain_saved' ORDER BY id DESC LIMIT 1")->fetchColumn()], [[[$dm_a, $dm_b], 'off', $dm_day('-3 day'), -3, false], 'konec-test.cz (nehlídá se)']);
    $dm_save(['name' => 'konec-test.cz', 'watched' => '1'], $cookie_jar);

    // --- An account that sees one of the websites ---
    api_post($base, 'action=save_user', ['username' => 'domeny_test', 'email' => 'domeny@example.com', 'role' => 'user', 'password' => 'DomenyHeslo123!', 'monitorIds' => [$dm_b, $dm_c]], $cookie_jar);
    $dm_user = (int)$pdo->query("SELECT id FROM users WHERE username = 'domeny_test'")->fetchColumn();
    [$dm_code, $dm_login] = api_post($base, 'action=login', ['username' => 'domeny_test', 'password' => 'DomenyHeslo123!'], $dm_jar, '');
    check('druhý účet se přihlásí', $dm_code, 200);
    $dm_body = $dm_get($dm_jar)[1];
    check('vidí jen domény svých webů', array_column($dm_body['domains'] ?? [], 'name'), ['konec-test.cz', 'blog-test.com']);
    check('první tu, která končí dřív, a z cizích webů ani číslo', $dm_listed($dm_body),
        ['konec-test.cz' => [[$dm_b], 'ended', $dm_day('-3 day'), -3, true], 'blog-test.com' => [[$dm_c], 'unknown', null, null, true]]);
    [$dm_code, $dm_body] = api_post($base, 'action=domain_save', ['name' => 'konec-test.cz', 'endsOn' => $dm_day('+1 year'), 'watched' => '1'], $dm_jar, (string)($dm_login['csrfToken'] ?? ''));
    check('měnit je nesmí', [$dm_code, $dm_body['error'] ?? null, $dm_row('konec-test.cz')[0]], [403, 'Přístup odepřen — vyžadována role administrátora.', $dm_day('-3 day')]);

    // --- The findings ---
    /** What the findings say about the test's domains: [monitor, kind, severity, source, title, detail]. */
    $dm_found = fn (string $jar, string $more = ''): array => array_values(array_map(
        fn (array $f): array => [$f['monitorId'], $f['kind'], $f['severity'], $f['source'], $f['title'], $f['detail']],
        array_filter((array)(api_get_auth($base, "action=findings&limit=500{$more}", $jar)[1]['findings'] ?? []),
            fn (array $f): bool => str_starts_with((string)$f['kind'], 'domain_') && in_array($f['monitorId'], [$dm_a, $dm_b, $dm_c], true))));
    $dm_over = ['domain_ended', 'warning', 'domain', 'Registrace domény konec-test.cz měla skončit ' . date('j. n. Y', (int)strtotime('-3 day')), $dm_typed];
    check('správce: doména po konci jednou, u prvního jejího webu', $dm_found($cookie_jar, '&lang=cs'), [[$dm_a, ...$dm_over]]);
    $dm_heard = fn (): array => array_intersect_key(array_column((array)($dm_get($cookie_jar)[1]['domains'] ?? []), 'registry', 'name'), ['konec-test.cz' => 1, 'blog-test.com' => 1]);
    check('co řekl registr, je v odpovědi, napřed nic', [$dm_heard(), $dm_ask(time()), $dm_heard()],
        [['konec-test.cz' => null, 'blog-test.com' => null], ['konec-test.cz', 'blog-test.com'], ['konec-test.cz' => 'no_service', 'blog-test.com' => 'no_service']]);
    check('a že u druhé datum chybí, jakmile ho registr neřekl', $dm_found($cookie_jar, '&lang=cs'), [[$dm_a, ...$dm_over],
        [$dm_c, 'domain_unknown', 'info', 'domain', 'Není známo, kdy končí registrace domény blog-test.com', 'Registr datum neřekl. Zadejte ho na stránce Weby a monitoring na konec upozorní předem.']]);
    check('druhý účet: totéž u webu, který vidí, a chybějící datum ne, zadat ho nemůže', $dm_found($dm_jar, '&lang=cs'), [[$dm_b, ...$dm_over]]);
    $dm_after = [];
    foreach (['ok', 'renewing', 'deleted', 'gone'] as $dm_said) {
        $pdo->prepare("UPDATE domains SET registry = ?, answered_at = NOW() WHERE name = 'konec-test.cz'")->execute([$dm_said]);
        $dm_after[$dm_said] = array_map(fn (array $found): array => array_slice($found, 1, 4), $dm_found($dm_jar, '&lang=cs'));
    }
    $dm_past = 'Registrace domény konec-test.cz skončila ' . date('j. n. Y', (int)strtotime('-3 day'));
    check('když registr konec potvrdí, sám prodlouží, doménu zruší nebo když zmizí', $dm_after, [
        'ok' => [['domain_expired', 'critical', 'domain', $dm_past]], 'renewing' => [['domain_renewing', 'info', 'domain', "{$dm_past} a registr ji zatím sám prodloužil"]],
        'deleted' => [['domain_deleted', 'critical', 'domain', 'Registrace domény konec-test.cz je v registru zrušená']],
        'gone' => [['domain_gone', 'critical', 'domain', 'Registrace domény konec-test.cz je zrušená nebo pozastavená']]]);
    $pdo->exec("UPDATE domains SET registry = 'no_service', answered_at = NULL WHERE name = 'konec-test.cz'");
    $dm_save(['name' => 'konec-test.cz', 'endsOn' => $dm_day('+30 day'), 'watched' => '1'], $cookie_jar);
    $dm_save(['name' => 'blog-test.com', 'endsOn' => $dm_day('+31 day'), 'watched' => '1'], $cookie_jar);
    check('anglicky, a až od nastavené lhůty', $dm_found($cookie_jar, '&lang=en'), [[$dm_a, 'domain_ending', 'warning', 'domain',
        'The registration of konec-test.cz ends on ' . date('j. n. Y', (int)strtotime('+30 day')) . ', days left: 30',
        'A registration is renewed at the company the domain was bought from. If that is done, type the new day in on the Websites page.']]);

    // --- The public page: that a domain is about to be free is nobody else's business ---
    $pdo->exec("UPDATE monitors SET is_public = 1 WHERE id = {$dm_a}");
    $pdo->prepare("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description) VALUES (?, 'x', 'web', 'domain_warning', ?)")
        ->execute([$dm_a, 'Registrace domény konec-test.cz brzy končí']);
    check('v aplikaci je to v historii webu', str_contains(api_get_auth($base, "action=monitor_insights&monitor_id={$dm_a}", $cookie_jar)[2], 'domain_warning'), true);
    check('návštěvník web vidí, ale o konci jeho domény se nedozví', [
        in_array($dm_a, array_column((array)(api_get($base, 'action=monitors')[1]['monitors'] ?? []), 'id'), true),
        array_values(array_filter(['monitors', "events&monitor_id={$dm_a}", "monitor_insights&monitor_id={$dm_a}", 'incidents', 'public_status', 'findings', 'websites_overview', 'health'],
            fn (string $action): bool => preg_match('/domain_|Registrace dom|endsOn/i', api_get($base, "action={$action}")[2]) === 1))], [true, []]);

    // --- The backup and the report ---
    check('záloha nastavení data nese', array_column((array)(api_get_auth($base, 'action=export_config', $cookie_jar)[1]['domains'] ?? []), null, 'name'), [
        'blog-test.com' => ['name' => 'blog-test.com', 'ends_on' => $dm_day('+31 day'), 'watched' => 1], 'konec-test.cz' => ['name' => 'konec-test.cz', 'ends_on' => $dm_day('+30 day'), 'watched' => 1]]);
    $pdo->exec("UPDATE domains SET answered_at = NOW()");
    $dm_backup = fn (): array => (array)(api_get_auth($base, 'action=export_config', $cookie_jar)[1]['domains'] ?? []);
    check('data od registrů ne, ty se zjistí znovu, a že se na doménu nemá upozorňovat, ano', [$dm_backup(), $pdo->exec("UPDATE domains SET watched = 0 WHERE name = 'blog-test.com'"), $dm_backup()],
        [[], 1, [['name' => 'blog-test.com', 'ends_on' => null, 'watched' => 0]]]);
    $pdo->exec("UPDATE domains SET answered_at = NULL, watched = 1");
    $dm_digest = build_digest_data($pdo, 'weekly');
    $dm_report = fn (string $lang, array $digest): string => (string)preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', bk_with_email_lang($lang, fn () => render_digest_html($digest)))));
    check('přehled má jen tu, která končí', array_column($dm_digest['domains'], 'name'), ['konec-test.cz']);
    check('a píše o ní česky i anglicky', [str_contains($dm_report('cs', $dm_digest), 'Domény konec-test.cz končí ' . date('j. n. Y', (int)strtotime('+30 day')) . ', zbývá dní: 30'),
        str_contains($dm_report('en', $dm_digest), 'Domains konec-test.cz ends on ' . date('j. n. Y', (int)strtotime('+30 day')) . ', days left: 30')], [true, true]);
    $dm_save(['name' => 'konec-test.cz', 'endsOn' => '', 'watched' => '1'], $cookie_jar);
    $dm_digest = build_digest_data($pdo, 'weekly');
    check('bez končící domény ta část není', [$dm_digest['domains'], str_contains($dm_report('cs', $dm_digest), ' Domény '), $dm_row('konec-test.cz')], [[], false, [null, 1, null, null]]);
} finally {
    $GLOBALS['system_settings'] = $dm_settings;
    foreach ([$dm_a, $dm_b, $dm_c, $dm_port['id'], $dm_alien['id'], ...$dm_more] as $dm_monitor) {
        api_post($base, 'action=delete_monitor', ['id' => $dm_monitor], $cookie_jar);
    }
    if ($dm_user > 0) {
        api_post($base, 'action=delete_user', ['id' => $dm_user], $cookie_jar);
    }
    @unlink($dm_jar);
    $pdo->exec('DELETE FROM domains');
    $pdo->exec("DELETE FROM settings WHERE key_name = 'domain_registries'");
}

// =======================================================================
// A newer release of the monitoring (update_notice.php).
//
// GitHub, the clock and the mailer are the test's. Which copy asks at all and
// how an answer is read is in run_tests.php.
// =======================================================================
require_once $root . '/update_notice.php';
$un_settings = $GLOBALS['system_settings'];
$un_version = $root . '/version.php';
try {
    $un_at = fn (int $day, string $time): int => (int)strtotime("2027-03-{$day} {$time}");
    // The newest release, or the code GitHub answers with, or an exception.
    $un_out = 'v0.1.8-alpha';
    $un_asked = 0;
    $un_head = function (string $address) use (&$un_out, &$un_asked): array {
        $un_asked++;
        if ($un_out === null) {
            throw new RuntimeException('běh skončil');
        }
        $file = BK_RELEASES . "/download/{$un_out}/" . BK_RELEASE_ZIP;
        return is_int($un_out) ? ['code' => $un_out, 'to' => '', 'errno' => 0] : ['code' => 302, 'to' => $address === $file ? 'https://objects.test/x' : $file, 'errno' => 0];
    };
    /** Cron's turn with the question: how many times GitHub was asked and what is known then. */
    $un_ask = function (?string $running, int $now) use ($pdo, $un_head, &$un_asked): array {
        $un_asked = 0;
        bk_release_ask($pdo, $running, $now, $un_head);
        $row = json_decode((string)$pdo->query("SELECT key_value FROM settings WHERE key_name = 'update_state'")->fetchColumn(), true);
        return [$un_asked, $row['newest'] ?? null, $row['problem'] ?? null];
    };
    $un_forget = function () use ($pdo): void {
        bk_setting_set($pdo, 'update_state', null);
    };
    $un_forget();

    // --- The question ---
    check('kopie bez značky vydání se nikoho neptá', $un_ask(null, $un_at(1, '10:00')), [0, null, null]);
    check('první běh se zeptá na vydání a na jeho balíček', $un_ask('v0.1.7-alpha', $un_at(1, '10:00')), [2, 'v0.1.8-alpha', null]);
    $un_out = 'v0.1.9-alpha';
    check('znovu až za den', [$un_ask('v0.1.7-alpha', $un_at(1, '10:01')), $un_ask('v0.1.7-alpha', $un_at(2, '09:59')), $un_ask('v0.1.7-alpha', $un_at(2, '10:00'))],
        [[0, 'v0.1.8-alpha', null], [0, 'v0.1.8-alpha', null], [2, 'v0.1.9-alpha', null]]);
    $un_out = 429;
    check('odmítnutá otázka: co se vědělo, platí dál', $un_ask('v0.1.7-alpha', $un_at(3, '10:00')), [1, 'v0.1.9-alpha', 'refused']);
    $un_out = 'v0.2.0';
    check('a zkusí se za šest hodin', [$un_ask('v0.1.7-alpha', $un_at(3, '15:59')), $un_ask('v0.1.7-alpha', $un_at(3, '16:00'))], [[0, 'v0.1.9-alpha', 'refused'], [2, 'v0.2.0', null]]);
    $un_out = null;
    $un_broke = null;
    try {
        $un_ask('v0.1.7-alpha', $un_at(4, '16:00'));
    } catch (RuntimeException $un_broke) {
        // The run ended in the middle of the question.
    }
    $un_out = 'v0.2.0';
    check('otázka, která běh ukončí, se nevrací každou minutu, ale za šest hodin ano', [$un_broke?->getMessage(), $un_ask('v0.1.7-alpha', $un_at(4, '16:01')), $un_ask('v0.1.7-alpha', $un_at(4, '22:00'))],
        ['běh skončil', [0, 'v0.2.0', 'no_answer'], [2, 'v0.2.0', null]]);
    bk_setting_set($pdo, 'update_state', (string)json_encode(['askedAt' => (int)strtotime('2031-01-01')]));
    check('hodiny, které šly jeden den napřed, otázku nezastaví', $un_ask('v0.1.7-alpha', $un_at(5, '10:00')), [2, 'v0.2.0', null]);
    $GLOBALS['system_settings']['update_notice'] = '0';
    check('vypnuto v nastavení = žádná otázka', $un_ask('v0.1.7-alpha', $un_at(9, '10:00'))[0], 0);
    unset($GLOBALS['system_settings']['update_notice']);

    // --- The e-mail ---
    $un_forget();
    $un_mail = [];
    $un_answer = ['attempted' => 1, 'sent' => 1, 'unknown' => 0, 'failed' => 0];
    /** Cron's turn with the e-mail: what it was about, and how many went out. */
    $un_tell = function (?string $running, int $now) use ($pdo, &$un_mail, &$un_answer): array {
        $un_mail = [];
        $told = bk_release_tell($pdo, $running, $now, function (string $status, callable $render, int $priority) use (&$un_mail, &$un_answer): array {
            $un_mail[] = [$status, $priority, ...bk_with_email_lang('cs', $render)];
            return $un_answer ?? throw new RuntimeException('e-mail spadl');
        });
        return [$told, count($un_mail)];
    };
    $un_out = 'v0.1.8-alpha';
    check('bez odpovědi GitHubu se nepíše', $un_tell('v0.1.7-alpha', $un_at(10, '09:00')), [null, 0]);
    $un_ask('v0.1.7-alpha', $un_at(10, '03:00'));
    check('o vydání, které běží, a o kopii bez značky se nepíše', [$un_tell('v0.1.8-alpha', $un_at(10, '09:00')), $un_tell(null, $un_at(10, '09:00'))], [[null, 0], [null, 0]]);
    check('v noci ne, od osmi jednou', [$un_tell('v0.1.7-alpha', $un_at(10, '07:59')), $un_tell('v0.1.7-alpha', $un_at(10, '08:00'))], [[null, 0], ['v0.1.8-alpha', 1]]);
    check('stav a priorita, předmět a text', $un_mail[0] === [] ? [] : [$un_mail[0][0], $un_mail[0][1], $un_mail[0][2], $un_mail[0][4]], ['update_available', 0, '📦 Vyšla nová verze monitoringu: v0.1.8-alpha',
        "📦 Vyšla nová verze monitoringu: v0.1.8-alpha\nNa vašem serveru běží v0.1.7-alpha.\nCo je v ní nového: https://github.com/BKPepe/monitoring/releases/tag/v0.1.8-alpha\nJak ji nahrát, najdete v aplikaci v Nastavení. Tam se dá tahle zpráva i vypnout."]);
    check('odkaz na popis vydání jde v mailu otevřít', substr_count($un_mail[0][3], '<a href="https://github.com/BKPepe/monitoring/releases/tag/v0.1.8-alpha"'), 1);
    check('ani druhý den znovu', [$un_tell('v0.1.7-alpha', $un_at(10, '08:01')), $un_tell('v0.1.7-alpha', $un_at(11, '08:00')), $un_tell('v0.1.7-alpha', $un_at(20, '12:00'))], [[null, 0], [null, 0], [null, 0]]);
    $un_out = 'v0.1.9-alpha';
    $un_ask('v0.1.7-alpha', $un_at(21, '09:00'));
    check('o dalším vydání zase jednou', [$un_tell('v0.1.7-alpha', $un_at(21, '09:01')), $un_tell('v0.1.7-alpha', $un_at(21, '09:02'))], [['v0.1.9-alpha', 1], [null, 0]]);
    $un_out = 'v0.1.10-alpha';
    $un_ask('v0.1.7-alpha', $un_at(22, '09:00'));
    bk_setting_set($pdo, 'update_state', (string)json_encode(['triedOn' => '2027-03-22'] + bk_release_state()));
    check('dvě vydání za den = druhý e-mail až zítra', [$un_tell('v0.1.7-alpha', $un_at(22, '20:00')), $un_tell('v0.1.7-alpha', $un_at(23, '08:00'))], [[null, 0], ['v0.1.10-alpha', 1]]);
    $un_out = 'v0.1.11-alpha';
    $un_ask('v0.1.7-alpha', $un_at(24, '09:00'));
    $un_answer = ['attempted' => 1, 'sent' => 0, 'unknown' => 0, 'failed' => 1];
    check('e-mail, který nikdo nevzal, se zkusí druhý den', [$un_tell('v0.1.7-alpha', $un_at(24, '09:00')), $un_tell('v0.1.7-alpha', $un_at(24, '15:00')), $un_tell('v0.1.7-alpha', $un_at(25, '08:00'))], [[null, 1], [null, 0], [null, 1]]);
    $un_answer = null;
    $un_broke = 0;
    foreach (['08:00', '08:01', '20:00'] as $un_time) {
        try {
            $un_tell('v0.1.7-alpha', $un_at(26, $un_time));
        } catch (RuntimeException) {
            // The cron step around it writes it to the log.
            $un_broke++;
        }
    }
    check('ani po pádu se nezkouší každou minutu', $un_broke, 1);
    $un_answer = ['attempted' => 1, 'sent' => 0, 'unknown' => 1, 'failed' => 0];
    $GLOBALS['system_settings'] = ['quiet_hours_enabled' => '1', 'quiet_hours_from' => '22', 'quiet_hours_to' => '10', 'daily_reminder_hour' => '23', 'update_notice' => '0'] + $GLOBALS['system_settings'];
    check('vypnuto v nastavení = žádný e-mail', $un_tell('v0.1.7-alpha', $un_at(27, '12:00')), [null, 0]);
    $GLOBALS['system_settings']['update_notice'] = '1';
    check('tiché hodiny se dodrží a e-mail bez potvrzení se počítá', [$un_tell('v0.1.7-alpha', $un_at(27, '09:59')), $un_tell('v0.1.7-alpha', $un_at(27, '10:00')), $un_tell('v0.1.7-alpha', $un_at(29, '10:00'))],
        [[null, 0], ['v0.1.11-alpha', 1], [null, 0]]);
    check('anglicky', explode("\n", bk_with_email_lang('en', fn (): string => bk_release_message('v0.1.7-alpha', 'v0.1.8-alpha')[2])), [
        '📦 A new version of the monitoring is out: v0.1.8-alpha', 'Your server runs v0.1.7-alpha.', 'What is new in it: https://github.com/BKPepe/monitoring/releases/tag/v0.1.8-alpha',
        'How to install it is in the app under Settings. This message can be switched off there too.']);

    // --- What /app reads ---
    $GLOBALS['system_settings'] = $un_settings;
    $un_read = fn (): array => array_slice(api_get_auth($base, 'action=update_status', $cookie_jar), 0, 2);
    $un_state = ['newest' => 'v0.1.8-alpha', 'askedAt' => $un_at(10, '16:00'), 'answeredAt' => $un_at(10, '10:00'), 'problem' => 'refused', 'told' => 'v0.1.8-alpha', 'triedOn' => '2027-03-10'];
    bk_setting_set($pdo, 'update_state', (string)json_encode($un_state));
    check('kopie bez version.php: žádná verze a nikdo se neptá', array_diff_key($un_read()[1], ['askedAt' => 1, 'answeredAt' => 1]),
        ['running' => null, 'build' => null, 'watched' => false, 'newer' => null, 'problem' => 'refused']);
    file_put_contents($un_version, "<?php define('APP_VERSION_LABEL', '2027-03-10 · abc1234');");
    check('kopie z nasazení řekne, z čeho je', array_intersect_key($un_read()[1], ['running' => 1, 'build' => 1, 'watched' => 1, 'newer' => 1]),
        ['running' => null, 'build' => '2027-03-10 · abc1234', 'watched' => false, 'newer' => null]);
    file_put_contents($un_version, "<?php define('APP_VERSION_LABEL', 'v0.1.7-alpha · abc1234');\ndefine('APP_RELEASE', 'v0.1.7-alpha');");
    check('kopie ze ZIPu řekne, co běží a co vyšlo', $un_read(), [200, ['running' => 'v0.1.7-alpha', 'build' => null, 'watched' => true, 'newer' => 'v0.1.8-alpha',
        'askedAt' => date('c', $un_state['askedAt']), 'answeredAt' => date('c', $un_state['answeredAt']), 'problem' => 'refused']]);
    [$un_code] = api_post($base, 'action=save_settings', ['settings' => ['update_notice' => '0']], $cookie_jar);
    check('přepínač v Nastavení jde uložit a po vypnutí se o nové verzi mlčí', [$un_code, array_intersect_key($un_read()[1], ['running' => 1, 'watched' => 1, 'newer' => 1])],
        [200, ['running' => 'v0.1.7-alpha', 'watched' => false, 'newer' => null]]);
    check('prázdná hodnota přepínač nepřepne', api_post($base, 'action=save_settings', ['settings' => ['update_notice' => '']], $cookie_jar)[0], 400);
} finally {
    @unlink($un_version);
    $pdo->exec("DELETE FROM settings WHERE key_name IN ('update_state', 'update_notice')");
    $GLOBALS['system_settings'] = $un_settings;
}

// =======================================================================
// What a website answers with (check_http): a certificate that does not pass,
// and a page that has no end.
//
// Against websites on this machine (fixtures/web_server.php), in a PHP of its
// own as cron is. It trusts one of the authorities of $bk_test_tls and has
// 64 MB for everything, a page included.
// =======================================================================
/** What $code returns there, and how many MB it took. A run that dies returns nothing. */
$ws_run = function (string $code, ?string $ca = null, string $ini = 'display_errors=1') use ($root, $bk_test_tls): array {
    $load = 'foreach (["bootstrap", "lang", "cron_check"] as $file) { require ' . var_export($root, true) . ' . "/{$file}.php"; } ob_start();'
        . ' $said = (function () use ($pdo) { ' . $code . ' })(); ob_end_clean(); echo "\n", json_encode([$said, memory_get_peak_usage(true) >> 20]);';
    $out = [];
    exec(sprintf('%s -d memory_limit=64M -d openssl.cafile=%s -d %s -d %s -r %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($ca ?? $bk_test_tls['trusted_ca']),
        escapeshellarg('sendmail_path="cat >/dev/null"'), escapeshellarg($ini), escapeshellarg($load)), $out);
    return json_decode((string)end($out), true) ?? ['PHP skončilo: ' . implode(' ', array_slice($out, -2)), 0];
};
/** What the check says of each address: the status, the state of the certificate, whose fault it is and the name in the page's own certificate. */
$ws_look = fn (array $urls, bool $verify = true, ?string $ca = null): mixed => $ws_run('return array_map(function (string $url): array {
        $said = check_http($url, 4, null, ' . var_export($verify, true) . ');
        $tls = $said["check_stages"]["tls"] ?? null;
        return [$said["status"], $tls["state"] ?? null, $tls["host"] ?? null, $tls["cert"]["cn"] ?? null];
    }, ' . var_export($urls, true) . ');', $ca)[0];
$ws_sites = [];
$ws_pipes = [];
foreach (['plain' => [], 'trusted' => [$bk_test_tls['trusted']], 'expired' => [$bk_test_tls['expired']], 'own' => [$bk_test_tls['own']], 'foreign' => [$bk_test_tls['foreign']]] as $ws_name => $ws_with) {
    $ws_process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/web_server.php', ...$ws_with], [1 => ['pipe', 'w']], $ws_pipes[$ws_name]);
    $ws_sites[$ws_name] = [$ws_process, is_resource($ws_process) ? (int)fgets($ws_pipes[$ws_name][1]) : 0];
}
$ws_at = fn (string $name, string $path = '/page', string $host = 'localhost'): string => ($name === 'plain' ? 'http' : 'https') . "://{$host}:{$ws_sites[$name][1]}{$path}";
$ws_web = bk_monitor_create($pdo, ['name' => 'Web <test>', 'type' => 'web', 'target' => $ws_at('trusted', '/page', '127.0.0.1'), 'timeout' => 4], null, 'Web <test>');
$ws_next = bk_monitor_create($pdo, ['name' => 'Další v pořadí', 'type' => 'web', 'target' => $ws_at('plain'), 'timeout' => 4], null, 'Další v pořadí');
$ws_id = (int)$ws_web['id'];
try {
    check('zkušební weby naslouchají', count(array_filter(array_column($ws_sites, 1))), 5);

    // --- The certificate ---
    check('certifikát, který projde, a vady ostatních', $ws_look([
        'v pořádku' => $ws_at('trusted'), 'na jiné jméno' => $ws_at('trusted', '/page', '127.0.0.1'), 'vypršelý' => $ws_at('expired'),
        'vlastní' => $ws_at('own'), 'od neznámé autority' => $ws_at('foreign'), 'bez šifrování' => $ws_at('plain')]), [
        'v pořádku' => ['up', 'ok', null, 'localhost'], 'na jiné jméno' => ['up', 'name', '127.0.0.1', 'localhost'], 'vypršelý' => ['up', 'expired', 'localhost', 'localhost'],
        'vlastní' => ['up', 'self_signed', 'localhost', 'localhost'], 'od neznámé autority' => ['up', 'issuer', 'localhost', 'localhost'], 'bez šifrování' => ['up', null, null, null]]);
    check('vada po cestě zastaví návštěvníka taky, údaje jsou o cíli', $ws_look([$ws_at('trusted', '/to?' . $ws_at('trusted'), '127.0.0.1'), $ws_at('plain', '/to?' . $ws_at('own')),
        $ws_at('trusted', '/to?' . $ws_at('plain'))]), [['up', 'name', '127.0.0.1', 'localhost'], ['up', 'self_signed', 'localhost', 'localhost'], ['up', null, null, null]]);
    check('vypnuté ověřování vadu nehledá a dny do konce čte dál', $ws_look([$ws_at('own'), $ws_at('trusted')], false), [['up', 'off', null, 'localhost'], ['up', 'off', null, 'localhost']]);
    check('bez seznamu autorit se neví, ale stránka jde a dny taky', $ws_look([$ws_at('trusted'), $ws_at('own')], true, '/není/tu.pem'),
        [['up', null, null, 'localhost'], ['up', null, null, 'localhost']]);
    // Two servers take the connection and never say a word.
    $ws_quiet = [stream_socket_server('tcp://127.0.0.1:0'), stream_socket_server('tcp://127.0.0.1:0')];
    $ws_silent = array_map(fn ($socket): string => 'https://' . stream_socket_get_name($socket, false), $ws_quiet);
    check('mlčící servery po cestě mají na všechno jeden limit a údaje o cíli nezdrží', $ws_run('$from = microtime(true);
        $tls = bk_tls_stage(' . var_export([...$ws_silent, $ws_at('trusted', '')], true) . ', true, 1.0);
        return [$tls["state"], $tls["cert"]["cn"] ?? null, microtime(true) - $from < 2.0];')[0], [null, 'localhost', true]);

    // --- How far a check got, and what the app says about it ---
    check('kontrola ukáže na jediné místo, a to tam, kde skončila', $ws_run('return array_map(function (string $url) use ($pdo): array {
            $said = check_http($url, 1);
            $tips = bk_get_knowledge_tips(["id" => 0, "type" => "web"], [], $said["check_stages"], $said["status"], null, $pdo);
            return [$said["status"], array_map(fn (array $stage): bool => $stage["ok"], array_filter($said["check_stages"], "is_array")), array_column($tips, "kind")];
        }, ' . var_export(['jménem' => $ws_at('plain'), 'adresou' => $ws_at('plain', '/page', '127.0.0.1'), 'zavřený port' => 'http://127.0.0.1:1/',
            'přijme spojení a mlčí' => str_replace('https', 'http', $ws_silent[0]), 'chybová stránka' => $ws_at('plain', '/error', '127.0.0.1'),
            'přesměrování dokola' => $ws_at('plain', '/circle', '127.0.0.1'), 'šifrování na obyčejném portu' => 'https://127.0.0.1:' . $ws_sites['plain'][1] . '/page'], true) . ');')[0], [
        'jménem' => ['up', ['dns' => true, 'tcp' => true, 'http' => true], []],
        'adresou' => ['up', ['tcp' => true, 'http' => true], []],
        'zavřený port' => ['down', ['tcp' => false], ['knowledge_tip_web_tcp_fail']],
        'přijme spojení a mlčí' => ['down', ['tcp' => true, 'http' => false], ['knowledge_tip_web_no_page']],
        'chybová stránka' => ['down', ['tcp' => true, 'http' => false], ['knowledge_tip_web_http_fail']],
        'přesměrování dokola' => ['down', ['tcp' => true, 'http' => false], ['knowledge_tip_web_no_page']],
        'šifrování na obyčejném portu' => ['down', ['tcp' => true, 'tls' => false], ['knowledge_tip_web_tls_fail']]]);
    // Stored before the update, when everything behind the first fault failed with it.
    check('i ve starším rozpadu platí jen první chyba', array_column(bk_get_knowledge_tips(['id' => 0, 'type' => 'web'], [],
        ['dns' => ['ok' => true], 'tcp' => ['ok' => false], 'http' => ['ok' => false, 'status_code' => 0]], 'down', null, $pdo), 'kind'), ['knowledge_tip_web_tcp_fail']);

    // --- What cron does with it ---
    /** Runs of cron over the website: the messages of each, and what is known afterwards. */
    $ws_cron = function (int $runs, bool $verify = true) use ($pdo, $ws_run, $ws_id): mixed {
        $pdo->exec('UPDATE monitors SET cert_check = ' . (int)$verify . " WHERE id = {$ws_id}");
        return $ws_run('$said = [];
            for ($i = 0; $i < ' . $runs . '; $i++) {
                $said[$i] = [];
                bk_cron_check_all($pdo, $pdo->query("SELECT * FROM monitors WHERE id = ' . $ws_id . '")->fetchAll(), null, function ($pdo, $m, $status, $text) use (&$said, $i) { $said[$i][] = [$status, $text]; });
            }
            $m = $pdo->query("SELECT * FROM monitors WHERE id = ' . $ws_id . '")->fetch();
            $d = bk_monitor_details($m);
            return [$said, $m["status"], $d["cert_state"] ?? null, $d["ssl_days_remaining"] ?? null];')[0];
    };
    $ws_finding = fn (): ?array => array_column(api_get_auth($base, 'action=findings&limit=500&lang=cs', $cookie_jar)[1]['findings'] ?? [], null, 'key')["certificate:{$ws_id}:ssl_invalid"] ?? null;
    $ws_words = 'Certifikát serveru 127.0.0.1 je vystavený na jiné jméno. Prohlížeče místo stránky ukážou varování.';
    check('cizí jméno v certifikátu se ohlásí po druhé kontrole a jen jednou', $ws_cron(3),
        [[[], [['ssl_invalid', "Web <test>: {$ws_words} Je-li to schválně, vypněte ověřování certifikátu v nastavení monitoru."]], []], 'up', 'name', 59]);
    check('v historii je jednou a výpadek z toho není', [
        $pdo->query("SELECT event_type, description FROM monitor_events WHERE monitor_id = {$ws_id} AND event_type LIKE 'ssl%'")->fetchAll(PDO::FETCH_NUM),
        $pdo->query("SELECT status, COUNT(*) FROM monitor_logs WHERE monitor_id = {$ws_id} GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR),
        (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE monitor_id = {$ws_id}")->fetchColumn(),
    ], [[['ssl_warning', $ws_words]], ['up' => 3], 0]);
    $ws_found = $ws_finding();
    check('mezi zjištěními je s důvodem a s tím, od kdy trvá', [$ws_found['severity'] ?? null, $ws_found['title'] ?? null, $ws_found['detail'] ?? null, is_string($ws_found['since'] ?? null)],
        ['warning', 'Certifikát neprošel ověřením', "{$ws_words} Je-li to schválně, vypněte ověřování certifikátu v nastavení monitoru.", true]);
    check('jméno serveru se z veřejného pohledu nedozví nikdo', array_filter(['public_status', 'health&scope=public', 'monitors&scope=public', "events&monitor_id={$ws_id}"],
        fn (string $what): bool => str_contains(api_get($base, "action={$what}")[2], 'cert_') || str_contains(api_get($base, "action={$what}")[2], 'jiné jméno')), []);
    check('vypnuté ověřování zjištění smaže hned', [$ws_cron(1, false), $ws_finding()], [[[[]], 'up', 'off', 59], null]);
    // Without what was told before: the limit of one message a day would keep it quiet too.
    $pdo->exec("UPDATE monitors SET target = '" . $ws_at('foreign') . "', last_details = NULL WHERE id = {$ws_id}");
    check('neznámý vydavatel je jen v aplikaci, zprávu neposílá', [$ws_cron(3), $ws_finding()['severity'] ?? null], [[[[], [], []], 'up', 'issuer', 59], 'warning']);
    $pdo->exec("UPDATE monitors SET target = '" . $ws_at('plain') . "' WHERE id = {$ws_id}");
    check('web, který přešel na http, už žádný certifikát nemá', [$ws_cron(1), $ws_finding()], [[[[]], 'up', null, null], null]);

    // --- The history of its settings ---
    /** One run of cron at each address in turn: what the history then says about the protocol and the certificate. */
    $ws_history = function (string ...$targets) use ($pdo, $ws_cron, $ws_id): array {
        $pdo->exec("DELETE FROM monitor_events WHERE monitor_id = {$ws_id}");
        foreach ($targets as $target) {
            $pdo->prepare('UPDATE monitors SET target = ? WHERE id = ?')->execute([$target, $ws_id]);
            $ws_cron(1);
        }
        return $pdo->query("SELECT event_type FROM monitor_events WHERE monitor_id = {$ws_id} AND event_type IN ('scheme_upgraded', 'cert_renewed') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    };
    // An address without https that leads to it, as most of the websites have.
    $ws_secured = $ws_at('plain', '/to?' . $ws_at('trusted'));
    $ws_off = 'http://127.0.0.1:1/';
    $pdo->exec("UPDATE monitors SET config_snapshot = NULL WHERE id = {$ws_id}");
    check('výpadek webu ani první kontrola bez odpovědi neznamenají přechod na https', [$ws_history($ws_off, $ws_secured), $ws_history($ws_off, $ws_secured)], [[], []]);
    $pdo->exec("UPDATE monitors SET config_snapshot = JSON_SET(config_snapshot, '$.cert_valid_to', '2026-01-01T00:00:00+00:00') WHERE id = {$ws_id}");
    check('certifikát vyměněný za výpadku v historii je', $ws_history($ws_off, $ws_secured), ['cert_renewed']);
    check('a skutečný přechod na https taky', $ws_history($ws_at('plain'), $ws_secured), ['scheme_upgraded']);
    $pdo->exec("UPDATE monitors SET target = '" . $ws_at('plain') . "' WHERE id = {$ws_id}");
    $ws_cron(1);

    // --- The figures of its hosting ---
    /** One run of cron: the state of the website, the disk, whether that is from now, what fails in the collection, and the rows of history. */
    $ws_panel = function (string $page, ?string $exporter, int $age = 0) use ($pdo, $ws_run, $ws_at, $ws_id): array {
        $pdo->prepare("UPDATE monitors SET status = 'up', target = ?, cpanel_stats_url = ?, last_details = JSON_SET(last_details, '$.cpanel_stats_at', ?) WHERE id = ?")
            ->execute([$ws_at('plain', $page), $exporter === null ? null : $ws_at('plain', $exporter), time() - $age, $ws_id]);
        $ws_run('bk_cron_check_all($pdo, $pdo->query("SELECT * FROM monitors WHERE id = ' . $ws_id . '")->fetchAll(), null, fn () => null);');
        $row = $pdo->query("SELECT * FROM monitors WHERE id = {$ws_id}")->fetch();
        $details = bk_monitor_details($row);
        return [$row['status'], $details['cpanel_stats']['disk']['percent'] ?? null, time() - (int)$details['cpanel_stats_at'] < 60,
            array_column(bk_get_collection_issues($row, $details), 'message'), (int)$pdo->query("SELECT COUNT(*) FROM vps_metrics WHERE monitor_id = {$ws_id}")->fetchColumn()];
    };
    check('hodnoty hostingu jdou s kontrolou webu', $ws_panel('/page', '/exporter', 1000), ['up', 41.5, true, [], 1]);
    check('a jdou dál, i když web neodpovídá', $ws_panel('/error', '/exporter', 1000), ['down', 41.5, true, [], 2]);
    // They cannot be stored (a column is missing): the website is judged all the same, and the app says it.
    $pdo->exec('ALTER TABLE vps_metrics RENAME COLUMN hdd_usage TO hdd_away');
    try {
        $ws_lost = $ws_panel('/page', '/exporter');
    } finally {
        $pdo->exec('ALTER TABLE vps_metrics RENAME COLUMN hdd_away TO hdd_usage');
    }
    check('hodnoty hostingu, které se neuložily, kontrolu webu nezastaví', $ws_lost, ['up', 41.5, true, [t('collection_issue_metrics_unstored')], 2]);
    $ws_panel('/error', '/exporter', 1000);
    $pdo->exec("DELETE FROM vps_metrics WHERE monitor_id = {$ws_id} ORDER BY id DESC LIMIT 1");
    check('ve výpadku se napíše, že stroj běží', str_contains((string)$pdo->query("SELECT error_message FROM monitor_logs WHERE monitor_id = {$ws_id} ORDER BY id DESC LIMIT 1")->fetchColumn(), 'cPanel exporter odpovídá'), true);
    check('když mlčí obojí, je to jeden výpadek', $ws_panel('/error', '/error', 1000), ['down', 41.5, false, [], 2]);
    check('když mlčí jen hodnoty, je to vidět a poslední chvíli zůstanou', $ws_panel('/page', '/error', 1000), ['up', 41.5, false, ['HTTP status kód: 503'], 2]);
    check('potom už ne', $ws_panel('/page', '/error', bk_agent_figures_max_age() + 60), ['up', null, false, ['HTTP status kód: 503'], 2]);
    check('bez adresy není na co upozorňovat', array_slice($ws_panel('/page', null), 0, 4), ['up', null, false, []]);

    // --- The switch in the form ---
    $ws_save = fn (array $more): array => array_slice(api_post($base, 'action=save_monitor', ['id' => $ws_id, 'name' => 'Web <test>', 'type' => 'web',
        'target' => $ws_at('trusted'), 'category' => 'Test'] + $more, $cookie_jar), 0, 2);
    $ws_switch = fn (): array => [(int)$pdo->query("SELECT cert_check FROM monitors WHERE id = {$ws_id}")->fetchColumn(),
        array_column(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? [], 'certCheck', 'id')[$ws_id] ?? null];
    check('ověřování se vypne, vynechané se nemění a zase se zapne', array_map(fn (array $more): array => [$ws_save($more)[0], ...$ws_switch()],
        [['cert_check' => false], [], ['cert_check' => true]]), [[200, 0, false], [200, 0, false], [200, 1, true]]);
    check('hodnota, která není ano ani ne, se odmítne', [$ws_save(['cert_check' => 'ne'])[0], $ws_switch()[0]], [400, 1]);
    check('v záloze nastavení je', array_column(api_get_auth($base, 'action=export_config', $cookie_jar)[1]['monitors'] ?? [], 'cert_check', 'name')['Web <test>'] ?? null, 1);

    // --- The text a page must hold and the one it must not ---
    $ws_asks = array_map(fn (array $ask): array => [$ws_at('plain', $ask[2] ?? '/page'), $ask[0], $ask[1]], [
        'nic se nehledá' => [null, null], 'obojí v pořádku' => ['Blood Kings', 'Account Suspended'], 'očekávaný chybí' => ['Blood Queens', 'Account Suspended'],
        'nežádoucí tam je' => [null, 'Blood Kings'], 'i s očekávaným' => ['Blood', 'Kings'], 'a očekávaný ne' => ['Queens', 'Kings'],
        'nežádoucí až za třemi MB' => [null, 'Blood Kings', '/late'], 'a očekávaný hned na začátku' => ['xxx', 'Blood Kings', '/late']]);
    /** What the check says of each: the status, the reason and the stage of the body without its time. */
    $ws_texts = fn (string ...$ini): mixed => $ws_run('return array_map(function (array $ask): array {
            $said = check_http($ask[0], 4, $ask[1], true, $ask[2]);
            return [$said["status"], $said["error"], array_diff_key($said["check_stages"]["body"] ?? [], ["time_ms" => 1])];
        }, ' . var_export($ws_asks, true) . ');', null, ...$ini)[0];
    $ws_said = $ws_texts();
    check('hledané texty: stav, důvod a co se ukáže u průběhu kontroly', $ws_said, [
        'nic se nehledá' => ['up', null, []], 'obojí v pořádku' => ['up', null, ['ok' => true, 'keyword_found' => true, 'forbidden_found' => false]],
        'očekávaný chybí' => ['down', 'Stránka odpověděla HTTP 200, ale neobsahuje očekávaný text „Blood Queens“', ['ok' => false, 'keyword_found' => false, 'forbidden_found' => false]],
        'nežádoucí tam je' => ['down', 'Stránka odpověděla HTTP 200, ale obsahuje nežádoucí text „Blood Kings“', ['ok' => false, 'forbidden_found' => true]],
        'i s očekávaným' => ['down', 'Stránka odpověděla HTTP 200, ale obsahuje nežádoucí text „Kings“', ['ok' => false, 'keyword_found' => true, 'forbidden_found' => true]],
        // Nobody has read the rest of the page, so nobody knows about the other text.
        'a očekávaný ne' => ['down', 'Stránka odpověděla HTTP 200, ale obsahuje nežádoucí text „Kings“', ['ok' => false, 'forbidden_found' => true]],
        'nežádoucí až za třemi MB' => ['up', null, ['ok' => true, 'forbidden_found' => false]],
        'a očekávaný hned na začátku' => ['up', null, ['ok' => true, 'keyword_found' => true, 'forbidden_found' => false]]]);
    $ws_outcome = fn (mixed $said): array => array_map(fn (array $one): array => array_slice($one, 0, 2), (array)$said);
    check('na hostingu bez curl vyjde totéž', $ws_outcome($ws_texts('disable_functions=curl_init')), $ws_outcome($ws_said));
    // In the form. What it leaves out stays, as from a tab opened before the text could be set.
    $ws_kept = fn (): array => $pdo->query("SELECT body_keyword, body_forbidden FROM monitors WHERE id = {$ws_id}")->fetch(PDO::FETCH_NUM);
    check('nežádoucí text se uloží, vynechaný zůstane a prázdný se smaže', array_map(fn (array $more): array => [$ws_save($more)[0], $ws_kept()],
        [['body_forbidden' => ' Account Suspended '], [], ['body_forbidden' => '  ']]), [[200, [null, 'Account Suspended']], [200, [null, 'Account Suspended']], [200, [null, null]]]);
    check('dva texty, se kterými by web nikdy nebyl v provozu, se odmítnou, i když přijde jen jeden z nich', array_map(fn (array $more): array => [$ws_save($more)[0], $ws_kept()],
        [['body_keyword' => 'Kings', 'body_forbidden' => 'Kings'], ['body_keyword' => 'Kings', 'body_forbidden' => 'Blood'], ['body_keyword' => 'Blood Kings']]), [[400, [null, null]], [200, ['Kings', 'Blood']], [400, ['Kings', 'Blood']]]);
    check('příliš dlouhý se odmítne větou, ne chybou databáze', array_map(fn (string $key): array => [$ws_save([$key => str_repeat('ž', 256)])[0], $ws_kept()], ['body_keyword', 'body_forbidden']), array_fill(0, 2, [400, ['Kings', 'Blood']]));
    check('aplikace ho čte a v záloze nastavení je', [array_column(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? [], 'bodyForbidden', 'id')[$ws_id] ?? null,
        array_column(api_get_auth($base, 'action=export_config', $cookie_jar)[1]['monitors'] ?? [], 'body_forbidden', 'name')['Web <test>'] ?? null], ['Blood', 'Blood']);
    [$ws_code] = api_post($base, 'action=save_monitor', ['id' => $ws_id, 'name' => 'Web <test>', 'type' => 'port', 'target' => 'localhost', 'port' => 80, 'category' => 'Test', 'body_forbidden' => 'Blood'], $cookie_jar);
    check('monitor, který není web, žádný nemá', [$ws_code, $ws_kept()], [200, [null, null]]);
    $ws_save([]);

    // --- A page without an end ---
    /** One run of cron over this page and the website after it: both states, whether both were checked, and whether the memory held. */
    $ws_long = function (string $path, ?string $text, ?string $unwanted = null) use ($pdo, $ws_run, $ws_at, $ws_id, $ws_next): array {
        $pdo->prepare("UPDATE monitors SET status = 'up', target = ?, body_keyword = ?, body_forbidden = ?, last_checked = NULL, timeout = 2 WHERE id = ?")->execute([$ws_at('plain', $path), $text, $unwanted, $ws_id]);
        $pdo->exec("UPDATE monitors SET status = 'unknown', last_checked = NULL WHERE id = {$ws_next['id']}");
        [$said, $mb] = $ws_run('bk_setting_set($pdo, "alert_confirm_failures", "1");
            return bk_cron_check_all($pdo, $pdo->query("SELECT * FROM monitors WHERE id IN (' . $ws_id . ', ' . $ws_next['id'] . ') ORDER BY id")->fetchAll(), null, fn () => null);');
        return [$said, ...$pdo->query("SELECT status, last_checked IS NOT NULL FROM monitors WHERE id IN ({$ws_id}, {$ws_next['id']}) ORDER BY id")->fetchAll(PDO::FETCH_NUM), $mb < 32];
    };
    $ws_confirm = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'alert_confirm_failures'")->fetchColumn();
    check('nekonečná stránka je v provozu a kontroly po ní proběhnou', $ws_long('/endless', null), [[], ['up', 1], ['up', 1], true]);
    check('hledaný text se v ní nenajde: výpadek, a běh jede dál', $ws_long('/endless', 'Blood Kings'), [[], ['down', 1], ['up', 1], true]);
    check('text až za třemi MB se najde', $ws_long('/late', 'Blood Kings'), [[], ['up', 1], ['up', 1], true]);
    check('a který v ní není, chybí', $ws_long('/late', 'Blood Queens'), [[], ['down', 1], ['up', 1], true]);
    check('nežádoucí text je výpadek i v cronu, na konečné stránce i na nekonečné', [$ws_long('/page', null, 'Blood Kings'), $ws_long('/endless', 'Blood Kings', 'xxx')], array_fill(0, 2, [[], ['down', 1], ['up', 1], true]));
    check('a s jiným textem je web v provozu', $ws_long('/page', 'Blood Kings', 'Account Suspended'), [[], ['up', 1], ['up', 1], true]);
} finally {
    if (isset($ws_confirm)) {
        bk_setting_set($pdo, 'alert_confirm_failures', $ws_confirm === false ? null : (string)$ws_confirm);
    }
    foreach ($ws_sites as [$ws_process]) {
        proc_terminate($ws_process);
        proc_close($ws_process);
    }
    foreach ([$ws_web, $ws_next] as $ws_monitor) {
        api_post($base, 'action=delete_monitor', ['id' => $ws_monitor['id']], $cookie_jar);
    }
}
