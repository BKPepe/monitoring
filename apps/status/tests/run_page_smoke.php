<?php
/**
 * Smoke test of the public PHP pages against a running installation.
 *
 * Running:
 *   php apps/status/tests/run_page_smoke.php
 *   BK_SMOKE_BASE=http://localhost:8080/status php .../run_page_smoke.php
 *   BK_SMOKE_BASE=http://127.0.0.1:8123 BK_SMOKE_LOCAL=1 php .../run_page_smoke.php
 *
 * The deploy runs it against production after its upload. The API suite
 * (run_api_tests.php) runs it with BK_SMOKE_LOCAL=1 against its php -S
 * instance of the tree under test, which is how the Quality Gate requests
 * every page before anything is deployed (R352). php -S knows nothing of the
 * hosting's server rules - it would serve schema.sql and run
 * tests/run_tests.php - and the agents reach /status/ only through the
 * deploy, so a local run leaves out what only production can answer: the
 * server rules, the agents and the deep error page.
 *
 * Why it exists: widget.php and badge.php returned HTTP 500 for months for
 * every existing monitor, because they called a function that did not exist.
 * Nobody noticed - those pages were never opened and `php -l` cannot catch a
 * runtime error. This test simply requests every page and expects it
 * nespadne.
 *
 * Both the status code AND the response body are checked: PHP on shared
 * hosting can return a 200 with a printed fatal error in the body, which is
 * just as broken for the user as a 500.
 */

$base = rtrim(getenv('BK_SMOKE_BASE') ?: 'https://bloodkings.eu/status', '/');
// /app next to the status directory, as bk_app_url() builds it: the target of
// the legacy pages' old addresses (D1).
$app = (function (string $base): string {
    $p = parse_url($base);
    $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    return $origin . rtrim(dirname(rtrim($p['path'] ?? '', '/') ?: '/'), '/') . '/app';
})($base);

/** A real monitor id for pages that require one. */
$monitor_id = getenv('BK_SMOKE_MONITOR_ID') ?: null;
if ($monitor_id === null) {
    // The first monitor from the public API is taken - the test thus does not
    // depend on which ids happen to be in the database.
    $json = @file_get_contents($base . '/api.php?action=monitors&scope=public');
    $decoded = $json ? json_decode($json, true) : null;
    $monitor_id = $decoded['monitors'][0]['id'] ?? 1;
}

/**
 * page => [description, expected status codes, optional redirect target]
 *
 * 404 for a nonexistent monitor is the right answer - the test guards
 * crashes, not authorisation. With
 * a redirect target, a 3xx answer must point exactly there: accepting a
 * redirect by its status alone would also accept one to anywhere.
 */
