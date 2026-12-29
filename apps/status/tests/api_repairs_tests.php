<?php
/**
 * A part of run_api_tests.php, which includes it and says why there are parts:
 * switching a server on, restarting a service and a WAN.
 *
 * @var PDO $pdo the test database
 * @var string $base the address of the test server
 * @var string $cookie_jar the session of the first admin
 */

// =======================================================================
// The link from a device to its hosting's panel (hosting_panel.php).
//
// Against a panel that speaks TLS on this machine and logs every request
// that reached it (fixtures/solusvm_panel.php). The key can switch the server
// off as well, so what never left matters as much as what came back.
// =======================================================================
$hp_asked = bk_test_tls_asked(...);
$hp_do = fn (string $what, int $asset, array $fields = []): array
    => api_post($base, "action=hosting_{$what}", ['asset_id' => $asset] + $fields, $cookie_jar);
$hp_post = fn (string $what, int $asset, array $fields = []): array => $hp_do("link_{$what}", $asset, $fields);
$hp_link = fn (int $asset): array => array_slice(api_get_auth($base, "action=hosting_link&asset_id={$asset}", $cookie_jar), 0, 2);
$hp_said = fn (array $res): array => [$res[1]['link']['state'] ?? null, $res[1]['link']['error'] ?? null, $res[1]['link']['detail'] ?? null];
$hp_hash = 'H-' . bin2hex(random_bytes(12));

