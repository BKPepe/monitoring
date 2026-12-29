<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * the endpoints every page calls, who may write, monitors and their devices.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// 1. monitors - the backbone endpoint, called by every app page
// =======================================================================
[$code, $data, $raw] = api_get_auth($base, 'action=monitors', $cookie_jar);
check('monitors vrací HTTP 200', $code, 200);
check_true('monitors vrací pole monitorů', isset($data['monitors']) && is_array($data['monitors']));

$by_id = [];
foreach (($data['monitors'] ?? []) as $m) {
    $by_id[$m['id']] = $m;
}
check_true('web monitor je v odpovědi', isset($by_id[1]));
check_true('agent monitor je v odpovědi', isset($by_id[2]));

// The heart of the honesty rule: unmeasured metrics are null, not zero.
// array_key_exists, not ?? - the ?? operator treats NULL as missing and
// would trip up a test for null.
$agent = $by_id[2] ?? [];
foreach (['cpu' => 'CPU', 'ram' => 'RAM', 'hdd' => 'disk'] as $key => $label) {
    check_true("klíč {$key} je v odpovědi přítomen", array_key_exists($key, $agent));
    check("nezměřené {$label} je null, ne 0", $agent[$key] ?? null, null);
    check_false("nezměřené {$label} není nula", ($agent[$key] ?? null) === 0 || ($agent[$key] ?? null) === 0.0);
}
check('naměřená odezva se vrací', (int)($by_id[1]['responseMs'] ?? 0), 120);
// R56: an OS nobody reported is null. It fell back to the monitor's type,
// so a page said "OS: web" or "OS: openwrt".
check('nenahlášený OS je null, ne typ monitoru',
    [array_key_exists('os', $by_id[1] ?? []), $by_id[1]['os'] ?? 'chybí', $by_id[2]['os'] ?? 'chybí'], [true, 'chybí', 'chybí']);

// Anonymous access must not see the network topology.
check_true(
    'anonymní odpověď neobsahuje wan_ipv4',
    !str_contains($raw, 'wan_ipv4') && !str_contains($raw, 'wireguard_peers')
);

// Announced maintenance is public (the public page shows it in a banner), but
// the description may leave ONLY while the flag is on - a stale description of
// a past window is an internal note, not a public announcement.
check_true('monitor nese klíč maintenance', array_key_exists('maintenance', $by_id[1] ?? []));
check_false('bez údržby je maintenance false', ($by_id[1]['maintenance'] ?? null) === true);
check('bez údržby se popis nevrací', $by_id[1]['maintenanceDescription'] ?? null, null);

$pdo->exec("UPDATE monitors SET maintenance = 1, maintenance_description = 'Výměna disku', maintenance_end = '2030-01-02 03:00:00' WHERE id = 1");
[, $mnt_data] = api_get($base, 'action=monitors');
$mnt_by_id = [];
foreach (($mnt_data['monitors'] ?? []) as $m) {
    $mnt_by_id[$m['id']] = $m;
}
check_true('zapnutá údržba je v anonymní odpovědi', ($mnt_by_id[1]['maintenance'] ?? null) === true);
check('popis údržby je veřejný, dokud běží', $mnt_by_id[1]['maintenanceDescription'] ?? null, 'Výměna disku');
// With the server's offset (R221): a bare time was read in the visitor's zone.
check_true('konec údržby je veřejný, dokud běží, s posunem serveru',
    preg_match('/^2030-01-02T03:00:00[+-]\d\d:\d\d$/', (string)($mnt_by_id[1]['maintenanceEnd'] ?? '')) === 1);

// Switching the flag off hides the description again even though it stayed in the DB.
$pdo->exec("UPDATE monitors SET maintenance = 0 WHERE id = 1");
[, $mnt_data2] = api_get($base, 'action=monitors');
$mnt_row2 = null;
foreach (($mnt_data2['monitors'] ?? []) as $m) {
    if ((int)$m['id'] === 1) $mnt_row2 = $m;
}
check('po vypnutí údržby je popis zase skrytý', $mnt_row2['maintenanceDescription'] ?? null, null);
$pdo->exec("UPDATE monitors SET maintenance_description = NULL, maintenance_end = NULL WHERE id = 1");

// A monitor that is down has no uptime - it has an outage duration.
// uptimeSeconds used to be 0 for a down monitor ("uptime 0 s"), which the
// dashboard printed as if the service had just come back.
// PHP-side timestamps: api.php reads the column with strtotime() in PHP's
// timezone, and the container's NOW() is not necessarily in the same zone.
$dn_stmt = $pdo->prepare("UPDATE monitors SET status = 'down', last_status_change = ? WHERE id = 1");
$dn_stmt->execute([date('Y-m-d H:i:s', time() - 7200)]);
[, $dn_data] = api_get_auth($base, 'action=monitors', $cookie_jar);
$dn_row = null;
foreach (($dn_data['monitors'] ?? []) as $m) {
    if ((int)$m['id'] === 1) $dn_row = $m;
}
check_true('výpadek: klíč uptimeSeconds je přítomen', is_array($dn_row) && array_key_exists('uptimeSeconds', $dn_row));
// array_key_exists, not ?? - ?? would turn the null under test into the fallback.
check_true('výpadek: uptimeSeconds je null, ne 0', is_array($dn_row) && array_key_exists('uptimeSeconds', $dn_row) && $dn_row['uptimeSeconds'] === null);
// The magnitude is checked against the API's own lastStatusChange (ISO with
// offset, so strtotime() is timezone-safe) - the test's DB session and the
// app's PHP do not share a timezone, so "2 hours ago" is not comparable.
$dn_since = $dn_row['sinceStatusChangeSeconds'] ?? null;
$dn_expected = !empty($dn_row['lastStatusChange']) ? time() - strtotime((string)$dn_row['lastStatusChange']) : null;
check_true('výpadek: sinceStatusChangeSeconds je celé číslo', is_int($dn_since) && $dn_since > 0);
check_true('výpadek: sinceStatusChangeSeconds sedí na lastStatusChange', $dn_expected !== null && $dn_since !== null && abs($dn_since - $dn_expected) <= 5);
check_true('bez agenta je agentSilent null (nikdy nehlásil)', array_key_exists('agentSilent', $dn_row) && $dn_row['agentSilent'] === null);
check_true('a o stáří hlášení není co říct', array_key_exists('reportOld', $dn_row) && $dn_row['reportOld'] === null);

// agent_offline_timeout = 0 means "detection off" (cron honours it), so there
// is no verdict to hand out - an agent that reported a second ago must not be
// reported as silent.
$ag_set = $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('agent_offline_timeout', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
$pdo->exec("UPDATE monitors SET last_details = '" . json_encode(['agent_last_seen' => time() - 60]) . "' WHERE id = 2");
$ag_set->execute(['0']);
[, $ag_data] = api_get_auth($base, 'action=monitors', $cookie_jar);
$ag_row = null;
foreach (($ag_data['monitors'] ?? []) as $m) {
    if ((int)$m['id'] === 2) $ag_row = $m;
}
check_true('vypnutá detekce: agentSilent je null, ne true', array_key_exists('agentSilent', $ag_row ?? []) && $ag_row['agentSilent'] === null);
$ag_set->execute(['50']);
[, $ag_data] = api_get_auth($base, 'action=monitors', $cookie_jar);
foreach (($ag_data['monitors'] ?? []) as $m) {
    if ((int)$m['id'] === 2) $ag_row = $m;
}
check('čerstvý agent mlčící není a jeho hlášení platí', [$ag_row['agentSilent'] ?? 'chybí', $ag_row['reportOld'] ?? 'chybí'], [false, false]);
$pdo->exec("UPDATE monitors SET last_details = '" . json_encode(['agent_last_seen' => time() - 7200]) . "' WHERE id = 2");
[, $ag_data] = api_get_auth($base, 'action=monitors', $cookie_jar);
foreach (($ag_data['monitors'] ?? []) as $m) {
    if ((int)$m['id'] === 2) $ag_row = $m;
}
check('agent po dvou hodinách mlčí a jeho hlášení je staré', [$ag_row['agentSilent'] ?? 'chybí', $ag_row['reportOld'] ?? 'chybí'], [true, true]);
[, $ag_public] = api_get($base, 'action=monitors');
check('veřejný pohled o stáří hlášení nemluví',
    array_values(array_unique(array_map(fn ($m) => array_key_exists('reportOld', $m) ? $m['reportOld'] : 'chybí', $ag_public['monitors'] ?? []), SORT_REGULAR)), [null]);
check_true('a výpadek sběru ho jmenuje', in_array('agent_silent', array_column($ag_row['collectionIssues'] ?? [], 'type'), true));
// The collection banner (and the daily reminder) used to read 0 as "every
// agent is silent", while agentSilent in the same row said "no verdict".
$ag_set->execute(['0']);
[, $ag_data] = api_get_auth($base, 'action=monitors', $cookie_jar);
foreach (($ag_data['monitors'] ?? []) as $m) {
    if ((int)$m['id'] === 2) $ag_row = $m;
}
check('vypnutá detekce: dvě hodiny ticha nejsou mlčení ani výpadek sběru',
    [array_key_exists('agentSilent', $ag_row ?? []) ? $ag_row['agentSilent'] : 'chybí',
        in_array('agent_silent', array_column($ag_row['collectionIssues'] ?? [], 'type'), true)],
    [null, false]);
check('ale hodnoty v něm nejsou ze současnosti ani tak', $ag_row['reportOld'] ?? 'chybí', true);
$ag_set->execute(['50']);
$pdo->exec("UPDATE monitors SET last_details = NULL WHERE id = 2");

// A recovery is an OK check whose immediately preceding check failed. The
// events list mixes older outages in, so the frontend cannot tell from row
// order - the server marks the row it can actually prove.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at)
            VALUES (2, 'down', NULL, DATE_SUB(NOW(), INTERVAL 4 MINUTE))");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at)
            VALUES (2, 'up', 5, DATE_SUB(NOW(), INTERVAL 3 MINUTE))");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at)
            VALUES (2, 'up', 6, DATE_SUB(NOW(), INTERVAL 2 MINUTE))");
[$ev_code, $ev_data] = api_get_auth($base, 'action=events&monitor_id=2&limit=200', $cookie_jar);
check('events vrací 200', $ev_code, 200);
$ev_rows = $ev_data['events'] ?? [];
check_true('events vrací tři řádky monitoru', count($ev_rows) === 3);

// Řádek "co se změnilo" se nedá uhodnout ze seznamu: ten drží nejnovější
// kontroly plus nejnovější výpadky, takže samotný přechod v něm často není.
// Server proto vrací ten řádek přímo, přišpendlený na last_status_change.
$pdo->exec("UPDATE monitors SET status = 'up', last_status_change = DATE_SUB(NOW(), INTERVAL 3 MINUTE) WHERE id = 2");
[, $sc_data] = api_get_auth($base, 'action=events&monitor_id=2&limit=200', $cookie_jar);
check_true('events vrací statusChange', array_key_exists('statusChange', $sc_data));
check('a je to ta kontrola, která stav změnila', $sc_data['statusChange']['status'] ?? null, 'up');
check_true(
    'zná i stav, ze kterého se přešlo',
    ($sc_data['statusChange']['fromStatus'] ?? null) === 'down'
);
// Bez zaznamenané změny se nic nevymýšlí.
$pdo->exec("UPDATE monitors SET last_status_change = DATE_SUB(NOW(), INTERVAL 40 DAY) WHERE id = 2");
[, $sc_none] = api_get_auth($base, 'action=events&monitor_id=2&limit=200', $cookie_jar);
check_true(
    'bez odpovídajícího řádku zůstává statusChange null',
    array_key_exists('statusChange', $sc_none) && $sc_none['statusChange'] === null
);
// Newest first: [0] běžná OK kontrola, [1] obnovení, [2] výpadek.
check('nejnovější OK kontrola není obnovení', $ev_rows[0]['isRecovery'] ?? 'chybí', false);
check('OK kontrola hned po výpadku je obnovení', $ev_rows[1]['isRecovery'] ?? 'chybí', true);
check('výpadek sám obnovením není', $ev_rows[2]['isRecovery'] ?? 'chybí', false);
// R292: the log of every monitor promised recoveries and marked none - the
// fresh tail is contiguous by id, so each monitor's rows in it are its own
// consecutive checks, interleaved with another monitor's or not.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at)
            VALUES (1, 'up', 7, DATE_SUB(NOW(), INTERVAL 1 MINUTE))");
[, $evf_data] = api_get_auth($base, 'action=events&limit=10', $cookie_jar);
$evf_rec = [];
foreach ($evf_data['events'] ?? [] as $e) {
    if ((int)($e['monitorId'] ?? 0) === 2) {
        $evf_rec[] = [$e['rawStatus'] ?? null, $e['isRecovery'] ?? null];
    }
}
check('protokol všech monitorů označí obnovení po monitoru', $evf_rec, [['up', false], ['up', true], ['down', false]]);
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 1 AND checked_at > DATE_SUB(NOW(), INTERVAL 90 SECOND) AND response_time = 7");
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 2");
$dn_stmt = $pdo->prepare("UPDATE monitors SET status = 'up', last_status_change = ? WHERE id = 1");
$dn_stmt->execute([date('Y-m-d H:i:s', time() - 1800)]);
[, $up_data] = api_get_auth($base, 'action=monitors', $cookie_jar);
foreach (($up_data['monitors'] ?? []) as $m) {
    if ((int)$m['id'] === 1) $dn_row = $m;
}
check_true('běží: uptimeSeconds je celé číslo', is_int($dn_row['uptimeSeconds'] ?? null) && $dn_row['uptimeSeconds'] > 0);
check('běží: uptimeSeconds = doba od změny stavu', $dn_row['uptimeSeconds'] ?? null, $dn_row['sinceStatusChangeSeconds'] ?? 'chybí');

// ui_config carries portalUrl for the public page footer - the key must exist
// even when empty, so the frontend can tell "unset" from "old server without the field".
[$code, $uicfg] = api_get($base, 'action=ui_config');
check('ui_config vrací HTTP 200', $code, 200);
check_true('ui_config nese portalUrl', array_key_exists('portalUrl', $uicfg ?? []));
// R119: the accent colour, null for the design's own and for anything that is
// no colour - the endpoint is public and /app writes it into a stylesheet.
$ac_before = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'custom_color_theme'")->fetchColumn();
$ac_of = function (?string $value) use ($pdo, $base) {
    $pdo->exec("DELETE FROM settings WHERE key_name = 'custom_color_theme'");
    if ($value !== null) {
        $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('custom_color_theme', ?)")->execute([$value]);
    }
    [, $cfg] = api_get($base, 'action=ui_config');
    return array_key_exists('accentColor', $cfg ?? []) ? $cfg['accentColor'] : 'chybí';
};
check('akcent v ui_config: barva, rozepsaná, jinak null', [$ac_of('#ABC'), $ac_of(null), $ac_of('red; } body { color: red')], ['#aabbcc', null, null]);
$pdo->exec("DELETE FROM settings WHERE key_name = 'custom_color_theme'");
if ($ac_before !== false) {
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('custom_color_theme', ?)")->execute([$ac_before]);
}

// uptime_windows: four windows in one query. Monitor 1 has seeded up and down
// measurements (must land between 0 and 100), monitor 2 has not a single log -
// it must not appear in the response at all (the frontend turns absence into a dash, not 100 %).
[$code, $uw] = api_get_auth($base, 'action=uptime_windows', $cookie_jar);
check('uptime_windows vrací HTTP 200', $code, 200);
$uw_m1 = $uw['windows']['1'] ?? ($uw['windows'][1] ?? null);
check_true('uptime_windows zná monitor 1', is_array($uw_m1));
foreach (['d1', 'd7', 'd30', 'd90'] as $uw_key) {
    check_true("okno {$uw_key} existuje", array_key_exists($uw_key, $uw_m1 ?? []));
}
check_true('d1 je mezi 0 a 100 (up i down v seedu)', is_numeric($uw_m1['d1'] ?? null) && $uw_m1['d1'] > 0 && $uw_m1['d1'] < 100);
check_true('monitor bez logů v oknech není', !isset($uw['windows']['2']) && !isset($uw['windows'][2]));

// daily_uptime carries avgMs for the latency sparkline - an average of real
// answers only (the down row with a NULL latency must not drag it down).
[, $du] = api_get_auth($base, 'action=daily_uptime&days=7', $cookie_jar);
$du_days = $du['series']['1'] ?? ($du['series'][1] ?? []);
$du_has_120 = false;
$du_has_key = false;
foreach ($du_days as $du_day) {
    if (array_key_exists('avgMs', $du_day)) $du_has_key = true;
    if (($du_day['avgMs'] ?? null) === 120) $du_has_120 = true;
}
check_true('daily_uptime dny nesou klíč avgMs', $du_has_key);
check_true('den s měřeními má avgMs 120', $du_has_120);

// badge: embeddable SVG. An unknown monitor is 404, not an invented green badge.
[$code, , $bdg_raw] = api_get($base, 'action=badge');
check('badge (flotila) vrací HTTP 200', $code, 200);
check_true('badge je SVG', str_contains($bdg_raw, '<svg'));
$bdg_name = $pdo->query("SELECT name FROM monitors WHERE id = 1")->fetchColumn();
[$code, , $bdg_raw1] = api_get($base, 'action=badge&monitor_id=1');
check('badge monitoru vrací HTTP 200', $code, 200);
check_true('badge nese jméno monitoru', str_contains($bdg_raw1, htmlspecialchars((string)$bdg_name, ENT_QUOTES)));
// R8: a stopped collector left this badge green in someone else's README.
$bdg_at = fn (string $ran): string => (function () use ($pdo, $ran, $base): string {
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('last_cron_run', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")->execute([$ran]);
    [, , $svg] = api_get($base, 'action=badge&monitor_id=1');
    return (string)$svg;
})();
$bdg_saved = $pdo->query("SELECT status, maintenance, last_checked FROM monitors WHERE id = 1")->fetch();
$bdg_saved_ran = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'last_cron_run'")->fetchColumn();
$pdo->exec("UPDATE monitors SET status = 'up', maintenance = 0, last_checked = NOW() WHERE id = 1");
check_true('odznak se sběrem v chodu říká online', str_contains($bdg_at(date('Y-m-d H:i:s')), '>online<'));
$bdg_stale = $bdg_at(date('Y-m-d H:i:s', time() - 6 * 3600));
check_true('odznak se zastaveným sběrem říká neznámý, ne online', str_contains($bdg_stale, 'neznámý') && !str_contains($bdg_stale, '>online<'));
$pdo->exec("UPDATE monitors SET status = 'down' WHERE id = 1");
check_true('výpadek odznak ukáže i se zastaveným sběrem', str_contains($bdg_at(date('Y-m-d H:i:s', time() - 6 * 3600)), 'výpadek'));
$pdo->exec("UPDATE monitors SET status = 'warning' WHERE id = 1");
check_true('zhoršený stav zůstane zhoršený', str_contains($bdg_at(date('Y-m-d H:i:s')), 'zhoršeno'));
$pdo->prepare("UPDATE monitors SET status = ?, maintenance = ?, last_checked = ? WHERE id = 1")->execute([$bdg_saved['status'], $bdg_saved['maintenance'], $bdg_saved['last_checked']]);
if ($bdg_saved_ran === false) {
    $pdo->exec("DELETE FROM settings WHERE key_name = 'last_cron_run'");
} else {
    $bdg_at((string)$bdg_saved_ran);
}
[$code] = api_get($base, 'action=badge&monitor_id=99999');
check('badge neexistujícího monitoru je 404', $code, 404);

// type=uptime: monitor 1 has measurements (must return a percentage), monitor 2
// has not a single log - "no data", never an invented percentage.
[$code, , $bdg_up] = api_get($base, 'action=badge&monitor_id=1&type=uptime');
check('uptime badge vrací HTTP 200', $code, 200);
// The mark goes with the language of the badge itself, not with the visitor's.
[, , $bdg_up_en] = api_get($base, 'action=badge&monitor_id=1&type=uptime&lang=en');
check('uptime badge nese procenta podle svého jazyka', [preg_match('/>\d+,\d{2} %</', $bdg_up), preg_match('/>\d+\.\d{2} %</', $bdg_up_en)], [1, 1]);
// Monitor 2 is the home router, off the public page (W1-G3): the badge is
// asked for with the admin's session, the anonymous 404 is checked later.
[, , $bdg_nodata] = api_get_auth($base, 'action=badge&monitor_id=2&type=uptime', $cookie_jar);
check_true('bez měření říká "bez dat"', str_contains($bdg_nodata, 'bez dat'));

// badge.php is a deprecated alias - old README embeds must keep working
// via a 302 to action=badge with the parameters preserved.
$ch_alias = curl_init($base . '/badge.php?id=1&type=uptime');
curl_setopt_array($ch_alias, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
curl_exec($ch_alias);
$alias_code = (int)curl_getinfo($ch_alias, CURLINFO_RESPONSE_CODE);
$alias_loc = (string)curl_getinfo($ch_alias, CURLINFO_REDIRECT_URL);
check('badge.php přesměrovává', $alias_code, 302);
check_true('alias míří na action=badge s parametry', str_contains($alias_loc, 'action=badge') && str_contains($alias_loc, 'monitor_id=1') && str_contains($alias_loc, 'type=uptime'));

// widget.php is one too (D4): its HTML card headlined the 30-day
// availability, so an old embed gets that badge.
[$wdg_code, $wdg_head, $wdg_body] = bk_raw_request($base . '/widget.php?id=1');
check('widget.php přesměruje na odznak dostupnosti monitoru', [
    $wdg_code, preg_match('/^location:\s*(\S+)/mi', $wdg_head, $wdg_m) ? $wdg_m[1] : null, $wdg_body,
], [302, 'api.php?action=badge&monitor_id=1&type=uptime', '']);

// =======================================================================
// 2. public_status - the basis of the public page and the widget
// =======================================================================
[$code, $data] = api_get($base, 'action=public_status');
check('public_status vrací HTTP 200', $code, 200);
check_true('public_status zná počet monitorů', isset($data['totalMonitors']));
// The web is on the public page, the home router is not (W1-G3).
check('veřejný public_status počítá jen web, router ne', (int)($data['totalMonitors'] ?? 0), 1);
[, $data_admin] = api_get_auth($base, 'action=public_status', $cookie_jar);
check('v aplikaci admin počítá oba monitory', (int)($data_admin['totalMonitors'] ?? 0), 2);

// =======================================================================
// 3. dashboard_layout - the tile catalogue (new feature, previously untested)
// =======================================================================
[$code, $data] = api_get_auth($base, 'action=dashboard_layout', $cookie_jar);
check('dashboard_layout vrací HTTP 200', $code, 200);
check_true('katalog je pole', isset($data['catalog']) && is_array($data['catalog']));

$panels = array_filter($data['catalog'] ?? [], fn($c) => ($c['kind'] ?? '') === 'panel');
check_true('katalog nabízí panely dashboardu', count($panels) >= 5);
// A panel the catalogue leaves out disappears for good from any saved layout.
check_true('katalog nabízí karty routerů a serverů', in_array('devices', array_column($panels, 'key'), true));

// A metric without a single sample must not be offered as available - the user
// would enable a tile that stays forever empty.
foreach (($data['catalog'] ?? []) as $entry) {
    if (($entry['kind'] ?? '') === 'metric' && ($entry['key'] ?? '') === 'metric_cpu') {
        check('metrika bez vzorků není available', $entry['available'], false);
    }
}

// An empty list is the page nobody arranged. The app saves the default as one,
// so it has to be accepted and come back as a list, not as an object.
foreach (['["monitors"]' => [['key' => 'monitors', 'visible' => true, 'size' => 'wide']], '[]' => []] as $dl_keys => $dl_tiles) {
    [$dl_code] = api_post($base, 'action=dashboard_layout', ['tiles' => $dl_tiles], $cookie_jar);
    [, $dl_read, $dl_raw] = api_get_auth($base, 'action=dashboard_layout', $cookie_jar);
    check("rozložení {$dl_keys} se uloží a přečte", [$dl_code, json_encode(array_column($dl_read['tiles'] ?? [], 'key')), str_contains($dl_raw, '"tiles":[')], [200, $dl_keys, true]);
}

// =======================================================================
// 4. websites_overview - the SLA windows for the websites page
// =======================================================================
// The 7-day window reads every day but today from uptime_daily, which cron's
// time rollup writes every ten minutes. Between 00:00 and 00:30 the seed's
// 'down' row is yesterday's, and without that rollup it was in no window at
// all: the run that started at 00:14 Prague time got 100. So the rollup runs
// first, in a PHP that loads the app the way cron.php does.
$ro_out = [];
exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export($root . '/bootstrap.php', true) . ';'
    . ' echo json_encode(bk_rollup_daily_uptime_time($pdo, 2));') . ' 2>&1', $ro_out, $ro_rc);
check_true('časový souhrn dnů proběhl jako v cronu (' . implode(' ', $ro_out) . ')', $ro_rc === 0 && (int)end($ro_out) > 0);
[$code, $data] = api_get_auth($base, 'action=websites_overview', $cookie_jar);
check('websites_overview vrací HTTP 200', $code, 200);
check_true('vrací mapu monitorů', isset($data['monitors']) && is_array($data['monitors']));

$sla = $data['monitors'][1] ?? $data['monitors']['1'] ?? null;
check_true('web má spočítané SLA za 7 dní', $sla !== null && $sla['sla7'] !== null);
// In time, not in rows (W1-B1): the rows are one minute apart, so the 'down'
// row 30 minutes ago stands for 2.5 minutes (the cap), the nine up minutes
// after it for nine. The 18 minutes between them nobody measured. That is
// 78-82 % depending on how long after the insert the request runs. The row
// ratio (10 up / 11) was 90.9 % and a lost 'down' would be 100 %.
check_true(
    'SLA počítá výpadek v čase, ne v řádcích (dostal ' . json_encode($sla['sla7'] ?? null) . ')',
    $sla !== null && $sla['sla7'] !== null && $sla['sla7'] > 75 && $sla['sla7'] < 85
);

$sla_agent = $data['monitors'][2] ?? $data['monitors']['2'] ?? null;
check('monitor bez logů nemá vymyšlené SLA', $sla_agent, null);

// R324: before the first rollup the long window holds today's checks only,
// and its coverage started at 0, which the page read as "rok".
try {
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category) VALUES (9324, 'R324', 'web', 'https://r324.example.test', 'up', 'Test')");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_at) VALUES (9324, 'up', 90, NOW() - INTERVAL 2 MINUTE), (9324, 'up', 90, NOW() - INTERVAL 1 MINUTE)");
    $pdo->exec("DELETE FROM settings WHERE key_name = 'websites_overview_cache'");
    [, $lt_data] = api_get_auth($base, 'action=websites_overview', $cookie_jar);
    $lt_sla = $lt_data['monitors'][9324] ?? $lt_data['monitors']['9324'] ?? [];
    check('dlouhé okno bez denního souhrnu pokrývá jeden den, ne rok ani 0', $lt_sla['longTermDays'] ?? 'chybí', 1);
} finally {
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9324");
    $pdo->exec("DELETE FROM monitors WHERE id = 9324");
    $pdo->exec("DELETE FROM settings WHERE key_name = 'websites_overview_cache'");
}

