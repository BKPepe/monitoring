<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * the weekly and the monthly mail.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

/**
 * An outage as the app writes it down: an incident with the line of the fall
 * and the one of the return. Without $to it lasts, or a person closed it.
 */
$dg_outage = function (int $monitor_id, int $from, ?int $to, string $reason = 'HTTP 503', ?int $closed = null) use ($pdo): void {
    $pdo->prepare('INSERT INTO incidents (title, status, monitor_id, created_at, resolved_at) VALUES (?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))')
        ->execute(['Výpadek: souhrn', ($to ?? $closed) === null ? 'investigating' : 'resolved', $monitor_id, $from, $to ?? $closed]);
    $id = (int)$pdo->lastInsertId();
    foreach ([[$from, 'Automaticky detekován výpadek.' . ($reason === '' ? '' : " Důvod: {$reason}")], [$to, 'Monitor je opět dostupný - incident uzavřen automaticky.']] as [$at, $said]) {
        if ($at !== null) {
            $pdo->prepare('INSERT INTO incident_updates (incident_id, status, automatic, message, created_at) VALUES (?, ?, 1, ?, FROM_UNIXTIME(?))')
                ->execute([$id, 'investigating', $said, $at]);
        }
    }
};

// =======================================================================
// The digest in the recipient's language - the preview renders with the same
// template as the real e-mail. The EN version must not leak a single Czech
// template string. Czech data (monitor names from the seeds) is removed
// before the check, because it rightfully stays untranslated.
//
// The app opens the preview from api.php. admin.php kept a twin of it until
// D1 made it an old address.
// =======================================================================
if (isset($cookie_jar)) {
    // An installed site has setup_completed. The test DB never ran the wizard,
    // so the flag is set directly.
    $pdo->exec("INSERT INTO settings (key_name, key_value) VALUES ('setup_completed', '1') ON DUPLICATE KEY UPDATE key_value = '1'");
    /** [status, Content-Type, body] of one page with the admin's session. */
    $digest_fetch = function (string $path) use ($base, $cookie_jar): array {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $cookie_jar,
            CURLOPT_COOKIEFILE => $cookie_jar,
            CURLOPT_TIMEOUT => 30,
        ]);
        $body = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        return [$code, $type, $body];
    };
    $digest_preview = function (string $lang) use ($pdo, $digest_fetch): string {
        $pdo->exec("UPDATE users SET email_lang = " . ($lang === '' ? 'NULL' : "'{$lang}'") . " WHERE username = 'admin'");
        return $digest_fetch('/api.php?action=digest_preview&period=weekly')[2];
    };
    // Events of the same second: the digest keeps the newest 25, and under a
    // LIMIT MySQL returns equal times in any order, so two previews listed the
    // same new servers in different orders now and then. The later row comes
    // first now, every time.
    $dg_tie = date('Y-m-d H:i:s');
    $dg_tie_ins = $pdo->prepare("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at)
                                 VALUES (NULL, ?, 'vps', 'monitor_added', 'test', ?)");
    $dg_tie_ins->execute(['Souběh A', $dg_tie]);
    $dg_tie_ins->execute(['Souběh B', $dg_tie]);
    $dg_tie_names = array_values(array_filter(array_column(bk_test_digest($pdo, 'weekly')['new_servers'], 'name'),
        fn ($n) => str_starts_with((string)$n, 'Souběh ')));
    check('nové servery ze stejné sekundy: pozdější řádek první, pokaždé stejně', $dg_tie_names, ['Souběh B', 'Souběh A']);
    $pdo->exec("DELETE FROM monitor_events WHERE monitor_name LIKE 'Souběh %'");

    // R151, R256: twenty 'down' rows of one outage were twenty incidents.
    $dg151_base = bk_test_digest($pdo, 'monthly');
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, created_at) VALUES (9151, 'R151', 'web', 'https://r151.example.test', 'up', NOW() - INTERVAL 1 DAY)");
    $dg151_t0 = time() - 3600;
    for ($i = -1; $i <= 20; $i++) {
        $pdo->prepare('INSERT INTO monitor_logs (monitor_id, status, checked_at) VALUES (9151, ?, FROM_UNIXTIME(?))')->execute([$i < 0 || $i === 20 ? 'up' : 'down', $dg151_t0 + $i * 60]);
    }
    $dg_outage(9151, $dg151_t0, $dg151_t0 + 1200);
    $dg151 = bk_test_digest($pdo, 'monthly');
    check('dvacet řádků jednoho výpadku je jeden incident', $dg151['incident_count'] - $dg151_base['incident_count'], 1);
    check('mapa incidentů dá výpadku jedno políčko', array_sum($dg151['monthly']['incident_heatmap'] ?? []) - array_sum($dg151_base['monthly']['incident_heatmap'] ?? []), 1);
    $pdo->exec("DELETE FROM incidents WHERE monitor_id = 9151");
    $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id = 9151");
    $pdo->exec("DELETE FROM monitors WHERE id = 9151");

    // R250: with nothing measured, "no outage" followed "cannot be judged".
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM monitor_logs");
    $pdo->exec("DELETE FROM uptime_daily");
    $dg250 = bk_test_digest($pdo, 'weekly');
    $pdo->rollBack();
    check_true('bez měření digest netvrdí, že výpadek nebyl', !in_array(t('digest_summary_no_outages'), $dg250['executive_summary'], true));

    // R202: the biggest incident came from the first 2000 'down' rows sorted
    // by monitor id, so a flapping monitor with a lower id hid a longer
    // outage. Only these two monitors count here, the rest is archived.
    $pdo->beginTransaction();
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, created_at) VALUES
        (9201, 'R202 kolísající', 'web', 'https://r202a.example.test', 'up', NOW() - INTERVAL 1 DAY),
        (9203, 'R202 dlouhý', 'web', 'https://r202b.example.test', 'up', NOW() - INTERVAL 1 DAY)");
    foreach (range(1, 40) as $dg202_n) {
        $dg_outage(9201, time() - 7200 + $dg202_n * 120, time() - 7200 + $dg202_n * 120 + 60, 'Timeout');
    }
    $dg_outage(9203, time() - 4 * 3600, time() - 4 * 3600 + 181 * 60);
    $dg202 = bk_test_digest($pdo, 'weekly');
    $pdo->rollBack();
    check('největší incident je nejdelší výpadek, ne první podle id: kde, jak dlouho, proč, vyřešený',
        [$dg202['incident_count'], array_diff_key($dg202['biggest_incident'] ?? [], ['date' => 0])],
        [41, ['monitor' => 'R202 dlouhý', 'reason' => 'HTTP 503', 'duration_sec' => 181 * 60, 'resolved' => true]]);

    // R203: the monthly best and worst day counted archived monitors.
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM monitor_logs");
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, created_at, archived_at) VALUES
        (9205, 'R203 aktivní', 'web', 'https://r203a.example.test', 'up', NOW() - INTERVAL 3 DAY, NULL),
        (9206, 'R203 archivovaný', 'web', 'https://r203b.example.test', 'down', NOW() - INTERVAL 3 DAY, NOW())");
    $pdo->exec("INSERT INTO monitor_logs (monitor_id, status, checked_at) VALUES
        (9205, 'up', NOW() - INTERVAL 1 HOUR), (9206, 'down', NOW() - INTERVAL 1 HOUR), (9206, 'down', NOW() - INTERVAL 70 MINUTE)");
    // The archived ids are cached per process. This test changes them twice.
    bk_archived_monitor_ids($pdo, true);
    $dg203 = bk_test_digest($pdo, 'monthly')['monthly'] ?? [];
    $pdo->rollBack();
    bk_archived_monitor_ids($pdo, true);
    check('měsíční nejhorší den nepočítá archivovaný monitor', (float)($dg203['worst_day']['uptime'] ?? 0), 100.0);

    // An outage across the first or the last midnight has its own first day and
    // its whole length. The mail said "before", and "more than" what fell in.
    $dg_cross = strtotime('-6 day', strtotime('today'));
    $dg_biggest = fn (array $data): string => preg_match('~' . preg_quote(t('digest_section_biggest_incident'), '~') . '(.*?)' . preg_quote(t('digest_section_performance'), '~') . '~s', render_digest_html($data), $m)
        ? trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('</div>', ' ', $m[1]))))) : 'chybí';
    $dg_crossed = function (int $from, ?int $to, string $reason = 'HTTP 503', ?int $closed = null) use ($pdo, $dg_outage, $dg_biggest, $dg_cross): array {
        $pdo->beginTransaction();
        $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
        $pdo->exec("INSERT INTO monitors (id, name, type, target, status, created_at) VALUES (9207, 'Přes půlnoc', 'web', 'https://pulnoc.example.test', 'up', NOW() - INTERVAL 60 DAY)");
        $dg_outage(9207, $from, $to, $reason, $closed);
        // Three whole days of last week, whichever day it is now.
        $data = build_digest_data($pdo, 'monthly', ['from' => $dg_cross, 'to' => (int)strtotime('+3 day', $dg_cross)]);
        $pdo->rollBack();
        return [$data['incident_count'], array_sum($data['monthly']['incident_heatmap']), $dg_biggest($data)];
    };
    $dg_ends = (int)strtotime('+3 day', $dg_cross);
    check('výpadek přes první půlnoc: svůj den, celá délka, v mapě dnů měsíce není', $dg_crossed($dg_cross - 600, $dg_cross + 5400),
        [1, 0, 'Přes půlnoc ' . date('d.m.Y', $dg_cross - 600) . ' HTTP 503 Trvání: ' . bk_format_duration(100) . ' · Vyřešeno']);
    check('výpadek přes poslední půlnoc: celá délka a že skončil', $dg_crossed($dg_ends - 3600, $dg_ends + 3600, ''),
        [1, 1, 'Přes půlnoc ' . date('d.m.Y', $dg_ends - 3600) . ' Nespecifikovaná chyba Trvání: ' . bk_format_duration(120) . ' · Vyřešeno']);
    check('výpadek zavřený ručně trvá do zavření', $dg_crossed($dg_cross + 3600, null, 'HTTP 503', $dg_cross + 7200)[2],
        'Přes půlnoc ' . date('d.m.Y', $dg_cross + 3600) . ' HTTP 503 Trvání: ' . bk_format_duration(60) . ' · Vyřešeno');
    check_true('výpadek, který trvá, trvá dodnes', str_ends_with($dg_crossed($dg_cross + 3600, null)[2], 'Trvání: ' . bk_format_duration((int)round((time() - $dg_cross - 3600) / 60)) . ' · Probíhá'));
    check('co skončilo před první půlnocí nebo začalo po poslední, do nich nepatří', [$dg_crossed($dg_cross - 7200, $dg_cross - 1), $dg_crossed($dg_ends, $dg_ends + 60)],
        array_fill(0, 2, [0, 0, 'chybí']));

    // Ten servers down were "eight recommendations", and the list ended there.
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM monitor_logs");
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->exec("UPDATE incidents SET status = 'resolved' WHERE status <> 'resolved'");
    foreach (range(1, 10) as $dg_n) {
        $pdo->exec("INSERT INTO monitors (name, type, target, status, last_status_change, created_at) VALUES ('Mimo {$dg_n}', 'web', 'https://mimo.example.test', 'down', NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 3 DAY)");
    }
    bk_archived_monitor_ids($pdo, true);
    $dg_many = bk_test_digest($pdo, 'weekly');
    // And with nothing measured and nothing wrong there is no verdict at all.
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE name LIKE 'Mimo %'");
    $pdo->exec("INSERT INTO monitors (name, type, target, status) VALUES ('Ještě bez kontroly', 'web', 'https://nova.example.test', 'unknown')");
    $pdo->exec("DELETE FROM uptime_daily");
    bk_archived_monitor_ids($pdo, true);
    $dg_none = bk_test_digest($pdo, 'weekly');
    $pdo->rollBack();
    bk_archived_monitor_ids($pdo, true);
    $dg_many_text = html_entity_decode(strip_tags(render_digest_html($dg_many)));
    check('deset věcí: osm v seznamu, deset v počtu a řádek o zbytku', [substr_count($dg_many_text, 'je mimo provoz od') - 1, $dg_many['warning_count'], str_contains($dg_many_text, sprintf(t('digest_more_items'), 2))],
        [8, 10, true]);
    $dg_none_text = html_entity_decode(strip_tags(render_digest_html($dg_none)));
    check('nic nezměřeno: žádné „vše v pořádku“ a místo doporučení, že dat je málo', [
        array_values(array_filter([t('digest_no_recommendations'), t('digest_summary_no_critical_action'), t('digest_summary_no_outages'), t('digest_summary_healthy')], fn (string $w): bool => str_contains($dg_none_text, $w))),
        $dg_none['executive_summary'], substr_count($dg_none_text, t('digest_not_enough_data')),
    ], [[], [t('digest_summary_no_data')], 2]);

    // 0 days are the last 24 hours in which a certificate still holds.
    $pdo->beginTransaction();
    $pdo->exec("DELETE FROM monitor_logs");
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    foreach ([[9267, 'Obchod', 0], [9268, 'Fórum', -1]] as [$dg_id, $dg_name, $dg_left]) {
        $pdo->exec("INSERT INTO monitors (id, name, type, target, status, created_at) VALUES ({$dg_id}, '{$dg_name}', 'web', 'https://cert.example.test', 'up', NOW() - INTERVAL 1 DAY)");
        $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, check_stages) VALUES (?, 'up', 20, ?)")
            ->execute([$dg_id, json_encode(['tls' => ['ok' => true, 'cert' => ['days_remaining' => $dg_left]]])]);
    }
    $dg_certs = bk_test_digest($pdo, 'weekly');
    $pdo->rollBack();
    check('přehled: certifikát, kterému zbývá necelý den, není vypršelý', [$dg_certs['ssl']['expiring'], $dg_certs['ssl']['expired'],
        array_values(array_filter($dg_certs['recommendations'], fn (string $r): bool => str_contains($r, 'TLS')))],
        [1, 1, ['TLS certifikát pro Fórum již vypršel.', 'TLS certifikát pro Obchod vyprší do 24 hodin.']]);

    // R153: the rules that compare with the tariff never fired in the e-mail.
    $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, wan_plan_down_mbit, last_details) VALUES (9153, 'R153 router', 'openwrt', 'r153.example.test', 'up', 1000, ?)")
        ->execute([json_encode(['agent_version' => '0.1.13', 'agent_last_seen' => time() - 30, 'wan_link_dev' => 'eth2'])]);
    $dg153_md = $pdo->prepare("INSERT INTO metrics_daily (monitor_id, day, metric_key, min_val, avg_val, max_val, samples) VALUES (9153, ?, 'wan_link_mbit', 100, 100, 100, 1440)");
    foreach (bk_router_rec_window(date('Y-m-d'))['days'] as $dg153_day) {
        $dg153_md->execute([$dg153_day]);
    }
    $dg153 = array_values(array_filter(bk_test_digest($pdo, 'weekly')['routers'] ?? [], fn ($r) => (int)$r['id'] === 9153))[0] ?? [];
    check_true('pravidlo pod tarifem v digestu vystřelí', str_contains((string)json_encode($dg153), 'wan_link_below_plan'));
    $pdo->exec("DELETE FROM metrics_daily WHERE monitor_id = 9153");
    $pdo->exec("DELETE FROM monitors WHERE id = 9153");

    $digest_en = $digest_preview('en');
    check_true('EN digest se vyrenderoval', str_contains($digest_en, 'Weekly Report'));
    // DB data stays in its original language - only the template translates.
    // Monitor names are the user's own words, and /app's new monitors reach the
    // digest. So are the title of an incident, one the app opened is in Czech,
    // and the reason of an outage, which is what the check said.
    $digest_names = $pdo->query("SELECT DISTINCT monitor_name FROM monitor_events WHERE monitor_name IS NOT NULL
        UNION SELECT name FROM monitors UNION SELECT title FROM incidents
        UNION SELECT SUBSTRING_INDEX(message, ' Důvod: ', -1) FROM incident_updates WHERE message LIKE '% Důvod: %'")->fetchAll(PDO::FETCH_COLUMN);
    $digest_en_clean = str_replace(array_merge(['Testovací web', 'Router bez metrik', 'Síť', 'Weby'], $digest_names), '', $digest_en);
    $digest_leaks = [];
    if (preg_match_all('/[^\s>]*[ěščřžýáíéúůťďňóĚŠČŘŽÝÁÍÉÚŮŤĎŇ][^\s<]*/u', $digest_en_clean, $m)) {
        $digest_leaks = array_slice(array_unique($m[0]), 0, 5);
    }
    check('EN digest nepropouští české řetězce šablony', $digest_leaks, []);

    // A preview must not move the trend base the next real digest compares
    // against. A known snapshot goes in first, so "unchanged" is not "absent".
    $dp_snapshot_saved = $pdo->query("SELECT key_value FROM settings WHERE key_name = 'digest_snapshot_weekly'")->fetchColumn();
    $dp_snapshot = '{"score":42,"saved_at":"2026-01-05T06:00:00+01:00"}';
    $pdo->prepare("INSERT INTO settings (key_name, key_value) VALUES ('digest_snapshot_weekly', ?) ON DUPLICATE KEY UPDATE key_value = VALUES(key_value)")
        ->execute([$dp_snapshot]);

    $digest_cs = $digest_preview('cs');
    check_true('CS digest je česky', str_contains($digest_cs, 'Týdenní report'));
    check('náhled nepřepíše snímek, se kterým srovná příští souhrn',
        $pdo->query("SELECT key_value FROM settings WHERE key_name = 'digest_snapshot_weekly'")->fetchColumn(), $dp_snapshot);
    if ($dp_snapshot_saved === false) {
        $pdo->exec("DELETE FROM settings WHERE key_name = 'digest_snapshot_weekly'");
    } else {
        $pdo->prepare("UPDATE settings SET key_value = ? WHERE key_name = 'digest_snapshot_weekly'")->execute([$dp_snapshot_saved]);
    }

    [$dp_code, $dp_type, $dp_monthly] = $digest_fetch('/api.php?action=digest_preview&period=monthly');
    check('měsíční náhled z api.php: adminovi 200', $dp_code, 200);
    check_true('náhled je HTML, ne JSON (dostal ' . $dp_type . ')', str_starts_with($dp_type, 'text/html'));
    check_true('měsíční náhled je měsíční report', str_contains($dp_monthly, 'Měsíční report'));

    // An unknown period is refused, never shown as the weekly digest.
    foreach (['&period=yearly' => 'neznámé období', '' => 'chybějící období'] as $dp_query => $dp_label) {
        [$dp_bad_code, , $dp_bad_body] = $digest_fetch('/api.php?action=digest_preview' . $dp_query);
        check("náhled souhrnu: {$dp_label} je 400", $dp_bad_code, 400);
        check_false("náhled souhrnu: {$dp_label} nevrátí týdenní report", str_contains($dp_bad_body, 'Týdenní report'));
    }
    [$dp_anon_code, , $dp_anon_body] = api_get($base, 'action=digest_preview&period=weekly');
    check('náhled souhrnu bez přihlášení: 403', $dp_anon_code, 403);
    check_false('a bez kousku souhrnu', str_contains($dp_anon_body, 'report'));

    // The mail said "Žádná doporučení - vše vypadá v pořádku." above a server
    // that had been down for eleven days. Three devices that are fine, and a
    // fourth one with one trouble at a time: whatever the findings call
    // critical, neither report may call the fleet fine. The other half are
    // troubles somebody was told of that the findings call a warning, or not at all.
    $calm_kept = $pdo->query("SELECT id FROM monitors WHERE archived_at IS NULL")->fetchAll(PDO::FETCH_COLUMN);
    $calm_open = $pdo->query("SELECT id, status FROM incidents WHERE status <> 'resolved'")->fetchAll(PDO::FETCH_KEY_PAIR);
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL");
    $pdo->exec("UPDATE incidents SET status = 'resolved' WHERE status <> 'resolved'");
    $calm_now = time();
    // Nothing was watched before this week and this month, so the preview is of them.
    $calm_since = max($calm_now - 1800, strtotime('monday this week 00:00'), strtotime('first day of this month 00:00'));
    /** One device with a row of the log for each of the last thirty minutes. */
    $calm_put = function (int $id, string $name, string $type, array $columns = [], array $details = [], ?array $stages = null) use ($pdo, $calm_now, $calm_since): void {
        $columns += ['status' => 'up', 'target' => 'https://klid.example.test', 'last_checked' => date('Y-m-d H:i:s', $calm_now),
            'created_at' => date('Y-m-d H:i:s', $calm_since)];
        $agent = in_array($type, ['vps', 'openwrt'], true) ? ['agent_version' => '0.1.17', 'agent_last_seen' => $calm_now, 'agent_type' => $type === 'vps' ? 'vps' : 'openwrt'] : [];
        $columns = ['id' => $id, 'name' => $name, 'type' => $type, 'last_details' => json_encode($details + $agent)] + $columns;
        $pdo->prepare('INSERT INTO monitors SET ' . implode(' = ?, ', array_keys($columns)) . ' = ?')->execute(array_values($columns));
        $rows = [];
        for ($i = 30; $i >= 0; $i--) {
            $rows[] = sprintf('(%d, %s, %s, 20, %s, FROM_UNIXTIME(%d))', $id, $pdo->quote($columns['status']), $columns['status'] === 'down' ? "'HTTP 503'" : 'NULL',
                $stages === null ? 'NULL' : $pdo->quote((string)json_encode($stages)), $calm_now - $i * 60);
        }
        $pdo->exec('INSERT INTO monitor_logs (monitor_id, status, error_message, response_time, check_stages, checked_at) VALUES ' . implode(', ', $rows));
    };
    /** The critical findings of one device, and the weekly and the monthly report as text. */
    $calm_said = function (int $id) use ($digest_fetch): array {
        $feed = json_decode($digest_fetch('/api.php?action=findings&limit=500')[2], true);
        $text = fn (string $period): string => html_entity_decode(strip_tags($digest_fetch("/api.php?action=digest_preview&period={$period}")[2]), ENT_QUOTES);
        return [array_column(array_filter($feed['findings'] ?? [], fn (array $f): bool => $f['severity'] === 'critical' && ($id === 0 || $f['monitorId'] === $id)), 'kind'),
            $text('weekly'), $text('monthly')];
    };
    $calm_words = ['Infrastruktura je ve výborném stavu.', 'Infrastruktura je celkově zdravá', 'Žádná kritická akce není momentálně potřeba.', 'Žádná doporučení - vše vypadá v pořádku.'];
    $calm_found = fn (string $mail): array => array_values(array_filter($calm_words, fn (string $w): bool => str_contains($mail, $w)));
    $calm_ok = ['dns' => ['ok' => true], 'tcp' => ['ok' => true], 'tls' => ['ok' => true, 'cert' => ['days_remaining' => 80]], 'http' => ['ok' => true]];
    $digest_preview('cs');
    try {
        $calm_put(9710, 'Klidný web', 'web', stages: $calm_ok);
        $calm_put(9711, 'Klidný server', 'vps', details: ['cpu' => 5, 'ram' => 20, 'hdd' => 30, 'wan_up' => null]);
        $calm_put(9712, 'Klidný router', 'openwrt', details: ['wan_up' => true]);
        [$calm_feed, $calm_week, $calm_month] = $calm_said(0);
        check('souhrn klidné sítě: aplikace nemá nic kritického', $calm_feed, []);
        foreach (['týdenní' => $calm_week, 'měsíční' => $calm_month] as $calm_which => $calm_mail) {
            check("souhrn klidné sítě, {$calm_which}: říká, že je vše v pořádku", $calm_found($calm_mail), [$calm_words[0], $calm_words[2], $calm_words[3]]);
            check_true("souhrn klidné sítě, {$calm_which}: ani výpadek", str_contains($calm_mail, 'Za sledované období nedošlo k žádnému výpadku.'));
        }

        $calm_ago = fn (int $secs): string => date('Y-m-d H:i:s', $calm_now - $secs);
        $calm_asset = bk_asset_create($pdo, 'Zkoumané zařízení');
        $pdo->exec("INSERT INTO domains (name, ends_on, answered_at, registry) VALUES ('prosla.cz', CURDATE() - INTERVAL 3 DAY, NOW(), 'ok')");
        foreach ([
            // name => [type, columns, details, stages, what the findings call critical, what the mail says]
            'služba mimo provoz' => ['web', ['status' => 'down', 'last_status_change' => $calm_ago(11 * 86400)], [], null, 'status_down',
                'Zkoumaný je mimo provoz od ' . date('d.m.Y H:i', $calm_now - 11 * 86400) . '.'],
            'doména skončila' => ['web', ['target' => 'https://www.prosla.cz'], [], $calm_ok, 'domain_expired', 'Registrace domény prosla.cz skončila'],
            'certifikát vypršel' => ['web', [], ['ssl_days_remaining' => -2], ['tls' => ['ok' => true, 'cert' => ['days_remaining' => -2]]], 'ssl_expired',
                'TLS certifikát pro Zkoumaný již vypršel.'],
            'služba serveru selhala' => ['vps', [], ['restart_services' => [['name' => 'nginx', 'state' => 'failed']]], null, 'knowledge_tip_service_failed',
                'Zkoumaný: Služba "nginx" skončila chybou'],
            'na oddíl nejde zapisovat' => ['vps', [], ['fs_readonly' => ['/data' => $calm_now]], null, 'knowledge_tip_fs_readonly', 'Zkoumaný: Na oddíl /data nejde zapisovat.'],
            'SMART varuje' => ['vps', [], ['smart' => 'WARNING'], null, 'knowledge_tip_smart_warning', 'Zkoumaný: SMART hlásí varování'],
            'procesor se přehřívá' => ['vps', [], ['temperature' => 85], null, 'knowledge_tip_temperature_high', 'Zkoumaný: Vysoká teplota CPU'],
            'sledovaný proces neběží' => ['vps', ['monitored_processes' => 'mysqld'], ['missing_processes' => ['mysqld']], null, 'knowledge_tip_process_missing',
                'Zkoumaný: Sledovaný proces "mysqld" neběží'],
            'Minecraft se seká' => ['minecraft', [], ['tps_1m' => 9.5], null, 'knowledge_tip_mc_tps_low', 'Zkoumaný: Minecraft server TPS je nízké'],
            'ServerQuery neodpovídá' => ['teamspeak', [], [], ['query' => ['ok' => false]], 'knowledge_tip_ts3_serverquery', 'Zkoumaný: ServerQuery neodpovídá'],
            'router bez firewallu' => ['openwrt', [], ['wan_up' => true, 'firewall_off_since' => $calm_now - 3600], null, 'firewall_off',
                'Zkoumaný: Pravidla firewallu nejsou načtená'],
            'oddíl routeru je plný' => ['openwrt', [], ['wan_up' => true, 'filesystems' => [['mount' => '/srv', 'fstype' => 'ext4', 'total_kb' => 1048576, 'used_pct' => 99.0, 'avail_kb' => 10485]]],
                null, 'fs_nearly_full', 'Zkoumaný: Plný oddíl'],
            'WAN bez internetu' => ['openwrt', [], ['wan_up' => true, 'wan_alert_sent' => true], null, null, 'Zkoumaný: Primární WAN bez internetu'],
            'agent mlčí pod běžící službou' => ['teamspeak', [], ['agent_last_seen' => $calm_now - 3 * 3600], null, null, 'Zkoumaný: Agent nehlásí data už 180 minut'],
            'procesor nad limitem' => ['vps', [], ['cpu' => 97], null, null, 'Server Zkoumaný má vysoké vytížení CPU'],
            'restart, který by nic neudělal' => ['vps', ['restart_service' => 'nginx'], ['restart_services' => []], null, null,
                'Zkoumaný: Automatický restart služby nginx teď nefunguje'],
            'zapnutí serveru, které by nevyšlo' => ['vps', ['asset_id' => $calm_asset], [], null, null, 'Zkoumané zařízení: Automatické zapnutí serveru teď nefunguje'],
            'převzatý incident' => ['web', [], [], $calm_ok, null, 'Incident „Výměna switche“ je otevřený od'],
        ] as $calm_case => [$calm_type, $calm_columns, $calm_details, $calm_stages, $calm_critical, $calm_needle]) {
            $calm_put(9719, 'Zkoumaný', $calm_type, $calm_columns, $calm_details, $calm_stages);
            if (isset($calm_details['cpu'])) {
                $pdo->exec('INSERT INTO vps_metrics (monitor_id, cpu_usage, ram_usage, hdd_usage) VALUES (9719, 97, 20, 30)');
            } elseif (isset($calm_columns['asset_id'])) {
                $pdo->exec("INSERT INTO hosting_links (asset_id, panel_origin, api_key, api_hash, error, checked_at, auto_start) VALUES ({$calm_asset}, 'https://panel.example.test', 'x', 'x', 'refused', NOW(), 1)");
            } elseif ($calm_case === 'převzatý incident') {
                $pdo->exec("INSERT INTO incidents (title, status, acknowledged_by, acknowledged_at) VALUES ('Výměna switche', 'investigating', 'admin', NOW())");
            }
            [$calm_feed, $calm_week, $calm_month] = $calm_said(9719);
            if ($calm_critical !== null) {
                check_true("souhrn, {$calm_case}: aplikace to má za kritické", array_filter($calm_feed, fn (string $kind): bool => str_starts_with($kind, $calm_critical)) !== []);
            }
            check("souhrn, {$calm_case}: ani týdenní, ani měsíční neříká, že je vše v pořádku", [$calm_found($calm_week), $calm_found($calm_month)], [[], []]);
            check("souhrn, {$calm_case}: oba řeknou, co se děje", [str_contains($calm_week, $calm_needle), str_contains($calm_month, $calm_needle)], [true, true]);
            foreach (['monitor_logs', 'vps_metrics', 'monitor_events'] as $calm_table) {
                $pdo->exec("DELETE FROM {$calm_table} WHERE monitor_id = 9719");
            }
            $pdo->exec("DELETE FROM monitors WHERE id = 9719");
        }

        // One failed request of a remote probe and a router ten minutes late
        // with its report were two outages in the mail and none in Reporty.
        // They cost some availability, and nobody was told of either.
        $pdo->exec("DELETE FROM incidents WHERE title = 'Výměna switche'");
        $calm_put(9716, 'Web se sondou', 'web', stages: $calm_ok);
        $pdo->exec('INSERT INTO monitor_logs (monitor_id, status, error_message, source, checked_from, checked_at) VALUES (9716, \'down\', \'timeout\', \'probe\', \'Frankfurt\', FROM_UNIXTIME(' . ($calm_now - 605) . '))');
        $calm_put(9717, 'Router po odmlce', 'openwrt', details: ['wan_up' => true]);
        $pdo->exec('DELETE FROM monitor_logs WHERE monitor_id = 9717 AND checked_at BETWEEN FROM_UNIXTIME(' . ($calm_now - 1500) . ') AND FROM_UNIXTIME(' . ($calm_now - 900) . ')');
        $pdo->exec('UPDATE monitors SET created_at = FROM_UNIXTIME(' . ($calm_now - 1800) . ') WHERE id BETWEEN 9710 AND 9717');
        /** What a report counts: outages, those of the map, who lost availability, and the same outages by Reporty. */
        $calm_count = function (string $period) use ($pdo, $digest_fetch): array {
            bk_archived_monitor_ids($pdo, true);
            bk_rollup_daily_uptime($pdo, 1);
            $data = bk_test_digest($pdo, $period);
            $page = json_decode($digest_fetch('/api.php?action=sla_report&days=' . ($period === 'monthly' ? 30 : 7))[2], true);
            $lost = array_column($data['worst_monitors'], 'name');
            sort($lost);
            return [$data['incident_count'], array_sum($data['monthly']['incident_heatmap'] ?? []), $lost,
                array_sum(array_column($page['monitors'] ?? [], 'incidentCount'))];
        };
        check('týdenní: selhání sondy a krátká odmlka nejsou výpadek, dostupnost ano', $calm_count('weekly'), [0, 0, ['Router po odmlce', 'Web se sondou'], 0]);
        check('měsíční stejně, i v mapě dnů', $calm_count('monthly'), [0, 0, ['Router po odmlce', 'Web se sondou'], 0]);
        check('nad monitorem, který přišel o dostupnost, nestojí, že výpadek nebyl, ani žádný jako největší', array_map(
            fn (string $period): array => array_filter(['nedošlo k žádnému výpadku', 'Největší incident'], fn (string $w): bool => str_contains(render_digest_html(bk_test_digest($pdo, $period)), $w)),
            ['weekly', 'monthly']), [[], []]);

        // The same router silent for the whole limit: cron put it down and
        // told of it, with one row and one incident.
        $pdo->exec('DELETE FROM monitor_logs WHERE monitor_id = 9717');
        $calm_put(9718, 'Router mimo provoz', 'openwrt', details: ['wan_up' => true]);
        $pdo->exec('INSERT INTO monitor_logs (monitor_id, status, error_message, checked_at) VALUES (9718, \'up\', NULL, FROM_UNIXTIME(' . ($calm_now - 5400) . ')),
            (9718, \'down\', \'Agent nehlásí data\', FROM_UNIXTIME(' . ($calm_now - 2400) . '))');
        $dg_outage(9718, $calm_now - 2400, $calm_now - 1800, 'Agent nehlásí data');
        check('odmlka, o které přišla zpráva, je jeden výpadek v obou i v Reportech', [array_diff_key($calm_count('weekly'), [2 => 0]), array_diff_key($calm_count('monthly'), [2 => 0])],
            [[0 => 1, 1 => 0, 3 => 1], [0 => 1, 1 => 1, 3 => 1]]);
    } finally {
        $pdo->exec("DELETE FROM incidents WHERE title = 'Výměna switche' OR monitor_id = 9718");
        $pdo->exec("DELETE FROM domains WHERE name = 'prosla.cz'");
        $pdo->exec("DELETE FROM assets WHERE name = 'Zkoumané zařízení'");
        $pdo->exec("DELETE FROM monitor_logs WHERE monitor_id BETWEEN 9710 AND 9719");
        $pdo->exec("DELETE FROM monitors WHERE id BETWEEN 9710 AND 9719");
        $pdo->exec('UPDATE monitors SET archived_at = NULL WHERE id IN (' . implode(',', array_map('intval', $calm_kept)) . ')');
        foreach ($calm_open as $calm_id => $calm_status) {
            $pdo->prepare("UPDATE incidents SET status = ? WHERE id = ?")->execute([$calm_status, $calm_id]);
        }
    }

    // Cleanup: the admin back to the global language.
    $digest_preview('');
}

// =======================================================================
// What the mail says is what happened: which certificates end soon, whose DNS
// failed, what came and what went in a busy week, how many outages there were
// and where, which day was the worst and when nobody measured at all.
// =======================================================================
$pdo->beginTransaction();
$dw_settings = $GLOBALS['system_settings'];
try {
    $dw_now = time();
    $dw_first = strtotime('-6 day', strtotime('today'));
    foreach (['monitor_logs', 'uptime_daily', 'monitor_events'] as $dw_table) {
        $pdo->exec("DELETE FROM {$dw_table}");
    }
    $pdo->exec('UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL');
    $pdo->exec("UPDATE incidents SET status = 'resolved' WHERE status <> 'resolved'");
    $GLOBALS['system_settings'] = array_diff_key($dw_settings, array_flip(['ssl_alert_days', 'collection_rhythm', 'digest_snapshot_weekly', 'digest_snapshot_monthly']));
    $dw_monitor = $pdo->prepare("INSERT INTO monitors (id, name, type, target, status, created_at, archived_at) VALUES (?, ?, ?, 'https://dw.example.test', 'up', NOW() - INTERVAL 90 DAY, ?)");
    $dw_check = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, check_stages, checked_from, checked_at) VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(?))");
    $dw_event = $pdo->prepare("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at) VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(?))");
    $dw_stages = static fn (int $cert, bool $dns): string => (string)json_encode(['dns' => ['ok' => $dns], 'tls' => ['ok' => true, 'cert' => ['days_remaining' => $cert]]]);
    foreach ([[9401, 'Obchod', 14, true], [9402, 'Forum', 15, true], [9403, 'Blog', 80, false], [9404, 'Wiki', 80, false]] as [$dw_id, $dw_name, $dw_cert, $dw_dns]) {
        $dw_monitor->execute([$dw_id, $dw_name, 'web', null]);
        $dw_check->execute([$dw_id, 'up', 20, $dw_stages($dw_cert, $dw_dns), 'Main Server', $dw_now - 60]);
    }
    $dw_monitor->execute([9405, 'Archivovany', 'openwrt', date('Y-m-d H:i:s')]);
    $dw_monitor->execute([9406, 'Router', 'openwrt', null]);
    bk_archived_monitor_ids($pdo, true);

    // "Soon" is the limit of the alerts. The mail had a month of its own.
    $dw_certs = function (?string $limit) use ($pdo): array {
        unset($GLOBALS['system_settings']['ssl_alert_days']);
        if ($limit !== null) {
            $GLOBALS['system_settings']['ssl_alert_days'] = $limit;
        }
        $data = bk_test_digest($pdo, 'weekly');
        return [$data['ssl']['expiring'], count(array_filter($data['recommendations'], fn (string $r): bool => str_contains($r, 'TLS')))];
    };
    check('souhrn: „brzy vyprší“ podle nastavení upozornění, výchozích 14 dní a 20 dní', [$dw_certs(null), $dw_certs('20')], [[1, 1], [2, 2]]);
    unset($GLOBALS['system_settings']['ssl_alert_days']);
    // The number of websites without DNS stood under the names of the same ones, as "checks of the period".
    $dw_dns = bk_test_digest($pdo, 'weekly');
    check('souhrn: web bez DNS se řekne jednou a jménem, a do varování se počítá taky jednou',
        [array_map(fn (string $r): string => strstr($r, ' znamená', true) ?: $r, array_values(array_filter($dw_dns['recommendations'], fn (string $r): bool => str_contains($r, 'DNS')))), $dw_dns['dns']['failures'], $dw_dns['warning_count']],
        [['Blog: Selhání DNS', 'Wiki: Selhání DNS'], 2, 3]);

    // A line that dropped all week: the newest 25 events of any kind were all
    // the mail knew of, so what came on the first day was not in it.
    $dw_event->execute([9401, 'Obchod', 'web', 'monitor_added', 'x', $dw_first + 60]);
    $dw_event->execute([null, 'Stara sluzba', 'web', 'monitor_removed', 'x', $dw_first + 120]);
    $dw_event->execute([9405, 'Archivovany', 'openwrt', 'monitor_added', 'x', $dw_first + 180]);
    $dw_event->execute([9405, 'Archivovany', 'openwrt', 'cert_renewed', 'x', $dw_now - 5]);
    foreach (range(1, 30) as $dw_i) {
        $dw_event->execute([9406, 'Router', 'openwrt', $dw_i % 2 ? 'wan_lost' : 'wan_restored', 'WAN dole', $dw_now - 4000 + $dw_i]);
    }
    $dw_event->execute([9406, 'Router', 'openwrt', 'oom_kill', 'x', $dw_now - 10]);
    $dw_week = bk_test_digest($pdo, 'weekly');
    $dw_month = bk_test_digest($pdo, 'monthly');
    check('souhrn: co přibylo a ubylo, je v něm i po rušném týdnu, archivovaný monitor ne', [array_column($dw_week['new_servers'], 'name'), array_column($dw_week['removed_servers'], 'name')],
        [['Obchod'], ['Stara sluzba']]);
    check('měsíční: nových monitorů je tolik, kolik jich vypíše', [$dw_month['monthly']['growth']['new_monitors'], count($dw_month['new_servers'])], [1, 1]);
    check('souhrn: ze změn nejnovějších šest, bez archivovaného monitoru a bez paměti routeru, a kolik jich je ještě',
        [array_count_values($dw_week['config_change_examples']), $dw_week['config_change_more'], $dw_week['ssl']['renewed']],
        [['Router: primární připojení (WAN) je opět funkční' => 3, 'Router: primární připojení (WAN) přestalo fungovat' => 3], 24, 0]);
    $dw_text = static fn (array $data): string => (string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('</div>', ' ', render_digest_html($data)))));
    check('a e-mail to řekne', substr_count($dw_text($dw_week), '… a ještě 24 v aplikaci.'), 1);
    foreach (range(1, 27) as $dw_i) {
        $dw_event->execute([null, "Novy {$dw_i}", 'web', 'monitor_added', 'x', $dw_now - 100 + $dw_i]);
    }
    $dw_many = bk_test_digest($pdo, 'weekly');
    check('souhrn: z 28 nových jich vypíše 25 a řekne, kolik jich chybí', [count($dw_many['new_servers']), $dw_many['fleet_more'], substr_count($dw_text($dw_many), '… a ještě 3 v aplikaci.')], [25, 3, 1]);

    // Every event in the language of the mail. The stored description is Czech.
    $pdo->exec('DELETE FROM monitor_events');
    foreach (['scheme_upgraded', 'dns_lost', 'dns_recovered', 'cert_renewed', 'agent_connected', 'agent_disconnected'] as $dw_i => $dw_type) {
        $dw_event->execute([9402, 'Forum', 'web', $dw_type, 'Česky řečené', $dw_now - 100 + $dw_i]);
    }
    $GLOBALS['system_settings']['collection_rhythm'] = json_encode(['at' => $dw_now, 'step' => 60, 'standstills' => [[$dw_now - 10000, $dw_now - 2000]]]);
    $dw_english = bk_with_email_lang('en', fn (): string => $dw_text(bk_test_digest($pdo, 'monthly')));
    check('anglický souhrn je anglicky i se změnami, DNS a stáním monitoringu', [preg_match_all('/\S*[ěščřžýáíéúůťďňó]\S*/ui', $dw_english, $dw_found) ? $dw_found[0] : [],
        array_map(fn (string $w): int => substr_count($dw_english, $w), ['Forum: the agent stopped sending data', 'Websites without DNS at the last check', 'did not run for 2 h 13 min in total', 'Forum: ', 'digest_'])], [[], [1, 1, 1, 6, 0]]);

    // The time in which the monitoring stood still belongs to nobody's
    // availability, and three days of it read as a week without an outage.
    $dw_still = function (array $stretches, string $period = 'weekly') use ($pdo, $dw_now): array {
        $GLOBALS['system_settings']['collection_rhythm'] = json_encode(['at' => $dw_now, 'step' => 60, 'standstills' => $stretches]);
        return array_values(array_filter(bk_test_digest($pdo, $period)['executive_summary'], fn (mixed $s): bool => is_string($s) && str_contains($s, 'neběžel')));
    };
    $dw_long = [[$dw_first - 90000, $dw_first - 3600], [$dw_first - 3600, $dw_first + 5400], [$dw_now - 3000, $dw_now - 1200]];
    check('souhrn: jak dlouho v něm monitoring stál, jen ve dnech, o kterých je, a do hodiny nic', [$dw_still($dw_long), $dw_still($dw_long, 'monthly'), $dw_still([[$dw_now - 3599, $dw_now]])],
        [['Samotný monitoring dohromady 2 h neběžel, o té době souhrn nic neví.'], ['Samotný monitoring dohromady 1 d 3 h neběžel, o té době souhrn nic neví.'], []]);
    unset($GLOBALS['system_settings']['collection_rhythm']);

    // One, three and five outages, and the longest of them.
    $dw_said = [];
    foreach ([[1, 9406], [2, 9402], [2, 9406]] as $dw_i => [$dw_count, $dw_id]) {
        foreach (range(1, $dw_count) as $dw_n) {
            $dg_outage($dw_id, $dw_now - 3000 + 120 * $dw_n, $dw_now - 2940 + 120 * $dw_n + 5 * $dw_i);
        }
        $dw_said[] = array_values(array_filter(bk_test_digest($pdo, 'weekly')['executive_summary'], fn (mixed $s): bool => is_string($s) && str_contains($s, 'Zaznamenali')))[0] ?? null;
    }
    check('souhrn: 1 incident, 3 incidenty, 5 incidentů, a u koho byl ten nejdelší', $dw_said,
        ['Zaznamenali jsme 1 incident, největší u monitoru Router.', 'Zaznamenali jsme 3 incidenty, největší u monitoru Forum.', 'Zaznamenali jsme 5 incidentů, největší u monitoru Router.']);
    $pdo->exec('DELETE FROM incidents WHERE monitor_id IN (9402, 9406)');
    check('žádný, dva, čtyři a jedenáct', array_map('bk_plural_form', [0, 2, 4, 11]), ['many', 'few', 'few', 'many']);

    // One millisecond is no better and no worse.
    $dw_trend = function (int $before) use ($pdo): array {
        $GLOBALS['system_settings']['digest_snapshot_weekly'] = json_encode(['avg_latency' => $before, 'score_rules' => BK_DIGEST_SCORE_RULES]);
        $data = bk_test_digest($pdo, 'weekly');
        return [$data['trend_latency'], count(array_filter($data['executive_summary'], fn (mixed $s): bool => is_string($s) && str_starts_with($s, 'Latence')))];
    };
    $pdo->exec('DELETE FROM monitor_logs');
    $dw_check->execute([9401, 'up', 100, null, 'Main Server', $dw_now - 60]);
    bk_rollup_daily_uptime($pdo, 1);
    check('souhrn: odezva se zlepšila nebo zhoršila až od pěti procent', array_map($dw_trend, [100, 104, 96, 110, 90]), [['flat', 0], ['flat', 0], ['flat', 0], ['down', 1], ['up', 1]]);

    // A remote place measures its own distance, and its failed check the time
    // it waited. The average counts neither, and the first mail that counts it
    // this way does not compare it with the one before.
    $dw_place = $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_from, source, checked_at) VALUES (9401, ?, ?, 'Tokio, JP', 'probe', FROM_UNIXTIME(?))");
    $dw_place->execute(['up', 400, $dw_now - 50]);
    $dw_place->execute(['down', 8000, $dw_now - 40]);
    bk_rollup_daily_uptime($pdo, 1);
    $GLOBALS['system_settings']['digest_snapshot_weekly'] = json_encode(['score' => 60, 'avg_latency' => 200, 'score_rules' => BK_DIGEST_SCORE_RULES - 1]);
    $dw_mixed = bk_test_digest($pdo, 'weekly');
    check('souhrn: průměrná odezva jen z hostingu, vzdálené místo má svou, bez čekání neúspěšné kontroly, a s jinak počítanou se nesrovná',
        [$dw_mixed['avg_latency'], array_column($dw_mixed['regions'], 'avg_latency', 'name'), $dw_mixed['trend_latency'], $dw_mixed['score_prev']],
        [100, ['Tokio, JP' => 400], null, null]);
    unset($GLOBALS['system_settings']['digest_snapshot_weekly']);
    $pdo->exec("DELETE FROM monitor_logs WHERE source = 'probe'");

    // The worst day in time: a router silent for ten hours writes no row, and
    // the day on which a website was slow for an hour stood there instead.
    $dw_day = $pdo->prepare('INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up, checks_warning, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 0, 0)');
    [$dw_silent, $dw_slow] = [date('Y-m-d', strtotime('-9 day')), date('Y-m-d', strtotime('-4 day'))];
    $dw_day->execute([9406, $dw_silent, 840, 840, 0, 50400, 0, 36000]);
    $dw_day->execute([9401, $dw_silent, 1440, 1440, 0, 86400, 0, 0]);
    $dw_day->execute([9406, $dw_slow, 1440, 1440, 0, 86400, 0, 0]);
    $dw_day->execute([9401, $dw_slow, 1440, 1380, 60, 82800, 3600, 0]);
    for ($dw_i = 0; $dw_i < 60; $dw_i++) {
        $dw_check->execute([9401, $dw_i < 5 ? 'warning' : 'up', 20, null, 'Main Server', strtotime($dw_slow . ' 10:00:00') + 60 * $dw_i]);
    }
    $dw_days = bk_test_digest($pdo, 'monthly')['monthly'];
    $dw_figures = static fn (string $lang): array => bk_with_email_lang($lang, function () use ($pdo, $dw_text): array {
        $mail = $dw_text(bk_test_digest($pdo, 'monthly'));
        return [preg_match('/(?:Dostupnost za období|Availability for the period): (\d\d)(\D)\d{3} %\./u', $mail, $m) ? [$m[1], $m[2]] : null,
            preg_match('/(?:Nejhorší den|Worst day)\s*\S+ · (\S+ %)/u', $mail, $m) ? $m[1] : null];
    });
    check('měsíční: čísla podle jazyka e-mailu', [$dw_figures('cs'), $dw_figures('en')], [[['89', ','], '79,17 %'], [['89', '.'], '79.17 %']]);
    check('měsíční: nejhorší den je ten, kdy router mlčel, ne ten s pomalým webem', [$dw_days['worst_day'], $dw_days['best_day']['uptime']],
        [['date' => date('d.m.', strtotime($dw_silent)), 'uptime' => 79.17], 100.0]);

    // The best and the worst are two, or nothing. One region was both, and so was a day like any other.
    $dw_extremes = function () use ($pdo, $dw_text): array {
        $mails = $dw_text(bk_test_digest($pdo, 'monthly')) . $dw_text(bk_test_digest($pdo, 'weekly'));
        return [substr_count($mails, 'Nejlepší region'), substr_count($mails, 'Nejhorší region'), substr_count($mails, 'Nejhorší den')];
    };
    $pdo->exec('DELETE FROM monitor_logs');
    $pdo->exec('DELETE FROM uptime_daily');
    foreach ([60, 120] as $dw_i) {
        $dw_check->execute([9401, 'up', 100, null, 'Praha', $dw_now - $dw_i]);
    }
    $dw_one = $dw_extremes();
    $dw_check->execute([9401, 'up', 180, null, 'Brno', $dw_now - 60]);
    $dw_two = $dw_extremes();
    $dw_check->execute([9401, 'down', null, null, 'Brno', $dw_now - 30]);
    check('souhrn: nejlepší a nejhorší region jen tam, kde jsou dva, den stejně tak', [$dw_one, $dw_two, $dw_extremes()], [[0, 0, 0], [2, 2, 0], [3, 3, 0]]);
    // A tile with a dash and no name stood in the weekly mail for the goal of the month.
    check('týdenní: žádná dlaždice beze jména', array_map(fn (string $p): int => preg_match_all('#margin-top:4px;[^>]*></div>#', render_digest_html(bk_test_digest($pdo, $p))), ['weekly', 'monthly']), [0, 0]);

    check('starý agent se má aktualizovat na novější verzi, ne na pevnou', array_map(fn (string $l): bool => (bool)preg_match('/0\.1\.\d/', bk_with_email_lang($l, fn (): string => t('digest_router_agent_old'))), ['cs', 'en']), [false, false]);
} finally {
    $pdo->rollBack();
    $GLOBALS['system_settings'] = $dw_settings;
    bk_archived_monitor_ids($pdo, true);
}