[$hp_process, $hp_port, $hp_log, $hp_pipes] = bk_test_tls_server($bk_test_tls['trusted']);
[$hp_foreign, $hp_foreign_port, $hp_foreign_log, $hp_foreign_pipes] = bk_test_tls_server($bk_test_tls['foreign']);
$hp_vps = bk_monitor_create($pdo, ['name' => 'VPS u hostingu (test)', 'type' => 'teamspeak', 'target' => 'vps.example.org']);
$hp_other = bk_monitor_create($pdo, ['name' => 'Jiné VPS (test)', 'type' => 'vps', 'target' => 'jine.example.org']);
$hp_id = $hp_vps['asset_id'];
$hp_panel = "https://localhost:{$hp_port}";
try {
    check_true('oba zkušební panely naslouchají', $hp_port > 0 && $hp_foreign_port > 0);
    check('zařízení bez propojení odpoví prázdnem, ne chybou', $hp_link($hp_id), [200, ['link' => null]]);
    check('a zkoušet není co', $hp_post('test', $hp_id)[0], 404);
    check('zařízení, které není, je 404 u čtení i zápisů', [
        $hp_link(987654)[0], $hp_post('save', 987654, ['panel' => $hp_panel, 'key' => 'K-online', 'hash' => $hp_hash])[0],
        $hp_post('test', 987654)[0], $hp_post('delete', 987654)[0], $hp_do('start', 987654)[0], $hp_do('auto_start', 987654)[0],
    ], [404, 404, 404, 404, 404, 404]);
    check('zapínat bez propojení nejde nic', [$hp_do('start', $hp_id)[0], $hp_do('auto_start', $hp_id, ['enabled' => true])[0]], [404, 404]);

    // --- What is refused, and that nothing of it is stored ---
    $hp_wrong = fn (array $fields): array => (function (array $res): array {
        return [$res[0], $res[1]['invalidKeys'] ?? null];
    })($hp_post('save', $hp_id, $fields));
    check('panel bez šifrování se odmítne', $hp_wrong(['panel' => 'http://localhost', 'key' => 'K-online', 'hash' => $hp_hash]), [400, ['panel']]);
    check('první uložení chce klíč i hash', $hp_wrong(['panel' => $hp_panel]), [400, ['key', 'hash']]);
    check('klíč s mezerou uvnitř není klíč', $hp_wrong(['panel' => $hp_panel, 'key' => 'K online', 'hash' => $hp_hash]), [400, ['key']]);
    check('a pole místo textu taky ne', $hp_wrong(['panel' => $hp_panel, 'key' => ['K-online'], 'hash' => $hp_hash]), [400, ['key']]);
    check('z odmítnutého se nic neuložilo', $hp_link($hp_id), [200, ['link' => null]]);

    // --- Stored, and what the panel is asked ---
    [$code, $hp_saved, $raw] = $hp_post('save', $hp_id, ['panel' => "{$hp_panel}/login.php?x=1", 'key' => " K-online\n", 'hash' => "{$hp_hash} "]);
    check('propojení se uloží: adresa bez cesty, stav zatím nikdo nezná', [$code, $hp_saved], [200, ['link' => [
        'panel' => $hp_panel, 'state' => null, 'error' => null, 'detail' => null, 'checkedAt' => null, 'autoStart' => false,
        'people' => [], 'starts' => []]]]);
    check('uložením se panel na nic neptá', $hp_asked($hp_log), []);
    [$code, $hp_tested, $raw_tested] = $hp_post('test', $hp_id);
    check('zkouška řekne, že server běží', [$code, $hp_said([$code, $hp_tested])], [200, ['online', null, null]]);
    check_true('a kdy se to panel dozvěděl', abs(time() - (int)strtotime((string)($hp_tested['link']['checkedAt'] ?? ''))) < 60);
    check('panel dostal jeden dotaz na stav a nic jiného, klíč a hash bez okrajů', $hp_asked($hp_log),
        [['POST', '/api/client/command.php', ['key' => 'K-online', 'hash' => $hp_hash, 'action' => 'status']]]);
    check('uložené se čte stejně', $hp_link($hp_id), [200, $hp_tested]);
    [, , $raw_read] = api_get_auth($base, "action=hosting_link&asset_id={$hp_id}", $cookie_jar);
    check('klíč ani hash neopustí server v žádné odpovědi',
        array_map(fn (string $text): bool => str_contains($text, 'K-online') || str_contains($text, $hp_hash), [$raw, $raw_tested, $raw_read]),
        [false, false, false]);

    // --- Every kind of answer, each under a new key and the stored hash ---
    foreach ([
        ['K-offline', ['offline', null, null], 'vypnutý server'],
        ['K-disabled', ['disabled', null, null], 'server zablokovaný poskytovatelem'],
        ['K-more', ['online', null, null], 'odpověď s dalšími značkami'],
        ['K-refused', [null, 'refused', 'Invalid key ••• or hash •••'], 'odmítnutý klíč slovy panelu, bez klíče a hashe'],
        ['K-page', [null, 'not_solusvm', null], 'webová stránka místo odpovědi'],
        ['K-endless', [null, 'not_solusvm', null], 'stránka delší než 64 kB'],
        ['K-500', [null, 'http', 'HTTP 500'], 'chyba panelu, i když je v ní „online“'],
        ['K-307', [null, 'http', 'HTTP 307'], 'přesměrování'],
    ] as [$hp_key, $hp_expected, $hp_label]) {
        $hp_before = count($hp_asked($hp_log));
        [$code, $hp_saved] = $hp_post('save', $hp_id, ['panel' => $hp_panel, 'key' => $hp_key, 'hash' => '']);
        check("{$hp_label}: nový klíč zapomene, co se vědělo se starým", [$code, $hp_said([$code, $hp_saved])], [200, [null, null, null]]);
        check("{$hp_label}: výsledek", $hp_said($hp_post('test', $hp_id)), $hp_expected);
        check("{$hp_label}: jediný dotaz, s uloženým hashem", array_slice($hp_asked($hp_log), $hp_before),
            [['POST', '/api/client/command.php', ['key' => $hp_key, 'hash' => $hp_hash, 'action' => 'status']]]);
    }
    check_false('z odpovědi s dalšími značkami se neuloží nic navíc',
        (bool)$pdo->query("SELECT COUNT(*) FROM hosting_links WHERE CONCAT_WS(' ', state, error, detail) LIKE '%example.org%'")->fetchColumn());

    // --- A state is what the last question brought ---
    $hp_post('save', $hp_id, ['panel' => $hp_panel, 'key' => 'K-online']);
    $hp_post('test', $hp_id);
    $hp_saved = $hp_link($hp_id);
    check('uložení beze změny známý stav nechá', [$hp_post('save', $hp_id, ['panel' => $hp_panel])[0], $hp_link($hp_id)], [200, $hp_saved]);
    require_once $root . '/hosting_panel.php';
    bk_hosting_ask($pdo, (array)bk_hosting_link($pdo, $hp_id),
        fn (): array => ['code' => 0, 'body' => '', 'errno' => 28, 'error' => 'Operation timed out']);
    check('po nezodpovězené otázce se poslední známý stav netváří jako dnešní', $hp_said($hp_link($hp_id)), [null, 'unreachable', 'Operation timed out']);
    // Asked with the old key, answered after the new one was stored.
    bk_hosting_ask($pdo, (array)bk_hosting_link($pdo, $hp_id), function () use ($pdo, $hp_id, $hp_panel): array {
        bk_hosting_link_save($pdo, $hp_id, $hp_panel, 'K-offline', '');
        return ['code' => 200, 'body' => '<status>success</status><statusmsg>online</statusmsg>', 'errno' => 0, 'error' => ''];
    });
    check('odpověď na starý klíč se k novému neuloží', $hp_said($hp_link($hp_id)), [null, null, null]);

    // --- The key goes to the panel or nowhere ---
    check('na jinou adresu se uložený klíč nepřenese', $hp_wrong(['panel' => "https://localhost:{$hp_foreign_port}"]), [400, ['key', 'hash']]);
    check('a propojení zůstane, jaké bylo', $hp_link($hp_id)[1]['link']['panel'] ?? null, $hp_panel);
    $hp_before = count($hp_asked($hp_log));
    $hp_post('save', $hp_id, ['panel' => "https://127.0.0.1:{$hp_port}", 'key' => 'K-online', 'hash' => $hp_hash]);
    check('certifikát na jiné jméno: spojení se neuskuteční', array_slice($hp_said($hp_post('test', $hp_id)), 0, 2), [null, 'certificate']);
    check('a klíč k panelu nedojde', count($hp_asked($hp_log)), $hp_before);
    $hp_post('save', $hp_id, ['panel' => "https://localhost:{$hp_foreign_port}", 'key' => 'K-online', 'hash' => $hp_hash]);
    check('certifikát od neznámé autority: totéž', array_slice($hp_said($hp_post('test', $hp_id)), 0, 2), [null, 'certificate']);
    check('a ani tam klíč nedojde', $hp_asked($hp_foreign_log), []);
    // Both panels are alive, so it was the certificate that stopped the key.
    $hp_post('save', $hp_id, ['panel' => $hp_panel, 'key' => 'K-online', 'hash' => $hp_hash]);
    check('první panel přitom běží a na správné jméno odpoví', $hp_said($hp_post('test', $hp_id)), ['online', null, null]);
    $ch = curl_init("https://localhost:{$hp_foreign_port}/alive");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CAINFO => $bk_test_tls['foreign_ca']]);
    curl_exec($ch);
    check('a druhý taky, tomu, kdo jeho autoritu zná', $hp_asked($hp_foreign_log), [['GET', '/alive', []]]);
    if (is_resource($hp_foreign)) {
        proc_terminate($hp_foreign);
        proc_close($hp_foreign);
        $hp_foreign = null;
    }
    $hp_post('save', $hp_id, ['panel' => "https://localhost:{$hp_foreign_port}", 'key' => 'K-online', 'hash' => $hp_hash]);
    check('panel, který neběží, je nedostupný, ne vypnutý server', array_slice($hp_said($hp_post('test', $hp_id)), 0, 2), [null, 'unreachable']);

    // --- Switched on by hand ---
    // A second monitor of the same device: what happens to the machine belongs
    // to the history of both.
    $hp_web = bk_monitor_create($pdo, ['name' => 'Web na témže VPS (test)', 'type' => 'web', 'target' => 'https://vps.example.org'], $hp_id);
    $hp_key_is = fn (string $key): array => $hp_post('save', $hp_id, ['panel' => $hp_panel, 'key' => $key, 'hash' => $hp_hash]);
    /** Runs the call and adds what the panel was asked to do meanwhile. */
    $hp_watch = function (callable $call) use ($hp_asked, $hp_log): array {
        $before = count($hp_asked($hp_log));
        return [$call(), array_map(fn (array $request): ?string => $request[2]['action'] ?? null, array_slice($hp_asked($hp_log), $before))];
    };
    $hp_history = fn (): array => $pdo->query("SELECT monitor_id, event_type FROM monitor_events
        WHERE event_type LIKE 'server\\_%' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    foreach ([
        ['K-online', ['online', null, null], 'server, který běží'],
        ['K-disabled', ['disabled', null, null], 'zablokovaný server'],
        ['K-refused', [null, 'refused', 'Invalid key ••• or hash •••'], 'server, o kterém panel nic neřekl'],
    ] as [$hp_key, $hp_expected, $hp_label]) {
        $hp_key_is($hp_key);
        [$hp_res, $hp_sent] = $hp_watch(fn (): array => $hp_do('start', $hp_id));
        check("ruční zapnutí, {$hp_label}: panel dostane jen otázku", [$hp_res[0], $hp_said($hp_res), $hp_res[1]['link']['starts'] ?? null, $hp_sent],
            [200, $hp_expected, [], ['status']]);
    }
    $hp_key_is('K-offline');
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => $hp_do('start', $hp_id));
    check('ruční zapnutí vypnutého serveru: nejdřív otázka, pak příkaz', [$hp_res[0], $hp_said($hp_res), $hp_sent],
        [200, ['offline', null, null], ['status', 'boot']]);
    check('příkaz nese klíč, hash a nic navíc', array_slice($hp_asked($hp_log), -1),
        [['POST', '/api/client/command.php', ['key' => 'K-offline', 'hash' => $hp_hash, 'action' => 'boot']]]);
    check('pokus je v odpovědi: ruční, přijatý a server se zatím neozval',
        array_map(fn (array $start): array => array_slice($start, 1), $hp_res[1]['link']['starts'] ?? []),
        [['by' => 'admin', 'user' => null, 'error' => null, 'detail' => null, 'backAt' => null]]);
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => $hp_do('start', $hp_id));
    check('druhý příkaz do minuty už k panelu neodejde', [$hp_res[0], $hp_sent], [409, ['status']]);
    $pdo->exec('UPDATE hosting_starts SET requested_at = requested_at - INTERVAL 61 SECOND');
    $hp_key_is('K-locked');
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => $hp_do('start', $hp_id));
    check('po minutě ano, a odmítnutí je vidět slovy panelu bez klíče', [$hp_res[0], array_map(fn (array $start): array => [$start['error'], $start['detail']],
        $hp_res[1]['link']['starts'] ?? []), $hp_sent], [200, [['refused', 'VPS of ••• is locked'], [null, null]], ['status', 'boot']]);
    check('oba příkazy jsou v historii obou monitorů a v auditu, zpráva se neposílá: správce u toho byl', [$hp_history(),
        $pdo->query("SELECT description FROM audit_log WHERE action = 'hosting_started' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
        (int)$pdo->query("SELECT COUNT(*) FROM notification_log WHERE status LIKE 'hosting\\_%'")->fetchColumn(),
    ], [[[$hp_vps['id'], 'server_start'], [$hp_web['id'], 'server_start'], [$hp_vps['id'], 'server_start_failed'], [$hp_web['id'], 'server_start_failed']],
        ['VPS u hostingu (test): accepted', 'VPS u hostingu (test): refused'], 0]);

    // --- Cron and an administrator at the same moment ---
    $pdo->exec('DELETE FROM hosting_starts');
    $hp_key_is('K-offline');
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => bk_test_rivals($pdo, "SELECT asset_id FROM hosting_links WHERE asset_id = {$hp_id} FOR UPDATE",
        'require ' . var_export($root . '/bootstrap.php', true) . '; require ' . var_export($root . '/hosting_panel.php', true) . ';'
        . " echo json_encode(bk_hosting_start(\$pdo, bk_hosting_link(\$pdo, {$hp_id}), bk_hosting_device(\$pdo, {$hp_id}, time()), \$argv[1]));",
        ['cron', 'admin'], $bk_test_tls['trusted_ca']));
    check('cron a správce ve stejnou chvíli: odejde jediný příkaz', [$hp_res, $hp_sent], [[2, ['accepted', 'wait']], ['boot']]);

    // --- The switch of the automatic start ---
    $hp_auto = fn (array $fields): array => (fn (array $res): array => [$res[0], $res[1]['link']['autoStart'] ?? null])($hp_do('auto_start', $hp_id, $fields));
    check('automatické zapínání čeká, až projde zkouška spojení', [$hp_auto(['enabled' => true]), $hp_link($hp_id)[1]['link']['autoStart'] ?? null],
        [[409, null], false]);
    $hp_post('test', $hp_id);
    check('po zkoušce jde zapnout', $hp_auto(['enabled' => true]), [200, true]);
    check('a nový klíč ho nechá zapnuté', $hp_key_is('K-online')[1]['link']['autoStart'] ?? null, true);
    check('vypnout jde i bez zkoušky, a co nic neříká, vypíná', [$hp_auto(['enabled' => false]), $hp_auto([])], [[200, false], [200, false]]);
    check('přepnutí je v auditu', $pdo->query("SELECT action FROM audit_log WHERE action LIKE 'hosting\\_auto\\_start\\_%' ORDER BY id")
        ->fetchAll(PDO::FETCH_COLUMN), ['hosting_auto_start_on', 'hosting_auto_start_off', 'hosting_auto_start_off']);
    $hp_post('test', $hp_id);
    $pdo->exec("UPDATE hosting_links SET told = 'asked,gave_up' WHERE asset_id = {$hp_id}");
    check('nové povolení začíná znovu, i když to cron předtím vzdal', [$hp_auto(['enabled' => true]),
        $pdo->query("SELECT told FROM hosting_links WHERE asset_id = {$hp_id}")->fetchColumn()], [[200, true], '']);
    $hp_auto([]);

    // --- Cron, minute by minute ---
    // The rows are real, the clock, the panel and the messages are the test's.
    // The machine goes off at minute 0, its agent reported a minute earlier.
    $hp_vm = bk_monitor_create($pdo, ['name' => 'TeamSpeak <test>', 'type' => 'teamspeak', 'target' => 'ts.example.org'], null, 'Donald <test>');
    $hp_vm_id = $hp_vm['asset_id'];
    $hp_zero = (int)strtotime('2026-03-01 12:00:00');
    $hp_at = fn (int $minute): string => date('Y-m-d H:i:s', $hp_zero + $minute * 60);
    /** A link that worked ten hours ago, and no attempt yet. */
    $hp_fresh = function (int $auto = 1) use ($pdo, $hp_vm_id, $hp_at): void {
        $pdo->exec('DELETE FROM hosting_starts');
        $pdo->exec("DELETE FROM monitor_events WHERE event_type LIKE 'server\\_%'");
        $pdo->prepare("REPLACE INTO hosting_links (asset_id, panel_origin, api_key, api_hash, state, checked_at, auto_start)
            VALUES (?, 'https://panel.example.org', 'K', 'H', 'online', ?, ?)")->execute([$hp_vm_id, $hp_at(-600), $auto]);
    };
    /** The device's monitor as the checks of that minute leave it. */
    $hp_checked = function (int $minute, array $found) use ($pdo, $hp_vm, $hp_zero, $hp_at): void {
        $found += ['agent' => $minute, 'vouched' => false, 'down' => null, 'up' => -9999, 'type' => 'teamspeak', 'maintenance' => 0, 'archived' => null];
        $pdo->prepare('UPDATE monitors SET status = ?, last_checked = ?, last_status_change = ?, last_details = ?, type = ?, maintenance = ?, archived_at = ? WHERE id = ?')
            ->execute([$found['down'] === null ? 'up' : 'down', $hp_at($minute), $hp_at($found['down'] ?? $found['up']),
                json_encode(['agent_last_seen' => $hp_zero + $found['agent'] * 60, 'api_fallback' => $found['vouched']]),
                $found['type'], $found['maintenance'], $found['archived'], $hp_vm['id']]);
    };
    $hp_answer = fn (string $word): array => match ($word) {
        'timeout' => ['code' => 0, 'body' => '', 'errno' => 28, 'error' => 'Operation timed out'],
        'refused' => ['code' => 200, 'body' => '<status>error</status><statusmsg>Denied &lt;b&gt;by staff&lt;/b&gt;</statusmsg>', 'errno' => 0, 'error' => ''],
        default => ['code' => 200, 'body' => "<status>success</status><statusmsg>{$word}</statusmsg>", 'errno' => 0, 'error' => ''],
    };
    $hp_messages = [];
    /**
     * Cron in the given minutes: what the panel says then ("locked" is off and
     * refuses the command) and what the checks have found. Returns the commands
     * and messages with their minutes, "!" at an urgent one, and how many
     * questions it took. The minutes left out are those with nothing new.
     */
    $hp_play = function (array $minutes, callable $panel, callable $machine) use ($pdo, $hp_zero, $hp_checked, $hp_answer, &$hp_messages): array {
        $log = [];
        $asked = 0;
        foreach ($minutes as $minute) {
            $hp_checked($minute, $machine($minute));
            bk_hosting_run($pdo, $hp_zero + $minute * 60, function (string $origin, string $key, string $hash, string $action) use ($minute, $panel, $hp_answer, &$log, &$asked): array {
                $says = $panel($minute);
                if ($action === 'status') {
                    $asked++;
                    return $hp_answer($says === 'locked' ? 'offline' : $says);
                }
                $log[] = "{$minute} {$action}";
                return $hp_answer($says === 'locked' ? 'refused' : 'booted');
            }, function (string $status, callable $render, int $priority) use ($minute, &$log, &$hp_messages): void {
                $log[] = "{$minute} {$status}" . ($priority > 0 ? '!' : '');
                $hp_messages[$status] = [$priority, ...$render()];
            });
        }
        return [$log, $asked];
    };
    $hp_fine = fn (int $m): array => [];
    // The direct check fails from minute 1. The agent's last report keeps the
    // monitor up for eleven minutes (bk_agent_backup_says_up).
    $hp_off = fn (int $m): array => $m < 1 ? [] : ['agent' => -1, 'vouched' => $m <= 10, 'down' => $m > 10 ? 11 : null];
    $hp_says_off = fn (int $m): string => 'offline';
    $hp_tries = [...range(0, 7), ...range(20, 22), ...range(35, 37), ...range(50, 52)];
    foreach ([
        'server se po zapnutí vrátil dřív, než ho monitor stihl ohlásit' => [range(0, 10), fn (int $m): string => $m <= 6 ? 'offline' : 'online',
            fn (int $m): array => $m < 8 ? $hp_off($m) : [], ['6 boot', '6 hosting_start', '8 hosting_back'], 8, ['server_start', 'server_back']],
        'monitor ohlásil výpadek i obnovení sám: druhá zpráva o tomtéž nepřijde' => [range(0, 11), fn (int $m): string => $m <= 6 ? 'offline' : 'online',
            fn (int $m): array => $m < 1 ? [] : ($m < 9 ? ['agent' => -1, 'down' => 1] : ['up' => 9]),
            ['6 boot', '6 hosting_start'], 8, ['server_start', 'server_back']],
        'stroj, ze kterého se ozývá jen agent' => [range(0, 17), $hp_says_off, fn (int $m): array => ['type' => 'vps', 'agent' => $m < 1 ? $m : -1],
            ['16 boot', '16 hosting_start'], 7, ['server_start']],
        'panel příkaz odmítá: tři pokusy a dost' => [$hp_tries, fn (int $m): string => 'locked', $hp_off,
            ['6 boot', '6 hosting_start_failed!', '21 boot', '36 boot', '51 hosting_gave_up!'], 15,
            array_fill(0, 4, 'server_start_failed')],
        'vypnuto, a přitom něco odpovídá: jedna zpráva za výpadek a nic se nezapíná' => [[...range(0, 7), ...range(19, 23), ...range(39, 46)], $hp_says_off,
            fn (int $m): array => $m < 1 || ($m > 20 && $m < 40) ? [] : ['down' => $m < 40 ? 1 : 40],
            ['6 hosting_still_answers', '44 hosting_still_answers'], 14, ['server_start_failed', 'server_start_failed']],
        'zablokovaný server se nezapíná' => [[0, 1, 2, 6, 10, 11, 12, 16, 40, 41, 42], fn (int $m): string => 'disabled', $hp_off,
            ['1 hosting_disabled!'], 3, ['server_start_failed']],
        'panel neodpovídá, po půlhodině se probere' => [[0, 1, 2, 5, 6, 10, 11, 12, 15, 16, 20, 21, 25, 26, 27, ...range(30, 37)],
            fn (int $m): string => $m < 30 ? 'timeout' : 'offline', $hp_off,
            ['26 hosting_no_answer!', '36 boot', '36 hosting_start'], 13, ['server_start_failed', 'server_start']],
        'jediná ztracená odpověď uprostřed výpadku: bez zprávy, že monitoring nic nezapne, protože zapíná dál' => [[...range(0, 7), ...range(20, 22), 30, ...range(35, 37)],
            fn (int $m): string => $m === 30 ? 'timeout' : 'offline', $hp_off, ['6 boot', '6 hosting_start', '21 boot', '36 boot'], 14, array_fill(0, 3, 'server_start')],
        'monitoring to vzdal a pak přestal odpovídat i panel: další zpráva už není' => [[...$hp_tries, 82, 112, 142], fn (int $m): string => $m > 60 ? 'timeout' : 'offline', $hp_off,
            ['6 boot', '6 hosting_start', '21 boot', '36 boot', '51 hosting_gave_up!'], 18, [...array_fill(0, 3, 'server_start'), 'server_start_failed']],
        'jedna nezodpovězená otázka pět minut „vypnuto“ nepřeruší' => [range(0, 9), fn (int $m): string => $m === 3 ? 'timeout' : 'offline', $hp_off,
            ['8 boot', '8 hosting_start'], 5, ['server_start']],
        'panel mezitím řekl „zapnuto“: pět minut začíná znovu' => [[...range(0, 4), ...range(10, 16)], fn (int $m): string => $m === 3 ? 'online' : 'offline', $hp_off,
            ['16 boot', '16 hosting_start'], 9, ['server_start']],
        'podle panelu server běží: jen do historie' => [[0, 1, 2, 10, 11, 12, 15, 16, 20, 21, 22, 26], fn (int $m): string => 'online', $hp_off,
            [], 5, ['server_online']],
        'panel o vypnutí ví až po čtvrthodině' => [[0, 1, 10, 11, 14, 15, ...range(16, 22)], fn (int $m): string => $m < 15 ? 'online' : 'offline', $hp_off,
            ['21 boot', '21 hosting_start'], 9, ['server_start']],
        'v údržbě se nikdo na nic neptá' => [[1, 6, 11, 16], $hp_says_off, fn (int $m): array => ['maintenance' => 1] + $hp_off($m), [], 0, []],
        'ani když jsou všechny monitory v archivu' => [[1, 6, 11, 16], $hp_says_off,
            fn (int $m): array => ['archived' => '2026-02-01 00:00:00'] + $hp_off($m), [], 0, []],
        'server v pořádku: tři otázky za tři dny' => [range(0, 4320, 120), fn (int $m): string => 'online', $hp_fine, [], 3, []],
    ] as $hp_label => [$hp_minutes, $hp_panel_says, $hp_machine, $hp_expected, $hp_questions, $hp_events]) {
        $hp_fresh();
        check("cron: {$hp_label}", [...$hp_play($hp_minutes, $hp_panel_says, $hp_machine), array_column($hp_history(), 1)],
            [$hp_expected, $hp_questions, $hp_events]);
    }
    check('příkazy od cronu jsou v auditu jako automatické', $pdo->query("SELECT DISTINCT action, description FROM audit_log
        WHERE action LIKE 'hosting\\_%started' AND target_id = {$hp_vm_id} ORDER BY description")->fetchAll(PDO::FETCH_NUM),
        [['hosting_auto_started', 'Donald <test>: accepted'], ['hosting_auto_started', 'Donald <test>: refused']]);
    $hp_fresh(0);
    check('cron: bez zapnutého přepínače se neděje nic', $hp_play([1, 6, 11, 16], $hp_says_off, $hp_off), [[], 0]);

    // An outage that lasts for days, and what is left of it once it ends.
    $hp_fresh();
    check('server, který nenaběhne: tři pokusy po čtvrthodině, zpráva o prvním a o tom, že to monitoring vzdal',
        [...$hp_play([...$hp_tries, 80, 81, 82], $hp_says_off, $hp_off), array_count_values(array_column($hp_history(), 1))],
        [['6 boot', '6 hosting_start', '21 boot', '36 boot', '51 hosting_gave_up!'], 16, ['server_start' => 3, 'server_start_failed' => 1]]);
    check('ve stejném výpadku už nic nepošle ani další dny', $hp_play([1500, 1530, 2000, 2030], $hp_says_off, $hp_off), [[], 4]);
    $hp_told = fn (): array => array_values((array)$pdo->query("SELECT state, told, offline_since FROM hosting_links WHERE asset_id = {$hp_vm_id}")->fetch());
    check('konec výpadku: ještě jedna otázka, aby po něm nezůstalo „vypnuto“', [$hp_play([3001, 3002, 3030], fn (int $m): string => 'online', $hp_fine), $hp_told()],
        [[[], 1], ['online', '', null]]);
    check('v dalším výpadku začíná znovu', $hp_play(range(3031, 3037), $hp_says_off, fn (int $m): array => ['agent' => 3030, 'vouched' => true]),
        [['3036 boot', '3036 hosting_start'], 7]);

    // One service that never works again must not leave the machine alone: it
    // ran for a day after cron gave up, and that ended the outage.
    $hp_fresh();
    $hp_broken = fn (int $m): array => ['type' => 'vps', 'down' => 1, 'agent' => $m < 1 || ($m >= 60 && $m < 1500) ? $m : ($m < 60 ? -1 : 1499)];
    check('monitoring to vzdal, server pak den běžel s jednou rozbitou službou: další výpadek zase zapíná', [
        array_slice($hp_play([...range(0, 6), ...range(19, 21), ...range(34, 36), ...range(49, 51)], $hp_says_off, $hp_broken)[0], -1),
        $hp_play([60, 91, 1000, 1486], fn (int $m): string => 'online', $hp_broken)[0],
        $hp_play([1500, ...range(1510, 1517)], $hp_says_off, $hp_broken)[0],
    ], [['50 hosting_gave_up!'], ['60 hosting_back'], ['1516 boot', '1516 hosting_start']]);

    $hp_fresh();
    $hp_broken = fn (int $m): array => ['type' => 'vps', 'down' => 1, 'agent' => match (true) { $m < 1 => $m, $m < 9 => -1, $m < 100 => $m, default => 99 }];
    check('a když se vypne podruhé ještě týž den, řekne se to taky znovu', $hp_play([...range(0, 12), 40, 70, 99, ...range(100, 112)],
        fn (int $m): string => $m <= 6 || $m >= 100 ? 'offline' : 'online', $hp_broken)[0],
        ['5 boot', '5 hosting_start', '9 hosting_back', '105 boot', '105 hosting_start']);

    // Two commands before it came up. The first one used to say for good that
    // the server had not been heard within an hour.
    $hp_fresh();
    $hp_play(range(0, 24), $hp_says_off, fn (int $m): array => $m < 23 ? $hp_off($m) : $hp_fine($m));
    check('server naběhl až po druhém příkazu: ozval se po obou', $pdo->query("SELECT requested_at, back_at FROM hosting_starts WHERE asset_id = {$hp_vm_id} ORDER BY id")->fetchAll(PDO::FETCH_NUM),
        [[$hp_at(6), $hp_at(23)], [$hp_at(21), $hp_at(23)]]);

    // One monitor of the device has been down for months. What is told of a
    // silent machine used to be told in the first outage only.
    $hp_months = fn (int $m): array => ['type' => 'vps', 'down' => -90000, 'agent' => match (true) { $m < 1 => $m, $m < 40 => -1, $m < 10000 => $m, default => 9999 }];
    $hp_twice = [...range(0, 35, 5), 40, 70, 9999, ...range(10000, 10035, 5)];
    $hp_fresh();
    check('jeden monitor je dole měsíce: mlčící panel se řekne v každém dalším výpadku znovu',
        $hp_play($hp_twice, fn (int $m): string => $m < 40 || $m >= 10000 ? 'timeout' : 'online', $hp_months)[0], ['25 hosting_no_answer!', '10025 hosting_no_answer!']);
    $hp_fresh();
    check('a že server podle panelu běží, je v historii taky u obou', [$hp_play($hp_twice, fn (int $m): string => 'online', $hp_months)[0], array_column($hp_history(), 1)],
        [[], ['server_online', 'server_online']]);

    // It goes off again minutes after each start, and nothing on it is heard.
    $hp_fresh();
    check('server, který se po zapnutí hned zase vypne: jeden výpadek, jedna zpráva o zapínání', $hp_play(range(0, 70),
        fn (int $m): string => in_array($m % 20, [7, 8, 9], true) ? 'online' : 'offline', $hp_off)[0],
        ['6 boot', '6 hosting_start', '21 boot', '37 boot', '57 hosting_gave_up!']);

    // Asked about in peace a while ago, and only the agent's last report still
    // keeps the monitor up.
    $hp_fresh();
    $pdo->prepare('UPDATE hosting_links SET checked_at = ? WHERE asset_id = ?')->execute([$hp_at(-10), $hp_vm_id]);
    check('poslední otázka deset minut před výpadkem: na novou se nečeká', $hp_play(range(0, 7), $hp_says_off, $hp_off)[0], ['6 boot', '6 hosting_start']);

    // The three attempts belong to the device, not to the key.
    $hp_fresh();
    $hp_play(range(1, 7), $hp_says_off, $hp_off);
    bk_hosting_link_save($pdo, $hp_vm_id, 'https://panel.example.org', 'K-novy', '');
    check('nový klíč uprostřed výpadku pokusy nevynuluje', $hp_play([...range(8, 14), ...range(20, 22), ...range(35, 37), 50, 51], $hp_says_off, $hp_off)[0],
        ['21 boot', '21 hosting_start', '36 boot', '51 hosting_gave_up!']);

    // By hand in an outage: cron leaves the server its quarter of an hour, and
    // that it came back is only written down.
    $hp_fresh();
    $hp_play([1, 2, 3], $hp_says_off, $hp_off);
    $hp_by_hand = fn (int $minute): string => bk_hosting_start($pdo, (array)bk_hosting_link($pdo, $hp_vm_id),
        (array)bk_hosting_device($pdo, $hp_vm_id, $hp_zero + $minute * 60), 'admin', null, fn (): array => $hp_answer('booted'), $hp_zero + $minute * 60);
    check('po ručním zapnutí cron neposílá svoje', [$hp_by_hand(3), $hp_play([4, 5, 6, 7, 8, 16, 17], $hp_says_off, $hp_off)[0]], ['accepted', []]);
    check('a návrat serveru jen zapíše', [$hp_play([18, 19, 20], fn (int $m): string => 'online', $hp_fine)[0], $hp_history()], [[], [[$hp_vm['id'], 'server_back']]]);

    $hp_fresh();
    $hp_play([1, 2, 3], $hp_says_off, $hp_off);
    $hp_by_hand(3);
    check('když ruční zapnutí nepomůže, zkusí to po čtvrthodině cron a počítá jen svoje pokusy', [
        $hp_play([4, 17, 18], $hp_says_off, $hp_off)[0], str_contains((string)$hp_messages['hosting_start'][3], 'pokus 1 ze 3')],
        [['18 boot', '18 hosting_start'], true]);
    check('server, který se ozval až po dvou hodinách, zapnul někdo jiný',
        [$hp_play([140, 141], fn (int $m): string => 'online', $hp_fine)[0], array_column($hp_history(), 1)], [[], ['server_start']]);
    // The command goes to the server whose panel was asked, or nowhere.
    $hp_fresh();
    check('klíč se mezi otázkou a příkazem změnil: nic neodejde a nic se nezapíše', [
        bk_hosting_start($pdo, ['api_key' => 'K-stary'] + (array)bk_hosting_link($pdo, $hp_vm_id), (array)bk_hosting_device($pdo, $hp_vm_id, $hp_zero),
            'admin', null, fn (): array => $hp_answer('booted'), $hp_zero),
        (int)$pdo->query('SELECT COUNT(*) FROM hosting_starts')->fetchColumn()], ['wait', 0]);

    // The panel thinks for long, and the world does not wait.
    foreach ([
        'se server ozval' => fn () => $hp_checked(6, []),
        'někdo propojení odebral' => fn () => $pdo->exec("DELETE FROM hosting_links WHERE asset_id = {$hp_vm_id}"),
        'někdo zapnul údržbu' => fn () => $pdo->exec("UPDATE monitors SET maintenance = 1 WHERE id = {$hp_vm['id']}"),
    ] as $hp_label => $hp_meanwhile) {
        $hp_fresh();
        check("než panel odpověděl, {$hp_label}: nic se nezapíná", $hp_play(range(1, 6), function (int $m) use ($hp_meanwhile): string {
            if ($m === 6) {
                $hp_meanwhile();
            }
            return 'offline';
        }, $hp_off)[0], []);
    }

    // What the administrators read, and that the way to them is connected.
    $hp_fresh();
    $hp_messages = [];
    $hp_play(range(1, 10), fn (int $m): string => $m <= 6 ? 'offline' : 'online', fn (int $m): array => $m < 9 ? $hp_off($m) : []);
    check('zprávy: předmět, text a priorita', array_map(fn (array $m): array => [$m[0], $m[1], $m[3]], $hp_messages), [
        'hosting_start' => [0, '🟠 Server Donald <test> byl vypnutý, monitoring ho zapíná', "🟠 Server Donald <test> byl vypnutý, monitoring ho zapíná\n"
            . 'Panel hostingu pět minut hlásil vypnutý server a nic se z něj neozvalo. Příkaz k zapnutí přijal, pokus 1 ze 3 za 24 hodin. Další zpráva přijde, až se server ozve, nebo až pokusy dojdou.'],
        'hosting_back' => [0, '🟢 Server Donald <test> zase běží', "🟢 Server Donald <test> zase běží\nOzval se 3 min po příkazu k zapnutí."],
    ]);
    check_true('e-mail nese totéž', str_contains($hp_messages['hosting_back'][2], '<p style="font-size:14px;">Ozval se 3 min po příkazu k zapnutí.</p>'));
    check('historie je česky i u správce s angličtinou', $pdo->query("SELECT description FROM monitor_events WHERE event_type = 'server_back'")->fetchColumn(),
        'Ozval se 3 min po příkazu k zapnutí.');
    check('a pokus se v odpovědi pro aplikaci uzavře', bk_hosting_link_out(bk_hosting_link($pdo, $hp_vm_id), bk_hosting_starts($pdo, $hp_vm_id, $hp_zero + 900))['starts'] ?? null,
        [['at' => date('c', $hp_zero + 360), 'by' => 'cron', 'user' => null, 'error' => null, 'detail' => null, 'backAt' => date('c', $hp_zero + 540)]]);
    $pdo->prepare('INSERT INTO hosting_starts (asset_id, automatic, requested_at) VALUES (?, 1, ?)')->execute([$hp_vm_id, $hp_at(12)]);
    check('běh, který skončil dřív než odpověď, se netváří jako přijatý příkaz',
        bk_hosting_link_out(bk_hosting_link($pdo, $hp_vm_id), bk_hosting_starts($pdo, $hp_vm_id, $hp_zero + 900))['starts'][0]['error'] ?? null, 'unreachable');
    $pdo->prepare('INSERT INTO hosting_starts (asset_id, automatic, requested_at) VALUES (?, 1, ?), (?, 1, ?)')
        ->execute([$hp_vm_id, $hp_at(13), $hp_vm_id, $hp_at(14)]);
    check('aplikace dostane jen tři poslední', array_column((array)bk_hosting_link_out(bk_hosting_link($pdo, $hp_vm_id),
        bk_hosting_starts($pdo, $hp_vm_id, $hp_zero + 900))['starts'], 'at'), array_map(fn (int $m): string => date('c', $hp_zero + $m * 60), [14, 13, 12]));
    $hp_fresh();
    $hp_play(range(1, 6), $hp_says_off, fn (int $m): array => ['down' => 1]);
    check('jména zařízení a monitoru jsou v e-mailu text, ne HTML', array_map(fn (string $part): bool => str_contains($hp_messages['hosting_still_answers'][2], $part),
        ['&lt;test&gt;</p>', '„TeamSpeak &lt;test&gt;“', '<test>']), [true, true, false]);
    $hp_fresh();
    $hp_play(range(1, 6), fn (int $m): string => 'locked', $hp_off);
    check('co panel řekl k odmítnutému příkazu, zůstane u zařízení a do zprávy ani historie nejde', [
        $pdo->query('SELECT detail FROM hosting_starts')->fetchColumn(),
        str_contains(implode(' ', $hp_messages['hosting_start_failed']), 'staff'),
        str_contains((string)$pdo->query("SELECT description FROM monitor_events WHERE event_type = 'server_start_failed'")->fetchColumn(), 'staff'),
    ], ['Denied <b>by staff</b>', false, false]);
    // One channel that leads nowhere, and nobody with an e-mail address.
    $hp_admins = $pdo->query("SELECT id FROM users WHERE role = 'admin'")->fetchAll(PDO::FETCH_COLUMN);
    $hp_settings = $GLOBALS['system_settings'];
    try {
        $pdo->exec("UPDATE users SET role = 'user' WHERE role = 'admin'");
        $GLOBALS['system_settings'] = ['discord_webhook_url' => 'https://127.0.0.1:1/'];
        $hp_fresh();
        $hp_play(range(1, 5), $hp_says_off, $hp_off);
        $hp_checked(6, $hp_off(6));
        check('běh bez náhrad pošle zprávu správcům a řekne, co udělal', [
            bk_hosting_run($pdo, $hp_zero + 360, fn (string $o, string $k, string $h, string $action): array => $hp_answer($action === 'boot' ? 'booted' : 'offline')),
            $pdo->query("SELECT channel, kind, status FROM notification_log WHERE status LIKE 'hosting\\_%'")->fetchAll(PDO::FETCH_NUM),
        ], [['Donald <test> je vypnutý, příkaz k zapnutí: accepted'], [['discord', 'admin_notice', 'hosting_start']]]);
    } finally {
        $GLOBALS['system_settings'] = $hp_settings;
        $pdo->exec("UPDATE users SET role = 'admin' WHERE id IN (" . implode(',', array_map('intval', $hp_admins)) . ')');
    }

    // One panel that breaks the run does not take the other devices with it.
    $hp_fresh();
    $hp_checked(1, $hp_off(1));
    $pdo->prepare("INSERT INTO hosting_links (asset_id, panel_origin, api_key, api_hash, auto_start) VALUES (?, 'https://jiny-panel.example.org', 'K-jiny', 'H', 1)")
        ->execute([$hp_other['asset_id']]);
    $hp_logged = ini_set('error_log', '/dev/null');
    check('chyba u jednoho zařízení ostatní nezastaví', [bk_hosting_run($pdo, $hp_zero + 60, fn (string $o, string $key): array => $key === 'K-jiny'
        ? throw new RuntimeException('zkouška') : $hp_answer('offline'), fn () => null), $hp_told()[0]],
        [["zařízení #{$hp_other['asset_id']} se nepodařilo zkontrolovat"], 'offline']);
    ini_set('error_log', (string)$hp_logged);
    // Asked longest ago, asked first: with a slow panel among them everybody still gets a turn.
    $hp_order = [];
    $pdo->prepare('UPDATE hosting_links SET checked_at = ? WHERE asset_id = ?')->execute([$hp_at(-60), $hp_vm_id]);
    $pdo->prepare('UPDATE hosting_links SET checked_at = ? WHERE asset_id = ?')->execute([$hp_at(-40), $hp_other['asset_id']]);
    bk_hosting_run($pdo, $hp_zero + 60, function (string $origin, string $key) use (&$hp_order, $hp_answer): array {
        $hp_order[] = $key;
        return $hp_answer('online');
    }, fn () => null);
    check('první na řadě je zařízení, na které se panelu nikdo neptal nejdéle', $hp_order, ['K', 'K-jiny']);
    $pdo->exec("DELETE FROM hosting_links WHERE asset_id IN ({$hp_vm_id}, {$hp_other['asset_id']})");

    // --- What the findings say about the link ---
    $hp_found = function (string $more = '') use ($base, $cookie_jar): array {
        $findings = api_get_auth($base, "action=findings{$more}", $cookie_jar)[1]['findings'] ?? null;
        // Since when stays open: it was the time of the last question.
        return array_map(fn (array $f): array => [$f['monitorId'], $f['source'], $f['kind'], $f['severity'], $f['detail'], $f['since']],
            array_values(array_filter((array)$findings, fn (array $f): bool => str_starts_with((string)$f['kind'], 'hosting_'))));
    };
    $hp_status = fn (string $status) => $pdo->exec("UPDATE monitors SET status = '{$status}', last_checked = NOW(), last_status_change = NOW()
        WHERE id IN ({$hp_vps['id']}, {$hp_web['id']})");
    $hp_status('up');
    $hp_key_is('K-refused');
    $hp_post('test', $hp_id);
    check('odmítnutý klíč bez automatického zapínání nálezem není', $hp_found(), []);
    $pdo->exec("UPDATE hosting_links SET auto_start = 1 WHERE asset_id = {$hp_id}");
    $hp_expected = ['check', 'hosting_link_broken', 'warning', 'Kdyby se server vypnul, monitoring ho nezapne, protože panel odmítl uložený klíč nebo příkaz.', null];
    check('s ním ano, jednou za zařízení a bez slov panelu', $hp_found(), [[$hp_vps['id'], ...$hp_expected]]);
    check('na stránce druhého monitoru taky', $hp_found("&monitor_id={$hp_web['id']}"), [[$hp_web['id'], ...$hp_expected]]);
    $hp_key_is('K-offline');
    $hp_post('test', $hp_id);
    check('panel říká vypnuto a od té doby se nic neozvalo: server se mohl vypnout právě teď', $hp_found(), []);
    $pdo->exec("UPDATE hosting_links SET checked_at = checked_at - INTERVAL 1 MINUTE, offline_since = offline_since - INTERVAL 1 MINUTE WHERE asset_id = {$hp_id}");
    check('ozval se až po té odpovědi: jedno „vypnuto“ o klíči nic neříká, server mohl být vypnutý', $hp_found(), []);
    $pdo->exec("UPDATE hosting_links SET offline_since = offline_since - INTERVAL 5 MINUTE WHERE asset_id = {$hp_id}");
    check('řekl to dvakrát a server se ozývá: klíč patří jinam', $hp_found(),
        [[$hp_vps['id'], 'check', 'hosting_link_mismatch', 'warning', 'Klíč v nastavení monitoru nejspíš patří k jinému serveru.', null]]);
    $pdo->exec("UPDATE monitors SET status = 'down' WHERE id = {$hp_vps['id']}");
    check('když jedna služba nejde, řeší to cron a nález není potřeba', $hp_found(), []);
    $hp_status('down');
    check('ve výpadku je „vypnuto“ v pořádku', $hp_found(), []);
    $hp_status('up');
    $pdo->exec("UPDATE hosting_links SET told = 'asked' WHERE asset_id = {$hp_id}");
    check('a těsně po něm taky, než se cron zeptá znovu', $hp_found(), []);
    $hp_key_is('K-online');
    $hp_post('test', $hp_id);
    check('server běží a panel to ví: žádný nález', $hp_found(), []);
    $pdo->exec("UPDATE hosting_links SET checked_at = checked_at - INTERVAL 1 MINUTE WHERE asset_id = {$hp_id}");
    check('ani o minutu později', $hp_found(), []);
    // Links that cannot be read must not take the other findings with them.
    $pdo->exec('RENAME TABLE hosting_links TO hosting_links_away');
    [$hp_code, $hp_body] = api_get_auth($base, 'action=findings', $cookie_jar);
    $pdo->exec('RENAME TABLE hosting_links_away TO hosting_links');
    check('nečitelná propojení nálezy neshodí, jen je u nich napsáno, co chybí',
        [$hp_code, is_array($hp_body['findings'] ?? null), $hp_body['sourceErrors'] ?? null],
        [200, true, [['source' => 'attention', 'monitorId' => null, 'error' => 'attention_unavailable']]]);

    // --- Somebody else who may switch it on ---
    // One account sees a service of the server, another its website, the third
    // neither. Their clicks go through the site, with their own sessions.
    $hp_sees = ['zapina' => [$hp_vps['id']], 'kouka' => [$hp_web['id'], $hp_other['id']], 'cizi' => [$hp_other['id']]];
    /** Saves the account of $id (0 is a new one) with the monitors it sees. A null in $with leaves that field out. */
    $hp_account_of = fn (int $id, string $who, array $with): array => api_post($base, 'action=save_user', array_filter($with
        + ['id' => $id, 'username' => "{$who}_test", 'email' => "{$who}@example.com", 'role' => 'user', 'monitorIds' => $hp_sees[$who]], fn (mixed $value): bool => $value !== null), $cookie_jar);
    $hp_people = [];
    foreach (array_keys($hp_sees) as $hp_who) {
        $hp_made = $hp_account_of(0, $hp_who, ['password' => 'ZapinaHeslo123!'])[1];
        $hp_jar = (string)tempnam(sys_get_temp_dir(), 'bk_test_person');
        $hp_login = api_post($base, 'action=login', ['username' => "{$hp_who}_test", 'password' => 'ZapinaHeslo123!'], $hp_jar, '')[1];
        $hp_people[$hp_who] = ['id' => (int)($hp_made['id'] ?? 0), 'jar' => $hp_jar, 'csrf' => (string)($hp_login['csrfToken'] ?? '')];
    }
    $hp_account = fn (string $who, array $with = []): array => $hp_account_of($hp_people[$who]['id'], $who, $with);
    $hp_allow = fn (string $who, bool $allowed = true): array => $hp_do('start_allow', $hp_id, ['user_id' => $hp_people[$who]['id'], 'allowed' => $allowed]);
    $hp_power = fn (string $who, int $asset): array => api_get_auth($base, "action=server_power&asset_id={$asset}", $hp_people[$who]['jar']);
    $hp_click = fn (string $who, int $asset): array => api_post($base, 'action=server_power_on', ['asset_id' => $asset], $hp_people[$who]['jar'], $hp_people[$who]['csrf']);
    /** Who may, by the administrator's list: name => yes or no. */
    $hp_listed = fn (): array => array_column($hp_link($hp_id)[1]['link']['people'] ?? [], 'mayStart', 'name');
    $hp_rights = fn (): array => $pdo->query('SELECT asset_id, user_id FROM hosting_starters ORDER BY asset_id, user_id')->fetchAll(PDO::FETCH_NUM);
    /** Both monitors down for ten minutes, or up again. Nothing on the server is heard while they are down. */
    $hp_down = fn (bool $down = true) => $pdo->exec("UPDATE monitors SET status = '" . ($down ? 'down' : 'up') . "', last_checked = NOW(),
        last_status_change = NOW() - INTERVAL 10 MINUTE, last_details = NULL, maintenance = 0 WHERE id IN ({$hp_vps['id']}, {$hp_web['id']})");
    $hp_later = fn (int $seconds) => $pdo->exec("UPDATE hosting_starts SET requested_at = requested_at - INTERVAL {$seconds} SECOND");
    $hp_unknown = [404, ['error' => 'Zařízení nenalezeno.']];
    $pdo->exec("DELETE FROM hosting_starts");
    $pdo->exec("DELETE FROM monitor_events WHERE event_type LIKE 'server\\_%'");
    $pdo->exec("UPDATE hosting_links SET auto_start = 0, told = '' WHERE asset_id = {$hp_id}");

    check('správce má na výběr jen ty, kdo zařízení vidí, a zatím to nesmí nikdo', $hp_listed(), ['kouka_test' => false, 'zapina_test' => false]);
    $hp_key_is('K-refused');
    check('dovolit to jde, až když propojení funguje', [$hp_allow('zapina')[0], $hp_rights()], [409, []]);
    $hp_key_is('K-online');
    $hp_post('test', $hp_id);
    check('účtu, který zařízení nevidí, správci ani neznámému to dovolit nejde', [$hp_allow('cizi')[0], array_map(
        fn (int $user): int => $hp_do('start_allow', $hp_id, ['user_id' => $user, 'allowed' => true])[0], [1, 0, 987654]), $hp_rights()], [404, [404, 404, 404], []]);
    check('ani u zařízení bez propojení', $hp_do('start_allow', $hp_other['asset_id'], ['user_id' => $hp_people['cizi']['id'], 'allowed' => true])[0], 404);

    $hp_down();
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => array_map(fn (string $who, int $asset): array => array_map(
        fn (callable $call): array => array_slice($call($who, $asset), 0, 2), [$hp_power, $hp_click]), ['zapina', 'cizi', 'zapina', 'zapina'], [$hp_id, $hp_id, $hp_other['asset_id'], 987654]));
    check('bez dovolení je zařízení pro každého neznámé a panel se nic nedozví', [$hp_res, $hp_sent], [array_fill(0, 4, [$hp_unknown, $hp_unknown]), []]);

    // --- Allowed ---
    $hp_said_yes = $hp_allow('zapina');
    check('dovolení je hned vidět v odpovědi, druhé nic nepřidá', [$hp_said_yes[0], array_column($hp_said_yes[1]['link']['people'] ?? [], 'mayStart', 'name'), $hp_allow('zapina')[0], $hp_rights()],
        [200, ['kouka_test' => false, 'zapina_test' => true], 200, [[$hp_id, $hp_people['zapina']['id']]]]);
    check('v auditu je jednou a s kým', $pdo->query("SELECT action, description, target_id FROM audit_log WHERE action LIKE 'hosting\\_start\\_%'")->fetchAll(PDO::FETCH_NUM),
        [['hosting_start_allowed', 'VPS u hostingu (test): zapina_test', $hp_id]]);
    check('správcovské akce propojení mu zůstávají zavřené', [api_get_auth($base, "action=hosting_link&asset_id={$hp_id}", $hp_people['zapina']['jar'])[0],
        ...array_map(fn (string $what): int => api_post($base, "action=hosting_{$what}", ['asset_id' => $hp_id, 'user_id' => $hp_people['kouka']['id'], 'allowed' => true, 'enabled' => true,
            'panel' => $hp_panel, 'key' => 'K-online', 'hash' => $hp_hash], $hp_people['zapina']['jar'], $hp_people['zapina']['csrf'])[0],
            ['link_save', 'link_test', 'link_delete', 'start', 'auto_start', 'start_allow'])], array_fill(0, 7, 403));
    check('kdo se nepřihlásil, dostane 401, správce 404: má svoje tlačítko', [api_get($base, "action=server_power&asset_id={$hp_id}")[0],
        array_slice(api_get_auth($base, "action=server_power&asset_id={$hp_id}", $cookie_jar), 0, 2)], [401, $hp_unknown]);
    check('příkaz jde jen přes POST a s tokenem', [api_get_auth($base, "action=server_power_on&asset_id={$hp_id}", $hp_people['zapina']['jar'])[0],
        api_post($base, 'action=server_power_on', ['asset_id' => $hp_id], $hp_people['zapina']['jar'], '')[0]], [405, 403]);
    $hp_marked = fn (string $jar, string $more = ''): array => array_column(array_filter((array)(api_get_auth($base, "action=monitors{$more}", $jar)[1]['monitors'] ?? []),
        fn (array $m): bool => ($m['canStartServer'] ?? false) === true), 'id');
    check('seznam monitorů mu řekne, u kterého tlačítko je, ostatním a veřejnosti nic', [$hp_marked($hp_people['zapina']['jar']), $hp_marked($hp_people['zapina']['jar'], '&scope=public'),
        $hp_marked($hp_people['kouka']['jar']), $hp_marked($cookie_jar)], [[$hp_vps['id']], [], [], []]);

    // --- When a click does nothing ---
    /** What the account reads, what its click ends with, and what the panel was asked. */
    $hp_tries_it = function () use ($hp_watch, $hp_power, $hp_click, $hp_id): array {
        $next = $hp_power('zapina', $hp_id)[1]['link']['next'] ?? null;
        [$res, $sent] = $hp_watch(fn (): array => $hp_click('zapina', $hp_id));
        return [$next, $res[0], $sent];
    };
    $hp_down(false);
    check('nic nechybí: není co zapínat', $hp_tries_it(), ['fine', 409, []]);
    $hp_down();
    $pdo->exec("UPDATE monitors SET status = 'up' WHERE id = {$hp_web['id']}");
    check('na serveru spadla jen jedna služba: taky ne', $hp_tries_it(), ['answers', 409, []]);
    $hp_down();
    $pdo->exec("UPDATE monitors SET maintenance = 1 WHERE id = {$hp_web['id']}");
    check('údržba u monitoru, který ani nevidí, platí taky', $hp_tries_it(), ['maintenance', 409, []]);

    // --- What the panel says to a user ---
    $hp_down();
    check('co panel řekl za výpadku, vidí i uživatel, bez adresy a podrobností', array_diff_key($hp_power('zapina', $hp_id)[1]['link'] ?? [], ['checkedAt' => 1]),
        ['state' => 'online', 'error' => null, 'next' => 'start', 'nextAt' => null, 'starts' => []]);
    $pdo->exec("UPDATE monitors SET last_details = '" . json_encode(['agent_last_seen' => time() - 600]) . "' WHERE id = {$hp_vps['id']}");
    $pdo->exec("UPDATE hosting_links SET checked_at = NOW() - INTERVAL 11 MINUTE WHERE asset_id = {$hp_id}");
    check('co panel řekl, než se server naposledy ozval, o dnešku nic neříká', array_slice($hp_power('zapina', $hp_id)[1]['link'] ?? [], 0, 3),
        ['state' => null, 'error' => null, 'checkedAt' => null]);
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => $hp_click('zapina', $hp_id));
    check('panel říká zapnuto: nic se nepošle a uživatel se to dozví', [$hp_res[0], $hp_res[1]['link']['state'] ?? null, $hp_res[1]['link']['starts'] ?? null, $hp_sent],
        [200, 'online', [], ['status']]);
    check('další klik do minuty se panelu neptá, po minutě ano', [$hp_watch(fn (): int => $hp_click('zapina', $hp_id)[0]),
        $pdo->exec("UPDATE hosting_links SET checked_at = checked_at - INTERVAL 61 SECOND WHERE asset_id = {$hp_id}"),
        $hp_watch(fn (): int => $hp_click('zapina', $hp_id)[0])], [[200, []], 1, [200, ['status']]]);
    $hp_key_is('K-refused');
    $hp_res = $hp_click('zapina', $hp_id);
    check('panel odmítá klíč: uživatel ví jen, že panel nejde použít', [$hp_res[0], array_slice($hp_res[1]['link'] ?? [], 0, 2), array_map(
        fn (string $secret): bool => stripos($hp_res[2], $secret) !== false, ['invalid', 'refused', 'localhost', $hp_hash, 'K-refused'])],
        [200, ['state' => null, 'error' => 'unavailable'], [false, false, false, false, false]]);
    $hp_key_is('K-disabled');
    check('server zablokovaný poskytovatelem: jen se to řekne', $hp_watch(fn (): ?string => $hp_click('zapina', $hp_id)[1]['link']['state'] ?? null), ['disabled', ['status']]);

    // --- Switched on ---
    $hp_key_is('K-offline');
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => $hp_click('zapina', $hp_id));
    $hp_now = time();
    $hp_wait = (int)strtotime((string)($hp_res[1]['link']['nextAt'] ?? '')) - $hp_now;
    check('panel říká vypnuto: odejde otázka a příkaz, další až za čtvrt hodiny, a „vypnuto“ už neplatí', [$hp_res[0], $hp_sent, $hp_res[1]['link']['state'] ?? 'none', $hp_res[1]['link']['next'] ?? null,
        $hp_wait > 890 && $hp_wait <= 900, array_map(fn (array $start): array => array_slice($start, 1), $hp_res[1]['link']['starts'] ?? [])],
        [200, ['status', 'boot'], 'none', 'wait', true, [['by' => 'you', 'error' => null, 'backAt' => null]]]);
    check('správce vidí, kdo to byl', array_map(fn (array $start): array => array_slice($start, 1, 2), $hp_link($hp_id)[1]['link']['starts'] ?? []),
        [['by' => 'user', 'user' => 'zapina_test']]);
    $hp_later(5);
    $hp_post('test', $hp_id);
    check('co panel řekne po příkazu, už zase platí', $hp_power('zapina', $hp_id)[1]['link']['state'] ?? null, 'offline');
    $hp_allow('kouka');
    check('dovolení platí jen pro to jedno zařízení, i když vidí dvě', array_map(fn (int $asset): bool => bk_hosting_user_may($pdo, $asset, $hp_people['kouka']['id']), [$hp_id, $hp_other['asset_id']]), [true, false]);
    [$hp_res, $hp_sent] = $hp_watch(fn (): array => [$hp_power('kouka', $hp_id), $hp_click('kouka', $hp_id)]);
    check('druhý uživatel vidí, že to někdo zkusil, ale ne kdo, a svůj příkaz nepošle', [$hp_res[0][1]['link']['next'] ?? null, array_column($hp_res[0][1]['link']['starts'] ?? [], 'by'),
        str_contains($hp_res[0][2], 'zapina'), $hp_res[1][0], $hp_sent], ['wait', ['user'], false, 409, []]);
    $hp_told_admins = fn (): array => $pdo->query("SELECT status, kind, channel, subject FROM notification_log WHERE status LIKE 'hosting\\_user%' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    $hp_events_said = fn (): array => $pdo->query("SELECT monitor_id, event_type, description FROM monitor_events WHERE event_type LIKE 'server\\_%' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    $hp_said_on = 'Příkaz k zapnutí poslal uživatel, který to má povolené, a panel hostingu ho přijal. Až se server ozve, přijde další zpráva.';
    check('historie obou monitorů to říká beze jména, audit se jménem a správce dostane zprávu', [$hp_events_said(),
        $pdo->query("SELECT actor_username, description FROM audit_log WHERE action = 'hosting_started' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM), $hp_told_admins()], [
            [[$hp_vps['id'], 'server_start', $hp_said_on], [$hp_web['id'], 'server_start', $hp_said_on]], ['zapina_test', 'VPS u hostingu (test): accepted'],
            [['hosting_user', 'admin_notice', 'email', '🟠 Server VPS u hostingu (test) byl vypnutý, zapíná ho uživatel']]]);
    $hp_read = fn (string $query): string => (string)json_encode(api_get_auth($base, $query, $hp_people['kouka']['jar'])[1], JSON_UNESCAPED_UNICODE);
    check('ani druhý uživatel v událostech a souhrnu svého monitoru jméno nenajde', array_map(fn (string $text): array => [str_contains($text, 'který to má povolené'), str_contains($text, 'zapina')],
        [$hp_read("action=monitor_insights&monitor_id={$hp_web['id']}"), $hp_read("action=metric_detail&metric=response_time&monitor_id={$hp_web['id']}")]), [[true, false], [true, false]]);
    $hp_later(901);
    $hp_key_is('K-locked');
    $hp_res = $hp_click('kouka', $hp_id);
    check('panel příkaz odmítne: uživatel ví, že neprošel, a proč, ví správce', [$hp_res[0], $hp_res[1]['link']['state'] ?? null, array_column($hp_res[1]['link']['starts'] ?? [], 'error', 'by'), str_contains($hp_res[2], 'locked'),
        array_map(fn (array $start): array => array_slice($start, 1, 4), $hp_link($hp_id)[1]['link']['starts'] ?? [])], [200, 'offline', ['you' => 'unavailable', 'user' => null], false, [
            ['by' => 'user', 'user' => 'kouka_test', 'error' => 'refused', 'detail' => 'VPS of ••• is locked'], ['by' => 'user', 'user' => 'zapina_test', 'error' => null, 'detail' => null]]]);
    check('a správce o tom dostane zprávu taky', array_slice($hp_told_admins(), 1), [['hosting_user_failed', 'admin_notice', 'email', '🔴 Server VPS u hostingu (test) je vypnutý a uživateli se ho zapnout nepodařilo']]);
    $hp_later(901);
    $hp_click('zapina', $hp_id);
    $hp_later(901);
    check('po třech příkazech za den je konec pro všechny uživatele dohromady', [$hp_power('kouka', $hp_id)[1]['link']['next'] ?? null, $hp_tries_it()], ['gave_up', ['gave_up', 409, []]]);
    check('správce zapnout může dál a jeho příkaz je bez jména', [$hp_do('start', $hp_id)[0], array_slice($hp_link($hp_id)[1]['link']['starts'][0] ?? [], 1, 2)], [200, ['by' => 'admin', 'user' => null]]);

    // --- At the same moment ---
    $hp_rivals = fn (string $second): array => $hp_watch(fn (): array => bk_test_rivals($pdo, "SELECT asset_id FROM hosting_links WHERE asset_id = {$hp_id} FOR UPDATE",
        'require ' . var_export($root . '/bootstrap.php', true) . '; require ' . var_export($root . '/hosting_panel.php', true) . ';'
        . " echo json_encode(bk_hosting_start(\$pdo, bk_hosting_link(\$pdo, {$hp_id}), bk_hosting_device(\$pdo, {$hp_id}, time()), 'user', (int)\$argv[1]));",
        [(string)$hp_people['zapina']['id'], $second], $bk_test_tls['trusted_ca']));
    $pdo->exec('DELETE FROM hosting_starts');
    $hp_key_is('K-offline');
    check('dva uživatelé ve stejnou chvíli: odejde jediný příkaz', $hp_rivals((string)$hp_people['kouka']['id']), [[2, ['accepted', 'wait']], ['boot']]);
    $pdo->exec('DELETE FROM hosting_starts');
    check('a kdo dovolení nemá, neprojde ani až k zámku', $hp_rivals((string)$hp_people['cizi']['id']), [[2, ['accepted', 'forbidden']], ['boot']]);
    $pdo->exec("UPDATE hosting_starts SET result = NULL, requested_at = NOW()");
    $hp_on_its_way = function () use ($hp_power, $hp_link, $hp_id): array {
        $link = $hp_power('zapina', $hp_id)[1]['link'] ?? [];
        return [$link['next'] ?? null, array_column($link['starts'] ?? [], 'error'), array_column($hp_link($hp_id)[1]['link']['starts'] ?? [], 'error')];
    };
    check('příkaz, na který panel ještě neodpověděl, se netváří jako neúspěšný, po minutě už ano',
        [$hp_on_its_way(), $hp_later(60), $hp_on_its_way()], [['wait', [], []], 1, ['wait', ['unavailable'], ['unreachable']]]);

    // --- The permission ends with the view, for good ---
    /** Does $change, puts everything back by $back, and says who may after each of the two. */
    $hp_ends = function (callable $change, callable $back) use ($hp_rights, $hp_people): array {
        $may = fn (): array => array_map(fn (int $user) => array_search($user, array_map(fn (array $person): int => $person['id'], $hp_people), true), array_column($hp_rights(), 1));
        $change();
        $after = $may();
        $back();
        return [$after, $may()];
    };
    $hp_both = function () use ($hp_allow, $hp_post, $hp_id): void {
        $hp_post('test', $hp_id);
        $hp_allow('zapina');
        $hp_allow('kouka');
    };
    $hp_save = fn (int $monitor, array $with): array => api_post($base, 'action=save_monitor', $with
        + ['id' => $monitor, 'name' => 'Web na témže VPS (test)', 'type' => 'web', 'target' => 'https://vps.example.org'], $cookie_jar);
    [$hp_two, $hp_one] = [['zapina', 'kouka'], ['zapina']];
    foreach ([
        'uložený účet beze změny' => [fn () => $hp_account('kouka'), fn () => null, $hp_two],
        'uložený účet bez seznamu monitorů' => [fn () => $hp_account('kouka', ['monitorIds' => null]), fn () => null, $hp_two],
        'vzatý a vrácený přístup' => [fn () => $hp_account('kouka', ['monitorIds' => [$hp_other['id']]]), fn () => $hp_account('kouka'), $hp_one],
        'správce a zase uživatel' => [fn () => $hp_account('kouka', ['role' => 'admin']), fn () => $hp_account('kouka'), $hp_one],
        'monitor v archivu a zpátky' => [fn () => api_post($base, 'action=archive_monitor', ['id' => $hp_web['id']], $cookie_jar),
            fn () => api_post($base, 'action=unarchive_monitor', ['id' => $hp_web['id']], $cookie_jar), $hp_one],
        'monitor na jiném zařízení a zpátky' => [fn () => $hp_save($hp_web['id'], ['asset_id' => $hp_other['asset_id']]), fn () => $hp_save($hp_web['id'], ['asset_id' => $hp_id]), $hp_one],
        'přejmenovaný monitor' => [fn () => $hp_save($hp_web['id'], ['asset_id' => $hp_id, 'name' => 'Web jinak (test)']), fn () => $hp_save($hp_web['id'], ['asset_id' => $hp_id]), $hp_two],
        'nový klíč k témuž panelu' => [fn () => $hp_key_is('K-online'), fn () => null, $hp_two],
        'zákaz' => [fn () => $hp_allow('kouka', false), fn () => null, $hp_one],
        'odebrané a nové propojení' => [fn () => $hp_post('delete', $hp_id), fn () => $hp_key_is('K-online'), []],
    ] as $hp_label => [$hp_change, $hp_back, $hp_expected]) {
        $hp_both();
        check("právo zapnout server: {$hp_label}", $hp_ends($hp_change, $hp_back), [$hp_expected, $hp_expected]);
    }
    check('zákaz je v auditu', $pdo->query("SELECT description FROM audit_log WHERE action = 'hosting_start_forbidden'")->fetchAll(PDO::FETCH_COLUMN), ['VPS u hostingu (test): kouka_test']);
    $hp_offered = function (callable ...$changes) use ($hp_link, $hp_id): array {
        array_map(fn (callable $change) => $change(), $changes);
        return array_column($hp_link($hp_id)[1]['link']['people'] ?? [], 'name');
    };
    check('na výběr je každý jednou, i když vidí oba monitory, správce ani ten, kdo vidí jen monitor v archivu, tam není', [
        $hp_offered(fn () => $hp_account('zapina', ['monitorIds' => [$hp_vps['id'], $hp_web['id']]])),
        $hp_offered(fn () => $hp_account('kouka', ['role' => 'admin'])),
        $hp_offered(fn () => $hp_account('kouka'), fn () => $hp_account('zapina'), fn () => api_post($base, 'action=archive_monitor', ['id' => $hp_web['id']], $cookie_jar)),
        $hp_offered(fn () => api_post($base, 'action=unarchive_monitor', ['id' => $hp_web['id']], $cookie_jar)),
    ], [['kouka_test', 'zapina_test'], ['zapina_test'], ['zapina_test'], ['kouka_test', 'zapina_test']]);
    $hp_third = bk_monitor_create($pdo, ['name' => 'Třetí na témže VPS (test)', 'type' => 'web', 'target' => 'https://treti.example.org'], $hp_id)['id'];
    $hp_account('cizi', ['monitorIds' => [$hp_third]]);
    $hp_post('test', $hp_id);
    check('smazaný monitor vezme dovolení s sebou', [$hp_allow('cizi')[0], $hp_ends(fn () => api_post($base, 'action=delete_monitor', ['id' => $hp_third], $cookie_jar), fn () => null)], [200, [[], []]]);
    $pdo->exec("INSERT INTO assets (name) VALUES ('Zrušené zařízení (test)')");
    $hp_gone = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO hosting_starters (asset_id, user_id) VALUES ({$hp_gone}, {$hp_people['zapina']['id']})");
    bk_asset_drop_if_empty($pdo, $hp_gone);
    check('a zrušené zařízení taky', $hp_rights(), []);

    // --- Through a day, with the test's clock and panel ---
    $hp_account('zapina', ['monitorIds' => [$hp_vps['id'], $hp_vm['id']]]);
    $hp_player = $hp_people['zapina']['id'];
    $hp_can = fn () => $pdo->prepare('INSERT IGNORE INTO hosting_starters (asset_id, user_id) VALUES (?, ?)')->execute([$hp_vm_id, $hp_player]);
    /** Clicks in the given minutes of an outage from minute 0. What was sent and told, with its minute, and how many questions it took. */
    $hp_clicks = function (array $minutes, callable $panel, ?callable $meanwhile = null, ?PDO $through = null) use ($pdo, $hp_vm_id, $hp_player, $hp_zero, $hp_off, $hp_checked, $hp_answer, &$hp_messages): array {
        [$log, $asked, $refused] = [[], 0, []];
        foreach ($minutes as $minute) {
            $hp_checked($minute, $hp_off($minute));
            $refused[] = bk_hosting_user_start($through ?? $pdo, $hp_vm_id, $hp_player, function (string $o, string $k, string $h, string $action) use ($minute, $panel, $meanwhile, $hp_answer, &$log, &$asked): array {
                if ($action === 'status') {
                    $asked++;
                    if ($meanwhile !== null) {
                        $meanwhile();
                    }
                    return $hp_answer($panel($minute) === 'locked' ? 'offline' : $panel($minute));
                }
                $log[] = "{$minute} {$action}";
                return $hp_answer($panel($minute) === 'locked' ? 'refused' : 'booted');
            }, function (string $status, callable $render, int $priority) use ($minute, &$log, &$hp_messages): void {
                $log[] = "{$minute} {$status}" . ($priority > 0 ? '!' : '');
                $hp_messages[$status] = [$priority, ...$render()];
            }, $hp_zero + $minute * 60);
        }
        return [$log, $asked, array_values(array_unique($refused))];
    };
    $hp_messages = [];
    $hp_fresh(0);
    check('kdo dovolení nemá, kvůli tomu se panelu nikdo neptá', $hp_clicks([5], $hp_says_off), [[], 0, ['forbidden']]);
    $hp_can();
    check('kdo kliká každou minutu celý den, pošle tři příkazy, správci dostanou tři zprávy a panel tři otázky', $hp_clicks(range(1, 1440), $hp_says_off),
        [['5 boot', '5 hosting_user', '20 boot', '20 hosting_user', '35 boot', '35 hosting_user'], 3, ['answers', null, 'wait', 'gave_up']]);
    check('po dni zase může', $hp_clicks([1444, 1445], $hp_says_off)[0], ['1445 boot', '1445 hosting_user']);
    [$hp_subject, $hp_html, $hp_text] = array_slice($hp_messages['hosting_user'], 1);
    check('jméno účtu je jen v těle e-mailu', [$hp_subject, $hp_text, substr_count($hp_html, 'zapina_test'), str_contains($hp_html, "<p style=\"font-size:14px;\">{$hp_said_on}</p><p style=\"font-size:14px;\">Účet: zapina_test</p>")],
        ['🟠 Server Donald <test> byl vypnutý, zapíná ho uživatel', "🟠 Server Donald <test> byl vypnutý, zapíná ho uživatel\n{$hp_said_on}", 1, true]);
    check('v týdenním přehledu jsou jen zásahy monitoringu', bk_digest_repairs($pdo, $hp_zero, time() + 1), []);
    $hp_fresh(0);
    $hp_can();
    check('panel příkaz odmítne: zpráva spěchá a neříká, co panel napsal', [$hp_clicks([5], fn (int $m): string => 'locked'), str_contains(implode(' ', $hp_messages['hosting_user_failed']), 'staff')],
        [[['5 boot', '5 hosting_user_failed!'], 1, [null]], false]);
    check('co panel nepotvrdí jako vypnuté, se nezapíná a za minutu se ptá znovu', array_map(function (string $says) use ($hp_fresh, $hp_can, $hp_clicks): array {
        $hp_fresh(0);
        $hp_can();
        return $hp_clicks([5, 5, 6], fn (int $m): string => $says);
    }, ['online', 'disabled', 'timeout', 'refused']), array_fill(0, 4, [[], 2, [null]]));

    // The panel thinks for long, and the world does not wait.
    foreach ([
        'se server ozval' => [fn () => $hp_checked(5, []), 'fine'],
        'někdo zapnul údržbu' => [fn () => $pdo->exec("UPDATE monitors SET maintenance = 1 WHERE id = {$hp_vm['id']}"), 'maintenance'],
        'správce dovolení vzal' => [fn () => $pdo->exec("DELETE FROM hosting_starters WHERE asset_id = {$hp_vm_id}"), 'forbidden'],
        'monitor šel do archivu' => [fn () => $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$hp_vm['id']}"), 'forbidden'],
        'někdo propojení odebral' => [fn () => $pdo->exec("DELETE FROM hosting_links WHERE asset_id = {$hp_vm_id}"), 'forbidden'],
        'server zapnul někdo jiný' => [fn () => $pdo->exec("INSERT INTO hosting_starts (asset_id, automatic, requested_at) VALUES ({$hp_vm_id}, 1, '{$hp_at(5)}')"), 'wait'],
    ] as $hp_label => [$hp_meanwhile, $hp_expected]) {
        $hp_fresh(0);
        $hp_can();
        check("než panel odpověděl uživateli, {$hp_label}: nic se nezapíná", $hp_clicks([5], $hp_says_off, $hp_meanwhile), [[], 1, [$hp_expected]]);
        $hp_checked(5, []);
    }

    // The same between the last look and the lock. The click ends there, and nobody is told that the command failed.
    $hp_slow = new class ("mysql:host={$db_host};port={$db_port};dbname={$db_name};charset=utf8mb4", $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]) extends PDO {
        public ?Closure $meanwhile = null;
        public function beginTransaction(): bool {
            ($this->meanwhile)();
            return parent::beginTransaction();
        }
    };
    foreach ([
        'někdo ho zapnul' => ["INSERT INTO hosting_starts (asset_id, automatic, requested_at) VALUES ({$hp_vm_id}, 1, '{$hp_at(5)}')", 'wait'],
        'správce dovolení vzal' => ["DELETE FROM hosting_starters WHERE asset_id = {$hp_vm_id}", 'forbidden'],
    ] as $hp_label => [$hp_meanwhile, $hp_expected]) {
        $hp_fresh(0);
        $hp_can();
        $hp_slow->meanwhile = fn () => $pdo->exec($hp_meanwhile);
        check("těsně před příkazem uživatele {$hp_label}: neodejde a nikomu se nepíše, že selhal", $hp_clicks([5], $hp_says_off, null, $hp_slow), [[], 1, [$hp_expected]]);
    }

    // With the automatic start on: the two leave each other their quarter of an hour, and count apart.
    $hp_fresh();
    $hp_can();
    $hp_play(range(1, 5), $hp_says_off, $hp_off);
    check('po zapnutí uživatelem cron čtvrt hodiny čeká, pak zkusí svůj první pokus ze tří', [$hp_clicks([5], $hp_says_off)[0], $hp_play([6, 19, 20], $hp_says_off, $hp_off)[0],
        str_contains((string)$hp_messages['hosting_start'][3], 'pokus 1 ze 3')], [['5 boot', '5 hosting_user'], ['20 boot', '20 hosting_start'], true]);
    $hp_fresh();
    $hp_can();
    $hp_play(range(1, 5), $hp_says_off, $hp_off);
    $hp_clicks([5], $hp_says_off);
    check('že se server po zapnutí uživatelem vrátil, správci dostanou, protože u toho nebyli', $hp_play([6, 7, 8], fn (int $m): string => 'online', $hp_fine)[0], ['6 hosting_back']);

    // --- A deleted account ---
    $hp_down();
    $pdo->exec('DELETE FROM hosting_starts');
    $hp_both();
    $hp_key_is('K-offline');
    $hp_click('kouka', $hp_id);
    check('smazaný účet: příkaz zůstane, ale už se neví čí, a právo je pryč', [$hp_link($hp_id)[1]['link']['starts'][0]['user'] ?? null,
        api_post($base, 'action=delete_user', ['id' => $hp_people['kouka']['id']], $cookie_jar)[0], array_slice($hp_link($hp_id)[1]['link']['starts'][0] ?? [], 1, 2),
        (int)$pdo->query('SELECT user_id FROM hosting_starts')->fetchColumn(), $hp_listed(), array_column($hp_rights(), 1)],
        ['kouka_test', 200, ['by' => 'user', 'user' => null], 0, ['zapina_test' => true], [$hp_people['zapina']['id'], $hp_people['zapina']['id']]]);

    // An install whose tables of this did not come yet still saves accounts and monitors.
    $pdo->exec('RENAME TABLE hosting_starters TO hosting_starters_away');
    $hp_res = [$hp_account('zapina')[0], $hp_save($hp_web['id'], ['asset_id' => $hp_other['asset_id']])[0], $hp_save($hp_web['id'], ['asset_id' => $hp_id])[0],
        array_column(api_get_auth($base, 'action=monitors', $hp_people['zapina']['jar'])[1]['monitors'] ?? [], 'id')];
    $pdo->exec('RENAME TABLE hosting_starters_away TO hosting_starters');
    check('bez tabulky s dovoleními jde uložit účet i monitor a seznam monitorů zůstane', $hp_res, [200, 200, 200, [$hp_vps['id']]]);
    foreach ($hp_people as $hp_person) {
        api_post($base, 'action=delete_user', ['id' => $hp_person['id']], $cookie_jar);
        @unlink($hp_person['jar']);
    }
    check('po smazaných účtech nezůstane žádné dovolení', $hp_rights(), []);

    // --- Removed, written down, and no secret anywhere else ---
    $hp_post('save', $hp_other['asset_id'], ['panel' => 'https://jiny-panel.example.org', 'key' => 'K-jiny', 'hash' => $hp_hash]);
    check('odebrání propojení', array_slice($hp_post('delete', $hp_other['asset_id']), 0, 2), [200, ['link' => null]]);
    check('druhé odebrání nemá co odebrat a nevadí', array_slice($hp_post('delete', $hp_other['asset_id']), 0, 2), [200, ['link' => null]]);
    check('v auditu je uložení, zkouška i jediné odebrání', $pdo->query("SELECT action, description, target_type FROM audit_log
        WHERE action LIKE 'hosting_link_%' AND target_id = {$hp_other['asset_id']} ORDER BY id")->fetchAll(PDO::FETCH_NUM), [
            ['hosting_link_saved', 'Jiné VPS (test): https://jiny-panel.example.org', 'asset'],
            ['hosting_link_deleted', 'Jiné VPS (test): https://jiny-panel.example.org', 'asset'],
        ]);
    check('zkouška v auditu říká výsledek', $pdo->query("SELECT description FROM audit_log WHERE action = 'hosting_link_tested'
        ORDER BY id LIMIT 4")->fetchAll(PDO::FETCH_COLUMN), array_map(fn (string $r): string => "VPS u hostingu (test): {$r}",
            ['online', 'offline', 'disabled', 'online']));
    check('audit, protokol serveru ani záloha nastavení klíč a hash neznají', array_map(
        fn (string $text): bool => str_contains($text, $hp_hash) || str_contains($text, 'K-online'), [
            (string)json_encode($pdo->query('SELECT * FROM audit_log')->fetchAll(), JSON_UNESCAPED_UNICODE),
            (string)file_get_contents($server_log),
            api_get_auth($base, 'action=export_config', $cookie_jar)[2],
        ]), [false, false, false]);
} finally {
    foreach ([$hp_process, $hp_foreign] as $hp_running) {
        if (is_resource($hp_running)) {
            proc_terminate($hp_running);
            proc_close($hp_running);
        }
    }
    @unlink($hp_log);
    @unlink($hp_foreign_log);
    // The first device still has its link, and the key must not outlive it.
    foreach (array_filter([$hp_vps, $hp_other, $hp_web ?? null, $hp_vm ?? null]) as $hp_monitor) {
        api_post($base, 'action=delete_monitor', ['id' => $hp_monitor['id']], $cookie_jar);
    }
}
check('s posledním monitorem zařízení zmizí i jeho propojení s klíčem a pokusy o zapnutí', [
    (int)$pdo->query('SELECT COUNT(*) FROM hosting_links')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM hosting_starts')->fetchColumn()], [0, 0]);

// =======================================================================
// The restart of a service on a server that allows it (service_restart.php).
//
// The agent's half has tests of its own. Here is the way through the site:
// what a report may offer, what an administrator can ask for, what goes out
// and signed how, what the answer does, and when a service is restarted by
// itself.
// =======================================================================
$sr_vps = bk_monitor_create($pdo, ['name' => 'Agent <test>', 'type' => 'vps', 'target' => 'donald.example.org'], null, 'Donald <test>');
$sr_ts = bk_monitor_create($pdo, ['name' => 'TeamSpeak (test)', 'type' => 'teamspeak', 'target' => 'donald.example.org'], $sr_vps['asset_id']);
$sr_away = bk_monitor_create($pdo, ['name' => 'Jiný server (test)', 'type' => 'vps', 'target' => 'jiny.example.org']);
[$sr_id, $sr_ts_id] = [$sr_vps['id'], $sr_ts['id']];
try {
    /** The agent sends something, the site answers: [code, body]. */
    $sr_send = function (array $body) use ($base): array {
        [$code, , $answer] = bk_raw_request("{$base}/agent_api.php", ['Content-Type: application/json'], (string)json_encode($body));
        return [$code, json_decode($answer, true)];
    };
    /** A report that offers services by name with their states. Returns the action it was given. */
    $sr_report = fn (array $states, array $with = []): ?array => $sr_send($with + ['agent_key' => $sr_vps['agent_key'], 'uptime' => 86400,
        'restart_services' => array_map(fn (string $name): array => ['name' => $name, 'state' => $states[$name]], array_keys($states))] + $agent_payload)[1]['pending_action'] ?? null;
    $sr_answer = fn (array $action, string $status, string $message, ?string $key = null): int => $sr_send(['agent_key' => $key ?? $sr_vps['agent_key'],
        'action_result' => ['action_id' => $action['action_id'], 'status' => $status, 'message' => $message]])[0];
    $sr_get = fn (int $monitor): array => array_slice(api_get_auth($base, "action=service_restart&monitor_id={$monitor}", $cookie_jar), 0, 2);
    $sr_do = fn (string $what, int $monitor, string $service): array
        => array_slice(api_post($base, "action=service_restart_{$what}", ['monitor_id' => $monitor, 'service' => $service], $cookie_jar), 0, 2);
    /** The last restarts as the app gets them, without their times. */
    $sr_seen = fn (): array => array_map(fn (array $r): array => [$r['service'], $r['automatic'], $r['stage'], $r['message']], $sr_get($sr_ts_id)[1]['restarts'] ?? []);
    /** What of it went into the history and out as a message. */
    $sr_told = fn (): array => [
        $pdo->query("SELECT monitor_id, event_type FROM monitor_events WHERE event_type LIKE 'service\\_restart%' ORDER BY id")->fetchAll(PDO::FETCH_NUM),
        $pdo->query("SELECT kind, status FROM notification_log WHERE status LIKE 'restart\\_%' GROUP BY kind, status")->fetchAll(PDO::FETCH_NUM)];
    $sr_forget = function () use ($pdo, $sr_id): void {
        $pdo->exec("DELETE FROM agent_actions WHERE monitor_id = {$sr_id}");
        $pdo->exec("DELETE FROM monitor_events WHERE event_type LIKE 'service\\_restart%'");
        $pdo->exec("DELETE FROM notification_log WHERE status LIKE 'restart\\_%'");
    };
    /** Who reads of a repair of a monitor on the public page: the administrator, the same without an account, the public answers with a word of it. */
    $sr_outside = function (int $monitor, string $event) use ($base, $cookie_jar, $pdo): array {
        $pdo->exec("UPDATE monitors SET is_public = 1 WHERE id = {$monitor}");
        $history = ["action=monitor_insights&monitor_id={$monitor}", "action=metric_detail&monitor_id={$monitor}&metric=cpu"];
        return [
            array_map(fn (string $query): bool => str_contains(api_get_auth($base, $query, $cookie_jar)[2], $event), $history),
            array_map(fn (string $query): int => api_get($base, $query)[0], $history),
            in_array($monitor, array_column((array)(api_get($base, 'action=monitors')[1]['monitors'] ?? []), 'id'), true),
            array_values(array_filter(['monitors', "events&monitor_id={$monitor}", 'incidents', 'public_status', 'daily_uptime&days=7', 'uptime_windows', 'regions', 'health', 'annotations'],
                fn (string $action): bool => preg_match('/restart|_ACTIONS|agent\.cfg/i', api_get($base, "action={$action}")[2]) === 1)),
        ];
    };

    // --- What a report offers ---
    $sr_nothing = ['agent' => null, 'services' => [], 'rule' => null, 'restarts' => []];
    check('server, který nic nenabízí', $sr_get($sr_ts_id), [200, $sr_nothing]);
    check('hlášení s nabídkou žádný pokyn nedostane', $sr_report(['teamspeak' => 'active', '../etc' => 'active', 'nginx' => 'Rozbitá']), null);
    [$code, $sr_body] = $sr_get($sr_ts_id);
    check_true('je vidět, kdy se agent ozval', abs(time() - (int)strtotime((string)($sr_body['agent']['seenAt'] ?? ''))) < 60);
    unset($sr_body['agent']['seenAt']);
    check('nabídku vidí i ostatní monitory zařízení, a jen názvy a stavy, které známe', [$code, $sr_body], [200, [
        'agent' => ['monitorId' => $sr_id, 'name' => 'Agent <test>'],
        'services' => [['name' => 'teamspeak', 'state' => 'active'], ['name' => 'nginx', 'state' => null]], 'rule' => null, 'restarts' => []]]);
    check('uloží se také jen to', json_decode((string)$pdo->query("SELECT last_details FROM monitors WHERE id = {$sr_id}")->fetchColumn(), true)['restart_services'] ?? null,
        $sr_body['services'] ?? null);
    check('jiné zařízení ne', $sr_get($sr_away['id']), [200, $sr_nothing]);
    check('co neexistuje, nebo to server nenabízí, restartovat ani povolit nejde', [
        $sr_get(987654)[0], $sr_do('now', 987654, 'nginx')[0], $sr_do('rule', 987654, 'nginx')[0], $sr_do('now', $sr_ts_id, 'sshd')[0], $sr_do('rule', $sr_ts_id, 'sshd')[0],
        $sr_do('now', $sr_ts_id, '')[0], $sr_do('now', $sr_away['id'], 'nginx')[0], $sr_do('rule', $sr_away['id'], 'nginx')[0],
    ], [404, 404, 404, 400, 400, 400, 400, 400]);
    check('a nic po tom nezbylo', [(int)$pdo->query("SELECT COUNT(*) FROM agent_actions WHERE monitor_id IN ({$sr_id}, {$sr_ts_id}, {$sr_away['id']})")->fetchColumn(),
        $sr_get($sr_ts_id)[1]['rule'] ?? null], [0, null]);

    // --- An administrator restarts a service ---
    $sr_two = ['teamspeak' => 'failed', 'nginx' => 'active'];
    $sr_res = $sr_do('now', $sr_ts_id, 'teamspeak');
    check('pokyn od správce čeká na agenta', [$sr_res[0], $sr_seen()], [200, [['teamspeak', false, 'waiting', null]]]);
    check('stejný podruhé ne, jiná služba ano', [$sr_do('now', $sr_id, 'teamspeak')[0], $sr_do('now', $sr_id, 'nginx')[0]], [409, 200]);
    $sr_queued = $pdo->query("SELECT id FROM agent_actions WHERE monitor_id = {$sr_id} ORDER BY id LIMIT 1")->fetchColumn();
    $sr_answer(['action_id' => (int)$sr_queued], 'executed', 'hotovo předem');
    check('odpověď na pokyn, který ještě neodešel, neplatí', $sr_seen(), [['nginx', false, 'waiting', null], ['teamspeak', false, 'waiting', null]]);
    $sr_act = (array)$sr_report($sr_two);
    check('s dalším hlášením pokyn odejde, podepsaný klíčem agenta', [$sr_act['action'] ?? null, $sr_act['service_name'] ?? null, $sr_act['signature'] ?? null], ['restart_service', 'teamspeak',
        hash_hmac('sha256', "action=restart_service|ts={$sr_act['timestamp']}|nonce={$sr_act['nonce']}", $sr_vps['agent_key'])]);
    $sr_next = (array)$sr_report($sr_two);
    check('pak druhý, a každý jen jednou', [$sr_next['service_name'] ?? null, $sr_report($sr_two)], ['nginx', null]);
    check('oba teď běží na serveru a další klik do toho neskočí', [array_column($sr_seen(), 2), $sr_do('now', $sr_ts_id, 'teamspeak')[0]], [['running', 'running'], 409]);
    $sr_answer($sr_act, 'executed', 'cizí agent', $sr_away['agent_key']);
    check('cizí agent na ně neodpoví', array_column($sr_seen(), 2), ['running', 'running']);
    $sr_answer($sr_act, 'executed', "Služba 'teamspeak' byla restartována a běží");
    $sr_answer($sr_act, 'failed', 'podruhé jinak');
    $sr_answer($sr_next, 'failed', "Služba 'nginx' na serveru není");
    check('platí první odpověď, slovy agenta', $sr_seen(),
        [['nginx', false, 'failed', "Služba 'nginx' na serveru není"], ['teamspeak', false, 'done', "Služba 'teamspeak' byla restartována a běží"]]);
    check('správce u toho byl: žádná zpráva a v historii jen jeho pokyny', [$sr_told(),
        array_count_values(array_column(bk_get_monitor_timeline($pdo, $sr_id, 1), 'event_type'))['remote_action'] ?? 0], [[[], []], 2]);
    check('hotový restart druhému nebrání', $sr_do('now', $sr_ts_id, 'teamspeak')[0], 200);
    $pdo->exec("INSERT INTO agent_actions (monitor_id, action_type, status, created_at, sent_at) VALUES ({$sr_id}, 'restart_wan', 'sent', NOW() - INTERVAL 6 MINUTE, NOW() - INTERVAL 5 MINUTE),
        ({$sr_id}, 'reboot_router', 'sent', NOW() - INTERVAL 7 MINUTE, NOW() - INTERVAL 4 MINUTE)");
    check('historie říká, co s pokynem je, a pokyn bez odpovědi po pěti minutách také', array_column(array_filter(bk_get_monitor_timeline($pdo, $sr_id, 1),
        fn (array $e): bool => $e['event_type'] === 'remote_action'), 'description'), [
        'Restart služby teamspeak: čeká na další hlášení agenta', "Restart služby nginx: neprovedeno. Služba 'nginx' na serveru není",
        "Restart služby teamspeak: provedeno. Služba 'teamspeak' byla restartována a běží",
        'Restart WAN: agent na pokyn neodpověděl. Buď má vzdálené akce vypnuté (REMOTE_ACTIONS_ENABLED v jeho nastavení), nebo se odpověď ztratila',
        'Restart celého routeru: odesláno agentovi',
    ]);
    $pdo->exec("DELETE FROM agent_actions WHERE monitor_id = {$sr_id} AND action_type <> 'restart_service'");

    // --- An agent that does not come ---
    $pdo->exec("UPDATE agent_actions SET created_at = created_at - INTERVAL 16 MINUTE WHERE monitor_id = {$sr_id}");
    check('pokyn, pro který se agent čtvrt hodiny nepřihlásil', $sr_seen()[0], ['teamspeak', false, 'silent', null]);
    check('se už ani později nepošle a je u něj proč', [$sr_report($sr_two), $sr_seen()[0]],
        [null, ['teamspeak', false, 'failed', 'Akce nebyla odeslána: agent si pro ni do čtvrt hodiny nepřišel.']]);
    check('co je vyřízené, zůstane, jak bylo', array_column($sr_seen(), 2), ['failed', 'failed', 'done']);
    $sr_silent = fn (int $secs) => $pdo->prepare("UPDATE monitors SET last_details = JSON_SET(last_details, '$.agent_last_seen', ?) WHERE id = ?")->execute([time() - $secs, $sr_id]);
    $sr_silent(670);
    check('agent, který jedenáct minut mlčí, pokyn nedostane', $sr_do('now', $sr_ts_id, 'teamspeak'),
        [409, ['error' => 'Agent na serveru se neozývá, takže by se k němu pokyn nedostal.']]);
    $sr_silent(600);
    check('jedno vynechané hlášení ještě mlčení není', $sr_do('now', $sr_ts_id, 'teamspeak')[0], 200);
    check('server, který mezitím přestal cokoli nabízet, pokyn nedostane', [$sr_report([]), $sr_report($sr_two), $pdo->query("SELECT status, result_message FROM agent_actions
        WHERE monitor_id = {$sr_id} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_NUM)], [null, null, ['failed', 'Akce nebyla odeslána: tento typ vzdálené akce už pro monitor není povolený.']]);

    // --- The service that is restarted by itself, through a real report ---
    $sr_forget();
    $sr_report($sr_two);
    check('co se restartuje samo, patří k jednomu monitoru', [$sr_do('rule', $sr_ts_id, 'teamspeak')[1]['rule'] ?? null, $sr_get($sr_id)[1]['rule'] ?? null], ['teamspeak', null]);
    $sr_goes = fn (string $status) => $pdo->exec("UPDATE monitors SET status = '{$status}', last_status_change = NOW() - INTERVAL 10 MINUTE WHERE id = {$sr_ts_id}");
    $sr_goes('up');
    check('dokud monitor běží, neděje se nic', $sr_report($sr_two), null);
    $sr_goes('down');
    check('server, který právě naběhl, se nechá naběhnout', $sr_report($sr_two, ['uptime' => 200]), null);
    $sr_do('now', $sr_id, 'nginx');
    check('pokyn od správce má přednost', $sr_report($sr_two)['service_name'] ?? null, 'nginx');
    $sr_act = (array)$sr_report($sr_two);
    check('monitor je dole a agent hlásí spadlou službu: hned dostane pokyn', [$sr_act['action'] ?? null, $sr_act['service_name'] ?? null, $sr_seen()[0], $sr_told()],
        ['restart_service', 'teamspeak', ['teamspeak', true, 'running', null], [[], []]]);
    check('další hlášení už ne', $sr_report($sr_two), null);
    $sr_answer($sr_act, 'executed', "Služba 'teamspeak' byla restartována a běží");
    $sr_answer($sr_act, 'failed', 'podruhé');
    check('odpověď je jednou v historii obou monitorů a správci dostanou zprávu', [$sr_seen()[0][2], $sr_told()],
        ['done', [[[$sr_id, 'service_restart'], [$sr_ts_id, 'service_restart']], [['admin_notice', 'restart_done']]]]);
    foreach (['serveru' => $sr_id, 'jeho služby' => $sr_ts_id] as $sr_label => $sr_monitor) {
        check("veřejný monitor {$sr_label}: o restartu se dozví jen přihlášený", $sr_outside($sr_monitor, 'service_restart'), [[true, true], [401, 401], true, []]);
    }
    // Sorted: PHP's clock dates the click, the database's the event.
    $sr_entries = array_filter(array_column(bk_get_monitor_timeline($pdo, $sr_id, 1), 'event_type'),
        fn (string $type): bool => $type === 'remote_action' || str_starts_with($type, 'service_restart'));
    sort($sr_entries);
    check('v historii monitoru není podruhé jako pokyn správce', $sr_entries, ['remote_action', 'service_restart']);
    // Donald himself: one monitor, of the type TeamSpeak, with an agent of its own.
    $sr_forget();
    $pdo->exec("UPDATE monitors SET type = 'teamspeak', restart_service = 'teamspeak', status = 'down', last_status_change = NOW() - INTERVAL 10 MINUTE WHERE id = {$sr_id}");
    $sr_goes('up');
    check('monitor služby, který má agenta sám, na tom je stejně', $sr_report($sr_two)['service_name'] ?? null, 'teamspeak');
    $pdo->exec("UPDATE monitors SET type = 'vps', restart_service = NULL, status = 'up' WHERE id = {$sr_id}");
    check('vypnout jde i to, co server mezitím přestal nabízet', [$sr_report(['nginx' => 'active']), $sr_do('rule', $sr_ts_id, '')[1]['rule'] ?? null], [null, null]);
    check('v auditu je, kdo co restartoval a co povolil', $pdo->query("SELECT action, description, target_id, actor_user_id IS NOT NULL FROM audit_log
        WHERE action LIKE 'service\\_restart\\_%' ORDER BY id")->fetchAll(PDO::FETCH_NUM), [
            ['service_restart_requested', 'TeamSpeak (test): teamspeak', $sr_ts_id, 1], ['service_restart_requested', 'Agent <test>: nginx', $sr_id, 1],
            ['service_restart_requested', 'TeamSpeak (test): teamspeak', $sr_ts_id, 1], ['service_restart_requested', 'TeamSpeak (test): teamspeak', $sr_ts_id, 1],
            ['service_restart_on', 'TeamSpeak (test): teamspeak', $sr_ts_id, 1], ['service_restart_requested', 'Agent <test>: nginx', $sr_id, 1],
            ['service_restart_automatic', 'Donald <test>: teamspeak', $sr_id, 0], ['service_restart_automatic', 'Donald <test>: teamspeak', $sr_id, 0],
            ['service_restart_off', 'TeamSpeak (test)', $sr_ts_id, 1]]);

    // --- Two at the same moment ---
    require_once $root . '/service_restart.php';
    $sr_report($sr_two);
    $pdo->exec("UPDATE monitors SET restart_service = 'teamspeak' WHERE id = {$sr_ts_id}");
    $sr_goes('down');
    foreach ([['dvě hlášení', ['report', 'report2'], [false, true]], ['hlášení a správce', ['report', 'click'], null]] as [$sr_label, $sr_names, $sr_expected]) {
        $sr_forget();
        [$sr_waited, $sr_got] = bk_test_rivals($pdo, "SELECT id FROM monitors WHERE id = {$sr_id} FOR UPDATE",
            'require ' . var_export($root . '/bootstrap.php', true) . '; require ' . var_export($root . '/service_restart.php', true) . ';'
            . " echo json_encode(\$argv[1] === 'click' ? bk_restart_queue(\$pdo, bk_restart_agent(bk_restart_device(\$pdo, {$sr_id})['monitors']), 'teamspeak', time()) === null"
            . " : bk_restart_due(\$pdo, {$sr_id}, [['name' => 'teamspeak', 'state' => 'failed']], 86400) !== null);", $sr_names, $bk_test_tls['trusted_ca']);
        check("{$sr_label} ve stejnou chvíli: jediný restart", [$sr_waited, $sr_got, (int)$pdo->query("SELECT COUNT(*) FROM agent_actions WHERE monitor_id = {$sr_id}")->fetchColumn()],
            [2, [false, true], 1]);
    }

    // --- By itself, minute by minute ---
    // The rows are real, the clock, the agent and the messages are the test's.
    // The monitor goes down at minute 0 and a report comes in each minute given.
    $sr_zero = (int)strtotime('2026-03-01 12:00:00');
    $sr_at = fn (int $minute): string => date('Y-m-d H:i:s', $sr_zero + $minute * 60);
    $sr_messages = [];
    $sr_play = function (array $minutes, callable $found) use ($pdo, $sr_id, $sr_ts_id, $sr_zero, $sr_at, &$sr_messages): array {
        $log = [];
        foreach ($minutes as $minute) {
            // The watching monitor, the service on the server and the agent's answer to a restart.
            $is = $found($minute) + ['down' => 0, 'state' => 'failed', 'uptime' => 86400, 'answer' => 'failed', 'maintenance' => 0, 'archived' => null,
                'rule' => 'teamspeak', 'second_down' => null, 'second_rule' => null, 'more' => []];
            $set = $pdo->prepare('UPDATE monitors SET status = ?, last_status_change = ?, restart_service = ?, maintenance = ?, archived_at = ? WHERE id = ?');
            $set->execute([$is['down'] === null ? 'up' : 'down', $sr_at($is['down'] ?? -900), $is['rule'], 0, $is['archived'], $sr_ts_id]);
            $set->execute([$is['second_down'] === null ? 'up' : 'down', $sr_at($is['second_down'] ?? -900), $is['second_rule'], $is['maintenance'], null, $sr_id]);
            $now = $sr_zero + $minute * 60;
            $notify = function (string $status, callable $render, int $priority) use ($minute, &$log, &$sr_messages): void {
                $log[] = "{$minute} {$status}" . ($priority > 0 ? '!' : '');
                $sr_messages[$status] = [$priority, ...$render()];
            };
            $services = [['name' => 'teamspeak', 'state' => $is['state']], ...$is['more']];
            $action = bk_restart_due($pdo, $sr_id, $services, $is['uptime'], $now, $notify);
            if ($action !== null) {
                $log[] = "{$minute} {$action['service_name']}";
                $pdo->prepare('UPDATE agent_actions SET status = ? WHERE id = ?')->execute([$is['answer'], $action['id']]);
                bk_restart_answered($pdo, $action['id'], $now, $notify);
            }
            $pdo->prepare("UPDATE monitor_events SET occurred_at = ? WHERE event_type LIKE 'service\\_restart%' AND occurred_at > NOW() - INTERVAL 1 DAY")->execute([$sr_at($minute)]);
        }
        return $log;
    };
    $sr_events = fn (): array => array_count_values(array_column($sr_told()[0], 1));
    $sr_failed = ['2 teamspeak', '2 restart_failed', '17 teamspeak', '17 restart_failed', '32 teamspeak', '32 restart_failed', '47 restart_gave_up!'];
    $sr_always = fn (int $m): array => [];
    foreach ([
        'služba, která nenaběhne: tři pokusy po čtvrthodině, pak to monitoring jednou řekne a nechá být' => [[...range(0, 60), 1500, 3000], $sr_always, $sr_failed,
            ['service_restart_failed' => 6, 'service_restart_gave_up' => 1]],
        'služba, která po restartu běží' => [range(0, 30), fn (int $m): array => $m < 4 ? ['answer' => 'executed'] : ['down' => null, 'state' => 'active'],
            ['2 teamspeak', '2 restart_done'], ['service_restart' => 2]],
        'restart prošel, ale monitor je dole dál a služba běží: potíž je jinde' => [range(0, 60), fn (int $m): array => $m < 3 ? ['answer' => 'executed'] : ['state' => 'active'],
            ['2 teamspeak', '2 restart_done'], ['service_restart' => 2]],
        'služba běží nebo startuje sama' => [range(0, 20), fn (int $m): array => ['state' => $m % 2 ? 'active' : 'activating'], [], []],
        'agent stav služby nezná, nebo ji server nemá či nesmí spustit' => [range(0, 20), fn (int $m): array => ['state' => [null, 'missing', 'masked'][$m % 3]], [], []],
        'služba, kterou agent nenabízí' => [range(0, 20), fn (int $m): array => ['rule' => 'mumble'], [], []],
        'monitor bez povoleného restartu' => [range(0, 20), fn (int $m): array => ['rule' => null], [], []],
        'monitor v archivu' => [range(0, 20), fn (int $m): array => ['archived' => '2026-02-01 00:00:00'], [], []],
        'údržba kteréhokoli monitoru zařízení' => [range(0, 20), fn (int $m): array => ['maintenance' => $m < 10 ? 1 : 0], ['10 teamspeak', '10 restart_failed'], ['service_restart_failed' => 2]],
        'server právě naběhl a služby teprve startují' => [range(0, 8), fn (int $m): array => ['uptime' => $m * 60], ['5 teamspeak', '5 restart_failed'], ['service_restart_failed' => 2]],
        'dva monitory jedné služby: jeden restart, i když druhý spadl později' => [range(0, 3), fn (int $m): array => $m < 1 ? [] : ['second_down' => 1, 'second_rule' => 'teamspeak'],
            ['2 teamspeak', '2 restart_failed'], ['service_restart_failed' => 2]],
        'druhý monitor téže služby spadl, když už to monitoring vzdal: v historii to má, zpráva už nechodí a zítra se to nezkouší znovu' => [[...range(0, 80), 1500, 1515, 3000],
            fn (int $m): array => $m < 60 ? [] : ['second_down' => 60, 'second_rule' => 'teamspeak'], $sr_failed, ['service_restart_failed' => 6, 'service_restart_gave_up' => 2]],
        'nový výpadek téhož dne po třech pokusech: řekne se, že se zase nerestartuje' => [range(0, 80), fn (int $m): array => $m >= 50 && $m < 60 ? ['down' => null, 'state' => 'active'] : ['down' => $m < 50 ? 0 : 60],
            [...$sr_failed, '62 restart_gave_up!'], ['service_restart_failed' => 6, 'service_restart_gave_up' => 2]],
        'správce ve výpadku přepnul monitor na správnou službu: ta má svoje tři pokusy' => [range(0, 110), fn (int $m): array => $m < 60 ? [] : ['rule' => 'ts3server', 'more' => [['name' => 'ts3server', 'state' => 'failed']]],
            [...$sr_failed, '60 ts3server', '60 restart_failed', '75 ts3server', '75 restart_failed', '90 ts3server', '90 restart_failed', '105 restart_gave_up!'],
            ['service_restart_failed' => 12, 'service_restart_gave_up' => 2]],
        'dvě služby: jedna v každém hlášení' => [range(0, 4), fn (int $m): array => ['second_down' => 0, 'second_rule' => 'nginx', 'more' => [['name' => 'nginx', 'state' => 'inactive']]],
            ['2 nginx', '2 restart_failed', '3 teamspeak', '3 restart_failed'], ['service_restart_failed' => 3]],
        'dva výpadky za sebou mají dohromady tři pokusy za den' => [range(0, 70), fn (int $m): array => $m >= 18 && $m < 20 ? ['down' => null, 'state' => 'active'] : ['down' => $m < 18 ? 0 : 20],
            [...array_slice($sr_failed, 0, 6), '47 restart_gave_up!'], ['service_restart_failed' => 6, 'service_restart_gave_up' => 1]],
        'další výpadek o den později začíná znovu' => [[...range(0, 50), 1000, ...range(2000, 2003)], fn (int $m): array => $m < 1000 ? [] : ($m < 2000 ? ['down' => null, 'state' => 'active'] : ['down' => 2000]),
            [...$sr_failed, '2002 teamspeak', '2002 restart_failed'], ['service_restart_failed' => 8, 'service_restart_gave_up' => 1]],
    ] as $sr_label => [$sr_minutes, $sr_found, $sr_expected, $sr_history]) {
        $sr_forget();
        check("samo od sebe: {$sr_label}", [$sr_play($sr_minutes, $sr_found), $sr_events()], [$sr_expected, $sr_history]);
    }
    $sr_forget();
    $pdo->prepare("INSERT INTO agent_actions (monitor_id, action_type, service_name, status, created_at, sent_at) VALUES (?, 'restart_service', 'teamspeak', 'executed', ?, ?)")
        ->execute([$sr_id, $sr_at(1), $sr_at(1)]);
    check('po restartu od správce dostane služba čtvrthodinu a do tří pokusů se nepočítá', $sr_play(range(0, 70), $sr_always),
        ['16 teamspeak', '16 restart_failed', '31 teamspeak', '31 restart_failed', '46 teamspeak', '46 restart_failed', '61 restart_gave_up!']);

    // What the administrators read. The agent's own words stay in the app.
    check_true('ve zprávě se počítají jen pokusy monitoringu', str_contains($sr_messages['restart_failed'][3], 'Pokus 3 ze 3'));
    $sr_forget();
    $sr_messages = [];
    $sr_play(range(0, 50), $sr_always);
    $sr_forget();
    $sr_play([2], fn (int $m): array => ['answer' => 'executed']);
    check('zprávy: předmět, text a priorita', array_map(fn (array $m): array => [$m[0], $m[1], $m[3]], $sr_messages), [
        'restart_failed' => [0, '🔴 Služba teamspeak na serveru Donald <test> neběží a restart se nepovedl', "🔴 Služba teamspeak na serveru Donald <test> neběží a restart se nepovedl\n"
            . 'Pokus 3 ze 3 za 24 hodin. Co na něj server odpověděl, najdete v nastavení monitoru na záložce Rozšíření a agent.'],
        'restart_gave_up' => [1, '🔴 Služba teamspeak na serveru Donald <test> neběží a monitoring ji už sám nerestartuje', "🔴 Služba teamspeak na serveru Donald <test> neběží a monitoring ji už sám nerestartuje\n"
            . 'Za posledních 24 hodin to zkusil 3×. Podívejte se do logu služby na serveru, proč neběží.'],
        'restart_done' => [0, '🟠 Služba teamspeak na serveru Donald <test> neběžela, monitoring ji restartoval', "🟠 Služba teamspeak na serveru Donald <test> neběžela, monitoring ji restartoval\n"
            . 'Restart proběhl bez chyby, pokus 1 ze 3 za 24 hodin. Proč služba neběžela, zjistíte v jejím logu na serveru.'],
    ]);
    check_true('jméno zařízení je v e-mailu text, ne HTML', str_contains($sr_messages['restart_done'][2], '&lt;test&gt;') && !str_contains($sr_messages['restart_done'][2], '<test>'));

    // The agent sends its answer once. When that one is lost, the restart
    // cut people off and neither the history nor a message said why.
    $pdo->exec("UPDATE monitors SET restart_service = 'teamspeak' WHERE id = {$sr_ts_id}");
    $sr_order = function (int $sent_ago, array $with = []) use ($pdo, $sr_id, $sr_zero): int {
        $with += ['action' => 'restart_service', 'automatic' => 1, 'status' => 'sent'];
        $pdo->prepare('INSERT INTO agent_actions (monitor_id, action_type, service_name, automatic, status, created_at, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$sr_id, $with['action'], 'teamspeak', $with['automatic'], $with['status'], ...array_fill(0, 2, date('Y-m-d H:i:s', $sr_zero - $sent_ago))]);
        return (int)$pdo->lastInsertId();
    };
    $sr_looks = function () use ($pdo, $sr_zero): array {
        $log = [];
        $count = bk_restart_unanswered($pdo, $sr_zero, function (string $status, callable $render, int $priority) use (&$log): void {
            $log[] = [$status, $priority, $render()[2]];
        });
        return [$count, $log];
    };
    foreach ([
        'agent má na odpověď pět minut' => [299, []],
        'pokyn od správce má odpověď v aplikaci' => [400, ['automatic' => 0]],
        'WAN má v historii už odeslání' => [400, ['action' => 'restart_wan']],
        'na tenhle agent odpověděl' => [400, ['status' => 'executed']],
        'co je starší než hodina, není novinka' => [3600, []],
    ] as $sr_label => [$sr_ago, $sr_with]) {
        $sr_forget();
        $sr_order($sr_ago, $sr_with);
        check("restart bez odpovědi: {$sr_label}", [$sr_looks(), $sr_events()], [[0, []], []]);
    }
    $sr_forget();
    $sr_unanswered = $sr_order(300);
    check('restart bez odpovědi: správcům se to řekne jednou a je to v historii obou monitorů', [$sr_looks(), $sr_looks(), $sr_told()[0], $sr_seen()], [
        [1, [['restart_silent', 0, "🟠 Služba teamspeak na serveru Donald <test> neběžela a jak dopadl její restart, se neví\n"
            . 'Agent na serveru si vyzvedl pokyn k restartu, ale do pěti minut na něj neodpověděl, pokus 1 ze 3 za 24 hodin. Podívejte se, jestli služba běží.']]],
        [0, []], [[$sr_id, 'service_restart'], [$sr_ts_id, 'service_restart']], []]);
    $sr_answer(['action_id' => $sr_unanswered], 'executed', 'přišlo pozdě');
    check('odpověď, která přece jen přijde, platí', $pdo->query("SELECT status, result_message FROM agent_actions WHERE id = {$sr_unanswered}")->fetch(PDO::FETCH_NUM),
        ['executed', 'přišlo pozdě']);

    // --- What the findings and the backup of the settings say ---
    $sr_forget();
    $sr_old = $pdo->prepare("INSERT INTO agent_actions (monitor_id, action_type, service_name, status, created_at) VALUES (?, 'restart_service', ?, 'executed', NOW() - INTERVAL ? DAY)");
    $sr_shown = [];
    foreach ([['před 31 dny', 31], ['před 29 dny', 29], ['druhý', 20], ['třetí', 10], ['čtvrtý', 1]] as [$sr_label, $sr_days]) {
        $sr_old->execute([$sr_id, $sr_label, $sr_days]);
        $sr_shown[] = array_column($sr_seen(), 0);
    }
    check('v aplikaci jsou poslední tři restarty za 30 dní', $sr_shown,
        [[], ['před 29 dny'], ['druhý', 'před 29 dny'], ['třetí', 'druhý', 'před 29 dny'], ['čtvrtý', 'třetí', 'druhý']]);
    $sr_found = fn (): array => array_map(fn (array $f): array => [$f['monitorId'], $f['source'], $f['severity'], $f['title'], $f['detail']], array_values(array_filter(
        (array)(api_get_auth($base, 'action=findings&lang=cs', $cookie_jar)[1]['findings'] ?? null), fn (array $f): bool => $f['kind'] === 'service_restart_broken')));
    $pdo->exec("UPDATE monitors SET status = 'up', last_checked = NOW(), last_status_change = NOW(), restart_service = NULL, maintenance = 0 WHERE id IN ({$sr_id}, {$sr_ts_id})");
    $pdo->exec("UPDATE monitors SET restart_service = 'teamspeak' WHERE id = {$sr_ts_id}");
    $sr_findings = [];
    foreach (['spadla' => $sr_two, 'nic nenabízí' => [], 'nabízí jinou' => ['nginx' => 'active'], 'nemá' => ['teamspeak' => 'missing'], 'zakázal' => ['teamspeak' => 'masked']] as $sr_label => $sr_states) {
        $sr_report($sr_states);
        $sr_findings[$sr_label] = $sr_found();
    }
    $sr_broken = fn (string $why): array => [[$sr_ts_id, 'check', 'warning', 'Automatický restart služby teamspeak teď nefunguje', $why]];
    check('automatický restart, který by nic neudělal, je nález u svého monitoru', $sr_findings, ['spadla' => [],
        'nic nenabízí' => $sr_broken('Agent na serveru ji nenabízí. Zkontrolujte RESTART_SERVICES v souboru agent.cfg.'),
        'nabízí jinou' => $sr_broken('Agent na serveru ji nenabízí. Zkontrolujte RESTART_SERVICES v souboru agent.cfg.'),
        'nemá' => $sr_broken('Server takovou službu nemá. Zkontrolujte její název v souboru agent.cfg.'),
        'zakázal' => $sr_broken('Služba je na serveru zakázaná (systemctl mask), takže ji nejde spustit.')]);
    $sr_silent(90000);
    check('o agentovi, který den mlčí, mluví jiné nálezy', $sr_found(), []);
    check('záloha nastavení ví, co se restartuje samo', array_column((array)(api_get_auth($base, 'action=export_config', $cookie_jar)[1]['monitors'] ?? []), 'restart_service', 'name')['TeamSpeak (test)'] ?? null, 'teamspeak');
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$sr_ts_id}");
    check('u monitoru v archivu se nic nespouští ani nemění', [$sr_do('now', $sr_ts_id, 'teamspeak')[0], $sr_do('rule', $sr_ts_id, '')[0], $sr_get($sr_ts_id)[0]], [409, 409, 200]);
    check('a nic se u něj nehledá', [$sr_report([]), bk_restart_reasons($pdo, time())], [null, []]);
} finally {
    foreach ([$sr_vps, $sr_ts, $sr_away] as $sr_monitor) {
        api_post($base, 'action=delete_monitor', ['id' => $sr_monitor['id']], $cookie_jar);
    }
    $pdo->exec("DELETE FROM notification_log WHERE status LIKE 'restart\\_%'");
}

// =======================================================================
// The WAN of a router that runs on its backup (service_restart.php too).
//
// The agents have known the action for long, so all of it is decided here:
// who may switch it on, what a report has to say, when an attempt goes out,
// and what is told about it.
// =======================================================================
$wr_save = fn (array $with): array => array_slice(api_post($base, 'action=save_monitor', $with + ['name' => 'Router <test>', 'type' => 'openwrt', 'target' => '',
    'category' => 'Test', 'remote_actions_enabled' => 1, 'allowed_actions' => ['restart_wan', 'renew_dhcp']], $cookie_jar), 0, 2);
[$code, $wr_made] = $wr_save(['new_asset_name' => 'Turris <test>', 'restart_wan' => true]);
$wr_id = (int)($wr_made['id'] ?? 0);
$wr_row = fn (): array => (array)$pdo->query("SELECT * FROM monitors WHERE id = {$wr_id}")->fetch(PDO::FETCH_ASSOC);
// The form sends the device each time. Left out, the monitor leaves it.
$wr_same = ['id' => $wr_id, 'asset_id' => $wr_row()['asset_id'] ?? null];
$wr_web = bk_monitor_create($pdo, ['name' => 'Web za routerem (test)', 'type' => 'web', 'target' => 'https://doma.example.org'], $wr_same['asset_id']);
try {
    // --- The switch ---
    check('router se rovnou založí s automatickým restartem WAN', [$code, $wr_row()['restart_wan']], [200, 1]);
    check('v seznamu monitorů je u každého, jestli ho má', array_intersect_key(array_column((array)(api_get_auth($base, 'action=monitors', $cookie_jar)[1]['monitors'] ?? []), 'restartWan', 'id'),
        [$wr_id => 1, $wr_web['id'] => 1]), [$wr_id => true, $wr_web['id'] => false]);
    check('a v záloze nastavení taky', array_column((array)(api_get_auth($base, 'action=export_config', $cookie_jar)[1]['monitors'] ?? []), 'restart_wan', 'name')['Router <test>'] ?? null, 1);
    $wr_switched = [];
    foreach ([
        'vynechaný přepínač nic nemění' => [[], 200, 1],
        'vypnout' => [['restart_wan' => false], 200, 0],
        'vynechaný nic nemění ani u vypnutého' => [[], 200, 0],
        'zapnout' => [['restart_wan' => 1], 200, 1],
        'zapnout to, co je zapnuté' => [['restart_wan' => true], 200, 1],
        'text místo ano a ne se odmítne' => [['restart_wan' => 'false'], 400, 1],
        'prázdná hodnota taky' => [['restart_wan' => null], 400, 1],
        'bez povolené akce restart_wan ho zapnout nejde' => [['restart_wan' => true, 'allowed_actions' => ['renew_dhcp']], 200, 0],
        'a při dalším uložení se nic nemění' => [['allowed_actions' => ['renew_dhcp']], 200, 0],
        'znovu zapnout' => [['restart_wan' => true], 200, 1],
        'kdo akci zakáže, vypne i jeho' => [['allowed_actions' => ['renew_dhcp']], 200, 0],
        'potřetí zapnout' => [['restart_wan' => true], 200, 1],
        'vypnuté vzdálené akce vypnou i jeho' => [['remote_actions_enabled' => 0], 200, 0],
        'a naposledy zapnout' => [['restart_wan' => true], 200, 1],
    ] as $wr_label => [$wr_with, $wr_code, $wr_stored]) {
        check("přepínač restartu WAN: {$wr_label}", [$wr_save($wr_with + $wr_same)[0], $wr_row()['restart_wan']], [$wr_code, $wr_stored]);
    }
    check('v auditu je každá změna a jen změny', $pdo->query("SELECT action FROM audit_log WHERE target_id = {$wr_id} AND action LIKE 'wan\\_restart\\_%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
        ['wan_restart_on', 'wan_restart_off', 'wan_restart_on', 'wan_restart_off', 'wan_restart_on', 'wan_restart_off', 'wan_restart_on', 'wan_restart_off', 'wan_restart_on']);

    // --- From a report to the message ---
    $wr_key = (string)$wr_row()['agent_key'];
    $wr_lost = ['wan_up' => false, 'wan_internet' => false, 'wan_proto' => 'dhcp', 'wan_link_dev' => 'eth2', 'wan_link_mbit' => 1000, 'mwan3_active_gw' => 'lte'];
    $wr_works = ['wan_up' => true, 'wan_internet' => true, 'mwan3_active_gw' => 'wan'] + $wr_lost;
    $wr_report = fn (array $wan): ?array => $sr_send($wan + ['agent_key' => $wr_key, 'uptime' => 86400] + $agent_payload)[1]['pending_action'] ?? null;
    $wr_since = fn (): ?int => json_decode((string)$wr_row()['last_details'], true)['wan_lost_at'] ?? null;
    /** The WAN is lost for so long. */
    $wr_ago = function (int $secs) use ($pdo, $wr_id): int {
        $at = time() - $secs;
        $pdo->prepare("UPDATE monitors SET last_details = JSON_SET(last_details, '$.wan_lost_at', ?) WHERE id = ?")->execute([$at, $wr_id]);
        return $at;
    };
    /** What of it went into the history and out as a message. */
    $wr_told = fn (): array => [
        $pdo->query("SELECT event_type FROM monitor_events WHERE monitor_id = {$wr_id} AND event_type LIKE 'wan\\_restart%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
        $pdo->query("SELECT kind, status FROM notification_log WHERE status LIKE 'wan\\_restart%' GROUP BY kind, status ORDER BY status")->fetchAll(PDO::FETCH_NUM)];
    $wr_back = fn (): string => (string)$pdo->query("SELECT description FROM monitor_events WHERE monitor_id = {$wr_id} AND event_type = 'wan_restored' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $wr_forget = function () use ($pdo, $wr_id): void {
        $pdo->exec("DELETE FROM agent_actions WHERE monitor_id = {$wr_id}");
        $pdo->exec("DELETE FROM monitor_events WHERE monitor_id = {$wr_id} AND event_type LIKE 'wan\\_restart%'");
        $pdo->exec("DELETE FROM notification_log WHERE status LIKE 'wan\\_restart%'");
    };
    check('dokud WAN funguje, neděje se nic', [$wr_report($wr_works), $wr_since()], [null, null]);
    check('jedno špatné hlášení ještě není výpadek', [$wr_report($wr_lost), $wr_since()], [null, null]);
    check('druhé je, ale pokyn hned nejde', $wr_report($wr_lost), null);
    check_true('ví se, od kdy WAN nefunguje', abs(time() - (int)$wr_since()) < 60);
    $wr_ago(280);
    check('necelých pět minut se čeká, jestli se nevrátí sama', $wr_report($wr_lost), null);
    $wr_from = $wr_ago(301);
    api_post($base, 'action=trigger_remote_action', ['monitorId' => $wr_id, 'action' => 'renew_dhcp'], $cookie_jar);
    check('pokyn od správce má přednost', $wr_report($wr_lost)['action'] ?? null, 'renew_dhcp');
    $wr_act = (array)$wr_report($wr_lost);
    check('po pěti minutách dostane router podepsaný pokyn, ať WAN restartuje', [$wr_act['action'] ?? null, $wr_act['service_name'] ?? null, $wr_act['signature'] ?? null], ['restart_wan', null,
        hash_hmac('sha256', "action=restart_wan|ts={$wr_act['timestamp']}|nonce={$wr_act['nonce']}", $wr_key)]);
    check('další hlášení už ne a začátek výpadku se neposouvá', [$wr_report($wr_lost), $wr_since()], [null, $wr_from]);
    $sr_answer($wr_act, 'executed', 'Restart WAN vyzadan (ifdown + ifup wan)', $wr_key);
    check('je to v historii, zpráva kvůli tomu nechodí: o výpadku i o jeho konci správci ví', $wr_told(), [['wan_restart'], []]);
    check('v historii monitoru není automatický restart podruhé jako pokyn správce', array_values(array_filter(array_column(bk_get_monitor_timeline($pdo, $wr_id, 1), 'event_type'),
        fn (string $type): bool => $type === 'remote_action' || str_starts_with($type, 'wan_restart'))), ['wan_restart', 'remote_action']);
    check('WAN je zpátky: u zprávy je, že ji monitoring krátce předtím restartoval', [$wr_report($wr_works), $wr_since(), $wr_back()],
        [null, null, 'Primární připojení (WAN) je opět funkční. Krátce předtím ho monitoring restartoval.']);
    $wr_report($wr_lost);
    $wr_report($wr_lost);
    $wr_ago(600);
    check('nový výpadek do čtvrt hodiny od restartu na další pokyn počká', $wr_report($wr_lost), null);
    $pdo->exec("UPDATE agent_actions SET created_at = created_at - INTERVAL 15 MINUTE, sent_at = sent_at - INTERVAL 15 MINUTE WHERE monitor_id = {$wr_id}");
    $wr_act = (array)$wr_report($wr_lost);
    $sr_answer($wr_act, 'failed', 'Odmitnuto: akce restart_wan neni v ALLOWED_ACTIONS', $wr_key);
    check('router, který pokyn odmítne: historie a zpráva správcům', [$wr_act['action'] ?? null, $wr_told()],
        ['restart_wan', [['wan_restart', 'wan_restart', 'wan_restart_failed'], [['admin_notice', 'wan_restart_failed']]]]);
    check('veřejný router: o restartu WAN se dozví jen přihlášený', $sr_outside($wr_id, 'wan_restart_failed'), [[true, true], [401, 401], true, []]);
    $wr_report($wr_works);
    check('WAN, která se vrátila sama, se za restartovanou nevydává', $wr_back(), 'Primární připojení (WAN) je opět funkční.');
    $wr_report($wr_lost);
    $wr_report($wr_lost);
    $pdo->exec("UPDATE monitors SET last_details = JSON_REMOVE(last_details, '$.wan_lost_at') WHERE id = {$wr_id}");
    check('výpadek z doby před aktualizací serveru se počítá od prvního hlášení po ní', [$wr_report($wr_lost), abs(time() - (int)$wr_since()) < 60], [null, true]);
    foreach ([
        'vypnutý přepínač' => [['restart_wan' => 0], $wr_lost, null],
        'akce restart_wan není povolená' => [['allowed_actions' => 'renew_dhcp'], $wr_lost, null],
        'vzdálené akce jsou vypnuté' => [['remote_actions_enabled' => 0], $wr_lost, null],
        'poskytovatel zahazuje ping a provoz jde dál po WAN' => [[], ['wan_up' => true, 'mwan3_active_gw' => 'wan'] + $wr_lost, null],
        'WAN je nahoře, ale mwan3 už jede po záloze' => [[], ['wan_up' => true] + $wr_lost, 'restart_wan'],
        'port bez linky' => [[], ['wan_link_mbit' => null] + $wr_lost, null],
        'router před chvílí naběhl' => [[], ['uptime' => 299] + $wr_lost, null],
        'neví se, jak dlouho běží' => [[], ['uptime' => null] + $wr_lost, null],
        'hlášení o WAN nic neříká' => [[], ['mwan3_active_gw' => 'lte'], null],
        'router bez mwan3, který přešel na zálohu' => [[], array_diff_key($wr_lost, ['mwan3_active_gw' => 1, 'wan_internet' => 1]), 'restart_wan'],
    ] as $wr_label => [$wr_set, $wr_wan, $wr_expected]) {
        $wr_forget();
        $wr_ago(600);
        $wr_columns = $wr_set + ['restart_wan' => 1, 'allowed_actions' => 'restart_wan,renew_dhcp', 'remote_actions_enabled' => 1];
        $pdo->prepare('UPDATE monitors SET ' . implode(' = ?, ', array_keys($wr_columns)) . ' = ? WHERE id = ?')->execute([...array_values($wr_columns), $wr_id]);
        check("restart WAN při hlášení: {$wr_label}", $wr_report($wr_wan)['action'] ?? null, $wr_expected);
    }
    check('v auditu je restart bez správce, pod jménem zařízení', $pdo->query("SELECT DISTINCT description, target_type, actor_user_id FROM audit_log
        WHERE action = 'wan_restart_automatic' AND target_id = {$wr_id}")->fetchAll(PDO::FETCH_NUM), [['Turris <test>', 'monitor', null]]);
    $wr_done = $pdo->prepare("INSERT INTO agent_actions (monitor_id, action_type, automatic, status, created_at, sent_at) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ([['monitoring ji restartoval', 'restart_wan', 1, 'executed', 899, true], ['už je to čtvrt hodiny', 'restart_wan', 1, 'executed', 900, false], ['restartoval ji správce', 'restart_wan', 0, 'executed', 60, false],
        ['router neodpověděl', 'restart_wan', 1, 'sent', 60, false], ['router odmítl', 'restart_wan', 1, 'failed', 60, false], ['šlo o jinou akci', 'renew_dhcp', 1, 'executed', 60, false]] as [$wr_label, $wr_type, $wr_auto, $wr_status, $wr_secs, $wr_expected]) {
        $wr_forget();
        $wr_done->execute([$wr_id, $wr_type, $wr_auto, $wr_status, $sr_at(0), $sr_at(0)]);
        check("WAN je zpátky a {$wr_label}", bk_wan_was_restarted($pdo, $wr_id, $sr_zero + $wr_secs), $wr_expected);
    }

    // --- Two reports of the router at the same moment ---
    $wr_forget();
    check('dvě hlášení routeru ve stejnou chvíli: jediný restart', [...bk_test_rivals($pdo, "SELECT id FROM monitors WHERE id = {$wr_id} FOR UPDATE",
        'require ' . var_export($root . '/bootstrap.php', true) . '; require ' . var_export($root . '/service_restart.php', true) . ';'
        . " \$router = \$pdo->query('SELECT * FROM monitors WHERE id = {$wr_id}')->fetch(PDO::FETCH_ASSOC);"
        . ' echo json_encode(bk_wan_restart_due($pdo, $router, ' . var_export($wr_lost, true) . ', 86400, time() - 600) !== null);', ['report', 'report2'], $bk_test_tls['trusted_ca']),
        (int)$pdo->query("SELECT COUNT(*) FROM agent_actions WHERE monitor_id = {$wr_id}")->fetchColumn(), $wr_told()[0]], [2, [false, true], 1, ['wan_restart']]);

    // --- The WAN, minute by minute ---
    // As with the service: real rows, the clock, the router and the messages
    // are the test's. The WAN is lost at minute 0.
    $wr_messages = [];
    $wr_play = function (array $minutes, callable $found) use ($pdo, $wr_id, $wr_web, $wr_row, $wr_lost, $sr_zero, $sr_at, &$wr_messages): array {
        $log = [];
        foreach ($minutes as $minute) {
            $is = $found($minute) + ['lost' => 0, 'report' => [], 'uptime' => 86400, 'answer' => 'executed', 'maintenance' => 0, 'on' => 1];
            $pdo->prepare('UPDATE monitors SET maintenance = ? WHERE id = ?')->execute([$is['maintenance'], $wr_web['id']]);
            $now = $sr_zero + $minute * 60;
            $notify = function (string $status, callable $render, int $priority) use ($minute, &$log, &$wr_messages): void {
                $log[] = "{$minute} {$status}" . ($priority > 0 ? '!' : '');
                $wr_messages[] = [$priority, ...$render()];
            };
            $action = bk_wan_restart_due($pdo, ['restart_wan' => $is['on']] + $wr_row(), $is['report'] + $wr_lost, $is['uptime'],
                $is['lost'] === null ? null : $sr_zero + $is['lost'] * 60, $now, $notify);
            if ($action !== null) {
                $log[] = "{$minute} {$action['action_type']}";
                if ($is['answer'] !== null) {
                    $pdo->prepare('UPDATE agent_actions SET status = ? WHERE id = ?')->execute([$is['answer'], $action['id']]);
                    bk_restart_answered($pdo, $action['id'], $now, $notify);
                }
            }
            $pdo->prepare("UPDATE monitor_events SET occurred_at = ? WHERE event_type LIKE 'wan\\_restart%' AND occurred_at > NOW() - INTERVAL 1 DAY")->execute([$sr_at($minute)]);
        }
        return $log;
    };
    $wr_events = fn (): array => array_count_values($wr_told()[0]);
    // Around the minutes when something may happen, where the first case has shown all of them.
    $wr_steps = [4, 5, 6, 19, 20, 34, 35, 49, 50, 51, 70];
    foreach ([
        'restart ji nespraví: tři pokusy po čtvrthodině, pak to monitoring jednou řekne a nechá být' => [[...range(0, 70), 1500, 3000], $sr_always,
            ['5 restart_wan', '20 restart_wan', '35 restart_wan', '50 wan_restart_gave_up!'], ['wan_restart' => 3, 'wan_restart_gave_up' => 1]],
        'router pokyny odmítá: dozví se to správci pokaždé' => [$wr_steps, fn (int $m): array => ['answer' => 'failed'],
            ['5 restart_wan', '5 wan_restart_failed', '20 restart_wan', '20 wan_restart_failed', '35 restart_wan', '35 wan_restart_failed', '50 wan_restart_gave_up!'],
            ['wan_restart' => 3, 'wan_restart_failed' => 3, 'wan_restart_gave_up' => 1]],
        'router neodpovídá' => [$wr_steps, fn (int $m): array => ['answer' => null],
            ['5 restart_wan', '20 restart_wan', '35 restart_wan', '50 wan_restart_gave_up!'], ['wan_restart' => 3, 'wan_restart_gave_up' => 1]],
        'po restartu se vrátí' => [[5, 6, ...$wr_steps], fn (int $m): array => $m < 7 ? [] : ['lost' => null], ['5 restart_wan'], ['wan_restart' => 1]],
        'vrátí se sama do pěti minut' => [[3, 4, ...$wr_steps], fn (int $m): array => $m < 5 ? [] : ['lost' => null], [], []],
        'neprojde jen ping' => [$wr_steps, fn (int $m): array => ['report' => ['wan_up' => true, 'mwan3_active_gw' => 'wan']], [], []],
        'port je bez linky a po obnovení linky WAN pořád nefunguje' => [range(0, 14), fn (int $m): array => $m < 9 ? ['report' => ['wan_link_mbit' => null]] : [], ['9 restart_wan'], ['wan_restart' => 1]],
        'router právě naběhl' => [range(0, 12), fn (int $m): array => ['uptime' => max(0, $m - 3) * 60], ['8 restart_wan'], ['wan_restart' => 1]],
        'údržba jiného monitoru zařízení' => [range(0, 14), fn (int $m): array => ['maintenance' => $m < 10 ? 1 : 0], ['10 restart_wan'], ['wan_restart' => 1]],
        'nikdo to nezapnul' => [$wr_steps, fn (int $m): array => ['on' => 0], [], []],
        'dva výpadky za sebou mají dohromady tři pokusy za den' => [range(0, 80), fn (int $m): array => ['lost' => $m < 18 ? 0 : ($m < 20 ? null : 20)],
            ['5 restart_wan', '25 restart_wan', '40 restart_wan', '55 wan_restart_gave_up!'], ['wan_restart' => 3, 'wan_restart_gave_up' => 1]],
        'výpadek o den později začíná znovu' => [[...$wr_steps, ...range(2000, 2006)], fn (int $m): array => ['lost' => $m < 2000 ? 0 : 2000],
            ['5 restart_wan', '20 restart_wan', '35 restart_wan', '50 wan_restart_gave_up!', '2005 restart_wan'], ['wan_restart' => 4, 'wan_restart_gave_up' => 1]],
    ] as $wr_label => [$wr_minutes, $wr_found, $wr_expected, $wr_history]) {
        $wr_forget();
        check("WAN sama od sebe: {$wr_label}", [$wr_play($wr_minutes, $wr_found), $wr_events()], [$wr_expected, $wr_history]);
    }
    $wr_forget();
    $wr_done->execute([$wr_id, 'restart_wan', 0, 'executed', $sr_at(1), $sr_at(1)]);
    check('po restartu od správce dostane WAN čtvrthodinu a do tří pokusů se nepočítá', $wr_play([5, 15, 16, 30, 31, 45, 46, 60, 61, 62], $sr_always),
        ['16 restart_wan', '31 restart_wan', '46 restart_wan', '61 wan_restart_gave_up!']);

    // What the administrators read, by how the router took the requests.
    $wr_read = [];
    foreach (['executed', 'failed', null] as $wr_answer) {
        $wr_forget();
        $wr_messages = [];
        $wr_play($wr_steps, fn (int $m): array => ['answer' => $wr_answer]);
        $wr_read[] = array_map(fn (array $m): array => [$m[0], $m[1], $m[3]], array_slice($wr_messages, -2));
    }
    $wr_over = '🔴 Primární připojení routeru Turris <test> nefunguje a monitoring ho už nerestartuje';
    $wr_modem = "{$wr_over}\nZa posledních 24 hodin to zkusil 3×. Podívejte se na modem nebo převodník, kterým je router připojený, a ozvěte se poskytovateli.";
    check('zprávy o WAN: předmět, text a priorita', $wr_read, [
        [[1, $wr_over, $wr_modem]],
        [[0, '🔴 Router Turris <test> WAN nerestartoval', "🔴 Router Turris <test> WAN nerestartoval\nMonitoring ho o to požádal, protože primární připojení nefunguje, ale router pokyn odmítl nebo neuspěl. "
            . 'Pokus 3 ze 3 za 24 hodin. Zkontrolujte na routeru ALLOWED_ACTIONS v nastavení agenta a jeho log.'], [1, $wr_over, $wr_modem]],
        [[1, $wr_over, "{$wr_over}\nZa posledních 24 hodin to zkusil 3× a router ani jednou neodpověděl. S vypnutým REMOTE_ACTIONS_ENABLED v nastavení agenta pokyny nevykoná. "
            . 'Pokud ho má zapnuté, podívejte se na modem nebo převodník a ozvěte se poskytovateli.']],
    ]);
    check_true('jméno routeru je v e-mailu text, ne HTML', str_contains($wr_messages[0][2], '&lt;test&gt;') && !str_contains($wr_messages[0][2], '<test>'));
    check('v historii je u pokynu, kolikátý byl', $pdo->query("SELECT description FROM monitor_events WHERE monitor_id = {$wr_id} AND event_type = 'wan_restart' ORDER BY id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN), [
        'Primární připojení (WAN) nefunguje a router jede po záloze. Monitoring mu řekl, ať WAN restartuje, pokus 1 ze 3 za 24 hodin.',
        'Primární připojení (WAN) nefunguje a router jede po záloze. Monitoring mu řekl, ať WAN restartuje, pokus 2 ze 3 za 24 hodin.']);

    // --- The weekly report counts what the monitoring did by itself ---
    // A router that is also a server at a hosting: one device with all of it.
    $wr_forget();
    $wr_acted = $pdo->prepare('INSERT INTO agent_actions (monitor_id, action_type, service_name, automatic, status, created_at) VALUES (?, ?, ?, ?, ?, ?)');
    $wr_switched_on = $pdo->prepare('INSERT INTO hosting_starts (asset_id, automatic, result, requested_at) VALUES (?, ?, ?, ?)');
    // The minutes are from the first of the period. What an administrator asked for is not a repair.
    foreach ([['restart_wan', null, 1, 'executed', 0], ['restart_wan', null, 1, 'sent', 5], ['restart_wan', null, 1, 'executed', -1], ['restart_wan', null, 0, 'executed', 5],
        ['restart_service', 'teamspeak', 1, 'failed', 5], ['restart_service', 'nginx', 1, 'executed', 5]] as [$wr_type, $wr_service, $wr_auto, $wr_status, $wr_minute]) {
        $wr_acted->execute([$wr_id, $wr_type, $wr_service, $wr_auto, $wr_status, $sr_at($wr_minute)]);
    }
    foreach ([[1, 'accepted', 0], [1, 'refused', 5], [1, null, 6], [1, 'accepted', -1], [0, 'accepted', 5]] as [$wr_auto, $wr_result, $wr_minute]) {
        $wr_switched_on->execute([$wr_same['asset_id'], $wr_auto, $wr_result, $sr_at($wr_minute)]);
    }
    $wr_repairs = fn (): array => array_map(array_values(...), bk_digest_repairs($pdo, $sr_zero, time() + 1));
    $wr_agent_did = [['Turris <test>', 'restart_service', 'nginx', 1, 1], ['Turris <test>', 'restart_service', 'teamspeak', 1, 0], ['Turris <test>', 'restart_wan', null, 2, 1]];
    $wr_panel_did = [['Turris <test>', 'start_server', null, 3, 1]];
    check('přehled počítá, co monitoring zkusil sám a co z toho má potvrzené', $wr_repairs(), [...$wr_agent_did, ...$wr_panel_did]);
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$wr_id}");
    check('monitor v archivu v něm není, zapínání serveru patří celému zařízení', $wr_repairs(), $wr_panel_did);
    $pdo->exec("UPDATE monitors SET archived_at = NOW() WHERE id = {$wr_web['id']}");
    check('zařízení, které je celé v archivu, taky ne', $wr_repairs(), []);
    $pdo->exec("UPDATE monitors SET archived_at = NULL WHERE id IN ({$wr_id}, {$wr_web['id']})");
    $wr_digest = bk_test_digest($pdo, 'weekly');
    check('týden, ve kterém se nic neopravovalo, tu část nemá', [$wr_digest['repairs'], str_contains(bk_with_email_lang('cs', fn () => render_digest_html($wr_digest)), 'Automatické opravy')], [[], false]);
    // From the first second of the days in its header, and not from the one before.
    $wr_first = strtotime('-6 day', strtotime('today'));
    foreach ([['restart_wan', null, 'executed', $wr_first], ['restart_wan', null, 'executed', $wr_first - 1], ['restart_service', 'teamspeak', 'failed', time()]] as [$wr_type, $wr_service, $wr_status, $wr_when]) {
        $wr_acted->execute([$wr_id, $wr_type, $wr_service, 1, $wr_status, date('Y-m-d H:i:s', $wr_when)]);
    }
    $wr_switched_on->execute([$wr_same['asset_id'], 1, null, date('Y-m-d H:i:s')]);
    $wr_digest = bk_test_digest($pdo, 'weekly');
    /** The section as text, one line a row. */
    $wr_section = function (string $lang, string $title) use ($wr_digest): array {
        $html = explode($title, bk_with_email_lang($lang, fn () => render_digest_html($wr_digest)))[1] ?? '';
        preg_match_all('~<tr>(.*?)</tr>~s', explode('</table>', $html)[0], $rows);
        return array_map(fn (string $row): string => trim((string)preg_replace('/<[^>]+>/', '|', str_replace('><', '', $row)), '|'), $rows[1]);
    };
    check('týden s opravami je má v tabulce, česky', $wr_section('cs', 'Automatické opravy'), ['Oprava|Pokusy|Potvrzeno',
        'Turris &lt;test&gt;|Restart služby teamspeak|1|0', 'Turris &lt;test&gt;|Restart WAN|1|1', 'Turris &lt;test&gt;|Zapnutí serveru|1|0']);
    check('a anglicky', $wr_section('en', 'Automatic repairs'), ['Repair|Attempts|Confirmed',
        'Turris &lt;test&gt;|Restart of service teamspeak|1|0', 'Turris &lt;test&gt;|WAN restart|1|1', 'Turris &lt;test&gt;|Server start|1|0']);
} finally {
    foreach ([$wr_web['id'], $wr_id] as $wr_monitor) {
        api_post($base, 'action=delete_monitor', ['id' => $wr_monitor], $cookie_jar);
    }
    $pdo->exec("DELETE FROM notification_log WHERE status LIKE 'wan\\_restart%'");
}