// =======================================================================
// 5. Authorisation - mutating operations must not be reachable without login
// =======================================================================
foreach ([
    'incident_action' => 'akce nad incidentem',
    'create_incident' => 'založení incidentu',
    'announcement_save' => 'oznámení',
    'announcement_end' => 'ukončení oznámení',
    'save_settings' => 'uložení nastavení',
    'test_notification' => 'testovací notifikace',
] as $action => $label) {
    $ch = curl_init($base . '/api.php?action=' . $action);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => '{}',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 15,
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    check_true("{$label} bez přihlášení je odmítnuto (dostal {$code})", in_array($code, [401, 403], true));
}

// =======================================================================
// 6. An unknown action and missing parameters must not crash the endpoint
// =======================================================================
[$code, , $raw] = api_get($base, 'action=neexistujici_akce_xyz');
check_true('neznámá akce nekončí chybou serveru', $code < 500);
check_true('odpověď neobsahuje fatální chybu', !str_contains($raw, 'Fatal error'));

[$code, , $raw] = api_get_auth($base, 'action=sla_report&days=999999', $cookie_jar);
check_true('nesmyslný rozsah SLA nekončí chybou serveru', $code < 500);
check_true('SLA report neobsahuje fatální chybu', !str_contains($raw, 'Fatal error'));

// Values pinned to the seed - they hold equivalence across the rewrite of the
// 3-queries-per-monitor loop into batched queries (see sla_report in api.php).
[, $sla_pin] = api_get_auth($base, 'action=sla_report&days=30', $cookie_jar);
$sla_by_id = [];
foreach (($sla_pin['monitors'] ?? []) as $sm) { $sla_by_id[(int)$sm['id']] = $sm; }
check('p50 monitoru 1 je 120 ms', $sla_by_id[1]['p50Ms'] ?? null, 120);
check('p99 monitoru 1 je 120 ms', $sla_by_id[1]['p99Ms'] ?? null, 120);
check_true('poslední výpadek monitoru 1 je vyřešený', ($sla_by_id[1]['lastOutage']['resolved'] ?? null) === true);
// array_key_exists, not ?? - the ?? operator treats NULL as a missing value.
check_true('monitor bez logů má p50 null, ne nulu', array_key_exists('p50Ms', $sla_by_id[2]) && $sla_by_id[2]['p50Ms'] === null);
check_true('a uptime null, ne 100', array_key_exists('uptimePercent', $sla_by_id[2]) && $sla_by_id[2]['uptimePercent'] === null);
// R27: no measurement is no outage figure, and the total sums what was measured.
check_true('a výpadek null, ne nula minut', array_key_exists('outageMinutes', $sla_by_id[2]) && $sla_by_id[2]['outageMinutes'] === null);
check('celkový výpadek sčítá jen změřené', $sla_pin['totalOutageMinutes'] ?? 'chybí', array_sum(array_filter(array_column($sla_pin['monitors'], 'outageMinutes'), fn ($v) => $v !== null)));

// =======================================================================
// =======================================================================
// 7. WRITE ENDPOINTS
//
// This part exists because save_monitor turned out to use a $preset_id that
// was never assigned - every monitor save silently erased its preset.
// Read tests cannot see such a bug. Only saving and reading back
// can catch it.
// =======================================================================


// The write guard end-to-end: a write without a token must fail with 403 before
// touching anything, and a GET on a POST-only action with 405. Without this the
// whole CSRF protection would be dead code nobody ever enforced.
[$wg_code, $wg_data] = api_post($base, 'action=create_incident', ['title' => 'CSRF test'], $cookie_jar, '');
check('zápis bez CSRF tokenu je 403', $wg_code, 403);
check_true('a hláška mluví o CSRF', str_contains((string)($wg_data['error'] ?? ''), 'CSRF'));
[$wg_code2] = api_get_auth($base, 'action=send_digest&period=weekly', $cookie_jar);
check('GET na POST-only akci je 405', $wg_code2, 405);
[$wg_code3, $wg_unknown] = api_get($base, 'action=neexistujici_akce');
check('neznámá akce je 400, ne tichých 200', $wg_code3, 400);
check_true('a nese klíč error', isset($wg_unknown['error']));

// Sign-out from the app: POST only, it ends the session the legacy admin page
// shares, and it leaves a trace in the audit log like that page's sign-out.
$jar_lo = tempnam(sys_get_temp_dir(), 'bk_test_lo');
[$lo_login] = api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password], $jar_lo, '');
check('druhá relace admina se přihlásí', $lo_login, 200);
[$lo_get] = api_get_auth($base, 'action=logout', $jar_lo);
check('odhlášení přes GET se odmítne', $lo_get, 405);
// The client drops its cookie on any logout answer, so the jar alone cannot
// prove the server ended the session. The old session id is replayed directly.
$lo_sid = null;
foreach (file($jar_lo) ?: [] as $lo_line) {
    $lo_line = trim($lo_line);
    if (str_starts_with($lo_line, '#HttpOnly_')) {
        $lo_line = substr($lo_line, strlen('#HttpOnly_'));
    } elseif ($lo_line === '' || $lo_line[0] === '#') {
        continue;
    }
    $lo_parts = explode("\t", $lo_line);
    if (count($lo_parts) >= 7 && $lo_parts[5] === 'PHPSESSID') {
        $lo_sid = $lo_parts[6];
    }
}
$lo_replay = function (string $sid) use ($base): array {
    $ch = curl_init($base . '/api.php?action=session');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_COOKIE => 'PHPSESSID=' . $sid]);
    $body = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($body, true)];
};
check_true('relace má ID, které jde přehrát', is_string($lo_sid) && $lo_sid !== '');
[, $lo_replay_before] = $lo_replay((string)$lo_sid);
check('přehrané ID je před odhlášením přihlášené', $lo_replay_before['authenticated'] ?? null, true);
$lo_before = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'logout'")->fetchColumn();
[$lo_code, $lo_res] = api_post($base, 'action=logout', [], $jar_lo, '');
check('odhlášení projde', $lo_code, 200);
check('a server ho potvrdí', $lo_res['success'] ?? null, true);
[$lo_replay_code, $lo_replay_after] = $lo_replay((string)$lo_sid);
check('staré ID relace po odhlášení odpoví', $lo_replay_code, 200);
check('staré ID relace už nikoho nepřihlásí', $lo_replay_after['authenticated'] ?? null, false);
check('odhlášení se zapíše do auditu', (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'logout'")->fetchColumn(), $lo_before + 1);
check('záznam nese odhlášený účet', $pdo->query("SELECT actor_username FROM audit_log WHERE action = 'logout' ORDER BY id DESC LIMIT 1")->fetchColumn(), 'admin');
[, $lo_main] = api_get_auth($base, 'action=session', $cookie_jar);
check_true('jiná relace téhož admina zůstane přihlášená', !empty($lo_main['authenticated']));
@unlink($jar_lo);

// CORS: a response to a foreign Origin must not carry Allow-Origin (anyone
// could read credentialed responses otherwise). The own origin gets it.
$cors_probe = function (string $origin) use ($base): string {
    $ch = curl_init($base . '/api.php?action=public_status');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_HTTPHEADER => ['Origin: ' . $origin],
        CURLOPT_TIMEOUT => 10,
    ]);
    $resp = (string)curl_exec($ch);
    return $resp;
};
check_false('cizí Origin nedostane Allow-Origin', stripos($cors_probe('https://evil.example'), 'Access-Control-Allow-Origin') !== false);
// $base, not a fixed port: a run on a scratch copy (BK_TEST_PORT) has another origin.
check_true('vlastní Origin Allow-Origin dostane', stripos($cors_probe($base), 'Access-Control-Allow-Origin: ' . $base) !== false);

// save_user/delete_user: do 2026-08-17 v api.php neexistovaly - React je
// called them, got 400 "unknown action" and user management from the app did not work.
[$su_code, $su_res] = api_post($base, 'action=save_user', ['username' => 'audit_tester', 'email' => 'audit@example.com', 'role' => 'user', 'password' => 'TesterHeslo123!'], $cookie_jar);
check('save_user vytvoří účet', $su_code, 200);
$su_new_id = (int)($su_res['id'] ?? 0);
check_true('vrací id nového účtu', $su_new_id > 0);
api_post($base, 'action=save_user', ['id' => $su_new_id, 'username' => 'audit_tester', 'email' => 'audit2@example.com', 'role' => 'user'], $cookie_jar);
$su_mail_stmt = $pdo->prepare("SELECT email FROM users WHERE id = ?");
$su_mail_stmt->execute([$su_new_id]);
check('úprava e-mailu se skutečně uloží', $su_mail_stmt->fetchColumn(), 'audit2@example.com');
[$sd_code] = api_post($base, 'action=delete_user', ['id' => 1], $cookie_jar);
check('vlastní přihlášený účet smazat nejde', $sd_code, 400);

// Roles: a regular account (role user) must not reach admin writes. Its own profile works.
$jar3 = tempnam(sys_get_temp_dir(), 'bk_test_c3');
[$u3_code, $u3_login] = api_post($base, 'action=login', ['username' => 'audit_tester', 'password' => 'TesterHeslo123!'], $jar3, '');
check_true('tester se přihlásí', $u3_code === 200 && !empty($u3_login['success']));
$u3_csrf = (string)($u3_login['csrfToken'] ?? '');
[$ri_code] = api_post($base, 'action=create_incident', ['title' => 'nesmí projít'], $jar3, $u3_csrf);
check('běžný uživatel nezaloží incident', $ri_code, 403);
[$rp_code] = api_post($base, 'action=save_preset', ['name' => 'nesmí projít'], $jar3, $u3_csrf);
check('běžný uživatel neuloží preset', $rp_code, 403);
// Muting a router recommendation silences a finding for EVERYBODY who can see
// the router, so it is an admin decision (CORE 3.9) - the CSRF token alone
// must not be enough.
[$rm3_code] = api_post($base, 'action=router_recommendation_mute',
    ['monitor_id' => 2, 'key' => 'fs_nearly_full:m:x', 'muted' => true], $jar3, $u3_csrf);
check('běžný uživatel neztlumí doporučení routeru', $rm3_code, 403);
[$mp3_code] = api_get_auth($base, 'action=my_profile', $jar3);
check('vlastní profil běžnému uživateli funguje', $mp3_code, 200);

// The maintenance switch and five admin reads were gated on login alone: a
// 'user' account could silence every alert by putting the monitors into
// maintenance, and download every user's e-mail and phone, the delivery log
// and the configuration export.
$rtm_before = (int)$pdo->query("SELECT maintenance FROM monitors WHERE id = 1")->fetchColumn();
[$rtm_code] = api_post($base, 'action=toggle_maintenance', ['monitor_ids' => [1], 'maintenance' => !$rtm_before], $jar3, $u3_csrf);
check('běžný uživatel nepřepne údržbu', $rtm_code, 403);
check('údržba monitoru zůstala, jak byla', (int)$pdo->query("SELECT maintenance FROM monitors WHERE id = 1")->fetchColumn(), $rtm_before);
foreach ([
    'users' => 'action=users',
    'notification_log' => 'action=notification_log&monitor_id=1',
    // Filtry ani souhrn nejsou jiná dvířka do téže tabulky - adresáti jsou
    // osobní údaj bez ohledu na to, jak se na ně někdo zeptá.
    'notification_log se souhrnem' => 'action=notification_log&summary=1&kind=alert&ok=0',
    'export_config' => 'action=export_config',
    'audit_logs' => 'action=audit_logs',
    // Even masked, it says who is not being reached.
    'notification_health' => 'action=notification_health',
    // An excerpt of config.php.
    'site_health' => 'action=site_health',
    // Every monitor's SLA, incidents and router findings in one page.
    'digest_preview' => 'action=digest_preview&period=weekly',
] as $ra_name => $ra_query) {
    [$ra_code] = api_get_auth($base, $ra_query, $jar3);
    check("běžný uživatel nedostane {$ra_name}", $ra_code, 403);
}