$pages = [
    // Old addresses since D1: the public status page is /app/public.
    '/' => ['veřejná stavová stránka (stará adresa)', [301], $app . '/public'],
    '/index.php' => ['stavová stránka přímo (stará adresa)', [301], $app . '/public'],
    '/index.php?page=neexistuje' => ['stará adresa neexistující stránky stavu', [404]],
    // An old address since D1: the monitor's page in /app, for everyone.
    "/monitor.php?id={$monitor_id}" => ['detail monitoru (stará adresa)', [301], $app . "/infrastructure/{$monitor_id}"],
    '/monitor.php?id=0' => ['stará adresa monitoru bez id', [404]],
    // badge.php je od konsolidace 302 alias na api.php?action=badge -
    // both the redirect AND the target action are checked (right below).
    "/badge.php?id={$monitor_id}" => ['odznak (alias, stav)', [302]],
    "/badge.php?id={$monitor_id}&type=uptime" => ['odznak (alias, dostupnost)', [302]],
    '/badge.php?id=999999' => ['odznak s neexistujícím id (alias)', [302]],
    // widget.php too (D4), to the availability badge of its monitor.
    "/widget.php?id={$monitor_id}" => ['widget (alias, dostupnost)', [302],
        $base . "/api.php?action=badge&monitor_id={$monitor_id}&type=uptime"],
    '/widget.php?id=999999' => ['widget s neexistujícím id (alias)', [302], $base . '/api.php?action=badge&monitor_id=999999&type=uptime'],
    '/api.php?action=badge' => ['odznak (API, flotila)', [200]],
    "/api.php?action=badge&monitor_id={$monitor_id}&type=uptime" => ['odznak (API, dostupnost)', [200]],
    '/api.php?action=badge&monitor_id=999999' => ['odznak API s neexistujícím id', [404]],
    '/error.php?code=404' => ['chybová stránka', [200, 404]],
    '/health.php' => ['health endpoint', [200, 403]],
    '/api.php?action=public_status' => ['veřejné API', [200]],
    '/api.php?action=ui_config' => ['konfigurace UI', [200]],
    // The external watchdog stands on this - if it breaks, nobody learns about
    // a collection outage, because this very endpoint is meant to report it.
    '/api.php?action=collection_health' => ['stav sběru dat', [200]],
    // The feed must return valid XML even with an empty incident database - an
    // empty feed is a legitimate state, a server error is not.
    '/rss.php' => ['RSS kanál', [200]],
    '/rss.php?page=neexistuje' => ['RSS neexistující stránky', [404]],
    // An unknown token should return 404, not 500. Exactly here hid the bug
    // that took down widget.php and badge.php for every real monitor.
    '/heartbeat.php?token=' . str_repeat('f', 48) => ['příjem heartbeatu', [404]],
    '/heartbeat.php' => ['heartbeat bez tokenu', [404]],
    '/metrics.php' => ['Prometheus exportér', [200, 401, 403]],
    '/admin.php' => ['administrace (stará adresa)', [301], $app . '/'],
];

/**
 * What the hosting's server rules (.htaccess) answer, not PHP: production only.
 */
$server_pages = [
    // Code and deploy files that were served to anyone until 09/2026: the test
    // suites ran on an anonymous GET, and schema.sql plus the deploy sync state
    // mapped the database and every file. They must stay closed; a change that
    // reopens them fails the deploy here instead of going unnoticed.
    '/tests/' => ['testy nejsou veřejné', [404]],
    '/tests/run_tests.php' => ['testovací sada se nespustí', [404]],
    '/tests/fixtures/omnia_router.php' => ['fixtury nejsou veřejné', [404]],
    '/lib/' => ['knihovny nejsou veřejné', [404]],
    '/schema.sql' => ['schéma databáze není veřejné', [403]],
    '/README.md' => ['interní dokumentace není veřejná', [403]],
    '/.ftp-deploy-sync-state.json' => ['seznam nasazených souborů není veřejný', [403]],
    '/uploads/' => ['adresář nahraných souborů se nevypisuje', [404]],
    // Without the slash production (LiteSpeed) answers either 404 or a 301 of
    // its own to '/uploads/', the 404 above: the first request after a quiet
    // spell gets the 404, the ones after it the 301 (seen 09/2026). The 301
    // comes before the rewrite in .htaccess runs and has only been seen here,
    // at the one directory with an .htaccess of its own; Apache answers 404.
    // It is left as it is: it lands on the same 404, and whether LiteSpeed
    // would honour "DirectorySlash Off" in uploads/.htaccess cannot be learnt
    // without deploying it. A listing, an error or a redirect anywhere else
    // than '/uploads/' fails the deploy.
    '/uploads' => ['adresář nahraných souborů bez lomítka se nevypisuje', [301, 404], $base . '/uploads/'],
    // assets/ listed its files until W1-F3; the files themselves stay served.
    '/assets/' => ['adresář stylů a log se nevypisuje', [404]],
    // PHP's per-directory settings (the session cookie flags) are read from
    // disk by the server and are nobody's business over HTTP.
    '/.user.ini' => ['nastavení PHP není veřejné', [403, 404]],
];

$local = getenv('BK_SMOKE_LOCAL') === '1';
/** Checks a local run leaves to production (see the top of this file). */
$left_out = 0;
if ($local) {
    $left_out += count($server_pages);
} else {
    $pages += $server_pages;
}