// =======================================================================
// Which days the mail is of. A server that was down on Monday afternoon and
// back in the evening was in no weekly mail: the one of that morning was out,
// and the next one began on Monday at eight, or counted its first day whole.
// =======================================================================
$pdo->beginTransaction();
$ds_settings = $GLOBALS['system_settings'];
try {
    foreach (['monitor_logs', 'uptime_daily', 'monitor_events', 'agent_actions', 'hosting_starts', 'incidents'] as $ds_table) {
        $pdo->exec("DELETE FROM {$ds_table}");
    }
    $pdo->exec('UPDATE monitors SET archived_at = NOW() WHERE archived_at IS NULL');
    $pdo->exec("UPDATE users SET created_at = NOW()");
    $GLOBALS['system_settings'] = array_diff_key($ds_settings, array_flip(['collection_rhythm', 'digest_snapshot_weekly', 'digest_snapshot_monthly', 'hub_location']));
    $pdo->exec("INSERT INTO monitors (id, name, type, target, status, last_details, created_at) VALUES
        (9501, 'Donald', 'web', 'https://ds.example.test', 'up', NULL, NOW() - INTERVAL 100 DAY),
        (9502, 'Tichy router', 'openwrt', 'ds.example.test', 'down', '{\"agent_last_seen\": 1}', NOW() - INTERVAL 100 DAY),
        (9503, 'Dnes pridany web', 'web', 'https://ds3.example.test', 'unknown', NULL, NOW())");
    bk_archived_monitor_ids($pdo, true);
    $ds_today = strtotime('today');
    [$ds_week, $ds_month] = [strtotime('monday this week 00:00'), strtotime('first day of this month 00:00')];
    [$ds_week_before, $ds_month_before] = [strtotime('-7 days', $ds_week), strtotime('-1 month', $ds_month)];
    $ds_said = fn (array $data): array => [$data['range_from'], $data['range_to'], $data['incident_count'], $data['biggest_incident']['date'] ?? null, $data['biggest_incident']['duration_sec'] ?? null];

    // Whichever day this runs, the mail is of the week and of the month before.
    foreach (['weekly' => [$ds_week_before, $ds_week], 'monthly' => [$ds_month_before, $ds_month]] as $ds_period => [$ds_from, $ds_to]) {
        $pdo->exec('DELETE FROM incidents');
        $dg_outage(9501, $ds_from + 14 * 3600, $ds_from + 18 * 3600);
        $dg_outage(9501, $ds_from - 7200, $ds_from - 1);
        $dg_outage(9501, $ds_to, $ds_to + 60);
        check("e-mail {$ds_period}: celé minulé období a v něm výpadek prvního dne odpoledne", $ds_said(build_digest_data($pdo, $ds_period)),
            [date('d.m.Y', $ds_from), date('d.m.Y', $ds_to - 1), 1, date('d.m.Y', $ds_from), 4 * 3600]);
    }

    // What came after its last second belongs to the next one, whatever it is.
    [$ds_from, $ds_to] = [strtotime('-9 day', $ds_today), strtotime('-6 day', $ds_today)];
    // An incident that a person opened can hold several outages, and none of
    // them is the incident's own time. What a person writes into it ends none.
    $pdo->exec('DELETE FROM incidents');
    $pdo->prepare("INSERT INTO incidents (title, status, monitor_id, created_at) VALUES ('Výměna disku', 'investigating', 9501, FROM_UNIXTIME(?))")->execute([$ds_from - 3 * 86400]);
    $ds_long = (int)$pdo->lastInsertId();
    foreach ([[-2 * 86400, 'Automaticky detekován výpadek. Důvod: před'], [-86400, 'Monitor je opět dostupný.'], [3600, 'Automaticky detekován výpadek. Důvod: v něm'], [7200, 'Monitor je opět dostupný.', 0], [10800, 'Monitor je opět dostupný.'],
        [$ds_to - $ds_from, 'Automaticky detekován výpadek. Důvod: po něm']] as $ds_line) {
        $pdo->prepare("INSERT INTO incident_updates (incident_id, status, automatic, message, created_at) VALUES (?, 'investigating', ?, ?, FROM_UNIXTIME(?))")->execute([$ds_long, $ds_line[2] ?? 1, $ds_line[1], $ds_from + $ds_line[0]]);
    }
    check('z incidentu, který založil člověk, jen výpadek těch dnů', bk_incident_outages($pdo, [9501, 9502], $ds_from, $ds_to),
        [9501 => [['from' => $ds_from + 3600, 'to' => $ds_from + 10800, 'closed' => null, 'reason' => 'v něm']]]);
    $pdo->exec('DELETE FROM incidents');
    $ds_user = $pdo->prepare("INSERT INTO users (username, password_hash, email, role, created_at) VALUES (?, 'x', ?, 'user', FROM_UNIXTIME(?))");
    foreach ([$ds_from - 1, $ds_from, $ds_to - 1, $ds_to] as $ds_i => $ds_at) {
        $pdo->prepare("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at) VALUES (9501, ?, 'web', ?, 'x', FROM_UNIXTIME(?))")
            ->execute(["Novy {$ds_i}", 'monitor_added', $ds_at]);
        $pdo->prepare("INSERT INTO monitor_events (monitor_id, monitor_name, monitor_type, event_type, description, occurred_at) VALUES (9501, ?, 'web', ?, 'x', FROM_UNIXTIME(?))")
            ->execute(["Zmena {$ds_i}", 'dns_lost', $ds_at]);
        $pdo->prepare("INSERT INTO agent_actions (monitor_id, action_type, automatic, status, created_at) VALUES (9502, 'restart_wan', 1, 'executed', FROM_UNIXTIME(?))")->execute([$ds_at]);
        $pdo->prepare("INSERT INTO monitor_logs (monitor_id, status, response_time, checked_from, source, checked_at) VALUES (9501, ?, ?, 'Praha', 'probe', FROM_UNIXTIME(?))")
            ->execute([in_array($ds_i, [1, 2], true) ? 'up' : 'down', 10 * $ds_i, $ds_at]);
        $ds_user->execute(["ds{$ds_i}", "ds{$ds_i}@example.test", $ds_at]);
    }
    $GLOBALS['system_settings']['collection_rhythm'] = json_encode(['at' => time(), 'step' => 60, 'standstills' => [[$ds_from - 3600, $ds_from + 3600], [$ds_to - 3600, $ds_to + 3600]]]);
    $ds_data = build_digest_data($pdo, 'monthly', ['from' => $ds_from, 'to' => $ds_to]);
    check('co přišlo před první nebo po poslední vteřině, v něm není: monitory, změny, účty, opravy, místa a stání monitoringu', [
        array_column($ds_data['new_servers'], 'name'), $ds_data['config_change_examples'], $ds_data['monthly']['growth'], array_column($ds_data['repairs'], 'tries'), $ds_data['regions'],
        array_values(array_filter($ds_data['executive_summary'], fn (mixed $s): bool => is_string($s) && str_contains($s, 'neběžel'))),
    ], [['Novy 2', 'Novy 1'], ['Zmena 2: ' . t('digest_event_dns_lost'), 'Zmena 1: ' . t('digest_event_dns_lost')], ['new_monitors' => 2, 'new_users' => 2], [2],
        [['name' => 'Praha', 'uptime' => 100.0, 'avg_latency' => 15]], ['Samotný monitoring dohromady 2 h neběžel, o té době souhrn nic neví.']]);
    unset($GLOBALS['system_settings']['collection_rhythm']);

    // A month whose first days have lost their checks. What is counted stays
    // in the daily rows, only the places do not know it.
    $ds_day = $pdo->prepare('INSERT INTO uptime_daily (monitor_id, day, checks_total, checks_up, avg_response_ms, secs_up, secs_down, secs_warning, secs_silent, secs_maintenance, secs_unmeasured) VALUES (9501, ?, ?, ?, ?, ?, ?, 0, 0, 0, 0)');
    foreach ([39 => [1000, 100, 0], 35 => [3000, 20, 0], 10 => [500, null, 0], 41 => [7, 9, 43200], 8 => [7, 9, 43200]] as $ds_ago => [$ds_checks, $ds_ms, $ds_down]) {
        $ds_day->execute([date('Y-m-d', strtotime("-{$ds_ago} day", $ds_today)), $ds_checks, $ds_checks, $ds_ms, 86400 - $ds_down, $ds_down]);
    }
    $ds_kept = strtotime('-' . bk_personal_data_limits()['measurement_days'] . ' day');
    $ds_text = fn (array $data): string => (string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('</div>', ' ', render_digest_html($data)))));
    $ds_places = function (int $first, int $last) use ($pdo, $ds_today, $ds_text): array {
        $data = build_digest_data($pdo, 'monthly', ['from' => strtotime("-{$first} day", $ds_today), 'to' => strtotime("-{$last} day", $ds_today)]);
        return [$data['total_checks'], $data['avg_latency'], $data['availability'], $data['monthly']['worst_day']['uptime'] ?? null, $data['region_count'], $data['regions_since'],
            preg_match('/Regiony(?: \(od [\d.]+\))? Region/u', $ds_text($data), $m) ? $m[0] : null];
    };
    check('měsíc, jehož první dny už kontroly nemají: kolik jich bylo, vážený průměr odezvy a od kdy ví o místech', [$ds_places(40, 8), $ds_places(40, 34), $ds_places(30, 8), $ds_places(9, 6)], [
        [4500, 40, 100.0, 100.0, 1, date('d.m.', $ds_kept), 'Regiony (od ' . date('d.m.', $ds_kept) . ') Region'],
        [4000, 40, 100.0, 100.0, null, date('d.m.', $ds_kept), null],
        [500, null, 100.0, 100.0, 1, null, 'Regiony Region'],
        [7, 9, 50.0, 50.0, 1, null, 'Regiony Region'],
    ]);

    // Silent all week: no check of it is anywhere, only its time is.
    bk_rollup_daily_uptime_time($pdo, 9);
    $ds_data = build_digest_data($pdo, 'weekly', ['from' => $ds_from, 'to' => $ds_to]);
    check('router, který celý týden mlčel, je mezi nejhoršími', array_map(fn (array $m): array => [$m['name'], $m['uptime_pct']], array_values(array_filter($ds_data['worst_monitors'], fn (array $m): bool => (int)$m['monitor_id'] === 9502))),
        [['Tichy router', 0.0]]);

    // Compared with the week before: a preview on Wednesday finds the figures
    // of the mail that went on Monday, and those are its own.
    $ds_kept_figures = function (int $saved, ?array $before) use ($pdo, $ds_week_before): array {
        $GLOBALS['system_settings']['digest_snapshot_weekly'] = json_encode(['score' => 90, 'score_rules' => BK_DIGEST_SCORE_RULES, 'saved_at' => date('c', $saved)] + ($before === null ? [] : ['before' => $before]));
        $data = build_digest_data($pdo, 'weekly');
        return [$data['score_prev'], $data['snapshot']['before']['score'] ?? null, isset($data['snapshot']['before']['before'])];
    };
    $ds_older = ['score' => 50, 'score_rules' => BK_DIGEST_SCORE_RULES, 'saved_at' => date('c', $ds_week_before + 8 * 3600)];
    check('souhrn se srovná s týdnem předtím: odeslaný minulé pondělí, odeslaný toto pondělí a ten, který z doby před aktualizací předchozí nezná', [
        $ds_kept_figures($ds_week_before + 8 * 3600, $ds_older), $ds_kept_figures($ds_week, $ds_older), $ds_kept_figures($ds_week + 8 * 3600, null)],
        [[90, 90, false], [50, 50, false], [null, null, false]]);
} finally {
    $pdo->rollBack();
    $GLOBALS['system_settings'] = $ds_settings;
    bk_archived_monitor_ids($pdo, true);
}