// Every admin action stops a 'user' account at one gate, bk_require_admin(),
// with one answer, writes and reads alike - it used to be 33 copies with three
// different messages. The account carries a valid CSRF token, so a write
// reaches the role check instead of the CSRF guard.
$ag_denied = 'Přístup odepřen — vyžadována role administrátora.';
foreach ([
    'save_monitor', 'delete_monitor', 'archive_monitor', 'unarchive_monitor',
    'import_discovered_service', 'upload_logo', 'trigger_remote_action',
    'convert_to_agent_check', 'clear_monitor_history', 'redetect_location',
    'toggle_maintenance', 'test_notification', 'save_settings',
    'generate_metrics_token', 'incident_action', 'create_incident', 'announcement_save', 'announcement_end',
    'save_preset', 'delete_preset', 'save_status_page',
    'delete_status_page', 'send_digest', 'save_user', 'delete_user',
    'router_recommendation_mute', 'wan_settings_save', 'delete_public_subscriber',
    'hosting_link_save', 'hosting_link_test', 'hosting_link_delete', 'hosting_start', 'hosting_auto_start',
    'service_restart_now', 'service_restart_rule', 'save_annotation', 'delete_annotation',
] as $ag_action) {
    [$ag_code, $ag_body] = api_post($base, "action={$ag_action}", [], $jar3, $u3_csrf);
    check("běžný uživatel neprojde zápisem {$ag_action}", $ag_code, 403);
    check("a {$ag_action} odpoví jednou hláškou", $ag_body['error'] ?? null, $ag_denied);
}
$ag_reads = [
    'heartbeat_info' => 'action=heartbeat_info&monitor_id=1',
    'agent_install_info' => 'action=agent_install_info&monitor_id=2',
    'discovered_services' => 'action=discovered_services',
    'get_settings' => 'action=get_settings',
    'notification_log' => 'action=notification_log',
    'site_health' => 'action=site_health',
    'update_status' => 'action=update_status',
    'notification_health' => 'action=notification_health',
    'export_config' => 'action=export_config',
    'user_audit_log' => 'action=user_audit_log',
    'public_subscribers' => 'action=public_subscribers',
    'hosting_link' => 'action=hosting_link&asset_id=1',
    'service_restart' => 'action=service_restart&monitor_id=1',
];
foreach ($ag_reads + [
    'users' => 'action=users',
    'audit_logs' => 'action=audit_logs',
] as $ag_name => $ag_query) {
    [$ag_code, $ag_body] = api_get_auth($base, $ag_query, $jar3);
    check("běžný uživatel neprojde čtením {$ag_name}", $ag_code, 403);
    check("a {$ag_name} odpoví jednou hláškou", $ag_body['error'] ?? null, $ag_denied);
}
// An anonymous caller gets the same 403 from an admin read. A write never
// reaches the gate anonymously - the CSRF guard answers first.
foreach ($ag_reads as $ag_name => $ag_query) {
    [$ag_code, $ag_body] = api_get($base, $ag_query);
    check("anonym neprojde čtením {$ag_name}", $ag_code, 403);
    check("a anonymovi {$ag_name} odpoví toutéž hláškou", $ag_body['error'] ?? null, $ag_denied);
}
// These ask for a login first, so an anonymous caller gets 401 there.
foreach ([
    'users' => 'action=users',
    'audit_logs' => 'action=audit_logs',
    'my_profile' => 'action=my_profile',
    'get_subscriptions' => 'action=get_subscriptions',
] as $ag_name => $ag_query) {
    [$ag_code, $ag_body] = api_get($base, $ag_query);
    check("anonym bez přihlášení nedostane {$ag_name}", $ag_code, 401);
    check("a {$ag_name} mu odpoví hláškou přihlášení", $ag_body['error'] ?? null, 'Unauthorized');
}
// install_cron belongs to the installer, which answers before this gate: on a
// finished install anyone but an administrator gets its lock, not a 403.
[$ag_code, $ag_body] = api_get_auth($base, 'action=install_cron', $jar3);
check('běžný uživatel nedostane cron řádek, jen zámek instalátoru', [$ag_code, $ag_body['error'] ?? null], [409, 'installer_locked']);

// A monitor that is not assigned answers exactly like one that does not exist.
foreach ([
    'process_top' => 'action=process_top&monitor_id=1',
    'interface_traffic_daily' => 'action=interface_traffic_daily&monitor_id=1',
] as $ra_name => $ra_query) {
    [$ra_code] = api_get_auth($base, $ra_query, $jar3);
    check("nepřiřazený monitor v {$ra_name} vrací 404", $ra_code, 404);
}
// Chart series keep their old answer for a missing monitor (200, empty points,
// an error text). An unassigned monitor must get exactly that answer.
[, , $ra_missing_series] = api_get_auth($base, 'action=metric_series&monitor_id=999999&metric=response_time&period=24h', $jar3);
[, , $ra_foreign_series] = api_get_auth($base, 'action=metric_series&monitor_id=1&metric=response_time&period=24h', $jar3);
check('graf nepřiřazeného monitoru vypadá jako neexistující monitor', $ra_foreign_series, $ra_missing_series);

// --- Monitors belong to users ------------------------------------------------
// A user sees only the monitors assigned to them (several users may share one),
// an admin sees every monitor, and the public view is the same status for
// everyone with no host internals.
$ma_details_before = $pdo->query("SELECT last_details FROM monitors WHERE id = 2")->fetchColumn();
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([json_encode([
    'version' => '1.2.3',
    'top_cpu_processes' => [['name' => 'tajny-proces', 'cpu' => 91.0, 'ram_mb' => 12]],
    'wan_l3_device' => 'pppoe-wan',
])]);
[$ma_save_code] = api_post($base, 'action=save_user', ['id' => $su_new_id, 'username' => 'audit_tester', 'email' => 'audit2@example.com', 'role' => 'user', 'monitorIds' => [1, 999999]], $cookie_jar);
check('admin přiřadí uživateli monitor', $ma_save_code, 200);
$ma_users_of = function () use ($base, $cookie_jar, $su_new_id): ?array {
    [, $list] = api_get_auth($base, 'action=users', $cookie_jar);
    foreach ($list['users'] ?? [] as $u) {
        if ((int)$u['id'] === $su_new_id) {
            return $u['monitorIds'] ?? null;
        }
    }
    return null;
};
check('uloží se jen existující monitor', $ma_users_of(), [1]);
// The editor of access starts from this list. Without the assignments it
// would show nobody any monitor, and saving it would take them away.
$pdo->exec('RENAME TABLE monitor_users TO monitor_users_away');
try {
    [$ma_away_code, $ma_away] = api_get_auth($base, 'action=users', $cookie_jar);
} finally {
    $pdo->exec('RENAME TABLE monitor_users_away TO monitor_users');
}
check('když se přiřazení nedají přečíst, je to chyba, a ne uživatelé bez monitorů', [$ma_away_code, isset($ma_away['users'])], [500, false]);

[, $ma_admin] = api_get_auth($base, 'action=monitors', $cookie_jar);
$ma_all_ids = array_map(fn($m) => (int)$m['id'], $ma_admin['monitors'] ?? []);
check_true('admin vidí víc monitorů než jeden', count($ma_all_ids) > 1);
[$ma_user_code, $ma_user] = api_get_auth($base, 'action=monitors', $jar3);
check('uživatel dostane seznam', $ma_user_code, 200);
check('uživatel vidí jen přiřazený monitor', array_map(fn($m) => (int)$m['id'], $ma_user['monitors'] ?? []), [1]);

// The limits of its metrics are for everybody who sees the monitor. The app
// judged a user's figures by its own defaults and disagreed with the alert.
$ma_kept_limits = $pdo->query('SELECT preset_id, cpu_threshold, ram_threshold, hdd_threshold FROM monitors WHERE id = 1')->fetch(PDO::FETCH_NUM);
$ma_limits = fn (?array $answer): array => array_column($answer['monitors'] ?? [], 'effectiveThresholds', 'id');
$pdo->exec("INSERT INTO metric_presets (id, name, cpu_threshold) VALUES (9717, 'Meze pro uživatele', 61)");
$pdo->exec('UPDATE monitors SET is_public = 1, preset_id = 9717, cpu_threshold = 90, ram_threshold = 62, hdd_threshold = NULL WHERE id = 1');
try {
    $ma_expected = ['cpu' => 61, 'ram' => 62, 'hdd' => null];
    $ma_seen = $ma_limits(api_get_auth($base, 'action=monitors', $jar3)[1]);
    check('meze má i uživatel, předvolba před hodnotou monitoru, a jen u svých', $ma_seen, [1 => $ma_expected]);
    check('správce má tytéž', $ma_limits(api_get_auth($base, 'action=monitors', $cookie_jar)[1])[1] ?? null, $ma_expected);
    foreach ([$jar3, $cookie_jar] as $ma_jar) {
        check('ve veřejném pohledu nejsou', $ma_limits(api_get_auth($base, 'action=monitors&scope=public', $ma_jar)[1]), []);
    }
    // They cannot take the list with them.
    $pdo->exec('ALTER TABLE monitors RENAME COLUMN hdd_threshold TO hdd_threshold_away');
    try {
        [$ma_code, $ma_without] = api_get_auth($base, 'action=monitors', $jar3);
    } finally {
        $pdo->exec('ALTER TABLE monitors RENAME COLUMN hdd_threshold_away TO hdd_threshold');
    }
    check('když se nedají přečíst, seznam zůstane', [$ma_code, array_column($ma_without['monitors'] ?? [], 'id'), $ma_limits($ma_without)], [200, [1], []]);
} finally {
    $pdo->prepare('UPDATE monitors SET is_public = NULL, preset_id = ?, cpu_threshold = ?, ram_threshold = ?, hdd_threshold = ? WHERE id = 1')->execute($ma_kept_limits);
    $pdo->exec('DELETE FROM metric_presets WHERE id = 9717');
}

// The public view is the public set (W1-G3). The router is put on it for the
// checks below, so the public projection is still verified on a router's
// details: an owner may publish one, and it must not leak then either.
$pdo->exec("UPDATE monitors SET is_public = 1 WHERE id = 2");
[, $ma_admin_pub] = api_get_auth($base, 'action=monitors', $cookie_jar);
$ma_public_ids = array_map(fn($m) => (int)$m['id'], array_values(array_filter($ma_admin_pub['monitors'] ?? [], fn($m) => ($m['isPublic'] ?? null) === true)));
check_true('veřejná sada má web i zveřejněný router', in_array(1, $ma_public_ids, true) && in_array(2, $ma_public_ids, true));
[, $ma_user_public] = api_get_auth($base, 'action=monitors&scope=public', $jar3);
check('veřejný pohled ukáže uživateli celou veřejnou sadu', count($ma_user_public['monitors'] ?? []), count($ma_public_ids));
[, $ma_anon, $ma_anon_raw] = api_get($base, 'action=monitors');
check('anonym dostane veřejný pohled na veřejnou sadu', count($ma_anon['monitors'] ?? []), count($ma_public_ids));
check_false('veřejný pohled neukáže názvy procesů', str_contains($ma_anon_raw, 'tajny-proces'));
check_false('veřejný pohled neukáže názvy rozhraní', str_contains($ma_anon_raw, 'pppoe-wan'));
$ma_anon_router = null;
foreach ($ma_anon['monitors'] ?? [] as $m) {
    if ((int)$m['id'] === 2) { $ma_anon_router = $m; }
}
check('veřejný pohled nechá verzi, kterou karta ukazuje', $ma_anon_router['details']['version'] ?? null, '1.2.3');
check_true('veřejný pohled neukáže cíle monitorů', array_key_exists('target', $ma_anon_router ?? []) && $ma_anon_router['target'] === null);
[, , $ma_admin_raw] = api_get_auth($base, 'action=monitors', $cookie_jar);
check_true('admin procesy v aplikaci vidí', str_contains($ma_admin_raw, 'tajny-proces'));

[, $ma_own] = api_get_auth($base, 'action=metric_series&monitor_id=1&metric=response_time&period=24h', $jar3);
check_false('přiřazený monitor se uživateli otevře', isset($ma_own['error']));
[, , $ma_other_raw] = api_get_auth($base, 'action=metric_series&monitor_id=2&metric=cpu&period=24h', $jar3);
[, , $ma_missing_raw] = api_get_auth($base, 'action=metric_series&monitor_id=999999&metric=cpu&period=24h', $jar3);
check('cizí monitor zůstane zavřený i po přiřazení jiného', $ma_other_raw, $ma_missing_raw);
[$ma_other_pt] = api_get_auth($base, 'action=process_top&monitor_id=2', $jar3);
check('procesy cizího monitoru uživatel nedostane', $ma_other_pt, 404);
[$ma_anon_series] = api_get($base, 'action=metric_series&monitor_id=1&metric=response_time&period=24h');
check('anonym grafy monitoru nedostane', $ma_anon_series, 401);
[, $ma_user_du] = api_get_auth($base, 'action=daily_uptime&days=7', $jar3);
check_true('denní dostupnost uživatele nese jeho monitor', isset($ma_user_du['series']['1']) || isset($ma_user_du['series'][1]));
check_false('denní dostupnost uživatele nenese cizí monitor', isset($ma_user_du['series']['2']) || isset($ma_user_du['series'][2]));
// Both sides are checked, so an empty list or a renamed key cannot pass as private.
[, $ma_admin_ev] = api_get_auth($base, 'action=events&monitor_id=1&limit=50', $cookie_jar);
check_true(
    'admin u událostí cíl kontroly vidí',
    array_filter($ma_admin_ev['events'] ?? [], fn($e) => ($e['target'] ?? null) === 'https://example.com') !== []
);
[$ma_anon_ev_code, $ma_anon_ev] = api_get($base, 'action=events&monitor_id=1&limit=50');
check('anonym dostane veřejné události', $ma_anon_ev_code, 200);
check_true('veřejné události nejsou prázdné', count($ma_anon_ev['events'] ?? []) > 0);
check_true(
    'veřejné události nenesou cíl kontroly',
    array_filter($ma_anon_ev['events'] ?? [], fn($e) => !array_key_exists('target', $e) || $e['target'] !== null) === []
);
[$ma_anon_dl] = api_get($base, 'action=dashboard_layout');
check('anonym rozložení dashboardu nedostane', $ma_anon_dl, 401);

// A list of the newest failures is the last minutes of one long outage. What
// failed before it was gone from the bell and from the public page until the
// log forgot that outage, also when it was over. So the failures before a long
// outage are read again. With starts=1, which the bell and the public page
// send, every outage has its first failed check in the answer too, and so has
// a router that fell silent and is still down behind them all. A paused monitor
// is not down now, so nothing is looked up for it.
$bs_now = time();
$bs_at = fn (int $minutes): string => date('Y-m-d H:i:s', $bs_now - $minutes * 60);
$bs_ids = [1921, 1922, 1923, 1924, 1925];
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, last_status_change) VALUES
            (1921, 'Web v dlouhém výpadku', 'web', 'https://example.com/long', 'down', 'Test', '" . $bs_at(60) . "'),
            (1922, 'Router bez hlášení', 'openwrt', '', 'down', 'Test', '" . $bs_at(4320) . "'),
            (1923, 'Pozastavený ve výpadku', 'web', 'https://example.com/off', 'paused', 'Test', '" . $bs_at(7200) . "'),
            (1924, 'Web po dlouhém výpadku', 'web', 'https://example.com/was', 'up', 'Test', '" . $bs_at(630) . "'),
            (1925, 'Web po dvou výpadcích', 'web', 'https://example.com/two', 'up', 'Test', '" . $bs_at(1988) . "')");
$bs_ins = $pdo->prepare('INSERT INTO monitor_logs (monitor_id, status, checked_at, source) VALUES (?, ?, ?, ?)');
// An outage of a monitor: the check that passed before it, its failures, the one that passed after it.
$bs_outage = function (int $monitor, int $first, int $last, bool $over = true) use ($bs_ins, $bs_at): void {
    $bs_ins->execute([$monitor, 'up', $bs_at($first + 1), 'cron']);
    for ($i = $first; $i >= $last; $i--) {
        $bs_ins->execute([$monitor, 'down', $bs_at($i), 'cron']);
    }
    if ($over) {
        $bs_ins->execute([$monitor, 'up', $bs_at($last - 1), 'cron']);
    }
};
try {
    $bs_outage(1923, 7200, 7200, false);
    $bs_outage(1924, 5000, 5000);
    $bs_outage(1922, 4320, 4320, false);
    $bs_outage(1925, 3000, 2989);
    $bs_outage(1925, 2000, 1989);
    $bs_outage(1921, 1000, 998);
    $bs_outage(1924, 700, 631);
    // A remote probe neither starts an outage nor ends one.
    $bs_ins->execute([1921, 'up', $bs_at(62), 'cron']);
    $bs_ins->execute([1921, 'down', $bs_at(61), 'probe']);
    for ($i = 60; $i >= 1; $i--) {
        $bs_ins->execute([1921, 'down', $bs_at($i), 'cron']);
        if ($i === 45) {
            $bs_ins->execute([1921, 'up', $bs_at($i), 'probe']);
        }
    }
    $pdo->exec("DELETE FROM monitor_users WHERE user_id = {$su_new_id}");
    foreach ($bs_ids as $bs_id) {
        $pdo->exec("INSERT INTO monitor_users (monitor_id, user_id) VALUES ({$bs_id}, {$su_new_id})");
    }
    // The outages in an answer as the app groups them, newest first: monitor,
    // minutes ago of its oldest and its newest failure there, whether it is over.
    $bs_outages = function (string $query, string $jar) use ($base, $bs_now, $bs_ids): array {
        [$code, $answer] = api_get_auth($base, $query, $jar);
        if (!is_array($answer['events'] ?? null)) {
            return ["HTTP {$code}"];
        }
        $out = [];
        foreach ($answer['events'] as $e) {
            if (!in_array($e['monitorId'] ?? 0, $bs_ids, true) || ($e['isDown'] ?? false) !== true) {
                continue;
            }
            $minutes = (int)round(($bs_now - strtotime((string)$e['timeIso'])) / 60);
            $key = $e['monitorId'] . ' ' . ($e['outageEnd'] ?? '');
            $out[$key] = [(int)$e['monitorId'], $minutes, $out[$key][2] ?? $minutes, $e['outageEnd'] !== null];
        }
        return array_values($out);
    };
    check('dlouhý výpadek nevytlačí ze seznamu ty před ním, ať trvá, nebo skončil', $bs_outages('action=events&limit=10', $jar3), [
        [1921, 10, 1, false], [1924, 640, 631, true], [1921, 1000, 998, true], [1925, 1995, 1989, true], [1925, 2998, 2989, true],
    ]);
    check('se starts=1 má každý výpadek svůj začátek a tichý router svůj řádek', $bs_outages('action=events&limit=10&starts=1', $jar3), [
        [1921, 60, 1, false], [1924, 700, 631, true], [1921, 1000, 998, true], [1925, 2000, 1989, true], [1925, 3000, 2989, true],
        [1922, 4320, 4320, false],
    ]);
    check('dotaz na jeden monitor je na tom stejně', $bs_outages('action=events&monitor_id=1921&limit=10&starts=1', $cookie_jar),
        [[1921, 60, 1, false], [1921, 1000, 998, true]]);
    check('když se výpadek vejde celý, starší se nepřidávají', [
        $bs_outages('action=events&monitor_id=1925&limit=12', $cookie_jar), $bs_outages('action=events&monitor_id=1925&limit=11', $cookie_jar),
    ], [[[1925, 2000, 1989, true]], [[1925, 1999, 1989, true], [1925, 2999, 2989, true]]]);
    // The newest failures of the whole fleet are all there, the older ones come on top.
    $bs_newest = array_map('intval', $pdo->query("SELECT l.id FROM monitor_logs l JOIN monitors m ON m.id = l.monitor_id
        WHERE l.status IN ('down', 'warning') AND (l.source IS NULL OR l.source <> 'probe') AND m.archived_at IS NULL
        ORDER BY l.checked_at DESC, l.id DESC LIMIT 50")->fetchAll(PDO::FETCH_COLUMN));
    $bs_answer = array_column(api_get_auth($base, 'action=events&limit=50', $cookie_jar)[1]['events'] ?? [], 'id');
    check('nejnovějších padesát selhání v seznamu nechybí', [count($bs_newest), array_diff($bs_newest, $bs_answer)], [50, []]);
    // An OK check that alert_confirm_recoveries did not accept: the state stays
    // down, but the outages in the list are cut there, so the start is too.
    $pdo->prepare("UPDATE monitor_logs SET status = 'up' WHERE monitor_id = 1921 AND source = 'cron' AND checked_at = ?")->execute([$bs_at(30)]);
    check('nepotvrzené obnovení: výpadek, který trvá, začíná až za ním, a ten před ním má taky svůj začátek',
        $bs_outages('action=events&monitor_id=1921&limit=10&starts=1', $cookie_jar),
        [[1921, 29, 1, false], [1921, 60, 31, true], [1921, 1000, 998, true]]);
    $pdo->exec("DELETE FROM monitor_users WHERE monitor_id <> 1922 AND monitor_id IN (" . implode(',', $bs_ids) . ')');
    check('uživatel s přiřazeným routerem uvidí jen ten', $bs_outages('action=events&limit=10&starts=1', $jar3), [[1922, 4320, 4320, false]]);
    $pdo->exec('DELETE FROM monitor_users WHERE monitor_id = 1922');
    check('a bez přiřazení o výpadcích neví', $bs_outages('action=events&limit=10&starts=1', $jar3), []);
} finally {
    $bs_in = implode(',', $bs_ids);
    $pdo->exec("DELETE FROM monitor_users WHERE monitor_id IN ({$bs_in})");
    $pdo->exec("INSERT IGNORE INTO monitor_users (monitor_id, user_id) VALUES (1, {$su_new_id})");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id IN ({$bs_in})");
    $pdo->exec("DELETE FROM monitors WHERE id IN ({$bs_in})");
}

// --- What leaked around the lists: pages, summaries, texts -----------------
$page_get = function (string $path, ?string $jar = null) use ($base): array {
    $ch = curl_init($base . $path);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEFILE] = $jar;
        $opts[CURLOPT_COOKIEJAR] = $jar;
    }
    curl_setopt_array($ch, $opts);
    $body = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
};