/** Strings that mean a broken page even with a 200 status. */
$fatal_markers = [
    'Fatal error',
    'Parse error',
    'Uncaught Error',
    'Uncaught TypeError',
    'Call to undefined',
    'Warning: require',
    'Warning: include',
];

$failed = 0;
$results = [];

/**
 * Statuses worth retrying the request for.
 *
 * The test runs right after the FTP deploy, while files on the server are still
 * being replaced one by one. A request hitting a half-written state gets a 520
 * from Cloudflare (the origin returned nothing usable) - and fails the deploy
 * although the page is fine. Exactly that happened with /heartbeat.php: a 520
 * in CI, five correct 404s in a row a minute later.
 *
 * Only gateway errors are retried. An application 500 is not - that is the
 * error this test exists to report, not to wait out.
 */
const BK_SMOKE_RETRY_CODES = [0, 502, 503, 504, 520, 521, 522, 523, 524];
const BK_SMOKE_MAX_ATTEMPTS = 3;

/**
 * One request with the retry rule above.
 *
 * @return array{0: int, 1: string|false, 2: int, 3: string} status, body,
 *         attempts, redirect target ('' when the answer is not a redirect)
 */
function bk_smoke_request(string $url, array $expected): array {
    $attempts = 0;
    do {
        $attempts++;
        if ($attempts > 1) {
            sleep(3);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_USERAGENT => 'BloodKings-PageSmoke',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        // Resolved to an absolute URL by curl, even from a relative Location.
        $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);

        // The expected status ends it; otherwise retry only for gateway errors.
        $transient = !in_array($code, $expected, true) && in_array($code, BK_SMOKE_RETRY_CODES, true);
    } while ($transient && $attempts < BK_SMOKE_MAX_ATTEMPTS);

    return [$code, $body, $attempts, $location];
}

foreach ($pages as $path => $case) {
    [$label, $expected] = $case;
    $redirect_to = $case[2] ?? null;
    [$code, $body, $attempts, $location] = bk_smoke_request($base . $path, $expected);

    $problem = null;
    if ($body === false) {
        $problem = 'požadavek selhal';
    } elseif (!in_array($code, $expected, true)) {
        $problem = 'neočekávaný stav (čekáno ' . implode('/', $expected) . ')';
    } elseif ($redirect_to !== null && $code >= 300 && $code < 400 && $location !== $redirect_to) {
        $problem = 'přesměrování vede na ' . ($location === '' ? '(nikam)' : $location) . ', čekáno ' . $redirect_to;
    } else {
        foreach ($fatal_markers as $marker) {
            if (stripos($body, $marker) !== false) {
                $problem = 'v těle odpovědi je "' . $marker . '"';
                break;
            }
        }
    }

    if ($problem !== null) {
        $failed++;
    }
    // The attempt count is printed: retries must not vanish from sight, or an
    // occasional failure becomes a norm nobody notices.
    $results[] = [$path, $label, $code, $problem, $attempts];
}

/**
 * The agent scripts served from /status/.
 *
 * Routers and servers download these when they self-update, and the install
 * instructions send people straight to the URL. On 2026-09-02 agent.sh was
 * missing from production while the other three were served fine: the deploy
 * had uploaded it hours earlier ("File replace: agent.sh" in its log) and it
 * was gone afterwards, so every bash agent was quietly stuck on its old
 * version. Every page answered, the deploy reported success, and nothing
 * ever asked for the agents.
 *
 * The body is checked, not just the status - a missing file answers with the
 * styled error page, and a quarantined or half-written one would answer 200
 * with nothing usable in it. The served version is only printed, not compared
 * with the repository. A local run has no agents to ask: they come from the
 * agents submodule, and only the deploy puts them in /status/.
 */
$agent_files = [
    'agent.sh' => 'agent pro Linux (bash)',
    'agent.py' => 'agent pro Linux (Python)',
    'agent.ps1' => 'agent pro Windows (PowerShell)',
    'agent_openwrt.sh' => 'agent pro OpenWrt',
];
if ($local) {
    $left_out += count($agent_files);
    $agent_files = [];
}