// Incident updates carried the check reason and the operator's name.
$pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('Výpadek: Router bez metrik', 'major', 'investigating', 2)");
$pi_id = (int)$pdo->lastInsertId();
$pi_upd = $pdo->prepare("INSERT INTO incident_updates (incident_id, status, message) VALUES (?, 'investigating', ?)");
$pi_upd->execute([$pi_id, 'Automaticky detekován výpadek. Důvod: Chybí běžící proces: tajny-proces']);
$pi_upd->execute([$pi_id, 'Incident převzal: operator-jmeno']);
$pi_upd->execute([$pi_id, '[operator-jmeno] Měníme zdroj']);
// Since the column automatic the app's words are in English as well, with the
// same reason and the same name.
$pi_both = $pdo->prepare('INSERT INTO incident_updates (incident_id, status, automatic, message, message_en) VALUES (?, ?, ?, ?, ?)');
$pi_both->execute([$pi_id, 'investigating', 1, 'Incident převzal: operator-jmeno', 'Taken over by operator-jmeno']);
$pi_both->execute([$pi_id, 'investigating', 1, 'Automaticky detekován výpadek. Důvod: tajny-proces', 'Outage detected automatically. Reason: tajny-proces']);
$pi_both->execute([$pi_id, 'identified', 0, '[operator-jmeno] Známe příčinu', '[operator-jmeno] We know the cause']);
$pdo->prepare("UPDATE incidents SET acknowledged_by = 'operator-jmeno', acknowledged_at = '2026-07-10 08:30:00', created_at = '2026-07-10 08:00:00' WHERE id = ?")
    ->execute([$pi_id]);
[, $pi_anon, $pi_anon_raw] = api_get($base, 'action=incidents&scope=public');
$pi_row = array_column($pi_anon['manualIncidents'] ?? [], null, 'id')[$pi_id] ?? [];
check('veřejná aktualizace řekne, jestli ji napsal člověk',
    array_column($pi_row['updates'] ?? [], 'automatic', 'message'),
    ['Automaticky detekován výpadek.' => true, 'Incident převzat.' => true, 'Měníme zdroj' => false, 'Známe příčinu' => false]);
check('anglicky veřejná aktualizace nese jen slova člověka',
    array_column($pi_row['updates'] ?? [], 'messageEn'), [null, null, null, null, null, 'We know the cause']);
check_false('že je incident na stavové stránce, veřejná odpověď neříká', array_key_exists('onStatusPage', $pi_row));
// The page counts "how long ago" from these, the times beside them have no zone.
check('časy incidentu jsou i se zónou',
    [$pi_row['createdAtIso'] ?? null, $pi_row['acknowledgedAtIso'] ?? null, $pi_row['resolvedAtIso'] ?? 'nic'],
    [date('c', strtotime('2026-07-10 08:00:00')), date('c', strtotime('2026-07-10 08:30:00')), 'nic']);
$pi_times = array_map(fn($at) => date('c', strtotime($at)),
    $pdo->query("SELECT created_at FROM incident_updates WHERE incident_id = {$pi_id} ORDER BY created_at")->fetchAll(PDO::FETCH_COLUMN));
$pi_iso = array_column($pi_row['updates'] ?? [], 'atIso');
sort($pi_iso);
check('i čas každé aktualizace', [count($pi_iso), $pi_iso], [6, $pi_times]);
check_true('veřejná aktualizace nese text poznámky', str_contains($pi_anon_raw, 'Měníme zdroj'));
check_false('veřejná aktualizace nenese důvod kontroly', str_contains($pi_anon_raw, 'tajny-proces'));
check_false('veřejná aktualizace nejmenuje operátora', str_contains($pi_anon_raw, 'operator-jmeno'));
[, , $pi_admin_raw] = api_get_auth($base, 'action=incidents', $cookie_jar);
check_true('admin vidí, kdo incident převzal', str_contains($pi_admin_raw, 'operator-jmeno'));
$pdo->prepare("DELETE FROM incident_updates WHERE incident_id = ?")->execute([$pi_id]);
$pdo->prepare("DELETE FROM incidents WHERE id = ?")->execute([$pi_id]);

// An outage whose incident gets closed while the monitor is still down. Closing
// the record used to leave the outage on the page with no incident behind it:
// no notes, no acknowledge, nothing for the escalation to find - and its
// duration restarted with every check, because cron writes a 'down' log each
// cycle and the card read the newest one.
$pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, last_status_change)
            VALUES (96, 'Router s trvajícím výpadkem', 'openwrt', '10.0.0.96', 'down', 'Síť', DATE_SUB(NOW(), INTERVAL 3 HOUR))");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at) VALUES (96, 'down', 'Agent routeru neodpovídá', DATE_SUB(NOW(), INTERVAL 3 HOUR))");
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at) VALUES (96, 'down', 'Agent routeru neodpovídá', NOW())");
$pdo->exec("INSERT INTO incidents (title, impact, status, monitor_id) VALUES ('Výpadek: Router s trvajícím výpadkem', 'major', 'investigating', 96)");
$oi_id = (int)$pdo->lastInsertId();

$oi_find = function (array $payload): ?array {
    foreach ($payload['incidents'] ?? [] as $row) {
        if ((int)($row['monitor_id'] ?? 0) === 96) {
            return $row;
        }
    }
    return null;
};

[, $oi_list] = api_get_auth($base, 'action=incidents', $cookie_jar);
$oi_row = $oi_find($oi_list);
check_true('trvající výpadek je v seznamu', $oi_row !== null);
$oi_start = $oi_row !== null ? DateTime::createFromFormat('d.m.Y H:i:s', (string)$oi_row['started_at']) : false;
check_true(
    'začátek výpadku je pád monitoru, ne poslední kontrola',
    $oi_start !== false && (time() - $oi_start->getTimestamp()) > 7000
);
// R275: the duration goes out in seconds. It was Czech text in the wrong
// forms ("1 dní, 2 hodin") that an English page printed as it came.
// R55: a check that stored no reason got a made-up one, in Czech only.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at) VALUES (96, 'down', NULL, NOW())");
[, $oi_noreason] = api_get_auth($base, 'action=incidents', $cookie_jar);
$oi_nr = $oi_find($oi_noreason);
check('výpadek bez zaznamenaného důvodu má důvod null, ne vymyšlený',
    is_array($oi_nr) && array_key_exists('reason', $oi_nr) ? $oi_nr['reason'] : 'chybí', null);
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 96 AND error_message IS NULL");
check_true('délka výpadku je v sekundách, ne český text',
    is_int($oi_row['duration_secs'] ?? null) && $oi_row['duration_secs'] > 10000 && !array_key_exists('duration_text', $oi_row ?? []));
// A silent router has a single row of its outage, and the log keeps 30 days.
// After that the outage was gone from the list, though the router still was.
$pdo->exec("UPDATE monitors SET last_status_change = NOW() - INTERVAL 40 DAY WHERE id = 96");
$pdo->exec("UPDATE monitor_logs SET status = 'unknown' WHERE monitor_id = 96");
$oi_old = $oi_find(api_get_auth($base, 'action=incidents', $cookie_jar)[1]) ?? [];
check('výpadek starší než historie kontrol v seznamu zůstane, jen bez důvodu', [$oi_old['id'] ?? null, $oi_old['reason'] ?? null, intdiv($oi_old['duration_secs'] ?? 0, 86400),
    $oi_old['incidentId'] ?? null, $oi_old['monitor_name'] ?? null], [-96, null, 40, $oi_id, 'Router s trvajícím výpadkem']);
$pdo->exec("UPDATE monitor_logs SET status = 'down' WHERE monitor_id = 96");
$pdo->exec("UPDATE monitors SET last_status_change = NOW() - INTERVAL 3 HOUR WHERE id = 96");

[$oi_res_code, $oi_res] = api_post($base, 'action=incident_action', ['id' => $oi_id, 'op' => 'resolve'], $cookie_jar);
check('incident trvajícího výpadku jde uzavřít', $oi_res_code, 200);
check_true('uzavření řekne, že monitor je pořád nedostupný', !empty($oi_res['monitorStillDown']));

[, $oi_list2] = api_get_auth($base, 'action=incidents', $cookie_jar);
$oi_row2 = $oi_find($oi_list2);
check_true('výpadek zůstane v seznamu i po uzavření incidentu', $oi_row2 !== null);
check_true('a zůstane bez otevřeného incidentu', $oi_row2 !== null && $oi_row2['incidentId'] === null);

[$oi_new_code, $oi_new] = api_post(
    $base,
    'action=create_incident',
    ['title' => 'Výpadek: Router s trvajícím výpadkem', 'impact' => 'major', 'monitorId' => 96],
    $cookie_jar
);
check('k trvajícímu výpadku jde incident otevřít znovu', $oi_new_code, 200);
[, $oi_list3] = api_get_auth($base, 'action=incidents', $cookie_jar);
$oi_row3 = $oi_find($oi_list3);
check_true(
    'a karta výpadku na něj zase odkazuje',
    $oi_row3 !== null && (int)$oi_row3['incidentId'] === (int)($oi_new['id'] ?? 0)
);

[$oi_dup_code] = api_post(
    $base,
    'action=create_incident',
    ['title' => 'Druhý incident', 'monitorId' => 96],
    $cookie_jar
);
check('druhý otevřený incident k témuž monitoru neprojde', $oi_dup_code, 409);
[$oi_dup_code] = api_post($base, 'action=create_incident', ['monitorId' => 96, 'reopen' => true], $cookie_jar);
check('ani když se výpadek otevírá znovu', $oi_dup_code, 409);
[$oi_missing_code] = api_post(
    $base,
    'action=create_incident',
    ['title' => 'Incident bez monitoru', 'monitorId' => 999999],
    $cookie_jar
);
check('incident k neexistujícímu monitoru neprojde', $oi_missing_code, 404);

// "The service runs" over a monitor that is down would be a lie to the visitors.
foreach (['watching', 'solved'] as $oi_say) {
    foreach (['note', 'resolve'] as $oi_op) {
        [$oi_lie_code] = api_post($base, 'action=incident_action', ['id' => (int)($oi_new['id'] ?? 0), 'op' => $oi_op, 'sentence' => $oi_say], $cookie_jar);
        check("nad výpadkem nejde říct, že služba běží: {$oi_say} přes {$oi_op}", $oi_lie_code, 409);
    }
}
check('incident zůstane otevřený a je v něm jen věta aplikace, že monitor je dole', $pdo->query("SELECT CONCAT(i.status, ' ', GROUP_CONCAT(u.automatic, ' ', u.message)) FROM incidents i
    LEFT JOIN incident_updates u ON u.incident_id = i.id WHERE i.id = " . (int)($oi_new['id'] ?? 0) . ' GROUP BY i.id')->fetchColumn(),
    'investigating 1 Monitor je v tuto chvíli nedostupný.');

// What the buttons write by themselves is the app's, a note is somebody's,
// also one that begins with the app's own sentence.
foreach ([
    ['op' => 'ack'],
    ['op' => 'postmortem', 'postmortem' => 'Vadný disk'],
    ['op' => 'note', 'message' => 'Postmortem doplněn. Příčinou byl vadný disk.'],
    ['op' => 'postmortem', 'postmortem' => ''],
    ['op' => 'resolve'],
] as $oi_press) {
    [$oi_press_code] = api_post($base, 'action=incident_action', ['id' => (int)($oi_new['id'] ?? 0)] + $oi_press, $cookie_jar);
    check('akce nad incidentem projde: ' . $oi_press['op'], $oi_press_code, 200);
}
[, $oi_said] = api_get_auth($base, 'action=incidents', $cookie_jar);
$oi_updates = (array_column($oi_said['manualIncidents'] ?? [], null, 'id')[(int)($oi_new['id'] ?? 0)] ?? [])['updates'] ?? [];
check('co napsala tlačítka, je zpráva aplikace, poznámka je zpráva člověka',
    array_column($oi_updates, 'automatic'), [true, true, true, false, true, true]);
check('zpráva aplikace je v obou jazycích, slova člověka tak, jak je napsal',
    array_column($oi_updates, 'messageEn'), ['The monitor is down at this moment.', 'Taken over by admin', '[admin] Postmortem added.', null,
        '[admin] Postmortem removed.', '[admin] Incident closed by hand. The monitor was still down at that moment.']);
[$oi_late_code] = api_post($base, 'action=incident_action', ['id' => (int)($oi_new['id'] ?? 0), 'op' => 'ack'], $cookie_jar);
check('uzavřený incident už nejde převzít', $oi_late_code, 409);
check_false('router na stavové stránce není a odpověď to správci řekne',
    (array_column($oi_said['manualIncidents'] ?? [], null, 'id')[(int)($oi_new['id'] ?? 0)] ?? [])['onStatusPage'] ?? true);
// Only who can send them gets the ready sentences.
[, $oi_user] = api_get_auth($base, 'action=incidents', $jar3);
check('běžný uživatel hotové věty nedostane, správce ano',
    [is_array($oi_user['manualIncidents'] ?? null), array_key_exists('sentences', $oi_user ?? []), count($oi_said['sentences'] ?? [])], [true, false, 5]);

// The outage goes on and its record is closed: the second one is the app's
// again, as the first was, and nobody has said a word yet.
[$oi_again_code, $oi_again] = api_post($base, 'action=create_incident', ['monitorId' => 96, 'reopen' => true, 'title' => 'jen jméno od stránky'], $cookie_jar);
$oi_second = $pdo->query('SELECT i.title, i.impact, i.status, i.acknowledged_by, u.automatic, u.message, u.message_en FROM incidents i
    JOIN incident_updates u ON u.incident_id = i.id WHERE i.id = ' . (int)($oi_again['id'] ?? 0))->fetchAll();
check('znovu otevřený incident pojmenuje a začne server', [$oi_again_code, $oi_second], [200, [[
    'title' => 'Výpadek: Router s trvajícím výpadkem', 'impact' => 'major', 'status' => 'investigating', 'acknowledged_by' => null,
    'automatic' => 1, 'message' => 'Incident znovu otevřen, monitor je stále nedostupný.', 'message_en' => 'Incident reopened, the monitor is still down.',
]]]);
// Somebody's last word stays theirs, that the monitor was still down is the app's.
api_post($base, 'action=incident_action', ['id' => (int)($oi_again['id'] ?? 0), 'op' => 'resolve', 'note' => 'Router vypínáme.'], $cookie_jar);
check('poslední slovo člověka a poznámka aplikace jsou dvě zprávy',
    $pdo->query('SELECT automatic, message FROM incident_updates WHERE incident_id = ' . (int)($oi_again['id'] ?? 0) . ' ORDER BY id DESC LIMIT 2')->fetchAll(PDO::FETCH_KEY_PAIR),
    [1 => '[admin] Incident uzavřen ručně. Monitor byl v tu chvíli stále nedostupný.', 0 => '[admin] Router vypínáme.']);
$pdo->exec("UPDATE monitors SET status = 'up' WHERE id = 96");
[$oi_up_code] = api_post($base, 'action=create_incident', ['monitorId' => 96, 'reopen' => true], $cookie_jar);
check('když monitor zase běží, není co otevírat', $oi_up_code, 409);

// An announcement is no incident. It has an end, which is a moment with its
// zone, and is gone after it without anybody closing it.
$an_iso = fn (int $at): string => gmdate('Y-m-d\\TH:i:s', $at) . '.000Z';
$an_ok = ['message' => 'V neděli <b>stěhujeme</b> server.', 'messageEn' => 'We are moving the server on Sunday.', 'kind' => 'info', 'endsAt' => $an_iso(time() + 3600)];
$an_send = fn (array $body, string $op = 'save'): array => api_post($base, "action=announcement_{$op}", $body, $cookie_jar);
$an_public = fn (): array => api_get($base, 'action=incidents&scope=public')[1]['announcements'] ?? ['chybí'];
$an_feed = function (string $query = '') use ($base): array {
    $feed = simplexml_load_string(bk_raw_request($base . '/rss.php' . $query)[2]);
    $found = [];
    foreach ($feed === false ? [] : $feed->channel->item as $item) {
        if (str_starts_with((string)$item->guid, 'announcement-')) {
            $found[(string)$item->guid] = [(string)$item->title, (string)$item->description];
        }
    }
    return $found;
};
foreach ([
    'bez textu' => ['message' => "  \n"],
    'delší než 500 znaků' => ['message' => str_repeat('ř', 501)],
    's delším anglickým textem' => ['messageEn' => str_repeat('a', 501)],
    'neznámého druhu' => ['kind' => 'danger'],
    'bez konce' => ['endsAt' => null],
    's koncem bez časové zóny' => ['endsAt' => date('Y-m-d\\TH:i', time() + 3600)],
    's koncem v minulosti' => ['endsAt' => $an_iso(time() - 60)],
    's koncem za víc než rok' => ['endsAt' => $an_iso(time() + 367 * 86400)],
] as $an_name => $an_bad) {
    check("oznámení {$an_name} neprojde", $an_send($an_bad + $an_ok)[0], 400);
}
check('a žádné nevzniklo', $an_public(), []);
$an_incidents = (int)$pdo->query('SELECT COUNT(*) FROM incidents')->fetchColumn();
// 500 letters are allowed, also when they take more bytes.
[$an_code, $an_new] = $an_send(['message' => str_repeat('ř', 500)] + $an_ok);
$an_long = (int)($an_new['id'] ?? 0);
[$an_code2, $an_new] = $an_send($an_ok);
$an_id = (int)($an_new['id'] ?? 0);
$an_seen = $an_public();
check('běží obě, novější první', [$an_code, $an_code2, array_column($an_seen, 'id')], [200, 200, [$an_id, $an_long]]);
check('návštěvník čte text v obou jazycích, od kdy a do kdy, ne kdo ho napsal', $an_seen[0] ?? null, [
    'id' => $an_id, 'message' => $an_ok['message'], 'messageEn' => $an_ok['messageEn'], 'kind' => 'info',
    'createdAtIso' => date('c', strtotime((string)$pdo->query("SELECT created_at FROM announcements WHERE id = {$an_id}")->fetchColumn())),
    'endsAtIso' => date('c', strtotime($an_ok['endsAt'])),
]);
[, $an_admin] = api_get_auth($base, 'action=incidents', $cookie_jar);
[, $an_user] = api_get_auth($base, 'action=incidents', $jar3);
check('kdo oznámení napsal, vidí jen správce',
    [($an_admin['announcements'][0] ?? [])['createdBy'] ?? null, count($an_user['announcements'] ?? []), array_column($an_user['announcements'] ?? [], 'createdBy')],
    ['admin', 2, []]);
check('oznámení není incident', (int)$pdo->query('SELECT COUNT(*) FROM incidents')->fetchColumn(), $an_incidents);
check('v RSS je česky i anglicky, s textem beze změny', [$an_feed()["announcement-{$an_id}"] ?? null, $an_feed('?lang=en')["announcement-{$an_id}"] ?? null], [
    ['[Oznámení] ' . $an_ok['message'], $an_ok['message']],
    ['[Announcement] ' . $an_ok['messageEn'], $an_ok['messageEn']],
]);
// Changed while it runs: the same one, said since the same moment.
[$an_code] = $an_send(['id' => $an_id, 'message' => 'Stěhujeme už v sobotu.', 'messageEn' => '', 'kind' => 'warning'] + $an_ok);
$an_after = $an_public()[0] ?? [];
check('úprava změní text, druh i angličtinu, ne začátek', [$an_code, $an_after['id'] ?? null, $an_after['message'] ?? null, $an_after['messageEn'] ?? 'nic', $an_after['kind'] ?? null, $an_after['createdAtIso'] ?? null],
    [200, $an_id, 'Stěhujeme už v sobotu.', 'nic', 'warning', $an_seen[0]['createdAtIso'] ?? null]);
check('bez angličtiny nese RSS první text i anglicky', $an_feed('?lang=en')["announcement-{$an_id}"] ?? null, ['[Notice] Stěhujeme už v sobotu.', 'Stěhujeme už v sobotu.']);
check('neznámé oznámení nejde upravit ani ukončit', [$an_send(['id' => 999999] + $an_ok)[0], $an_send(['id' => 999999], 'end')[0]], [404, 404]);
// Its time comes: nobody pressed anything and it is nowhere.
$pdo->exec("UPDATE announcements SET ends_at = NOW() WHERE id = {$an_id}");
[, $an_admin] = api_get_auth($base, 'action=incidents', $cookie_jar);
check('po svém konci zmizí všude samo', [array_column($an_public(), 'id'), array_column($an_admin['announcements'] ?? [], 'id'), isset($an_feed()["announcement-{$an_id}"])],
    [[$an_long], [$an_long], false]);
check('úpravou ho nejde vzkřísit', $an_send(['id' => $an_id] + $an_ok)[0], 409);
check('ukončit dřív jde hned, a podruhé to nevadí', [$an_send(['id' => $an_long], 'end')[0], $an_public(), $an_send(['id' => $an_long], 'end')[0]], [200, [], 200]);
check('protokol si pamatuje, kdo co oznámil a ukončil', $pdo->query("SELECT action, COUNT(*) FROM audit_log WHERE action LIKE 'announcement%' GROUP BY action ORDER BY action")->fetchAll(PDO::FETCH_KEY_PAIR),
    ['announcement_created' => 2, 'announcement_ended' => 1, 'announcement_updated' => 1]);
$pdo->exec('DELETE FROM announcements');

$pdo->exec("DELETE FROM incident_updates WHERE incident_id IN (SELECT id FROM incidents WHERE monitor_id = 96)");
$pdo->exec("DELETE FROM incidents WHERE monitor_id = 96");
$pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 96");
$pdo->exec("DELETE FROM monitors WHERE id = 96");
// The explicit id moved the counter to 97, so the next monitor created without
// an id took 97 and the archive fixture below collided with it. InnoDB lowers a
// counter set below the highest id to that id + 1 - back to where it was.
$pdo->exec("ALTER TABLE monitors AUTO_INCREMENT = 1");

// A failure text named the host it could not resolve.
$pdo->exec("INSERT INTO monitor_logs (monitor_id, status, response_time, error_message, checked_at) VALUES (1, 'down', NULL, 'cURL chyba: Could not resolve host: tajny-host.internal', DATE_SUB(NOW(), INTERVAL 5 SECOND))");
$pr_log = (int)$pdo->lastInsertId();
[, , $pr_anon_raw] = api_get($base, 'action=events&monitor_id=1&limit=50');
check_false('veřejná událost nejmenuje hostitele z chyby', str_contains($pr_anon_raw, 'tajny-host'));
check_true('ale řekne, že selhal překlad adresy', str_contains($pr_anon_raw, 'Adresu se nepodařilo přeložit'));
[, , $pr_admin_raw] = api_get_auth($base, 'action=events&monitor_id=1&limit=50', $cookie_jar);
check_true('admin celou chybu vidí', str_contains($pr_admin_raw, 'tajny-host'));
$pdo->prepare("DELETE FROM monitor_logs WHERE id = ?")->execute([$pr_log]);

// The dashboard summary counted the whole fleet for a user.
[, $ps_user] = api_get_auth($base, 'action=public_status', $jar3);
check('souhrn v aplikaci počítá jen přiřazené monitory', $ps_user['totalMonitors'] ?? null, 1);
check_false('uzly v aplikaci uživatele nenesou cizí monitor', in_array('Router bez metrik', array_column($ps_user['nodes'] ?? [], 'name'), true));
[, $ps_user_pub] = api_get_auth($base, 'action=public_status&scope=public', $jar3);
check('veřejný souhrn počítá veřejnou sadu', $ps_user_pub['totalMonitors'] ?? null, count($ma_public_ids));
[, $ps_anon] = api_get($base, 'action=public_status');
check('anonym dostane souhrn veřejné sady', $ps_anon['totalMonitors'] ?? null, count($ma_public_ids));
check_true('a v uzlech i zveřejněný router', in_array('Router bez metrik', array_column($ps_anon['nodes'] ?? [], 'name'), true));
// Back to the type's default: the router is off the public page again.
$pdo->exec("UPDATE monitors SET is_public = NULL WHERE id = 2");

// Admin-only diagnostics checked only for a login.
[$hl_user_code] = $page_get('/health.php?format=json', $jar3);
check('diagnostika schématu běžnému uživateli zůstane zavřená', $hl_user_code, 403);
// The browser view, not only ?format=json: it used to end in a fatal error at
// the <head> (a constant of functions.php, which health.php does not load).
[$hl_code, $hl_html] = $page_get('/health.php', $cookie_jar);
check('health.php v prohlížeči se vykreslí celá, s výsledky kontrol', [
    $hl_code, str_starts_with($hl_html, '<!DOCTYPE html>'), str_contains($hl_html, 'DB connection'),
    str_contains($hl_html, 'kontrol prošlo'), str_contains($hl_html, '</html>'), str_contains($hl_html, 'Fatal error'),
], [200, true, true, true, true, false]);
check_true('a nic si nebere odjinud, musí se otevřít, i když zbytek webu nejde',
    !preg_match('~<(?:link[^>]+rel="stylesheet"|script)~i', $hl_html));
[$hl_code, $hl_html] = $page_get('/health.php');
check('bez přihlášení nic neukáže', [$hl_code, str_contains($hl_html, 'DB connection')], [403, false]);

// monitor.php is an old address since D1: a 301 to the monitor's page in /app,
// the same for every visitor - an anonymous one learns nothing of which ids
// exist. A signed-in viewer is told when the monitor is missing or not theirs,
// by a 404 that is never stored.
$legacy_answer = function (string $path, ?string $jar = null) use ($base): array {
    $ch = curl_init($base . $path);
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $head = substr($raw, 0, (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE));
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $no_store = (bool)preg_match('/^cache-control:[^\r\n]*no-store/mi', $head);
    if ($code === 404) {
        return [404, $no_store];
    }
    $location = preg_match('/^location:\s*(\S+)/mi', $head, $lm) ? $lm[1] : null;
    return $code === 302 ? [302, $location, $no_store] : [$code, $location];
};
check('monitor.php: anonym jde stálým přesměrováním na monitor v /app', $legacy_answer('/monitor.php?id=1'), [301, '/app/infrastructure/1']);
check('i u id, které neexistuje: anonym nepozná, která id jsou', $legacy_answer('/monitor.php?id=999999'), [301, '/app/infrastructure/999999']);
check('uživatel k přiřazenému monitoru jde stejně', $legacy_answer('/monitor.php?id=1', $jar3), [301, '/app/infrastructure/1']);
check('cizí monitor uživateli: 404, která se neuloží', $legacy_answer('/monitor.php?id=2', $jar3), [404, true]);
check('neexistující monitor adminovi: 404, která se neuloží', $legacy_answer('/monitor.php?id=999999', $cookie_jar), [404, true]);
check('adresa bez platného id: 404', $legacy_answer('/monitor.php?id=x'), [404, true]);

// index.php is an old address since D1 too. The public page and a public
// status page move for good. A hidden page is the administrator's alone, by a
// 302 that is never stored, and anyone else gets the 404 a missing page gets.
// The metric page and the card old digest mails opened follow monitor.php.
$pdo->exec("DELETE FROM status_pages WHERE slug IN ('d1-verejna', 'd1-skryta')");
$pdo->exec("INSERT INTO status_pages (slug, title, is_public) VALUES ('d1-verejna', 'D1', 1), ('d1-skryta', 'D1 skrytá', 0)");
check('index.php: stálé přesměrování na veřejnou stránku v /app', $legacy_answer('/index.php'), [301, '/app/public']);
check('i s jiným dotazem (?lang=en)', $legacy_answer('/index.php?lang=en'), [301, '/app/public']);
check('veřejná stránka stavu jde za ní', $legacy_answer('/index.php?page=d1-verejna'), [301, '/app/public?page=d1-verejna']);
check('skrytá stránka anonymovi: 404 jako neexistující', $legacy_answer('/index.php?page=d1-skryta'), [404, true]);
check('skrytá stránka uživateli taky', $legacy_answer('/index.php?page=d1-skryta', $jar3), [404, true]);
check('neexistující stránka: 404', $legacy_answer('/index.php?page=d1-neni'), [404, true]);
check('skrytá stránka adminovi: dočasně a bez uložení', $legacy_answer('/index.php?page=d1-skryta', $cookie_jar),
    [302, '/app/public?page=d1-skryta', true]);
check('detail metriky: stránka metriky v /app', $legacy_answer('/index.php?view=metric&monitor=1&metric=cpu'),
    [301, '/app/infrastructure/1/metric/1/cpu']);
check('klíč, který /app nekreslí: stránka monitoru', $legacy_answer('/index.php?view=metric&monitor=1&metric=nic'), [301, '/app/infrastructure/1']);
check('karta ze starého souhrnu e-mailem: stránka monitoru', $legacy_answer('/index.php?expand=1'), [301, '/app/infrastructure/1']);
check('cizí monitor v detailu metriky uživateli: 404', $legacy_answer('/index.php?view=metric&monitor=2&metric=cpu', $jar3), [404, true]);
$pdo->exec("DELETE FROM status_pages WHERE slug IN ('d1-verejna', 'd1-skryta')");

// admin.php is an old address since D1 as well: its pages move to /app for
// good, a form post does nothing but go there, ?action=logout ends the
// session as it always did, and a password link keeps its token, by a 302
// that is never stored. The OAuth forwarding stays (checked with OAuth).
check('admin.php: stálé přesměrování do /app', $legacy_answer('/admin.php'), [301, '/app/']);
check('úprava monitoru a agent z veřejné stránky: stránka monitoru',
    [$legacy_answer('/admin.php?action=edit&id=5'), $legacy_answer('/admin.php?show_agent=7')],
    [[301, '/app/infrastructure/5'], [301, '/app/infrastructure/7']]);
check('úprava uživatele a audit log: /app/users',
    [$legacy_answer('/admin.php?action=edit_user&id=2'), $legacy_answer('/admin.php?view=audit_log')], [[301, '/app/users'], [301, '/app/users']]);
check('zapomenuté heslo a průvodce instalací: /app/setup',
    [$legacy_answer('/admin.php?action=forgot_password'), $legacy_answer('/admin.php?action=setup_wizard')], [[301, '/app/setup'], [301, '/app/setup']]);
check('náhled souhrnu: /app/reports', $legacy_answer('/admin.php?action=preview_monthly_digest'), [301, '/app/reports']);
check('odkaz na nastavení hesla: dočasně, bez uložení, s tokenem', $legacy_answer('/admin.php?action=set_password&token=abc123'),
    [302, '/app/set-password?token=abc123', true]);
$ap_ch = curl_init($base . '/admin.php');
curl_setopt_array($ap_ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'delete_monitor=1&id=1', CURLOPT_COOKIEFILE => $cookie_jar]);
$ap_raw = (string)curl_exec($ap_ch);
$ap_code = (int)curl_getinfo($ap_ch, CURLINFO_RESPONSE_CODE);
$ap_head = substr($ap_raw, 0, (int)curl_getinfo($ap_ch, CURLINFO_HEADER_SIZE));
check('formulář admin.php nic neprovede ani adminovi, jen pošle do /app', [$ap_code, preg_match('/^location:\s*(\S+)/mi', $ap_head, $ap_m) ? $ap_m[1] : null,
    (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE id = 1")->fetchColumn()], [303, '/app/', 1]);
$al_jar = tempnam(sys_get_temp_dir(), 'bk_test_al');
api_post($base, 'action=login', ['username' => 'admin', 'password' => $bk_test_admin_password], $al_jar, '');
[, $al_before] = api_get_auth($base, 'action=session', $al_jar);
$al_out = $legacy_answer('/admin.php?action=logout', $al_jar);
[, $al_after] = api_get_auth($base, 'action=session', $al_jar);
check('?action=logout odhlásí a otevře přihlášení', [$al_before['authenticated'] ?? null, $al_out, $al_after['authenticated'] ?? null],
    [true, [303, '/app/setup'], false]);
@unlink($al_jar);

// The role lived in the session: a demoted or deleted admin kept every right.
[$da_code] = api_post($base, 'action=save_user', ['username' => 'druhy_admin', 'email' => 'druhy@example.com', 'role' => 'admin', 'password' => 'DruhyAdmin123!'], $cookie_jar);
check('admin založí druhého admina', $da_code, 200);
$da_id = (int)$pdo->query("SELECT id FROM users WHERE username = 'druhy_admin'")->fetchColumn();
$jar4 = tempnam(sys_get_temp_dir(), 'bk_test_c4');
[$da_login] = api_post($base, 'action=login', ['username' => 'druhy_admin', 'password' => 'DruhyAdmin123!'], $jar4, '');
check('druhý admin se přihlásí', $da_login, 200);
[$da_users_code] = api_get_auth($base, 'action=users', $jar4);
check('jako admin seznam účtů dostane', $da_users_code, 200);
api_post($base, 'action=save_user', ['id' => $da_id, 'username' => 'druhy_admin', 'email' => 'druhy@example.com', 'role' => 'user', 'monitorIds' => []], $cookie_jar);
[$da_users_after] = api_get_auth($base, 'action=users', $jar4);
check('sesazený admin ve staré relaci práva ztratí', $da_users_after, 403);
[, $da_mon] = api_get_auth($base, 'action=monitors', $jar4);
check('a z monitorů v aplikaci nevidí nic', $da_mon['monitors'] ?? null, []);
api_post($base, 'action=delete_user', ['id' => $da_id], $cookie_jar);
[, $da_session] = api_get_auth($base, 'action=session', $jar4);
check_false('smazaný účet je ve staré relaci odhlášený', !empty($da_session['authenticated']));
@unlink($jar4);

// R158: nobody can appoint an admin without an admin, so the last one keeps the
// role. The others step aside for the test, leaving the one signed in here.
$la_row = $pdo->query("SELECT id, username, email FROM users WHERE username = 'admin'")->fetch();
$la_id = (int)$la_row['id'];
$la_others = array_map('intval', $pdo->query("SELECT id FROM users WHERE role = 'admin' AND id != {$la_id}")->fetchAll(PDO::FETCH_COLUMN));
if ($la_others) {
    $pdo->exec("UPDATE users SET role = 'user' WHERE id IN (" . implode(',', $la_others) . ')');
}
$la_demote = ['id' => $la_id, 'username' => $la_row['username'], 'email' => $la_row['email'], 'role' => 'user'];
$la_role = fn (): string => (string)$pdo->query("SELECT role FROM users WHERE id = {$la_id}")->fetchColumn();
[$la_code, $la_res] = api_post($base, 'action=save_user', $la_demote, $cookie_jar);
check('poslední admin o roli nepřijde', [$la_code, $la_role()], [409, 'admin']);
check_true('a odpověď řekne proč', str_contains((string)($la_res['error'] ?? ''), 'poslední administrátor'));
[$la_keep] = api_post($base, 'action=save_user', array_merge($la_demote, ['role' => 'admin']), $cookie_jar);
check('poslední admin si dál upraví vlastní údaje', $la_keep, 200);
[, $la_second] = api_post($base, 'action=save_user', ['username' => 'nahradni_admin', 'email' => 'nahradni@example.com', 'role' => 'admin', 'password' => 'NahradniAdmin123!'], $cookie_jar);
[$la_with_second] = api_post($base, 'action=save_user', $la_demote, $cookie_jar);
check('s druhým adminem může odejít', [$la_with_second, $la_role()], [200, 'user']);
$pdo->exec("UPDATE users SET role = 'admin' WHERE id = {$la_id}");
$pdo->prepare("DELETE FROM users WHERE id = ?")->execute([(int)($la_second['id'] ?? 0)]);
if ($la_others) {
    $pdo->exec("UPDATE users SET role = 'admin' WHERE id IN (" . implode(',', $la_others) . ')');
}

api_post($base, 'action=save_user', ['id' => $su_new_id, 'username' => 'audit_tester', 'email' => 'audit2@example.com', 'role' => 'user'], $cookie_jar);
check('uložení bez seznamu monitorů přiřazení nesmaže', $ma_users_of(), [1]);
api_post($base, 'action=save_user', ['id' => $su_new_id, 'username' => 'audit_tester', 'email' => 'audit2@example.com', 'role' => 'user', 'monitorIds' => []], $cookie_jar);
check('prázdný seznam přiřazení zruší', $ma_users_of(), []);
[, $ma_user_none] = api_get_auth($base, 'action=monitors', $jar3);
check('uživatel bez přiřazení nevidí v aplikaci nic', $ma_user_none['monitors'] ?? null, []);
$pdo->prepare("UPDATE monitors SET last_details = ? WHERE id = 2")->execute([$ma_details_before === false ? null : $ma_details_before]);
@unlink($jar3);

[$du_code] = api_post($base, 'action=delete_user', ['id' => $su_new_id], $cookie_jar);
check('delete_user účet skutečně smaže', $du_code, 200);
$su_gone_stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE id = ?");
$su_gone_stmt->execute([$su_new_id]);
check('řádek v DB zmizel', (int)$su_gone_stmt->fetchColumn(), 0);

if ($logged_in) {
    // --- Preset ---------------------------------------------------------
    [$code, $res] = api_post($base, 'action=save_preset', [
        'name' => 'Testovací preset',
        'serviceType' => 'web',
        'metrics' => ['ssl_card', 'headers'],
        'cpuThreshold' => 70,
        'ramThreshold' => '',
        'hddThreshold' => 0,
    ], $cookie_jar);
    check('save_preset vrací 200', $code, 200);
    $preset_id = (int)($res['id'] ?? 0);
    check_true('preset dostal id', $preset_id > 0);

    [$code, $plist] = api_get_auth($base, 'action=presets', $cookie_jar);
    $saved_preset = null;
    foreach (($plist['presets'] ?? []) as $p) {
        if ((int)$p['id'] === $preset_id) {
            $saved_preset = $p;
        }
    }
    check_true('preset je vidět v seznamu', $saved_preset !== null);
    check('preset si drží vybrané metriky', $saved_preset['metrics'] ?? null, ['ssl_card', 'headers']);
    check('vyplněný práh se uloží', $saved_preset['cpuThreshold'] ?? 'chybí', 70);
    // An empty field means "the preset does not govern this threshold" - it is not a zero.
    check_true('prázdný práh zůstává null', array_key_exists('ramThreshold', $saved_preset) && $saved_preset['ramThreshold'] === null);
    check('nulový práh se uloží jako nula', $saved_preset['hddThreshold'] ?? 'chybí', 0);

    // --- What somebody deleted meanwhile in another window ----------------
    // The save changed no row and the answer was "saved". The first of these
    // even left a new device behind.
    $gone = 9990001;
    $gone_sent = fn (int $id): array => [
        'save_monitor' => ['id' => $id, 'name' => 'Smazaný', 'type' => 'web', 'target' => 'https://example.com', 'new_asset_name' => 'Zařízení smazaného'],
        'import_discovered_service' => ['sourceMonitorId' => $id, 'name' => 'Smazaná služba', 'type' => 'web', 'target' => 'example.com'],
        'trigger_remote_action' => ['monitorId' => $id, 'action' => 'restart_wan'],
        'convert_to_agent_check' => ['id' => $id, 'process' => 'sshd'],
        'clear_monitor_history' => ['monitor_id' => $id, 'confirm_name' => 'Smazaný'],
        'create_incident' => ['monitorId' => $id, 'title' => 'Smazaný incident'],
        'save_annotation' => ['monitor_id' => $id, 'metric_key' => 'cpu', 'note' => 'Poznámka', 'timestamp' => date('c')],
        'heartbeat_info&regenerate=1&monitor_id=' . $id => [],
        'save_preset' => ['id' => $id, 'name' => 'Smazaný preset'],
        'save_status_page' => ['id' => $id, 'title' => 'Smazaná stránka'],
    ];
    $gone_audit = fn (int $id = 9990001): int => (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE target_id = {$id}")->fetchColumn();
    $gone_code = fn (string $action, array $body): int => api_post($base, "action={$action}", $body, $cookie_jar)[0];
    $gone_codes = fn (int $id): array => array_map($gone_code, array_keys($gone_sent($id)), $gone_sent($id));
    check('co mezitím někdo smazal, se neuloží a řekne se to', $gone_codes($gone), array_fill(0, 10, 404));
    check('nic po tom nezůstane, ani zařízení, ani řádek v auditu', [$gone_audit(),
        (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE name = 'Zařízení smazaného'")->fetchColumn(),
        (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE name LIKE 'Smazan%'")->fetchColumn()], [0, 0, 0]);
    check('smazat to podruhé nevadí, ale do auditu to nepatří',
        [$gone_code('delete_preset', ['id' => $gone]), $gone_code('delete_status_page', ['id' => $gone]), $gone_audit()], [200, 200, 0]);
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, category, archived_at) VALUES (9990002, 'Smazaný', 'heartbeat', '', 'up', 'Test', NOW())");
    check('ani co je v archivu, ten se jen čte', [...$gone_codes(9990002), $gone_audit(9990002)], [...array_fill(0, 8, 409), 404, 404, 0]);
    $pdo->exec('DELETE FROM monitors WHERE id = 9990002');
    // MySQL counts only the rows a save changed, so the number of them is no answer.
    $gone_page = ['title' => 'Beze změny', 'slug' => 'beze-zmeny', 'isPublic' => false];
    $gone_page['id'] = api_post($base, 'action=save_status_page', $gone_page, $cookie_jar)[1]['id'] ?? 0;
    $gone_preset = ['id' => $preset_id, 'name' => 'Testovací preset', 'serviceType' => 'web', 'metrics' => ['ssl_card', 'headers'], 'cpuThreshold' => 70, 'hddThreshold' => 0];
    check('uložit beze změny jde pořád', [$gone_code('save_preset', $gone_preset), $gone_code('save_preset', $gone_preset),
        $gone_code('save_status_page', $gone_page), $gone_code('save_status_page', $gone_page)], [200, 200, 200, 200]);
    $gone_code('delete_status_page', ['id' => $gone_page['id']]);
    check('smazání stránky v auditu je', $pdo->query("SELECT target_id FROM audit_log WHERE action = 'status_page_deleted' ORDER BY id DESC LIMIT 1")->fetchColumn(), $gone_page['id']);
    check('druhý preset stejného jména se odmítne s důvodem', array_slice(api_post($base, 'action=save_preset', ['name' => 'Testovací preset'], $cookie_jar), 0, 2),
        [400, ['error' => 'Preset s tímto názvem už existuje, zvolte jiný.']]);

    // --- Monitor: the preset and slowdown thresholds must survive a save ----
    [$code, $res] = api_post($base, 'action=save_monitor', [
        'name' => 'Zápisový test',
        'type' => 'web',
        'target' => 'https://example.com',
        'category' => 'Testy',
        'preset_id' => $preset_id,
        'latency_threshold_ms' => 750,
        'latency_threshold_mins' => 3,
    ], $cookie_jar);
    check('save_monitor vrací 200', $code, 200);
    $new_monitor_id = (int)($res['id'] ?? 0);
    // R218: a window that ends before it starts never applied and was saved.
    [$mw_code, $mw_res] = api_post($base, 'action=save_monitor', [
        'name' => 'Obrácené okno', 'type' => 'web', 'target' => 'https://example.com', 'category' => 'Testy',
        'maintenance' => 1, 'maintenance_start' => '2030-01-02 10:00:00', 'maintenance_end' => '2030-01-02 08:00:00',
    ], $cookie_jar);
    check('save_monitor s obráceným oknem údržby je 400 a nic neuloží',
        [$mw_code, (int)$pdo->query("SELECT COUNT(*) FROM monitors WHERE name = 'Obrácené okno'")->fetchColumn()], [400, 0]);
    check_true('a řekne proč', str_contains((string)($mw_res['error'] ?? ''), 'Konec údržby'));
    $mt_save = function (array $with) use ($base, $cookie_jar, $new_monitor_id): array {
        [$code, $res] = api_post($base, 'action=save_monitor', $with + ['id' => $new_monitor_id, 'name' => 'Zápisový test', 'type' => 'web',
            'target' => 'https://example.com', 'category' => 'Testy'], $cookie_jar);
        return [$code, $res['error'] ?? null];
    };
    $mt_row = fn (string $columns): array => $pdo->query("SELECT {$columns} FROM monitors WHERE id = {$new_monitor_id}")->fetch(PDO::FETCH_NUM);
    // Without an end nobody looked at the start, and the database refused it.
    check('začátek údržby, který není čas, se odmítne i bez konce', $mt_save(['maintenance' => 1, 'maintenance_start' => 'zítra ráno']), [400, 'Okno údržby má neplatné datum.']);
    $mt_from = time() + 3600;
    check('okno poslané i s pásmem se uloží v čase serveru', [$mt_save(['maintenance' => 1, 'maintenance_start' => gmdate('Y-m-d\TH:i:s\Z', $mt_from), 'maintenance_end' => gmdate('Y-m-d\TH:i:s\Z', $mt_from + 60)])[0],
        $mt_row('maintenance_start, maintenance_end')], [200, [date('Y-m-d H:i:s', $mt_from), date('Y-m-d H:i:s', $mt_from + 60)]]);
    // Of a type nobody checks the state would stay unknown for good.
    check('neznámý typ se odmítne a odpověď jmenuje ty známé', [$mt_save(['type' => 'dns']), $mt_save(['id' => 0, 'type' => 'dns'])],
        array_fill(0, 2, [400, "Typ monitoru 'dns' neznáme. Může to být: web, port, vps, openwrt, minecraft, teamspeak, discord, heartbeat, agent_service."]));
    $pdo->exec("UPDATE monitors SET type = 'dns' WHERE id = {$new_monitor_id}");
    check('monitor, který takový typ má, jde dál upravit', [$mt_save(['type' => 'dns', 'name' => 'Starý typ']), $mt_row('name, type')], [[200, null], ['Starý typ', 'dns']]);
    // The boxes of a website say nothing about a TeamSpeak.
    $mt_areas = fn (string $type, array $keys): array => [$mt_save(['type' => $type, 'enabled_metrics' => $keys])[0], $mt_row('enabled_metrics')[0]];
    check('u typu zůstane jen volba jeho vlastních oblastí', [$mt_areas('web', ['headers', 'ssl_card', 'quality']), $mt_areas('teamspeak', ['headers', 'ssl_card']), $mt_areas('port', ['headers'])],
        [[200, '["ssl_card","headers"]'], [200, null], [200, null]]);
    $mt_save(['preset_id' => $preset_id, 'latency_threshold_ms' => 750, 'latency_threshold_mins' => 3]);
    check_true('monitor dostal id', $new_monitor_id > 0);

    [$code, $mlist] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $saved_monitor = null;
    foreach (($mlist['monitors'] ?? []) as $m) {
        if ((int)$m['id'] === $new_monitor_id) {
            $saved_monitor = $m;
        }
    }
    check_true('nový monitor je v seznamu', $saved_monitor !== null);
    // Exactly this was the bug: the preset was lost on every save.
    check('preset zůstane přiřazený', $saved_monitor['presetId'] ?? 'chybí', $preset_id);
    check('práh zpomalení se uloží', $saved_monitor['latencyThresholdMs'] ?? 'chybí', 750);
    check('okno zpomalení se uloží', $saved_monitor['latencyThresholdMins'] ?? 'chybí', 3);

    // An edit must not knock out the other settings.
    [$code] = api_post($base, 'action=save_monitor', [
        'id' => $new_monitor_id,
        'name' => 'Zápisový test (upraveno)',
        'type' => 'web',
        'target' => 'https://example.com',
        'category' => 'Testy',
        'preset_id' => $preset_id,
        'latency_threshold_ms' => 750,
        'latency_threshold_mins' => 3,
    ], $cookie_jar);
    check('úprava monitoru vrací 200', $code, 200);

    [, $mlist2] = api_get_auth($base, 'action=monitors', $cookie_jar);
    $edited = null;
    foreach (($mlist2['monitors'] ?? []) as $m) {
        if ((int)$m['id'] === $new_monitor_id) {
            $edited = $m;
        }
    }
    check('přejmenování se projeví', $edited['name'] ?? 'chybí', 'Zápisový test (upraveno)');
    check('preset přežil i úpravu', $edited['presetId'] ?? 'chybí', $preset_id);

    // Disabling the alert: an empty value = null, not zero.
    api_post($base, 'action=save_monitor', [
        'id' => $new_monitor_id,
        'name' => 'Zápisový test (upraveno)',
        'type' => 'web',
        'target' => 'https://example.com',
        'category' => 'Testy',
        'latency_threshold_ms' => '',
    ], $cookie_jar);
    [, $mlist3] = api_get_auth($base, 'action=monitors', $cookie_jar);
    foreach (($mlist3['monitors'] ?? []) as $m) {
        if ((int)$m['id'] === $new_monitor_id) {
            check_true('vypnuté upozornění je null, ne 0', array_key_exists('latencyThresholdMs', $m) && $m['latencyThresholdMs'] === null);
        }
    }
    // A limit nobody would ever judge is not stored: these types measure no response.
    $lat_kept = [];
    foreach (['openwrt', 'port', 'vps', 'agent_service', 'heartbeat'] as $lat_type) {
        [$lat_code] = api_post($base, 'action=save_monitor', ['id' => $new_monitor_id, 'name' => 'Zápisový test (upraveno)', 'type' => $lat_type,
            'target' => 'example.com', 'port' => 443, 'category' => 'Testy', 'latency_threshold_ms' => 750, 'heartbeat_interval' => 3600], $cookie_jar);
        $lat_kept[$lat_type] = [$lat_code, $pdo->query("SELECT latency_threshold_ms FROM monitors WHERE id = {$new_monitor_id}")->fetchColumn()];
    }
    check('limit odezvy se uloží jen tam, kde ji někdo měří', $lat_kept,
        ['openwrt' => [200, 750], 'port' => [200, 750], 'vps' => [200, null], 'agent_service' => [200, null], 'heartbeat' => [200, null]]);
    // WireGuard taken over from a router has a port and no process. Nothing
    // about such a monitor could be saved, not even its name.
    $as_save = function (array $with) use ($base, $cookie_jar, $new_monitor_id): array {
        [$code, $res] = api_post($base, 'action=save_monitor', $with + ['id' => $new_monitor_id, 'name' => 'WireGuard doma',
            'type' => 'agent_service', 'target' => '', 'category' => 'Testy'], $cookie_jar);
        return [$code, $res['error'] ?? null];
    };
    check('služba hlídaná jen podle portu jde uložit', [$as_save(['port' => 51820]),
        $pdo->query("SELECT name, target, port FROM monitors WHERE id = {$new_monitor_id}")->fetch(PDO::FETCH_ASSOC)],
        [[200, null], ['name' => 'WireGuard doma', 'target' => '', 'port' => 51820]]);
    check('jen podle procesu taky', $as_save(['target' => 'sshd'])[0], 200);
    check('bez obojího ne, a řekne se proč', $as_save([]), [400, 'Zadejte název procesu, nebo port služby.']);
    check('webu cíl nechybí nikdy', $as_save(['type' => 'web', 'port' => 443]), [400, 'Název a cíl jsou povinné údaje.']);
    api_post($base, 'action=save_monitor', ['id' => $new_monitor_id, 'name' => 'Zápisový test (upraveno)', 'type' => 'web',
        'target' => 'https://example.com', 'category' => 'Testy'], $cookie_jar);

    // --- Status pages ----------------------------------------------------
    [$code, $sp] = api_post($base, 'action=save_status_page', [
        'title' => 'Veřejný přehled',
        'isPublic' => true,
        'monitorIds' => [$new_monitor_id],
    ], $cookie_jar);
    check('save_status_page vrací 200', $code, 200);
    check('slug se odvodí bez diakritiky', $sp['slug'] ?? 'chybí', 'verejny-prehled');

    // A second page with the same slug must end in an intelligible error,
    // not a crash on the database index.
    [$code, $dup] = api_post($base, 'action=save_status_page', [
        'title' => 'Jiný název',
        'slug' => 'verejny-prehled',
    ], $cookie_jar);
    check('duplicitní slug vrací 400', $code, 400);
    check_true('duplicita má srozumitelnou hlášku', !empty($dup['error']));

    // A hidden page must not be visible to the unauthenticated.
    api_post($base, 'action=save_status_page', [
        'title' => 'Interní',
        'slug' => 'interni',
        'isPublic' => false,
    ], $cookie_jar);
    [, $anon_pages] = api_get($base, 'action=status_pages');
    $anon_slugs = array_column($anon_pages['pages'] ?? [], 'slug');
    check_false('skrytá stránka není vidět anonymně', in_array('interni', $anon_slugs, true));
    check_true('veřejná stránka vidět je', in_array('verejny-prehled', $anon_slugs, true));

    // --- One page by slug (the public page in React) --------------------
    //
    // Skryta stranka musi byt pro anonyma K NEROZEZNANI od neexistujici:
    // stejny kod, stejne telo. Kdyby se lisily, existence skrytych stranek
    // by sla zjistit zkousenim adres.
    [$code, $sp_pub] = api_get($base, 'action=status_page&slug=verejny-prehled');
    check('veřejná stránka podle slugu vrací 200', $code, 200);
    check('a nese titulek', $sp_pub['title'] ?? null, 'Veřejný přehled');

    [$code_hidden, , $raw_hidden] = api_get($base, 'action=status_page&slug=interni');
    [$code_missing, , $raw_missing] = api_get($base, 'action=status_page&slug=neexistuje');
    check('skrytá stránka vrací anonymovi 404', $code_hidden, 404);
    check('neexistující slug vrací 404', $code_missing, 404);
    check('a obě odpovědi jsou k nerozeznání', $raw_hidden, $raw_missing);

    // Prihlaseny admin skrytou stranku vidi.
    [$code, $sp_admin] = api_get_auth($base, 'action=status_page&slug=interni', $cookie_jar);
    check('admin skrytou stránku vidí', $code, 200);
    check('včetně titulku', $sp_admin['title'] ?? null, 'Interní');

    [$code] = api_get($base, 'action=status_page');
    check('chybějící slug vrací 400', $code, 400);

    // A failed query is not a missing page: its 404 made /app/public say
    // "Stránka nenalezena", noindex the page and judge the whole fleet.
    $pdo->exec("RENAME TABLE status_pages TO status_pages_sp");
    try {
        [$code_sp_fail, $sp_fail, $raw_sp_fail] = api_get($base, 'action=status_page&slug=verejny-prehled');
    } finally {
        $pdo->exec("RENAME TABLE status_pages_sp TO status_pages");
    }
    check_true("selhaný dotaz status_page: 5xx, ne 404 (dostal {$code_sp_fail})", $code_sp_fail >= 500 && $code_sp_fail < 600);
    check('a kód chyby status_page_unavailable', $sp_fail['error'] ?? null, 'status_page_unavailable');
    check_false('a netvrdí, že stránka neexistuje', str_contains($raw_sp_fail, 'nenalezena'));
    check_false('a nic neprozradí', str_contains($raw_sp_fail, 'SQLSTATE') || str_contains($raw_sp_fail, 'status_pages'));
    [$code] = api_get($base, 'action=status_page&slug=verejny-prehled');
    check('po obnovení tabulky stránka zase odpovídá', $code, 200);

    // --- Status page display options ------------------------------------
    //
    // NULL in the database = "show everything". A page created before this
    // option must not change, so defaults are filled at read time and tested
    // before anything else.
    [, $sp_default] = api_get($base, 'action=status_page&slug=verejny-prehled');
    check('stránka bez voleb dostane výchozí showRegions', $sp_default['displayOptions']['showRegions'] ?? null, true);
    check('a detailLevel full', $sp_default['displayOptions']['detailLevel'] ?? null, 'full');

    [$code] = api_post($base, 'action=save_status_page', [
        'id' => 0,
        'title' => 'Jen stavy',
        'slug' => 'jen-stavy',
        'isPublic' => true,
        'displayOptions' => [
            'showRegions' => false,
            'showEvents' => false,
            'showIncidents' => true,
            'showUptime' => true,
            'detailLevel' => 'status',
        ],
    ], $cookie_jar);
    check('stránka s volbami se uloží', $code, 200);

    [, $sp_opts] = api_get($base, 'action=status_page&slug=jen-stavy');
    check('vypnuté sekce se vrátí vypnuté', $sp_opts['displayOptions']['showRegions'] ?? null, false);
    check('showEvents taky', $sp_opts['displayOptions']['showEvents'] ?? null, false);
    check('zapnuté zůstávají zapnuté', $sp_opts['displayOptions']['showIncidents'] ?? null, true);
    check('detailLevel status se drží', $sp_opts['displayOptions']['detailLevel'] ?? null, 'status');

    // An unknown key must not be stored - only the whitelist reaches the database.
    api_post($base, 'action=save_status_page', [
        'id' => 0,
        'title' => 'Podvržená',
        'slug' => 'podvrzena',
        'isPublic' => true,
        'displayOptions' => ['showRegions' => false, 'evil' => '<script>'],
    ], $cookie_jar);
    [, $sp_evil, $raw_evil] = api_get($base, 'action=status_page&slug=podvrzena');
    check_false('neznámý klíč se nevrací', str_contains($raw_evil, 'evil'));
    check('známý klíč z téhož požadavku ano', $sp_evil['displayOptions']['showRegions'] ?? null, false);

    // --- Export konfigurace ---------------------------------------------
    // cpanel_stats.php authenticates by ?key= alone - the stored URL is a credential.
    $cp_url_before = $pdo->query("SELECT cpanel_stats_url FROM monitors WHERE id = 1")->fetchColumn();
    $pdo->exec("UPDATE monitors SET cpanel_stats_url = 'https://hosting.example/status/cpanel_stats.php?key=tajny-klic-123' WHERE id = 1");
    $exp_rows = ['site_url' => 'https://export.example', 'pushover_user_key' => 'u-export-test',
        'discord_webhook_url' => 'https://discord.example/api/webhooks/1/tajny-webhook',
        'dashboard_insights_cache_cs' => '{"export":"cache"}', 'ip_loc_export_test' => 'Praha',
        'cron_key' => 'cron-export-tajny-klic'];
    $exp_before = $pdo->query("SELECT key_name, key_value FROM settings WHERE key_name IN ('" . implode("','", array_keys($exp_rows)) . "')")->fetchAll(PDO::FETCH_KEY_PAIR);
    $exp_set = $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
    foreach ($exp_rows as $exp_k => $exp_v) {
        $exp_set->execute([$exp_k, $exp_v]);
    }
    [$code, , $raw_export] = api_get_auth($base, 'action=export_config', $cookie_jar);
    $pdo->exec("DELETE FROM settings WHERE key_name IN ('" . implode("','", array_keys($exp_rows)) . "')");
    foreach ($exp_before as $exp_k => $exp_v) {
        $exp_set->execute([$exp_k, $exp_v]);
    }
    check_false('export nevydá webhook ani runtime řádky (cache, místo uzlu)',
        str_contains($raw_export, 'tajny-webhook') || str_contains($raw_export, 'dashboard_insights_cache_cs') || str_contains($raw_export, 'ip_loc_export_test'));
    $pdo->prepare("UPDATE monitors SET cpanel_stats_url = ? WHERE id = 1")->execute([$cp_url_before === false ? null : $cp_url_before]);
    check_false('export nevydá klíč z adresy cPanel statistik', str_contains($raw_export, 'tajny-klic-123'));
    check_true('adresa cPanel statistik v exportu zůstane', str_contains($raw_export, 'hosting.example'));
    check('export vrací 200', $code, 200);
    $export = json_decode($raw_export, true);
    check_true('export je platný JSON', is_array($export));
    check_true('export obsahuje monitory', !empty($export['monitors']));
    check_true('export obsahuje nastavení', isset($export['settings']));

    // A secret in a downloadable file is an instant leak. One rule decides it
    // with the form's masking: the settings keys minus the secret ones. A
    // name pattern decided it before, dropping site_url and pushover_user_key
    // and keeping caches, per-user layouts and per-node location rows.
    // db.php comes into this process further down, hence copies in the test namespace.
    $exp_ns = bk_test_load_pinned($root . '/db.php', ['bk_settings_keys', 'bk_settings_secret_keys']);
    $exp_keys = array_keys($export['settings'] ?? []);
    check('export neobsahuje tajemství ani webhooky',
        array_values(array_intersect($exp_keys, ($exp_ns . 'bk_settings_secret_keys')())), []);
    check('export nese jen klíče nastavení',
        array_values(array_diff($exp_keys, ($exp_ns . 'bk_settings_keys')())), []);
    check('adresa webu a uživatel Pushoveru v exportu jsou',
        [$export['settings']['site_url'] ?? 'chybí', $export['settings']['pushover_user_key'] ?? 'chybí'],
        ['https://export.example', 'u-export-test']);
    // The cron key is shown in full on the form, yet it authorises
    // node_api.php, cron.php?key= and agent registration: never in the file.
    check('export nenese cron klíč, ač ho formulář ukazuje celý',
        [array_key_exists('cron_key', $export['settings'] ?? []), str_contains($raw_export, 'cron-export-tajny-klic')], [false, false]);
    // Whatever can be set belongs in the file. A new column has to be put on one side or the other.
    $exp_left_out = function (string $table, string $part) use ($pdo, $export): array {
        return array_values(array_diff($pdo->query("SHOW COLUMNS FROM {$table}")->fetchAll(PDO::FETCH_COLUMN), array_keys($export[$part][0] ?? [])));
    };
    check('v záloze chybí jen tajemství a to, co se naměřilo', [$exp_left_out('monitors', 'monitors'), $exp_left_out('metric_presets', 'presets'),
        $exp_left_out('status_pages', 'statusPages'), $exp_left_out('assets', 'devices')], [
        ['status', 'last_checked', 'last_status_change', 'agent_key', 'last_details', 'heartbeat_token', 'last_heartbeat', 'heartbeat_last_result', 'heartbeat_last_message',
            'config_snapshot', 'sq_password', 'rcon_password', 'discord_webhook_url', 'telegram_bot_token', 'slack_webhook_url', 'created_at'],
        ['created_at', 'updated_at'], ['id', 'created_at', 'updated_at'], ['created_at'],
    ]);
    $exp_ids = array_column($export['monitors'] ?? [], 'id');
    check('na co záloha odkazuje, to v ní i je', [
        array_values(array_diff(array_merge(...array_map(fn (array $p): array => json_decode((string)$p['monitor_ids'], true) ?: [], $export['statusPages'] ?? [[]])), $exp_ids)),
        array_values(array_diff(array_filter(array_column($export['monitors'] ?? [], 'asset_id')), array_column($export['devices'] ?? [], 'id'))),
        array_values(array_diff(array_filter(array_column($export['monitors'] ?? [], 'preset_id')), array_column($export['presets'] ?? [], 'id')))], [[], [], []]);
    check_false('export neobsahuje klíče agentů', str_contains($raw_export, 'agent_key'));
    check_false('export neobsahuje hesla ServerQuery', str_contains($raw_export, 'sq_password'));

    // Without login the export must not pass at all.
    [$anon_code] = api_get($base, 'action=export_config');
    check_true('export bez přihlášení je odmítnut', in_array($anon_code, [401, 403], true));

    // --- Cleanup ---------------------------------------------------------
    [$code] = api_post($base, 'action=delete_preset', ['id' => $preset_id], $cookie_jar);
    check('smazání presetu vrací 200', $code, 200);

    [, $mlist4] = api_get_auth($base, 'action=monitors', $cookie_jar);
    foreach (($mlist4['monitors'] ?? []) as $m) {
        if ((int)$m['id'] === $new_monitor_id) {
            // Deleting a preset must not break the monitor - it just returns to its own.
            check_true('monitor po smazání presetu zůstává', array_key_exists('presetId', $m) && $m['presetId'] === null);
        }
    }
}

// =======================================================================
// 7b. assetId is the monitor's asset, or null - never the monitor's own id
// =======================================================================
//
// A monitor without an asset came back with its own id as assetId, and the
// edit form posted that back as asset_id: onto whichever device owns that
// asset id, or into a foreign-key 500. A self-registered agent was such a
// monitor - registration gave it no asset.
if (!empty($cookie_jar)) {
    $pdo->exec("INSERT INTO monitors (name, type, target, status, category) VALUES ('Bez zařízení (test)', 'web', 'https://example.com/r142', 'up', 'Weby')");
    $r142_id = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO assets (name) VALUES ('Zařízení bez agenta (test)')");
    $r142_asset = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO monitors (name, type, target, status, category, asset_id) VALUES ('Privátní web (test)', 'web', 'http://r142-test.internal', 'down', 'Weby', ?)")
        ->execute([$r142_asset]);
    $r142_priv = (int)$pdo->lastInsertId();
    $r142_reg_id = 0;
    $r142_reg_asset = null;
    $r142_anon_id = 0;
    $r142_anon_asset = null;
    try {
        $r142_row = function (int $id) use ($base, $cookie_jar): array {
            [, $list] = api_get_auth($base, 'action=monitors', $cookie_jar);
            foreach (($list['monitors'] ?? []) as $m) {
                if ((int)$m['id'] === $id) {
                    return $m;
                }
            }
            return [];
        };
        $r142_mon = $r142_row($r142_id);
        check_true('monitor bez zařízení má assetId null, ne vlastní id', array_key_exists('assetId', $r142_mon) && $r142_mon['assetId'] === null);

        // The form posts back what it read. Null keeps the monitor where it was.
        [$code] = api_post($base, 'action=save_monitor', [
            'id' => $r142_id, 'name' => 'Bez zařízení (test)', 'type' => 'web',
            'target' => 'https://example.com/r142', 'asset_id' => $r142_mon['assetId'] ?? null,
        ], $cookie_jar);
        check('uložení monitoru bez zařízení projde', $code, 200);
        check_true('a zařízení mu nepřibude', $pdo->query("SELECT asset_id FROM monitors WHERE id = {$r142_id}")->fetchColumn() === null);

        [$code, $r142_bad] = api_post($base, 'action=save_monitor', [
            'id' => $r142_id, 'name' => 'Bez zařízení (test)', 'type' => 'web',
            'target' => 'https://example.com/r142', 'asset_id' => 987654,
        ], $cookie_jar);
        check('neexistující zařízení je 400, ne 500', $code, 400);
        check_true('a hláška ho jmenuje', str_contains((string)($r142_bad['error'] ?? ''), '987654'));

        // The convert offer needs an agent on the device. Without one the
        // conversion is refused, so it is not offered.
        check_false('bez agenta se převod na kontrolu agentem nenabízí', !empty($r142_row($r142_priv)['unreachableTarget']));
        $pdo->prepare("INSERT INTO monitors (name, type, target, status, category, asset_id) VALUES ('Agent zařízení (test)', 'vps', '', 'up', 'Servery', ?)")
            ->execute([$r142_asset]);
        check_true('s agentem na zařízení se nabídne', !empty($r142_row($r142_priv)['unreachableTarget']));

        // Registration gives the agent its own asset, as save_monitor does.
        $pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('agent_registration_token', 'r142-test-token')
                    ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)");
        [$code, , $r142_body] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode([
            'action' => 'register', 'token' => 'r142-test-token', 'hostname' => 'r142-test.example.com', 'agent_type' => 'vps',
        ]));
        check('registrace agenta projde', $code, 200);
        $r142_reg_id = (int)(json_decode($r142_body, true)['monitor_id'] ?? 0);
        $r142_reg_asset = $pdo->query("SELECT asset_id FROM monitors WHERE id = {$r142_reg_id}")->fetchColumn();
        check_true('registrovaný agent dostane vlastní zařízení', $r142_reg_id > 0 && $r142_reg_asset !== null && $r142_reg_asset !== false
            && (int)$pdo->query('SELECT COUNT(*) FROM assets WHERE id = ' . (int)$r142_reg_asset)->fetchColumn() === 1);
        // "Local VPS Agent" was stored as its address, so the host name of the
        // first report never got there, and nor did it with a restored database.
        $r142_target = function (?string $stored) use ($pdo, $base, $r142_reg_id): string {
            if ($stored !== null) {
                $pdo->prepare('UPDATE monitors SET target = ? WHERE id = ?')->execute([$stored, $r142_reg_id]);
            }
            bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode([
                'agent_key' => $pdo->query("SELECT agent_key FROM monitors WHERE id = {$r142_reg_id}")->fetchColumn(),
                'agent_type' => 'vps', 'version' => '0.1.18', 'hostname' => 'r142-test.example.com', 'uptime' => 86400, 'cpu' => 5, 'ram' => 20, 'hdd' => 30]));
            return (string)$pdo->query("SELECT target FROM monitors WHERE id = {$r142_reg_id}")->fetchColumn();
        };
        $r142_first = $pdo->query("SELECT target FROM monitors WHERE id = {$r142_reg_id}")->fetchColumn();
        check('adresa je po registraci prázdná, první hlášení doplní jméno stroje, i místo textu od staré registrace, a vyplněnou nechá',
            [$r142_first, $r142_target(null), $r142_target('Local VPS Agent'), $r142_target('vps.example.test')],
            ['', 'r142-test.example.com', 'r142-test.example.com', 'vps.example.test']);

        // The agents send `hostname`. No agent version ever sent `name`, so
        // it is not read and a registration without hostname gets the
        // dated default name.
        [$code, , $r142_anon_body] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode([
            'action' => 'register', 'token' => 'r142-test-token', 'name' => 'r142-name-only', 'agent_type' => 'vps',
        ]));
        $r142_anon_id = (int)(json_decode($r142_anon_body, true)['monitor_id'] ?? 0);
        $r142_anon_asset = $pdo->query("SELECT asset_id FROM monitors WHERE id = {$r142_anon_id}")->fetchColumn();
        check('registrace bez hostname projde', $code, 200);
        check_true('a agent dostane výchozí jméno, klíč name se nečte',
            str_starts_with((string)$pdo->query("SELECT name FROM monitors WHERE id = {$r142_anon_id}")->fetchColumn(), 'VPS Agent '));

        // Asset and monitor are one transaction: a failed monitors INSERT
        // left an empty device behind on every retry of --register.
        $pdo->exec("CREATE TRIGGER r142_register_fail BEFORE INSERT ON monitors FOR EACH ROW
                    BEGIN IF NEW.name = 'r142-fail.example.com' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'r142 test'; END IF; END");
        [$code, , $r142_fail_body] = bk_raw_request($base . '/agent_api.php', ['Content-Type: application/json'], (string)json_encode([
            'action' => 'register', 'token' => 'r142-test-token', 'hostname' => 'r142-fail.example.com', 'agent_type' => 'vps',
        ]));
        check('nezdařená registrace je 500', $code, 500);
        check_true('a hlásí neúspěch', (json_decode($r142_fail_body, true)['success'] ?? null) === false);
        check('a nenechá po sobě prázdné zařízení', (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE name = 'r142-fail.example.com'")->fetchColumn(), 0);
    } finally {
        $pdo->exec("DROP TRIGGER IF EXISTS r142_register_fail");
        $pdo->exec("DELETE FROM assets WHERE name = 'r142-fail.example.com'");
        $pdo->exec("DELETE FROM settings WHERE key_name = 'agent_registration_token'");
        $pdo->prepare("DELETE FROM monitors WHERE id IN (?, ?, ?, ?) OR asset_id = ?")->execute([$r142_id, $r142_priv, $r142_reg_id, $r142_anon_id, $r142_asset]);
        $pdo->prepare("DELETE FROM assets WHERE id IN (?, ?, ?)")->execute([$r142_asset, (int)$r142_reg_asset, (int)$r142_anon_asset]);
    }
}

// =======================================================================
// 7c. TeamSpeak's voice port lives in the target as host:voice_port (R344)
// =======================================================================
//
// admin.php stores it so and check_teamspeak reads it so. The port column is
// the ServerQuery port. /app had no voice port field and saved the bare host,
// so re-saving a monitor made in admin.php lost its voice port.
if (!empty($cookie_jar)) {
    $ts_id = 0;
    $ts_asset = null;
    $ts_save = function (array $extra) use ($base, $cookie_jar, &$ts_id, &$ts_asset): array {
        return api_post($base, 'action=save_monitor', $extra + [
            'id' => $ts_id, 'name' => 'Hlasový port (test)', 'type' => 'teamspeak', 'port' => 10011, 'asset_id' => $ts_asset,
        ], $cookie_jar);
    };
    $ts_row = function () use ($pdo, &$ts_id): array {
        return $pdo->query("SELECT target, port FROM monitors WHERE id = " . (int)$ts_id)->fetch() ?: [];
    };
    try {
        [$code, $ts_res] = $ts_save(['target' => 'ts.example.test', 'teamspeak_voice_port' => 9988]);
        $ts_id = (int)($ts_res['id'] ?? 0);
        $ts_asset = (int)$pdo->query("SELECT asset_id FROM monitors WHERE id = {$ts_id}")->fetchColumn() ?: null;
        check('TS3 s hlasovým portem se uloží', $code, 200);
        check('hlasový port je v cíli', $ts_row()['target'] ?? null, 'ts.example.test:9988');
        check('ServerQuery port zůstane ve sloupci port', (int)($ts_row()['port'] ?? 0), 10011);

        $ts_save(['target' => 'ts.example.test', 'teamspeak_voice_port' => '9989']);
        check('úprava hlasového portu přepíše ten v cíli', $ts_row()['target'] ?? null, 'ts.example.test:9989');
        $ts_save(['target' => 'ts.example.test:9989', 'teamspeak_voice_port' => 9990]);
        check('port už poslaný v cíli se nahradí, nepřidá druhý', $ts_row()['target'] ?? null, 'ts.example.test:9990');
        $ts_save(['target' => 'ts.example.test:9990']);
        check('klient bez hlasového portu uloží cíl, jak ho poslal', $ts_row()['target'] ?? null, 'ts.example.test:9990');

        [$code] = $ts_save(['target' => 'ts.example.test', 'teamspeak_voice_port' => 70000]);
        check('hlasový port mimo rozsah je 400', $code, 400);
        check('a cíl zůstane, jak byl', $ts_row()['target'] ?? null, 'ts.example.test:9990');

        $ts_save(['target' => 'ts.example.test', 'teamspeak_voice_port' => null]);
        check('prázdný hlasový port uloží holého hostitele (kontrola počítá s 9987)', $ts_row()['target'] ?? null, 'ts.example.test');
        foreach (['2001:db8::1' => 9988, '[2001:db8::1]:9988' => 9989] as $ts_target => $ts_voice) {
            $ts_save(['target' => $ts_target, 'teamspeak_voice_port' => $ts_voice]);
            check("u adresy IPv6 je hlasový port za závorkou ({$ts_target})", $ts_row()['target'] ?? null, "[2001:db8::1]:{$ts_voice}");
        }
        $ts_save(['type' => 'port', 'target' => 'ts.example.test', 'teamspeak_voice_port' => 9988]);
        check('jiný typ hlasový port nečte', $ts_row()['target'] ?? null, 'ts.example.test');
    } finally {
        if ($ts_id > 0) {
            $pdo->exec("DELETE FROM monitors WHERE id = {$ts_id}");
        }
        if ($ts_asset !== null) {
            $pdo->exec("DELETE FROM assets WHERE id = {$ts_asset}");
        }
    }
}

// =======================================================================
// 7c2. What the form of a monitor may store, and what it may not
// =======================================================================
//
// A text longer than its column ended in a 500 without a reason, and a database
// that is not strict cut it: the stored address or password had no end.
if (!empty($cookie_jar)) {
    $mf_ids = [];
    $mf_save = function (array $with) use ($base, $cookie_jar, &$mf_ids): array {
        [$code, $res] = api_post($base, 'action=save_monitor', $with + ['name' => 'Formulář (test)', 'type' => 'web', 'target' => 'https://example.test',
            'category' => 'Test'], $cookie_jar);
        if ($code === 200) {
            $mf_ids[] = (int)$res['id'];
        }
        return [$code, $res['error'] ?? null, (int)($res['id'] ?? 0)];
    };
    $mf_row = fn (int $id, string $column): mixed => $pdo->query("SELECT {$column} FROM monitors WHERE id = {$id}")->fetchColumn();
    $mf_long = fn (int $characters): string => str_repeat('ž', $characters);
    try {
        foreach ([
            ['name', 'web', 100, 'Zobrazovaný název'], ['target', 'web', 255, 'Cíl'], ['target', 'agent_service', 255, 'Název procesu'],
            ['category', 'web', 50, 'Kategorie'], ['cpanel_stats_url', 'web', 255, 'Adresa cPanel Stats API'],
            ['sq_username', 'teamspeak', 100, 'Uživatel ServerQuery'], ['sq_password', 'teamspeak', 255, 'Heslo ServerQuery'],
            ['rcon_password', 'minecraft', 255, 'Heslo RCON'], ['discord_webhook_url', 'port', 255, 'Discord webhook URL'],
            ['slack_webhook_url', 'port', 255, 'Slack webhook URL'], ['telegram_bot_token', 'port', 255, 'Telegram bot token'],
            ['telegram_chat_id', 'port', 100, 'Telegram chat ID'],
        ] as [$mf_key, $mf_type, $mf_limit, $mf_field]) {
            [$code, , $mf_id] = $mf_save(['type' => $mf_type, $mf_key => $mf_long($mf_limit)]);
            check("{$mf_field}: {$mf_limit} znaků se uloží celých", [$code, $mf_row($mf_id, $mf_key)], [200, $mf_long($mf_limit)]);
            check("{$mf_field}: o znak víc se odmítne i s důvodem", array_slice($mf_save(['type' => $mf_type, $mf_key => $mf_long($mf_limit + 1)]), 0, 2),
                [400, "Pole „{$mf_field}“ má " . ($mf_limit + 1) . " znaků, vejde se do něj {$mf_limit}."]);
        }
        check('název nového zařízení taky', array_slice($mf_save(['new_asset_name' => $mf_long(151)]), 0, 2), [400, 'Pole „Název zařízení“ má 151 znaků, vejde se do něj 150.']);
        foreach ([
            ['create_incident', ['title' => $mf_long(256), 'message' => 'Text'], 'Název incidentu', 256, 255],
            ['save_preset', ['name' => $mf_long(81)], 'Název', 81, 80],
            ['save_preset', ['name' => 'Moc dlouhý popis', 'description' => $mf_long(256)], 'Popis', 256, 255],
            ['save_status_page', ['title' => $mf_long(121)], 'Název', 121, 120],
            ['save_status_page', ['title' => 'Dlouhá adresa', 'slug' => str_repeat('a', 61)], 'Adresa (slug)', 61, 60],
            ['save_status_page', ['title' => 'Dlouhý popis', 'description' => $mf_long(256)], 'Popis', 256, 255],
            ['save_user', ['username' => $mf_long(51), 'email' => 'dlouhe@example.test'], 'Uživatelské jméno', 51, 50],
            ['save_user', ['username' => 'dlouhy', 'email' => str_repeat('a', 89) . '@example.test'], 'E-mail', 102, 100],
            ['save_user', ['username' => 'dlouhy', 'email' => 'dlouhe@example.test', 'phone' => str_repeat('1', 21)], 'Telefon', 21, 20],
            ['update_profile', ['email' => $pdo->query('SELECT email FROM users WHERE id = 1')->fetchColumn(), 'phone' => str_repeat('1', 21)], 'Telefon (SMS)', 21, 20],
            ['import_discovered_service', ['name' => $mf_long(101), 'type' => 'port', 'port' => 22, 'target' => 'example.test'], 'Název služby', 101, 100],
        ] as [$mf_action, $mf_body, $mf_field, $mf_has, $mf_limit]) {
            [$code, $mf_res] = api_post($base, "action={$mf_action}", $mf_body, $cookie_jar);
            check("{$mf_action}: moc dlouhé pole „{$mf_field}“", [$code, $mf_res['error'] ?? null], [400, "Pole „{$mf_field}“ má {$mf_has} znaků, vejde se do něj {$mf_limit}."]);
        }
        // The address made from the title was longer than its column too.
        [$code, $mf_page] = api_post($base, 'action=save_status_page', ['title' => str_repeat('Herní servery ', 8)], $cookie_jar);
        check('stránka s dlouhým názvem se uloží a adresa se vejde', [$code, $mf_page['slug'] ?? null,
            $pdo->query('SELECT slug FROM status_pages WHERE id = ' . (int)($mf_page['id'] ?? 0))->fetchColumn()],
            [200, 'herni-servery-herni-servery-herni-servery-herni-servery-hern', 'herni-servery-herni-servery-herni-servery-herni-servery-hern']);
        $pdo->exec('DELETE FROM status_pages WHERE id = ' . (int)($mf_page['id'] ?? 0));

        // A website's port was never used, only printed after its address.
        check('port má jen typ, který ho používá', array_map(fn (string $type): mixed => $mf_row($mf_save(['type' => $type, 'port' => 8443])[2], 'port'),
            ['web', 'openwrt', 'port', 'minecraft', 'teamspeak', 'agent_service']), [null, null, 8443, 8443, 8443, 8443]);
        check('port, který není číslo od 1 do 65535, se odmítne a nezahodí', array_map(fn (mixed $port): array => array_slice($mf_save(['type' => 'port', 'port' => $port]), 0, 2),
            ['80a', 65536, -1]), array_fill(0, 3, [400, 'Port musí být číslo od 1 do 65535.']));
        check('stejně tak port RCON a přenosu souborů', [array_slice($mf_save(['type' => 'minecraft', 'rcon_port' => 'x']), 0, 2),
            array_slice($mf_save(['type' => 'teamspeak', 'ts3_filetransfer_port' => 70000]), 0, 2)],
            [[400, 'RCON port musí být číslo od 1 do 65535.'], [400, 'FileTransfer port musí být číslo od 1 do 65535.']]);

        // A stored password stays under an empty field, and goes only when the request says so.
        foreach (['teamspeak' => 'sq_password', 'minecraft' => 'rcon_password'] as $mf_type => $mf_key) {
            $mf_id = $mf_save(['type' => $mf_type, $mf_key => 'tajne'])[2];
            $mf_after = function (array $with) use ($mf_save, $mf_row, $mf_id, $mf_type, $mf_key): mixed {
                $mf_save($with + ['id' => $mf_id, 'type' => $mf_type]);
                return $mf_row($mf_id, $mf_key);
            };
            check("{$mf_key}: prázdné pole ani jiná hodnota než ano ho nesmaže", [$mf_after([]), $mf_after([$mf_key => '']), $mf_after(["remove_{$mf_key}" => false]),
                $mf_after(["remove_{$mf_key}" => 'false'])], array_fill(0, 4, 'tajne'));
            check("{$mf_key}: na pokyn se smaže, nové heslo má přednost a s typem zmizí", [$mf_after(["remove_{$mf_key}" => true]),
                $mf_after(["remove_{$mf_key}" => true, $mf_key => 'nove']), $mf_after(['type' => 'port'])], [null, 'nove', null]);
        }

        // The form shows the category the server would choose. A row without one says so, "Monitory" was invented for it.
        $mf_chosen = array_map(fn (string $type): mixed => $mf_row($mf_save(['type' => $type, 'category' => null])[2], 'category'),
            ['web', 'teamspeak', 'minecraft', 'discord', 'port', 'vps']);
        [$mf_games, $mf_net] = ['Komunikační & Herní Servery', 'Síťová Infrastruktura & Routery'];
        check('kdo kategorii nepošle, dostane ji podle typu', $mf_chosen, ['Webové Portály & API', $mf_games, $mf_games, $mf_games, $mf_net, $mf_net]);
        check('prázdná kategorie se uloží stejně jako žádná', array_map(fn (string $none): mixed => $mf_row($mf_save(['category' => $none])[2], 'category'),
            ['', '  ', 'Ostatní', '0']), ['Ostatní', 'Ostatní', 'Ostatní', '0']);
        $mf_id = $mf_save([])[2];
        $pdo->exec("UPDATE monitors SET category = NULL WHERE id = {$mf_id}");
        $mf_seen = array_column((array)(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? []), null, 'id')[$mf_id] ?? [];
        check('monitor bez kategorie žádnou nemá', [$mf_seen['id'] ?? null, $mf_seen['category'] ?? null], [$mf_id, null]);

        // The list of allowed actions was thrown away with the switch.
        $mf_id = $mf_save(['type' => 'openwrt', 'remote_actions_enabled' => 1, 'allowed_actions' => ['renew_dhcp', 'reboot_router', 'nesmysl']])[2];
        $mf_save(['id' => $mf_id, 'type' => 'openwrt', 'remote_actions_enabled' => 0, 'allowed_actions' => ['renew_dhcp', 'reboot_router']]);
        $mf_seen = array_column((array)(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? []), null, 'id')[$mf_id] ?? [];
        check('vypnuté vzdálené akce si seznam nechají, ale žádnou nepustí', [$mf_row($mf_id, 'allowed_actions'), $mf_seen['remoteActionsEnabled'] ?? null,
            $mf_seen['allowedActions'] ?? null, api_post($base, 'action=trigger_remote_action', ['monitorId' => $mf_id, 'action' => 'renew_dhcp'], $cookie_jar)[0]],
            ['renew_dhcp,reboot_router', false, ['renew_dhcp', 'reboot_router'], 400]);

        // A maintenance that is over never applies, and the form said it was saved.
        $mf_over = date('Y-m-d H:i:s', time() - 600);
        $mf_window = ['maintenance' => 1, 'maintenance_start' => date('Y-m-d H:i:s', time() - 3600), 'maintenance_end' => $mf_over];
        check('údržba, která už skončila, se odmítne', array_slice($mf_save($mf_window), 0, 2), [400, 'Konec údržby už minul.']);
        $mf_id = $mf_save(['maintenance' => 1, 'maintenance_end' => date('Y-m-d H:i:s', time() + 3600)])[2];
        $pdo->exec("UPDATE monitors SET maintenance_end = '" . substr($mf_over, 0, 17) . "37' WHERE id = {$mf_id}");
        check('uložená, která mezitím skončila, monitor uložit nebrání a zavře ji cron', [$mf_save($mf_window + ['id' => $mf_id])[0], (int)$mf_row($mf_id, 'maintenance')], [200, 1]);
        check('jiný konec v minulosti se odmítne i u ní', $mf_save(['maintenance_end' => date('Y-m-d H:i:s', time() - 1200)] + $mf_window + ['id' => $mf_id])[1], 'Konec údržby už minul.');
        $pdo->exec("UPDATE monitors SET maintenance = 0, maintenance_start = NULL, maintenance_end = NULL WHERE id = {$mf_id}");
        check('a po cronu taky, jinak by začala podruhé', $mf_save($mf_window + ['id' => $mf_id])[1], 'Konec údržby už minul.');
    } finally {
        foreach (array_unique($mf_ids) as $mf_id) {
            api_post($base, 'action=delete_monitor', ['id' => $mf_id], $cookie_jar);
        }
    }
}

// =======================================================================
// 7c3. A refusal in the language of the page that asked
// =======================================================================
//
// Every one was Czech, so the English app answered an empty form with "Název
// incidentu je povinný." The request names its language, and nothing but the
// sentence changes with it.
if (!empty($cookie_jar)) {
    $rl_ask = fn (string $query, ?array $body, string $jar): array => array_slice($body === null
        ? api_get_auth($base, $query, $jar) : api_post($base, $query, $body, $jar), 0, 2);
    $rl_monitor = ['name' => 'Formulář (test)', 'type' => 'teamspeak', 'target' => 'ts.example.test'];
    try {
        foreach ([
            ['prázdné povinné pole', 'action=create_incident', ['title' => ' '], 400,
                ['error' => 'Název incidentu je povinný.'], ['error' => 'The incident name is required.']],
            ['moc dlouhé pole', 'action=create_incident', ['title' => str_repeat('ž', 256), 'message' => 'Text'], 400,
                ['error' => 'Pole „Název incidentu“ má 256 znaků, vejde se do něj 255.'], ['error' => 'The field "Incident Name" has 256 characters, the limit is 255.']],
            ['port mimo rozsah', 'action=save_monitor', $rl_monitor + ['teamspeak_voice_port' => 70000], 400,
                ['error' => 'Hlasový port musí být číslo od 1 do 65535.'], ['error' => 'Voice port must be a number from 1 to 65535.']],
            ['neznámý typ', 'action=save_monitor', ['type' => 'dns'] + $rl_monitor, 400,
                ['error' => "Typ monitoru 'dns' neznáme. Může to být: web, port, vps, openwrt, minecraft, teamspeak, discord, heartbeat, agent_service."],
                ['error' => 'Unknown monitor type "dns". It can be: web, port, vps, openwrt, minecraft, teamspeak, discord, heartbeat, agent_service.']],
            ['nastavení, které není číslo', 'action=save_settings', ['settings' => ['daily_reminder_hour' => 'osm']], 400,
                ['error' => 'Pole „Hodina odeslání“ musí být celé číslo.', 'invalidKeys' => ['daily_reminder_hour']],
                ['error' => 'The field "Hour of the day" must be a whole number.', 'invalidKeys' => ['daily_reminder_hour']]],
            ['cíl ve vnitřní síti', 'action=import_discovered_service', ['name' => 'DNS', 'type' => 'port', 'port' => 53, 'target' => '192.168.1.5'], 400,
                ['error' => "Cíl '192.168.1.5' je v privátním nebo rezervovaném rozsahu - z hostingu není dosažitelný a kontrola by sondovala cizí vnitřní síť. Zadejte veřejnou adresu ručně."],
                ['error' => 'The target "192.168.1.5" is in a private or reserved range - the hosting cannot reach it and the check would probe somebody else\'s internal network. Enter a public address by hand.']],
            ['zkušební zpráva bez adresy', 'action=test_notification', ['channel' => 'slack'], 200,
                ['ok' => false, 'message' => 'Slack webhook není v nastavení uložen.'], ['ok' => false, 'message' => 'No Slack webhook is saved in the settings.']],
            ['monitor, který není', 'action=speedtest_history&monitor_id=-1', null, 404, ['error' => 'Monitor nenalezen'], ['error' => 'Monitor not found']],
            ['metrika, která není', 'action=metric_series&monitor_id=1&metric=neni', null, 200,
                ['points' => [], 'unit' => '', 'label' => 'Metrika', 'error' => 'Neznámá metrika'], ['points' => [], 'unit' => '', 'label' => 'Metric', 'error' => 'Unknown metric']],
            ['období, které čte jiná akce', 'action=metric_series_batch&monitor_id=1&period=90d', null, 400,
                ['error' => 'period_unsupported', 'message' => 'Období delší než 30 dní čte action=metric_series (denní souhrny).'],
                ['error' => 'period_unsupported', 'message' => 'Periods longer than 30 days are read by action=metric_series (daily summaries).']],
            ['akce, která není', 'action=neni_takova', null, 400, ['error' => 'Neznámá akce „neni_takova".'], ['error' => 'Unknown action "neni_takova".']],
        ] as [$rl_what, $rl_query, $rl_body, $rl_code, $rl_cs, $rl_en]) {
            check("odmítnutí česky a anglicky: {$rl_what}", [$rl_ask("{$rl_query}&lang=cs", $rl_body, $cookie_jar), $rl_ask("{$rl_query}&lang=en", $rl_body, $cookie_jar)],
                [[$rl_code, $rl_cs], [$rl_code, $rl_en]]);
        }
        check('kdo není přihlášený, čte je taky ve svém jazyce', [api_get($base, 'action=site_health&lang=en')[1], api_get($base, 'action=site_health')[1]],
            [['error' => 'Access denied — the administrator role is required.'], ['error' => 'Přístup odepřen — vyžadována role administrátora.']]);
        check('bez jazyka v adrese platí ten, který relace viděla naposled', [$rl_ask('action=neni_takova&lang=en', null, $cookie_jar)[1], $rl_ask('action=neni_takova', null, $cookie_jar)[1],
            $rl_ask('action=neni_takova&lang=cs', null, $cookie_jar)[1], $rl_ask('action=neni_takova', null, $cookie_jar)[1]],
            [['error' => 'Unknown action "neni_takova".'], ['error' => 'Unknown action "neni_takova".'], ['error' => 'Neznámá akce „neni_takova".'], ['error' => 'Neznámá akce „neni_takova".']]);

        // A failed read: the page gets its own language, the log of the server one.
        $rl_log_from = (int)filesize($server_log);
        $pdo->exec('ALTER TABLE metric_presets RENAME COLUMN hdd_threshold TO hdd_threshold_away');
        try {
            $rl_failed = $rl_ask('action=presets&lang=en', null, $cookie_jar);
        } finally {
            $pdo->exec('ALTER TABLE metric_presets RENAME COLUMN hdd_threshold_away TO hdd_threshold');
        }
        check('nepovedené čtení odpoví anglicky a do logu serveru jde pořád česky', [$rl_failed,
            str_contains((string)file_get_contents($server_log, false, null, $rl_log_from), '[api.php action=presets] HTTP 500: Presety se nepodařilo načíst.')],
            [[500, ['error' => 'The presets could not be loaded.']], true]);

        // Why a logo was not saved is a sentence of the action itself. A database
        // error came along with it, because PHP counts it as the same kind.
        $rl_logo = (string)tempnam(sys_get_temp_dir(), 'bk_test_logo');
        file_put_contents($rl_logo, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $pdo->exec("CREATE TRIGGER rl_logo_fail BEFORE INSERT ON settings FOR EACH ROW
                    BEGIN IF NEW.key_name = 'custom_logo_url' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tabulka settings'; END IF; END");
        try {
            $ch = curl_init("{$base}/api.php?action=upload_logo&lang=en");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_COOKIEFILE => $cookie_jar,
                CURLOPT_HTTPHEADER => ['X-CSRF-Token: ' . ($GLOBALS['bk_test_csrf'] ?? '')], CURLOPT_POSTFIELDS => ['logo' => new CURLFile($rl_logo, 'image/png', 'logo.png')]]);
            $rl_answer = (string)curl_exec($ch);
        } finally {
            $pdo->exec('DROP TRIGGER rl_logo_fail');
            array_map('unlink', [$rl_logo, ...(glob($root . '/uploads/custom-logo.*') ?: [])]);
        }
        check('neuložené logo neprozradí, co řekla databáze', json_decode($rl_answer, true), ['error' => 'upload_logo_failed', 'message' => 'The logo could not be saved.']);
    } finally {
        api_get_auth($base, 'action=session&lang=cs', $cookie_jar);
    }
}

// =======================================================================
// 7d. A device lives as long as its monitors (D1)
// =======================================================================
//
// Only admin.php could delete a device, by hand: every monitor deleted in
// /app left its device behind, empty, for good. /app never shows a device's
// name, so the device now goes with its last monitor - an archived one
// still counts, so restoring it finds the device where it was.
if (!empty($cookie_jar)) {
    $as_monitors = [];
    $as_assets = [];
    $as_device = function (int $id) use ($pdo): ?int {
        $asset = $pdo->query("SELECT asset_id FROM monitors WHERE id = {$id}")->fetchColumn();
        return $asset === false || $asset === null ? null : (int)$asset;
    };
    $as_exists = fn (?int $asset): bool => $asset !== null
        && (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE id = {$asset}")->fetchColumn() === 1;
    $as_new = function (string $name, ?int $asset = null) use ($base, $cookie_jar, &$as_monitors): int {
        [, $res] = api_post($base, 'action=save_monitor', [
            'id' => 0, 'name' => $name, 'type' => 'web', 'target' => 'https://example.com/as', 'asset_id' => $asset,
        ], $cookie_jar);
        $as_monitors[] = (int)($res['id'] ?? 0);
        return (int)($res['id'] ?? 0);
    };
    try {
        $as_one = $as_new('Jediný monitor zařízení (test)');
        $as_assets[] = $as_one_asset = $as_device($as_one);
        check_true('nový monitor dostane vlastní zařízení', $as_exists($as_one_asset));
        [$code] = api_post($base, 'action=delete_monitor', ['id' => $as_one], $cookie_jar);
        check('smazání monitoru projde', $code, 200);
        check_false('jeho zařízení, už prázdné, zmizí s ním', $as_exists($as_one_asset));

        $as_first = $as_new('První monitor sdíleného zařízení (test)');
        $as_assets[] = $as_shared = $as_device($as_first);
        $as_second = $as_new('Druhý monitor sdíleného zařízení (test)', $as_shared);
        check('druhý monitor stojí na stejném zařízení', $as_device($as_second), $as_shared);
        api_post($base, 'action=archive_monitor', ['id' => $as_second], $cookie_jar);
        api_post($base, 'action=delete_monitor', ['id' => $as_first], $cookie_jar);
        check_true('zařízení s archivovaným monitorem zůstává', $as_exists($as_shared));
        check('a archivovaný monitor na něm stojí dál', $as_device($as_second), $as_shared);
        api_post($base, 'action=delete_monitor', ['id' => $as_second], $cookie_jar);
        check_false('smazáním posledního (i archivovaného) monitoru zařízení zmizí', $as_exists($as_shared));

        // A monitor moved off its device leaves an empty one too.
        $as_moved = $as_new('Přesouvaný monitor (test)');
        $as_assets[] = $as_old = $as_device($as_moved);
        [$code] = api_post($base, 'action=save_monitor', [
            'id' => $as_moved, 'name' => 'Přesouvaný monitor (test)', 'type' => 'web',
            'target' => 'https://example.com/as', 'asset_id' => $as_old, 'new_asset_name' => 'Nové zařízení (test)',
        ], $cookie_jar);
        $as_assets[] = $as_moved_to = $as_device($as_moved);
        check('přesun na nové zařízení projde', $code, 200);
        check_true('monitor stojí na novém zařízení', $as_moved_to !== null && $as_moved_to !== $as_old && $as_exists($as_moved_to));
        check_false('a opuštěné prázdné zařízení zmizí', $as_exists($as_old));
        [$code] = api_post($base, 'action=save_monitor', [
            'id' => $as_moved, 'name' => 'Přesouvaný monitor (test)', 'type' => 'web',
            'target' => 'https://example.com/as', 'asset_id' => $as_moved_to,
        ], $cookie_jar);
        check('uložení na stejném zařízení projde', $code, 200);
        check_true('a zařízení zůstane', $as_exists($as_moved_to));
        api_post($base, 'action=save_monitor', ['id' => $as_moved, 'name' => 'Přesouvaný monitor (test)', 'type' => 'web', 'target' => 'https://example.com/as'], $cookie_jar);
        check('kdo o zařízení nic neřekne, monitor z něj neodpojí', $as_device($as_moved), $as_moved_to);
        api_post($base, 'action=save_monitor', [
            'id' => $as_moved, 'name' => 'Přesouvaný monitor (test)', 'type' => 'web',
            'target' => 'https://example.com/as', 'asset_id' => null,
        ], $cookie_jar);
        check('odpojený monitor nemá zařízení', $as_device($as_moved), null);
        check_false('a zařízení, od kterého se odpojil, zmizí', $as_exists($as_moved_to));

        // A refused save creates no device either.
        [$code] = api_post($base, 'action=save_monitor', [
            'id' => 0, 'name' => '', 'type' => 'web', 'target' => 'https://example.com/as', 'new_asset_name' => 'Odmítnuté zařízení (test)',
        ], $cookie_jar);
        check('uložení bez názvu je 400', $code, 400);
        check('a nové zařízení nevznikne', (int)$pdo->query("SELECT COUNT(*) FROM assets WHERE name = 'Odmítnuté zařízení (test)'")->fetchColumn(), 0);
    } finally {
        $as_monitors = array_values(array_filter($as_monitors));
        if ($as_monitors) {
            $pdo->exec('DELETE FROM monitors WHERE id IN (' . implode(',', $as_monitors) . ')');
        }
        $as_assets = array_values(array_filter($as_assets));
        if ($as_assets) {
            $pdo->exec('DELETE FROM assets WHERE id IN (' . implode(',', $as_assets) . ')');
        }
        $pdo->exec("DELETE FROM assets WHERE name = 'Odmítnuté zařízení (test)'");
    }
}