foreach ($agent_files as $file => $label) {
    [$code, $body, $attempts] = bk_smoke_request($base . '/' . $file, [200]);

    $problem = null;
    $version = null;
    if ($body === false) {
        $problem = 'požadavek selhal';
    } elseif ($code !== 200) {
        // Every deploy uploads all four agents, so a 404 here has so far
        // always been the host's malware scanner removing one afterwards.
        $problem = 'agent se neposkytuje (čekáno 200) - self-update i návod na instalaci vedou na tuhle adresu;'
            . ' po nasazení ho nejspíš smazal malware skener hostingu (karanténa cPGuard, viz apps/status/README.md)';
    } elseif (!preg_match('/^\$?AGENT_VERSION\s*=\s*["\']([0-9][0-9A-Za-z.\-]*)["\']/m', $body, $vm)) {
        // A styled 404 page, a quarantined stub or a truncated upload - all of
        // them arrive as "something", none of them is the agent.
        $problem = 'odpověď není skript agenta (chybí AGENT_VERSION)';
    } else {
        $version = $vm[1];
    }

    if ($problem !== null) {
        $failed++;
    }
    $results[] = ['/' . $file, $label . ($version !== null ? " v{$version}" : ''), $code, $problem, $attempts];
}

/**
 * The branded error page (W1-F3).
 *
 * It answers for any path, so its links have to be absolute: the relative
 * "index.php" it used to print led from /status/foo/bar.php to
 * /status/foo/index.php, which is another 404. It must not point at the admin
 * login, must stay out of search results, and has to exist for 410 and 503 as
 * well - db.php shows it with 503 whenever the database is down. The deep path
 * reaches it through the server's ErrorDocument: production only.
 */
$error_pages = [
    '/neexistuje/stranka.php' => ['chybová stránka (hluboká cesta)', 404, true],
    '/error.php?code=410' => ['chybová stránka 410', 410, false],
    '/error.php?code=503' => ['chybová stránka 503', 503, false],
    '/error.php?code=404&lang=en' => ['chybová stránka anglicky', 404, false],
];
foreach ($error_pages as $path => [$label, $status, $server_rule]) {
    if ($local && $server_rule) {
        $left_out++;
        continue;
    }
    [$code, $body, $attempts] = bk_smoke_request($base . $path, [$status]);

    $problem = null;
    if ($body === false) {
        $problem = 'požadavek selhal';
    } elseif ($code !== $status) {
        $problem = "neočekávaný stav (čekáno {$status})";
    } elseif (strpos($body, 'href="/status/"') === false || strpos($body, 'href="/app/public"') === false) {
        $problem = 'tlačítka nevedou na /status/ a /app/public';
    } elseif (preg_match('/href="(index|admin)\.php"/', $body)) {
        $problem = 'stránka má relativní odkaz nebo odkaz na administraci';
    } elseif (stripos($body, '<meta name="robots" content="noindex">') === false) {
        $problem = 'chybí meta robots noindex';
    } elseif (str_contains($path, 'lang=en') && stripos($body, '<html lang="en">') === false) {
        $problem = 'anglická verze nepřišla anglicky';
    }
    if ($problem !== null) {
        $failed++;
    }
    $results[] = [$path, $label, $code, $problem, $attempts];
}

/**
 * The session cookie: its flags, and nobody gets one for nothing.
 *
 * The admin login rides on this cookie. Until 09/2026 it went out without
 * HttpOnly (any injected script could read it) and without SameSite (other
 * sites' requests carried it), because the deployed config.php started the
 * session without its own flags. db.php and .user.ini now set them before
 * anything can start a session; this reads the real header a visitor gets.
 *
 * It is read where a session starts. The OAuth start is a plain GET that opens
 * one before it looks at the provider, and no cookie there is a failure too:
 * no sign-in lasts without one. A visitor who only looks gets none
 * (bk_session_settle), and that is asked here because the deployed config.php,
 * which starts the session, is not the one in the repository.
 */
$cookie_pages = [
    '/api.php?action=oauth_start' => ['cookie přihlášení', true],
    '/api.php?action=session' => ['návštěvník bez cookie (aplikace)', false],
    '/api.php?action=public_status' => ['návštěvník bez cookie (stav)', false],
    '/rss.php' => ['návštěvník bez cookie (RSS)', false],
];
foreach ($cookie_pages as $path => [$label, $starts_session]) {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'BloodKings-PageSmoke',
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $header_size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $head = is_string($raw) ? substr($raw, 0, $header_size) : '';
    preg_match_all('/^set-cookie:\s*(.+)$/mi', $head, $cm);
    // Cloudflare's own cookies (__cf_bm, cf_clearance) are its business and
    // carry SameSite=None by design; only the application's cookies are ours.
    $cookies = array_values(array_filter(
        array_map('trim', $cm[1] ?? []),
        fn (string $c): bool => !preg_match('/^(__cf|_cf|cf_)/i', $c)
    ));

    $problem = null;
    if ($raw === false) {
        $problem = 'požadavek selhal';
    } elseif (!$starts_session) {
        if ($cookies !== []) {
            $problem = 'návštěvník dostal cookie '
                . implode(', ', array_map(fn (string $c): string => (string)strtok($c, '='), $cookies));
        }
    } elseif ($cookies === []) {
        $problem = 'nepřišla žádná cookie relace - přihlášení bez ní nefunguje';
    } else {
        foreach ($cookies as $cookie) {
            $cookie_name = strtok($cookie, '=');
            $missing = [];
            if (!preg_match('/;\s*httponly\b/i', $cookie)) {
                $missing[] = 'HttpOnly';
            }
            if (!preg_match('/;\s*samesite=(lax|strict)\b/i', $cookie)) {
                $missing[] = 'SameSite=Lax';
            }
            if (str_starts_with($base, 'https://') && !preg_match('/;\s*secure\b/i', $cookie)) {
                $missing[] = 'Secure';
            }
            if ($missing !== []) {
                $problem = sprintf('cookie %s nemá %s', $cookie_name, implode(', ', $missing));
                break;
            }
        }
    }
    if ($problem !== null) {
        $failed++;
    }
    $results[] = [$path, $label, $code, $problem, 1];
}

/** printf counts bytes, so Czech diacritics would misalign the columns. */
$pad = function (string $text, int $width): string {
    $len = mb_strlen($text, 'UTF-8');
    if ($len > $width) {
        return mb_substr($text, 0, $width - 3, 'UTF-8') . '...';
    }
    return $text . str_repeat(' ', $width - $len);
};

echo $pad('adresa', 42) . ' ' . $pad('co to je', 34) . '   stav   výsledek' . "\n";
foreach ($results as [$path, $label, $code, $problem, $attempts]) {
    $note = $problem === null ? 'ok' : 'CHYBA: ' . $problem;
    if ($attempts > 1) {
        $note .= " (až na {$attempts}. pokus)";
    }
    printf(
        "%s %s %6d   %s\n",
        $pad($path, 42),
        $pad($label, 34),
        $code,
        $note
    );
}

if ($failed > 0) {
    // 1 adresa / 2-4 adresy / 5+ adres - číslo v hlášce o chybě má být česky.
    $noun = $failed === 1 ? '1 adresa je rozbitá' : ($failed < 5 ? "{$failed} adresy jsou rozbité" : "{$failed} adres je rozbitých");
    fwrite(STDERR, "\n{$noun}.\n");
    exit(1);
}
if ($local) {
    echo "\nVšechny stránky tohoto stromu odpovídají bez pádu. {$left_out} kontrol odpovídá až produkce"
        . " (pravidla serveru, agenti, hluboká chybová stránka); ty běží po deployi.\n";
    exit(0);
}
echo "\nVšechny stránky odpovídají bez pádu a agenti se poskytují.\n";
exit(0);
