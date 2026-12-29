<?php
/**
 * Tests of the pure functions from functions.php (no DB, no network).
 *
 * Running:  php apps/status/tests/run_tests.php
 * In CI: .github/workflows/deploy-status.yml runs them before the deploy.
 *
 * Why this way: the app runs on shared hosting without Composer, so PHPUnit
 * is unavailable. This runner needs nothing but PHP and catches exactly the
 * class of regressions this project kept producing -
 * invented values and wrong input evaluation.
 */

require_once __DIR__ . '/assert_helpers.php';
// The whole library, as the app loads it: a renamed or removed function is an
// error at its call below, not a block of checks that quietly stops running.
require_once __DIR__ . '/../functions.php';
require_once __DIR__ . '/../lang.php';

// --- The loader itself: a name it cannot find stops the run -----------------
// It used to skip such a name without a sound, so a renamed function took its
// tests with it and the suite stayed green. It still takes the few functions
// of files that cannot be loaded without effects, such as db.php.
$loader_error = null;
try {
    bk_test_load_functions(__DIR__ . '/../db.php', ['bk_test_jmeno_ktere_neexistuje']);
} catch (RuntimeException $e) {
    $loader_error = $e->getMessage();
}
check_true('neznámé jméno v načítání funkcí shodí běh', $loader_error !== null
    && str_contains($loader_error, 'bk_test_jmeno_ktere_neexistuje()'));

// The library reads its settings through db.php. Nothing is stored here, so
// each one answers its default until a test puts it into $system_settings.
bk_test_load_functions(__DIR__ . '/../db.php', ['get_setting', 'bk_settings_defaults', 'bk_monitor_details', 'bk_password_mark', 'bk_session_role', 'bk_config_output_excerpt', 'bk_request_is_https']);

// --- functions.php is a library, bootstrap.php starts the app ----------------
// functions.php set a session ini value, required db.php (config.php, the
// session, the connection) and corrected the session's role at its end, so the
// suites could only copy its functions out with eval. Loading it now defines
// functions and constants and nothing else; the role check runs in
// bootstrap.php, which every entry point that uses the library loads.
$lib_tokens = array_values(array_filter(token_get_all((string)file_get_contents(__DIR__ . '/../functions.php')),
    fn ($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)));
$lib_top = [];
for ($i = 0, $depth = 0, $n = count($lib_tokens); $i < $n; $i++) {
    $tok = $lib_tokens[$i];
    $text = is_array($tok) ? $tok[1] : $tok;
    if ($text === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
        $depth++;
    } elseif ($text === '}') {
        $depth--;
    } elseif ($depth === 0 && is_array($tok) && $tok[0] === T_FUNCTION) {
        continue;
    } elseif ($depth === 0 && ($i === 0 || in_array(is_array($lib_tokens[$i - 1]) ? $lib_tokens[$i - 1][1] : $lib_tokens[$i - 1], [';', '}'], true))) {
        // The first token of a top-level statement: `function`, `const` or define().
        if (!in_array(strtolower($text), ['function', 'const', 'define'], true)) {
            $lib_top[] = $text . ' (řádek ' . (is_array($tok) ? $tok[2] : '?') . ')';
        }
    }
}
check('functions.php mimo funkce jen deklaruje (function, const, define)', $lib_top, []);
$boot_users = [];
$lib_users = [];
foreach (glob(__DIR__ . '/../*.php') ?: [] as $entry) {
    $entry_src = (string)file_get_contents($entry);
    if (preg_match("~require(_once)?\\s+__DIR__\\s*\\.\\s*'/(functions|telegram|alerts)\\.php'~", $entry_src)) {
        $lib_users[] = basename($entry);
    }
    if (preg_match("~require(_once)?\\s+__DIR__\\s*\\.\\s*'/bootstrap\\.php'~", $entry_src)) {
        $boot_users[] = basename($entry);
    }
}
check('functions.php, telegram.php a alerts.php načítá jen bootstrap.php, žádná stránka napřímo', $lib_users, ['bootstrap.php']);
check('každá stránka a endpoint s funkcemi startuje přes bootstrap.php', $boot_users,
    ['admin.php', 'agent_api.php', 'api.php', 'cron.php', 'index.php', 'monitor.php', 'node_api.php', 'rss.php']);
// heartbeat.php, metrics.php and health.php need the database alone: none may
// name a function or a constant of the library. health.php did: its HTML view
// printed BK_CDN_FONTAWESOME, and PHP 8 ended the page there with a fatal error.
$lib_names = array_flip(array_map('strtolower', array_filter(get_defined_functions()['user'],
    fn ($f) => (new ReflectionFunction($f))->getFileName() === realpath(__DIR__ . '/../functions.php'))));
preg_match_all("/^(?:define\\('|const )([A-Z][A-Z0-9_]*)/m", (string)file_get_contents(__DIR__ . '/../functions.php'), $lib_consts);
$lib_consts = array_flip($lib_consts[1]);
$hb_calls = [];
foreach (['heartbeat.php', 'metrics.php', 'health.php'] as $hb_file) {
    foreach (token_get_all((string)file_get_contents(__DIR__ . '/../' . $hb_file)) as $tok) {
        if (is_array($tok) && $tok[0] === T_STRING && (isset($lib_names[strtolower($tok[1])]) || isset($lib_consts[$tok[1]]))) {
            $hb_calls[] = $hb_file . ': ' . $tok[1];
        }
    }
}
check('heartbeat.php, metrics.php a health.php nesahají na nic z functions.php, stačí jim db.php', $hb_calls, []);

// --- bk_api_json / bk_api_error: the answers of api.php ---------------------
// They replace about 160 pairs of http_response_code() and echo json_encode()
// in api.php, so the body has to stay byte for byte what the pair sent. Each
// call ends the request, so each runs in a child PHP: what it printed, the
// status it set and what went to the error log (stderr on the command line).
$api_answer = function (string $call, string $action = 'zkouska'): array {
    $php = 'require ' . var_export(__DIR__ . '/assert_helpers.php', true) . ';'
        . 'require ' . var_export(__DIR__ . '/../functions.php', true) . ';'
        . 'bk_test_load_functions(' . var_export(__DIR__ . '/../api.php', true) . ', ["bk_api_json", "bk_api_said", "bk_api_error", "bk_api_fail", "bk_api_printable"]);'
        . '$action = ' . var_export($action, true) . ';'
        . 'register_shutdown_function(function () { fwrite(STDERR, "\nHTTP=" . http_response_code()); });'
        . $call . ';';
    $proc = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=', '-r', $php], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    proc_close($proc);
    $status = preg_match('/HTTP=(\d+)\s*$/', $err, $m) ? (int)$m[1] : null;
    return [$status, $out, trim(preg_replace('/\s*HTTP=\d+\s*$/', '', $err))];
};
$api_pair = fn (array $payload): string => json_encode($payload, JSON_UNESCAPED_UNICODE);
check('chyba 404: stejné tělo jako dřívější pár, nic v logu',
    $api_answer('bk_api_error(404, "Monitor nenalezen.")'), [404, $api_pair(['error' => 'Monitor nenalezen.']), '']);
check('chyba s dalšími klíči: error první, unicode i lomítka jako dřív',
    $api_answer('bk_api_error(400, "Přepínač musí být 0 nebo 1: a/b", ["invalidKeys" => ["a/b"], "id" => 7])'),
    [400, $api_pair(['error' => 'Přepínač musí být 0 nebo 1: a/b', 'invalidKeys' => ['a/b'], 'id' => 7]), '']);
check('bk_api_json drží pořadí klíčů, jak ho handler napsal',
    $api_answer('bk_api_json(["entries" => [], "error" => "Historii se nepodařilo načíst."], 500)')[1],
    $api_pair(['entries' => [], 'error' => 'Historii se nepodařilo načíst.']));
[$api_code, $api_body, $api_log] = $api_answer('bk_api_error(500, "Účet se nepodařilo založit.")');
check('každá 500 jde i do logu, s akcí a větou',
    [$api_code, $api_body, $api_log], [500, $api_pair(['error' => 'Účet se nepodařilo založit.']), '[api.php action=zkouska] HTTP 500: Účet se nepodařilo založit.']);
[$api_code, $api_body, $api_log] = $api_answer('bk_api_json(["name" => "\xB1"], 200)');
check('nezakódovatelná odpověď je 500 s chybou, ne prázdná 200',
    [$api_code, $api_body], [500, $api_pair(['error' => 'Odpověď serveru se nepodařilo sestavit.'])]);
check_true('a log řekne proč (' . $api_log . ')', str_contains($api_log, 'HTTP 200 answer not encoded: Malformed UTF-8')
    && str_contains($api_log, 'HTTP 500: Odpověď serveru se nepodařilo sestavit.'));
// The page that asked in English gets the sentence in English, and the log of
// the server keeps the Czech one, which is the one to look for in the code.
check('anglické stránce anglicky, do logu česky', $api_answer('$GLOBALS["BK_LANG"] = "en"; bk_api_error(500, "Účet se nepodařilo založit.", ["id" => 7])'),
    [500, $api_pair(['error' => 'The account could not be created.', 'id' => 7]), '[api.php action=zkouska] HTTP 500: Účet se nepodařilo založit.']);
check('nepovedené čtení nechá kód a přeloží větu', $api_answer('$GLOBALS["BK_LANG"] = "en"; bk_api_fail("users_failed", 500, new Exception("sloupec"), "Seznam uživatelů se nepodařilo načíst.")'),
    [500, $api_pair(['error' => 'users_failed', 'message' => 'The list of users could not be loaded.']), '[api.php action=zkouska] users_failed: sloupec']);
check('větu bez angličtiny pošle, jak je', $api_answer('$GLOBALS["BK_LANG"] = "en"; bk_api_error(400, "Tuhle větu nikdo nepřeložil.")')[1],
    $api_pair(['error' => 'Tuhle větu nikdo nepřeložil.']));
// $action comes from the query string unchecked, and the unknown-action
// sentence carries it: invalid UTF-8 in it makes that answer unencodable,
// which logs the action twice. A newline in it wrote lines of the caller's
// choosing, and its length was the caller's too.
$api_forged = "x\xB1\n[api.php action=save_user] HTTP 500: podvrh\r\x1B" . str_repeat('y', 300);
$api_shown = 'x\xB1\x0A[api.php action=save_user] HTTP 500: podvrh\x0D\x1B' . str_repeat('y', 52) . '…';
check('akce z požadavku jde do logu opsaná v \xNN a zkrácená, žádný řádek navíc',
    $api_answer('bk_api_error(400, bk_say(\'Neznámá akce „%s".\', $action))', $api_forged),
    [500, $api_pair(['error' => 'Odpověď serveru se nepodařilo sestavit.']),
        "[api.php action={$api_shown}] HTTP 400 answer not encoded: Malformed UTF-8 characters, possibly incorrectly encoded\n"
        . "[api.php action={$api_shown}] HTTP 500: Odpověď serveru se nepodařilo sestavit."]);
bk_test_load_functions(__DIR__ . '/../api.php', ['bk_api_printable']);
check('akce z požadavku: obyčejný název zůstane, jiný typ se jen pojmenuje, 100 bajtů se nezkrátí',
    [bk_api_printable('save_user'), bk_api_printable(['x']), bk_api_printable(str_repeat('a', 100))],
    ['save_user', 'array', str_repeat('a', 100)]);

// --- bk_say: every sentence of the API has its English -----------------------
// The code says it in Czech and lang/api.en.php holds its English. Nothing but
// this test keeps the two together: a new refusal without its English would
// speak Czech to an English page, and nobody would notice.
$as_map = require __DIR__ . '/../lang/api.en.php';
$as_czech = '/[áčďéěíňóřšťúůýžÁČĎÉĚÍŇÓŘŠŤÚŮÝŽ„“]/u';
// Kept in Czech on purpose: history and logs are stored in one language, and a
// category is a name the monitor keeps.
$as_stored = ['bk_audit_log', 'log_monitor_event', 'error_log', 'bk_incident_update_add', 'bk_incident_close', 'prepare'];
$as_kept = ["'Webové Portály & API'", "'Komunikační & Herní Servery'", "'Síťová Infrastruktura & Routery'", "'Ostatní'",
    // the badge has both languages beside each other, the rest are the parts of a line in the audit log
    "'výpadek'", "'zhoršeno'", "'údržba'", "'neznámý'", "'vše online'", "'telefon změněn'", 'jméno ', 'přístup k monitorům: '];
$as_said = $as_loose = [];
foreach (['api.php', 'functions.php'] as $as_file) {
    $as_calls = [];
    $as_tokens = array_values(array_filter(token_get_all((string)file_get_contents(__DIR__ . '/../' . $as_file)),
        fn ($tok): bool => !is_array($tok) || !in_array($tok[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($as_tokens as $as_i => $as_tok) {
        $as_text = is_array($as_tok) ? $as_tok[1] : $as_tok;
        if ($as_text === '(') {
            $as_before = $as_tokens[$as_i - 1] ?? '';
            $as_calls[] = is_array($as_before) ? $as_before[1] : '';
        } elseif ($as_text === ')') {
            array_pop($as_calls);
        } elseif (is_array($as_tok) && in_array($as_tok[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
            $as_helper = array_intersect($as_calls, ['bk_api_error', 'bk_api_fail', 'bk_require_row', 'bk_require_fit', 'bk_say']) !== [];
            $as_whole = $as_tok[0] === T_CONSTANT_ENCAPSED_STRING;
            $as_is_czech = preg_match($as_czech, $as_text) === 1;
            // A sentence or a name of a field, not a key or a code.
            $as_for_people = $as_is_czech || preg_match('/^.[A-Z]|[a-z] [a-z]/', $as_text) === 1;
            if (array_intersect($as_calls, $as_stored) !== [] || in_array($as_text, $as_kept, true) || (!$as_helper && ($as_file !== 'api.php' || !$as_is_czech))) {
                continue;
            }
            if ($as_whole && $as_for_people) {
                $as_said[] = (string)eval("return {$as_text};");
            } elseif (!$as_whole && $as_is_czech) {
                $as_loose[] = "{$as_file}:{$as_tok[2]} {$as_text}";
            }
        }
    }
}
// These read the same in both languages.
$as_same = ['E-mail', 'Port', 'RCON port', 'FileTransfer port', 'ServerQuery port', 'Discord webhook URL', 'Slack webhook URL', 'Telegram bot token', 'Telegram chat ID', 'SMTP Port'];
bk_test_load_functions(__DIR__ . '/../db.php', ['bk_settings_whole_number_keys']);
$as_said = array_values(array_unique([...$as_said, ...array_values(bk_settings_whole_number_keys())]));
check('každá věta API má angličtinu', array_values(array_diff($as_said, array_keys($as_map), $as_same)), []);
check('a žádná angličtina nepatří k větě, kterou nikdo neříká', array_values(array_diff(array_keys($as_map), $as_said)), []);
check('věta s hodnotou je vzor pro bk_say(), ne slepený text', $as_loose, []);
$as_slots = function (string $text): array {
    preg_match_all('/%(?!%)./', $text, $m);
    return $m[0];
};
check('hodnoty stojí v obou jazycích ve stejném pořadí', array_keys(array_filter($as_map,
    fn (string $en, string $cs): bool => $as_slots($en) !== $as_slots($cs), ARRAY_FILTER_USE_BOTH)), []);
check('angličtina je bez češtiny', array_values(preg_grep($as_czech, $as_map)), []);
check('věty API jsou v obou jazycích bez středníků', array_values(preg_grep('/;/', [...array_keys($as_map), ...array_values($as_map)])), []);
check('bk_say: česky beze změny, anglicky ze slovníku a s hodnotami', [bk_say('Monitor nenalezen.'), bk_say('Pole „%s“ musí být celé číslo.', bk_say('Hodina odeslání')),
    ...bk_with_email_lang('en', fn (): array => [bk_say('Monitor nenalezen.'), bk_say('Pole „%s“ musí být celé číslo.', bk_say('Hodina odeslání')), bk_say('Nepřeložené %s', 'x')])],
    ['Monitor nenalezen.', 'Pole „Hodina odeslání“ musí být celé číslo.', 'Monitor not found.', 'The field "Hour of the day" must be a whole number.', 'Nepřeložené x']);
check('hodnota se znakem % větu nerozbije', bk_say('Neznámá akce „%s".', '100%s'), 'Neznámá akce „100%s".');
// What the helpers of functions.php answer with, in every branch.
$as_answers = fn (): array => [
    ...array_map('bk_validate_import_target', ['', '192.168.1.5', 'router.lan', 'localhost', 'a_b.example', 'donald']),
    bk_page_texts_refused(str_repeat('a', 256), null), bk_page_texts_refused('Blood Kings', 'Kings'),
    ...array_map(fn (array $plan): mixed => bk_discovered_service_plan(...$plan)['blocked'], [
        [['type' => 'port', 'port' => 5], ['type' => 'heartbeat'], []], [['type' => 'neco', 'target' => '8.8.8.8'], ['type' => 'web', 'target' => 'https://example.test'], []],
        [['type' => 'port', 'port' => 5, 'evidence' => ['config']], ['type' => 'vps'], []]]),
    ...array_map(fn (array $counts): string => bk_digest_result_message('monthly', $counts + ['error' => ''], $counts['total'] === 1 ? 'fallback' : 'smtp')['message'], [
        ['sent' => 0, 'total' => 0], ['sent' => 0, 'total' => 2, 'error' => 'SMTP'], ['sent' => 1, 'total' => 2, 'error' => 'SMTP'], ['sent' => 1, 'total' => 1], ['sent' => 2, 'total' => 2]]),
];
check('pomocníci mluví anglicky ve všech větvích', array_values(array_filter(bk_with_email_lang('en', $as_answers),
    fn (?string $answer): bool => $answer === null || $answer === '' || preg_match($as_czech, $answer) === 1)), []);
check('a česky odpoví jinak než anglicky', array_intersect(array_map('strval', $as_answers()), array_map('strval', bk_with_email_lang('en', $as_answers))), []);

// --- find_dead_code.php: what counts as a use -------------------------------
// The finder runs over a small tree of its own. A PHP function named only in a
// comment or called only from a test is no use by the app, and an inline JS
// function nothing calls is as dead as a PHP one. The helpers it requires are
// copied along and left out of the lists.
$dc_dir = sys_get_temp_dir() . '/bk_dead_code_' . bin2hex(random_bytes(4));
$dc_files = [
    'tests/find_dead_code.php' => (string)file_get_contents(__DIR__ . '/find_dead_code.php'),
    'tests/assert_helpers.php' => (string)file_get_contents(__DIR__ . '/assert_helpers.php'),
    'tests/fx_test.php' => "<?php\necho bk_fx_test_only();\n",
    'lang/cs.php' => "<?php\nreturn [];\n",
    'db.php' => "<?php\nfunction bk_settings_keys(): array {\n    return [];\n}\n",
    'page.php' => "<?php\n// bk_fx_commented() is named here only.\n"
        . "function bk_fx_used(): int { return 1; }\nfunction bk_fx_commented(): int { return 2; }\n"
        . "function bk_fx_test_only(): int { return 3; }\necho bk_fx_used() + count(bk_settings_keys());\n?>\n"
        . "<button onclick=\"fxUsed()\">x</button>\n<script>\nfunction fxUsed() {}\nfunction fxUnused() {}\n</script>\n",
];
foreach ($dc_files as $dc_path => $dc_src) {
    @mkdir(dirname($dc_dir . '/' . $dc_path), 0700, true);
    file_put_contents($dc_dir . '/' . $dc_path, $dc_src);
}
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($dc_dir . '/tests/find_dead_code.php') . ' 2>&1', $dc_out, $dc_rc);
$dc_text = implode("\n", $dc_out) . "\n";
$dc_list = function (string $title) use ($dc_text): array {
    if (!preg_match('/^' . preg_quote($title, '/') . ' \(\d+\):\n((?:  .+\n)+)/m', $dc_text, $m)) {
        return [];
    }
    $lines = array_map('trim', explode("\n", rtrim($m[1])));
    return array_values(array_filter($lines, fn($l) => !str_ends_with($l, '(assert_helpers.php)')));
};
check('mrtvý kód: bez volání je funkce jen z komentáře i nevolaná JS funkce',
    [$dc_rc, $dc_list('Funkce bez jediného volání')], [0, ['bk_fx_commented  (page.php)', 'fxUnused  (page.php, JS)']]);
check('mrtvý kód: funkce volaná jen z testu je zvlášť', $dc_list('Funkce volané jen z testů'), ['bk_fx_test_only  (page.php)']);
foreach (array_keys($dc_files) as $dc_path) {
    @unlink($dc_dir . '/' . $dc_path);
}
@rmdir($dc_dir . '/tests');
@rmdir($dc_dir . '/lang');
@rmdir($dc_dir);

// --- run_api_action_lint.php: a comment is no caller --------------------------
// The lint runs over a small tree of its own. Only lines that began with a
// comment marker used to be dropped, so a JSDoc one-liner over a type kept an
// action alive after its last caller was gone. A comment of any shape is no
// call now; an address in quotes or in JSX text still is, and a problem line
// keeps its number after a block comment over several lines.
$al_dir = sys_get_temp_dir() . '/bk_action_lint_' . bin2hex(random_bytes(4));
$al_files = [
    'apps/status/tests/run_api_action_lint.php' => (string)file_get_contents(__DIR__ . '/run_api_action_lint.php'),
    'apps/status/api.php' => "<?php\nif (\$action === 'shown' || \$action === 'listed' || \$action === 'doc_only') {}\n"
        . "if (\$action === 'audit_logs') {}\n",
    'apps/monitor/src/row.ts' => "/** One row of `api.php?action=doc_only`. */\n"
        . "export type Row = { id: number }; // from api.php?action=doc_only\n"
        . "/* api.php?action=doc_only\n   over two lines */\n"
        . "export const load = () => fetch('https://example.com/status/api.php?action=shown'); // in quotes\n",
    'apps/monitor/src/about.tsx' => "export const About = () => <p>GET https://example.com/status/api.php?action=listed</p>;\n",
];
$al_run = function () use ($al_dir): array {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($al_dir . '/apps/status/tests/run_api_action_lint.php') . ' 2>&1', $out, $rc);
    return [$rc, implode("\n", $out)];
};
foreach ($al_files as $al_path => $al_src) {
    @mkdir(dirname($al_dir . '/' . $al_path), 0700, true);
    file_put_contents($al_dir . '/' . $al_path, $al_src);
}
[$al_rc, $al_out] = $al_run();
check('lint akcí: komentář žádné volání není, adresa v uvozovkách a v textu JSX ano',
    [$al_rc, preg_match('/nic nevolá:\n\n((?:  .+\n)+)/', $al_out . "\n", $al_m) ? trim($al_m[1]) : $al_out], [1, 'doc_only']);
$al_files['apps/monitor/src/late.ts'] = "/*\n * three lines\n */\nrequest('nope');\n";
file_put_contents($al_dir . '/apps/monitor/src/late.ts', $al_files['apps/monitor/src/late.ts']);
[$al_rc, $al_out] = $al_run();
check('lint akcí: za blokovým komentářem sedí číslo řádku', [$al_rc, str_contains($al_out, 'late.ts:4 volá action=nope')], [1, true]);
foreach (array_keys($al_files) as $al_path) {
    @unlink($al_dir . '/' . $al_path);
}
foreach (['apps/status/tests', 'apps/status', 'apps/monitor/src', 'apps/monitor', 'apps', ''] as $al_sub) {
    @rmdir(rtrim($al_dir . '/' . $al_sub, '/'));
}


// --- bk_validate_import_target: imported targets ----------------------------
// Everything a hosting-side check can never reach is blocked. Exactly this
// gap produced three monitors reporting a permanent false outage.
check('veřejná doména projde', bk_validate_import_target('dns.example.com'), null);
check('veřejná IPv4 projde', bk_validate_import_target('8.8.8.8'), null);
check('veřejná IPv6 projde', bk_validate_import_target('2a06:98c1:3120::3'), null);
check('doména s portem projde', bk_validate_import_target('bloodkings.eu:53'), null);

check_true('privátní IPv4 odmítnuta', bk_validate_import_target('192.168.1.10') !== null);
check_true('privátní IPv4 s portem odmítnuta', bk_validate_import_target('10.0.0.5:53') !== null);
check_true('loopback IPv6 v závorkách odmítnut', bk_validate_import_target('[::1]:53') !== null);
check_true('link-local IPv6 odmítnuta', bk_validate_import_target('fe80::1') !== null);
check_true('localhost odmítnut', bk_validate_import_target('localhost') !== null);
check_true('.lan jméno odmítnuto', bk_validate_import_target('router.lan') !== null);
check_true('.internal jméno odmítnuto', bk_validate_import_target('kresd.internal') !== null);
// The default name of the Red Hat family. The check from the hosting asked the hosting itself, so it was always green.
check_true('localhost.localdomain odmítnut', bk_validate_import_target('localhost.localdomain:80') !== null);
check_true('prázdný cíl odmítnut', bk_validate_import_target('') !== null);
check_true('URL na privátní IP odmítnuta', bk_validate_import_target('https://192.168.0.1/admin') !== null);
// Exactly the input that produced the broken kresd monitor:
check_true('jméno monitoru není adresa', bk_validate_import_target('Router - Praha') !== null);
// What a machine calls itself. Every service imported from such a machine was down from the start.
check_true('jméno stroje bez tečky není adresa', bk_validate_import_target('donald') !== null);
check_true('ani s portem', bk_validate_import_target('turris:53') !== null);
check('adresa s cestou a bez schématu projde', bk_validate_import_target('example.com/status'), null);
check('hostitel z cíle monitoru', array_map('bk_target_host', ['https://example.com:8443/x?y=1', 'ts.example.org:8200', '[2a06:98c1::3]:53',
    '2a06:98c1:3120::3', ' example.com ', '']), ['example.com', 'ts.example.org', '2a06:98c1::3', '2a06:98c1:3120::3', 'example.com', '']);
check('kam se připojit: adresa IPv6 v závorkách a port jen tam, kde opravdu je', array_map('bk_target_address', ['ts.example.org:8200', 'ts.example.org',
    '[2a06:98c1::3]:53', '[2a06:98c1::3]', '2a06:98c1:3120::3', '::1', 'http://example.com:8080/x', 'https://example.com/a:1', '']),
    [['ts.example.org', 8200], ['ts.example.org', null], ['[2a06:98c1::3]', 53], ['[2a06:98c1::3]', null], ['[2a06:98c1:3120::3]', null], ['[::1]', null],
        ['example.com', 8080], ['example.com', null], ['', null]]);
check('adresa monitoru pro lidi: port jen u typů, které ho mají, a nikdy dvakrát', array_map(fn (array $m): string => bk_monitor_address(...$m), [
    ['port', 'example.com', 8080], ['port', 'example.com', null], ['minecraft', '2a06:98c1::3', 25570], ['minecraft', 'mc.example.com:25570', 25565],
    ['teamspeak', 'ts.example.org:9988', 10011], ['web', 'https://example.com', 443], ['openwrt', '192.168.1.1', 80], ['agent_service', 'sshd', 22],
    ['agent_service', '', 51820], ['port', 'http://example.com:8080/x', 80], ['port', 'https://example.com/a:1', 8443], ['minecraft', '[2a06:98c1::3]', 25570],
    ['teamspeak', 'ts.example.org', 10011]]),
    ['example.com:8080', 'example.com', '[2a06:98c1::3]:25570', 'mc.example.com:25570', 'ts.example.org:9988', 'https://example.com', '192.168.1.1', 'sshd:22',
        'port 51820', 'http://example.com:8080/x', 'example.com:8443', '[2a06:98c1::3]:25570', 'ts.example.org']);

check('agenta má server a router podle typu, ostatní podle hlášení', [bk_monitor_has_agent('VPS', []), bk_monitor_has_agent('openwrt', []),
    bk_monitor_has_agent('teamspeak', ['agent_last_seen' => 1798300000]), bk_monitor_has_agent('teamspeak', ['borrowed_agent_last_seen' => 1798300000]),
    bk_monitor_has_agent('web', [])], [true, true, true, false, false]);

// How a found service can be watched. The agent of a TeamSpeak server reports into the TeamSpeak monitor.
$ds_seen = ['hostname' => 'donald', 'agent_last_seen' => 1798300000];
$ds_plan = fn (array $svc, string $type, string $target, array $details): array => array_values(
    bk_discovered_service_plan($svc, ['type' => $type, 'target' => $target], $details));
$ds_sql = ['type' => 'postgresql', 'port' => 5432, 'evidence' => ['process', 'port', 'active_verify']];
check('adresa je ta, na které se zdroj kontroluje zvenku, ne jméno stroje', $ds_plan($ds_sql, 'teamspeak', 'donald.example.org:8200', $ds_seen),
    ['active', 'donald.example.org', 'postgres', null]);
check('jen jméno stroje: hlídá to agent, proces doplní server', $ds_plan(['type' => 'teamspeak', 'port' => 10011, 'evidence' => ['process']], 'vps', 'donald', $ds_seen),
    ['agent', 'donald', 'ts3server', null]);
check('ručně zadaná adresa serveru má přednost před jeho jménem', $ds_plan($ds_sql, 'vps', 'vps.example.org', $ds_seen),
    ['active', 'vps.example.org', 'postgres', null]);
check('celé jméno stroje je adresa', $ds_plan($ds_sql, 'vps', '', ['hostname' => 'vps.example.org']), ['active', 'vps.example.org', 'postgres', null]);
check('adresa v privátní síti: agent, nic jiného se nezkouší', $ds_plan(['type' => 'dns', 'port' => 53, 'process' => 'kresd', 'target' => '192.168.1.1'],
    'openwrt', 'router.example.org', ['hostname' => 'router.example.org']), ['agent', '192.168.1.1', 'kresd', null]);
check('VPN na UDP a služba bez portu: agent i při veřejné adrese', [
    $ds_plan(['type' => 'wireguard', 'port' => 51820, 'evidence' => ['port']], 'openwrt', 'router.example.org', []),
    $ds_plan(['type' => 'docker', 'port' => null, 'evidence' => ['process', 'config']], 'vps', 'vps.example.org', [])],
    [['agent', 'router.example.org', null, null], ['agent', 'vps.example.org', 'dockerd', null]]);
check('jméno procesu se nedoplní, když ho agent neviděl', $ds_plan(['type' => 'nginx', 'port' => 80, 'evidence' => ['port']], 'vps', 'donald', $ds_seen),
    ['agent', 'donald', null, null]);
$ds_config = $ds_plan(['type' => 'postgresql', 'port' => 5432, 'evidence' => ['config'], 'missing' => ['process', 'port']], 'vps', 'vps.example.org', []);
check_true('jen soubor s nastavením: nenabídne se a řekne proč', str_contains((string)$ds_config[3], 'neviděl proces ani otevřený port'));
check_true('bez agenta a bez adresy zůstane důvod', str_contains((string)$ds_plan($ds_sql, 'web', '', ['hostname' => 'donald'])[3], 'jméno stroje')
    && str_contains((string)$ds_plan($ds_sql, 'web', '', [])[3], 'žádnou adresu'));
check_true('číslo serveru na Discordu se za adresu nevezme', $ds_plan($ds_sql, 'discord', '1234567890', ['agent_last_seen' => 1])[1] === null);

// The import tries the address once, and only a check that is down hands the service to the agent.
bk_test_load_functions(__DIR__ . '/../cron_check.php', ['bk_hosting_cannot_reach']);
$ds_asked = [];
$ds_try = function (?array $answer) use (&$ds_asked): ?string {
    return bk_hosting_cannot_reach(['type' => 'port', 'target' => 'vps.example.org', 'port' => 5432, 'timeout' => 5], function (array $monitor) use ($answer, &$ds_asked): ?array {
        $ds_asked[] = [$monitor['target'], $monitor['port'], $monitor['timeout']];
        return $answer;
    });
};
check('hosting se nepřipojí: důvod, i když ho kontrola neřekne', [$ds_try(['status' => 'down', 'error' => 'Spojení odmítnuto']), $ds_try(['status' => 'down'])],
    ['Spojení odmítnuto', 'Bez odpovědi.']);
check('připojí se, i s varováním, nebo na to kontrolu nemá: hlídá se zvenku', [$ds_try(['status' => 'up', 'error' => null]),
    $ds_try(['status' => 'warning', 'error' => 'Pomalé']), $ds_try(null)], [null, null, null]);
check('zkouší se jednou, na adrese služby a krátce', array_unique($ds_asked, SORT_REGULAR), [['vps.example.org', 5432, 5]]);
check('pokusů bylo tolik, kolik otázek', count($ds_asked), 5);

// --- bk_version_is_older: the agent update offer ----------------------------
// String comparison reported "outdated" for current agents here.
check_true('1.5.2 je starší než 1.5.6', bk_version_is_older('1.5.2', '1.5.6'));
check_false('1.5.6 není starší než 1.5.6', bk_version_is_older('1.5.6', '1.5.6'));
check_false('1.7.3 není starší než 1.5.6', bk_version_is_older('1.7.3', '1.5.6'));
// The classic string-comparison trap: "1.10.0" < "1.9.0" as text.
check_false('1.10.0 není starší než 1.9.0', bk_version_is_older('1.10.0', '1.9.0'));
check_true('1.9.0 je starší než 1.10.0', bk_version_is_older('1.9.0', '1.10.0'));
check_false('neznámá verze nehlásí zastaralost', bk_version_is_older(null, '1.5.6'));
check_false('bez referenční verze se nehlásí nic', bk_version_is_older('1.0.0', null));

// --- scripts/assemble-agents.sh: what goes up is what every agent takes -----
// The deploy and the release copy the agents through this one script. It reads
// AGENT_VERSION with a copy of the server's regex, so the copy has to stay the
// server's: a file the script passes would otherwise be offered under another
// version than its last line names, and the whole fleet would refuse it.
$aa_regex = static function (string $src): ?string {
    $re = <<<'RE'
        ~preg_match\('(/\\\$\?AGENT_VERSION[^\n]*?/)', ~
        RE;
    return preg_match($re, $src, $m) ? $m[1] : null;
};
$aa_script = realpath(__DIR__ . '/../../..') . '/scripts/assemble-agents.sh';
$aa_server = $aa_regex((string)file_get_contents(__DIR__ . '/../functions.php'));
$aa_copy = $aa_regex((string)@file_get_contents($aa_script));
check('assemble-agents.sh čte AGENT_VERSION přesně regexem serveru', [$aa_copy !== null, $aa_copy], [true, $aa_server]);

// The script itself, on a tree of its own: the real path, not a test hook.
$aa_tmp = sys_get_temp_dir() . '/bk_assemble_' . bin2hex(random_bytes(4));
@mkdir($aa_tmp . '/scripts', 0777, true);
@mkdir($aa_tmp . '/agents/vps-agent', 0777, true);
@mkdir($aa_tmp . '/dest');
copy($aa_script, $aa_tmp . '/scripts/assemble-agents.sh');
$aa_good = [
    'agent.sh' => "#!/bin/bash\nAGENT_VERSION=\"1.2.3\"\n# bk-agent-end 1.2.3\n",
    'agent.py' => "AGENT_VERSION = \"1.2.3\"\n# bk-agent-end 1.2.3\n",
    'agent.ps1' => "\$AGENT_VERSION = \"1.2.3\"\n# bk-agent-end 1.2.3\n",
    'agent_openwrt.sh' => "#!/bin/sh\nAGENT_VERSION=\"1.2.3\"\n# bk-agent-end 1.2.3\n",
    'docker-compose.agent.yml' => "services: {}\n",
];
$aa_run = static function (array $files) use ($aa_tmp): array {
    foreach ($files as $name => $body) {
        file_put_contents($aa_tmp . '/agents/vps-agent/' . $name, $body);
        @unlink($aa_tmp . '/dest/' . $name);
    }
    $path = 'PATH=' . escapeshellarg(dirname(PHP_BINARY) . PATH_SEPARATOR . (string)getenv('PATH'));
    exec($path . ' bash ' . escapeshellarg($aa_tmp . '/scripts/assemble-agents.sh') . ' ' . escapeshellarg($aa_tmp . '/dest') . ' 2>&1', $out, $rc);
    $copied = [];
    foreach (array_keys($files) as $name) {
        $copied[$name] = @file_get_contents($aa_tmp . '/dest/' . $name);
    }
    return ['code' => $rc, 'out' => implode("\n", $out), 'copied' => $copied];
};
$aa_ok = $aa_run($aa_good);
check('assemble-agents.sh zkopíruje všech pět souborů beze změny', [$aa_ok['code'], $aa_ok['copied']], [0, $aa_good]);
$aa_cr = $aa_run(['agent.py' => "AGENT_VERSION = \"1.2.3\"\n# bk-agent-end 1.2.3\r\n"] + $aa_good);
check_true('assemble-agents.sh odmítne CR na posledním řádku', $aa_cr['code'] === 1 && str_contains($aa_cr['out'], 'agent.py') && str_contains($aa_cr['out'], '1.2.3\\r'));
$aa_ver = $aa_run(['agent.ps1' => "\$AGENT_VERSION = \"1.2.4\"\n# bk-agent-end 1.2.3\n"] + $aa_good);
check_true('assemble-agents.sh odmítne konec s jinou verzí, než nabídne server', $aa_ver['code'] === 1 && str_contains($aa_ver['out'], "'# bk-agent-end 1.2.4'"));
$aa_empty = $aa_run(['docker-compose.agent.yml' => ''] + $aa_good);
check_true('assemble-agents.sh odmítne prázdný soubor', $aa_empty['code'] === 1 && str_contains($aa_empty['out'], 'missing or empty'));
foreach (array_keys($aa_good) as $aa_name) {
    @unlink($aa_tmp . '/agents/vps-agent/' . $aa_name);
    @unlink($aa_tmp . '/dest/' . $aa_name);
}
@unlink($aa_tmp . '/scripts/assemble-agents.sh');
foreach (['/agents/vps-agent', '/agents', '/scripts', '/dest', ''] as $aa_dir) {
    @rmdir($aa_tmp . $aa_dir);
}
// deploy-hosting.yml starts the status deploy only when one of its paths
// changed, so every script that deploy runs has to be one of them: otherwise
// a change to what goes up waits for some unrelated apps/status push. So does
// the version of PHPMailer, or a security fix of it would wait like that.
$aa_wf = __DIR__ . '/../../../.github/workflows/';
$aa_hosting = (string)@file_get_contents($aa_wf . 'deploy-hosting.yml');
preg_match_all('~(?<![\w./-])scripts/[\w./-]+~', (string)@file_get_contents($aa_wf . 'deploy-status.yml'), $aa_used);
$aa_used = array_values(array_unique([...array_map(fn($s) => rtrim($s, '.'), $aa_used[0]), 'scripts/php-lib/composer.json', 'scripts/php-lib/composer.lock']));
$aa_paths = preg_match('~^  push:\n(?:.*\n)*?    paths:\n((?:      [-#].*\n)+)~m', $aa_hosting, $aa_pm)
    && preg_match_all("~^      - '([^']+)'$~m", $aa_pm[1], $aa_pp) ? $aa_pp[1] : [];
$aa_decide = preg_match("~^\s*decide status '([^']+)'$~m", $aa_hosting, $aa_dm) ? $aa_dm[1] : null;
$aa_unwatched = array_values(array_filter($aa_used, fn($s) => !array_filter($aa_paths, fn($g) => fnmatch($g, $s))
    || $aa_decide === null || !preg_match('~' . $aa_decide . '~', $s)));
check('změna skriptu, který deploy statusu spouští, deploy statusu spustí',
    [$aa_used !== [], $aa_paths !== [], $aa_decide !== null, $aa_unwatched], [true, true, true, []]);
// R185: a commit that changes only the root workspace's package files
// (a dependency bump) rebuilds and deploys /app.
$aa_app = preg_match("~^\s*decide app '([^']+)'$~m", $aa_hosting, $aa_am) ? $aa_am[1] : null;
check('bump závislostí v package(-lock).json nasadí /app',
    array_map(fn ($f) => in_array($f, $aa_paths, true) && $aa_app !== null && preg_match('~' . $aa_app . '~', $f) === 1, ['package.json', 'package-lock.json']),
    [true, true]);

// --- scripts/assemble-php-lib.sh: the library that sends the e-mails --------
// Not in the repository, so a checkout without it is the first thing to say.
$pl_root = dirname(__DIR__, 3);
$pl_run = function (string $args, string $path = '') use ($pl_root): array {
    $env = 'PATH=' . escapeshellarg(($path === '' ? '' : $path . PATH_SEPARATOR) . dirname(PHP_BINARY) . PATH_SEPARATOR . (string)getenv('PATH'));
    exec("{$env} bash " . escapeshellarg("{$pl_root}/scripts/assemble-php-lib.sh") . " {$args} 2>&1", $out, $code);
    return [$code, implode("\n", $out)];
};
$pl_lock = json_decode((string)@file_get_contents("{$pl_root}/scripts/php-lib/composer.lock"), true);
$pl_version = ltrim((string)($pl_lock['packages'][0]['version'] ?? ''), 'v');
check('PHPMailer v apps/status/lib je ten z composer.lock (jinak: bash scripts/assemble-php-lib.sh apps/status)',
    $pl_run('--check ' . escapeshellarg(dirname(__DIR__))), [0, "PHPMailer {$pl_version}"]);
// The script copies this one library. Another one in composer.json would reach no server.
check('jiná knihovna v zámku není', array_column($pl_lock['packages'] ?? [], 'name'), ['phpmailer/phpmailer']);
// A composer of the test's: it notes what it was asked and leaves the package it would have downloaded.
$pl_tmp = sys_get_temp_dir() . '/bk_php_lib_' . bin2hex(random_bytes(4));
mkdir("{$pl_tmp}/bin", 0777, true);
mkdir("{$pl_tmp}/dest");
file_put_contents("{$pl_tmp}/bin/composer", strtr(<<<'SH'
#!/bin/sh
for a; do case $a in --working-dir=*) dir=${a#--working-dir=};; esac; done
{ echo "$*"; ls "$dir"; } > ASKED
package=$dir/vendor/phpmailer/phpmailer
mkdir -p "$package/src"
cp LIB/PHPMailer.php LIB/SMTP.php LIB/Exception.php "$package/src/"
echo LGPL > "$package/LICENSE"
echo '<?php' > "$package/src/POP3.php"
SH, ['ASKED' => escapeshellarg("{$pl_tmp}/asked"), 'LIB' => escapeshellarg(dirname(__DIR__) . '/lib')]));
chmod("{$pl_tmp}/bin/composer", 0755);
$pl_dest = escapeshellarg("{$pl_tmp}/dest");
check('doplní se tři soubory knihovny a její licence a nic dalšího', [$pl_run($pl_dest, "{$pl_tmp}/bin"), array_map('basename', glob("{$pl_tmp}/dest/lib/*") ?: []), array_map('basename', glob("{$pl_tmp}/dest/*") ?: [])],
    [[0, "PHPMailer {$pl_version}"], ['Exception.php', 'LICENSE', 'PHPMailer.php', 'SMTP.php'], ['lib']]);
$pl_asked = explode("\n", trim((string)@file_get_contents("{$pl_tmp}/asked")));
check('composer instaluje ze zámku a nespustí nic z balíčku', [preg_match('~^install ~', $pl_asked[0]), array_diff(['--no-dev', '--no-scripts', '--no-plugins'], explode(' ', $pl_asked[0])), array_slice($pl_asked, 1)], [1, [], ['composer.json', 'composer.lock']]);
$pl_smtp = (string)file_get_contents("{$pl_tmp}/dest/lib/SMTP.php");
foreach ([
    'prázdný soubor' => ['', '~SMTP\.php is missing or empty~'],
    'jiná verze' => [str_replace("VERSION = '{$pl_version}'", "VERSION = '0.0.1'", $pl_smtp), '~composer\.lock wants ' . preg_quote($pl_version, '~') . '~'],
    'useknutý soubor' => [substr($pl_smtp, 0, 3000), '~Parse error|syntax error~i'],
    'chybějící soubor' => [null, '~SMTP\.php is missing or empty~'],
] as $pl_what => [$pl_body, $pl_says]) {
    $pl_body === null ? @unlink("{$pl_tmp}/dest/lib/SMTP.php") : file_put_contents("{$pl_tmp}/dest/lib/SMTP.php", $pl_body);
    [$pl_code, $pl_out] = $pl_run('--check ' . $pl_dest);
    check("nahrávání zastaví {$pl_what}", [$pl_code !== 0, preg_match($pl_says, $pl_out)], [true, 1]);
}
array_map('unlink', [...glob("{$pl_tmp}/dest/lib/*") ?: [], "{$pl_tmp}/bin/composer", "{$pl_tmp}/asked"]);
array_map('rmdir', ["{$pl_tmp}/dest/lib", "{$pl_tmp}/dest", "{$pl_tmp}/bin", $pl_tmp]);
// The upload removes from the server what is missing locally, so the look at the files comes right before it.
$pl_deploy = (string)@file_get_contents($aa_wf . 'deploy-status.yml');
preg_match_all('~^      - name: (.+)$~m', $pl_deploy, $pl_steps);
$pl_ftp = array_search('FTP Deploy to cPanel (status/ subfolder)', $pl_steps[1], true);
check('kontrola knihovny je poslední krok před nahráním', [$pl_steps[1][(int)$pl_ftp - 1] ?? null, substr_count($pl_deploy, 'run: bash scripts/assemble-php-lib.sh --check apps/status')], ['PHPMailer is there and whole', 1]);

// R242: the Cloudflare deploy runs one at a time, so an older build that
// finishes later cannot overwrite a newer one.
$cf_wf = (string)@file_get_contents($aa_wf . 'deploy.yml');
check('deploy na Cloudflare má vlastní frontu a běžící nezruší',
    [preg_match('~^concurrency:\n  group: [\w-]+\n  cancel-in-progress: false$~m', $cf_wf)], [1]);

// --- bk_format_duration --------------------------------------------------
check_true('trvání je neprázdný text', is_string(bk_format_duration(1800)) && bk_format_duration(1800) !== '');

// --- bk_effective_threshold (presety) ------------------------------------
// Preset ma prednost pred hodnotou monitoru, ale jen kdyz prah opravdu resi.
$preset_full = ['metrics' => null, 'cpu' => 70, 'ram' => 80, 'hdd' => null];

check('preset prebiji hodnotu monitoru', bk_effective_threshold($preset_full, 90, 'cpu'), 70);
check('preset bez prahu nechava hodnotu monitoru', bk_effective_threshold($preset_full, 90, 'hdd'), 90);
check('bez presetu plati hodnota monitoru', bk_effective_threshold(null, 85, 'cpu'), 85);
check('nic nenastaveno = zadny prah', bk_effective_threshold(null, null, 'cpu'), null);
check('prazdny retezec u monitoru = zadny prah', bk_effective_threshold(null, '', 'ram'), null);
// Nula je platny prah (napr. "hlas cokoli"), ne "nenastaveno".
check('nulovy prah v presetu se respektuje', bk_effective_threshold(['metrics' => null, 'cpu' => 0, 'ram' => null, 'hdd' => null], 90, 'cpu'), 0);
check('nulovy prah u monitoru se respektuje', bk_effective_threshold(null, 0, 'cpu'), 0);

// --- preset vs. vlastni sada metrik --------------------------------------
// Volajici musi predat $pdo, jinak je vetev s presetem mrtva a prepinac
// v UI nic nedela (presne to se stalo pri prvnim nasazeni presetu).
// Funkce se sem nenacita (potrebuje DB), takze se cte primo ze zdroje.
$fn_src = file_get_contents(__DIR__ . '/../functions.php');
check_true(
    'bk_get_enabled_metrics prijima $pdo',
    (bool)preg_match('/function bk_get_enabled_metrics\([^)]*\$pdo/', $fn_src)
);

$callers = [
    __DIR__ . '/../api.php',
];
$missing_pdo = [];
foreach ($callers as $caller_file) {
    foreach (file($caller_file, FILE_IGNORE_NEW_LINES) as $line) {
        $trimmed = ltrim($line);
        // Zminka v komentari neni volani - bez tehle podminky test padal
        // na radku "(viz bk_get_enabled_metrics())".
        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '*')) {
            continue;
        }
        if (!str_contains($line, 'bk_get_enabled_metrics(')) {
            continue;
        }
        // Definice funkce se take nepocita.
        if (str_contains($line, 'function bk_get_enabled_metrics')) {
            continue;
        }
        if (!str_contains($line, '$pdo')) {
            $missing_pdo[] = basename($caller_file);
        }
    }
}
check('vsichni volajici predavaji $pdo', $missing_pdo, []);

// --- The public view carries no host internals ------------------------------
//
// agent_api passes through keys the server has never heard of, so the public
// monitor list uses an allowlist (bk_public_monitor_details) instead of the
// name-based denylist it replaced: a denylist let every new key through, from
// process lists to interface names. This guards both halves - the network
// identity and new agent keys stay out, what the public card renders stays in.
$sample = array_fill_keys(['lte_ipv4', 'wan_ipv6', 'public_ip', 'lan_subnet', 'wifi_ssid', 'peer_endpoint',
    'device_mac', 'board_serial', 'hostname', 'agent_key', 'api_token', 'top_ram_processes', 'wan_l3_device',
    'mwan3_active_gw', 'net', 'filesystems', 'some_future_agent_key',
    // Router release 0.1.7: new explicit keys of last_details. The disk
    // list names models and partitions, the radios name the SSID, and
    // wan_path describes the household's line - none of it is public.
    // lan_ports draws the household's own wiring: which socket carries a
    // cable and how many devices sit behind it. Never in the public view.
    'storage_disks', 'agent_tools', 'fs_alerts', 'wifi_radios', 'wan_path', 'wan_counters_prev', 'lan_ports',
    // Which server has security updates waiting is a hint for an attacker.
    'updates', 'reboot_required', 'reboot_required_since', 'upgradable_packages',
    // Who is on Discord, what they play and where they talk.
    'members', 'voice_channels',
    'version', 'motd', 'players_online', 'players_max', 'clients_online', 'clients_max',
    'presence_count', 'model', 'os', 'cpanel_stats'], 1);
$public_keys = array_keys(bk_public_monitor_details($sample));
foreach (['lte_ipv4', 'wan_ipv6', 'public_ip', 'lan_subnet', 'wifi_ssid', 'peer_endpoint', 'device_mac',
          'board_serial', 'hostname', 'agent_key', 'api_token', 'top_ram_processes', 'wan_l3_device',
          'mwan3_active_gw', 'net', 'filesystems', 'some_future_agent_key',
          'storage_disks', 'agent_tools', 'fs_alerts', 'wifi_radios', 'wan_path', 'wan_counters_prev',
          'lan_ports', 'updates', 'reboot_required', 'reboot_required_since', 'upgradable_packages',
          'members', 'voice_channels'] as $private_key) {
    check_false("anonym neuvidí {$private_key}", in_array($private_key, $public_keys, true));
}
foreach (['version', 'motd', 'players_online', 'players_max', 'clients_online', 'clients_max',
          'presence_count', 'model', 'os', 'cpanel_stats'] as $card_key) {
    check_true("veřejná karta dostane {$card_key}", in_array($card_key, $public_keys, true));
}
check_true('veřejný pohled seznamu monitorů jde přes allowlist',
    str_contains(file_get_contents(__DIR__ . '/../api.php'), '$details_out = bk_public_monitor_details($details);'));

// --- Heartbeat monitory --------------------------------------------------
//
// Hlida se hlavne to, ze "jeste se neozvala" neni totez co "je dole".
// Monitor, ktery nikdy nedostal signal, o sobe nevi nic - a alert na vypadek,
// ktery se nestal, je stejna lez jako vymyslena nula v grafu.
$hb_base = [
    'heartbeat_interval' => 3600,
    'heartbeat_grace' => 300,
    'last_heartbeat' => null,
    'heartbeat_last_result' => null,
    'heartbeat_last_message' => null,
];
$now = strtotime('2026-08-10 12:00:00');
$hb_at = function (string $when) use ($now) { return date('Y-m-d H:i:s', strtotime($when, $now)); };

$r = bk_heartbeat_evaluate($hb_base, $now);
check('bez signalu neni down, ale unknown', $r['status'], 'unknown');
check('bez signalu se nehlasi stari', $r['age_secs'], null);

$r = bk_heartbeat_evaluate(array_merge($hb_base, ['heartbeat_interval' => null]), $now);
check('bez intervalu nejde nic vyhodnotit', $r['status'], 'unknown');

$r = bk_heartbeat_evaluate(array_merge($hb_base, ['last_heartbeat' => $hb_at('-10 minutes')]), $now);
check('cerstvy signal je up', $r['status'], 'up');
check('u up se nehlasi zpozdeni', $r['overdue_secs'], null);

// Presne na hranici intervalu + tolerance jeste ne - az za ni.
$r = bk_heartbeat_evaluate(array_merge($hb_base, ['last_heartbeat' => $hb_at('-3900 seconds')]), $now);
check('presne na limitu je jeste up', $r['status'], 'up');

$r = bk_heartbeat_evaluate(array_merge($hb_base, ['last_heartbeat' => $hb_at('-3901 seconds')]), $now);
check('sekundu za limitem uz je down', $r['status'], 'down');
check('zpozdeni se spocita od limitu', $r['overdue_secs'], 1);

// Tolerance musi opravdu odsouvat hranici, ne jen zdobit vypis.
$r = bk_heartbeat_evaluate(array_merge($hb_base, ['heartbeat_grace' => null, 'last_heartbeat' => $hb_at('-3700 seconds')]), $now);
check('bez tolerance plati holy interval', $r['status'], 'down');

// Uloha dobehla vcas, ale skoncila chybou. Mlcet o tom jen proto, ze signal
// prisel, by z hlidace udelalo kontrolu, ze cron startuje - ne ze zaloha vznikla.
$r = bk_heartbeat_evaluate(array_merge($hb_base, [
    'last_heartbeat' => $hb_at('-5 minutes'),
    'heartbeat_last_result' => 'fail',
    'heartbeat_last_message' => 'tar skoncil kodem 2',
]), $now);
check('ohlasene selhani je down i pri cerstvem signalu', $r['status'], 'down');
check_true('duvod nese text od ulohy', str_contains((string)$r['error'], 'tar skoncil kodem 2'));

// Stare 'fail' uz neni to hlavni - tam je problem, ze se uloha vubec neozvala.
$r = bk_heartbeat_evaluate(array_merge($hb_base, [
    'last_heartbeat' => $hb_at('-2 days'),
    'heartbeat_last_result' => 'fail',
]), $now);
check('po limitu prevazi mlceni nad starym selhanim', $r['status'], 'down');
check_true('hlaska mluvi o tom, ze se neozvala', str_contains((string)$r['error'], 'neozvala'));

// Rozejite hodiny na stroji s ulohou nesmi zpusobit falesny vypadek.
$r = bk_heartbeat_evaluate(array_merge($hb_base, ['last_heartbeat' => $hb_at('+10 minutes')]), $now);
check('signal z budoucnosti je porad cerstvy', $r['status'], 'up');

// --- The monitoring itself stood still (bk_rhythm) --------------------------
//
// The first run after an hour without this hosting took every server, router
// and job down at once, and their availability paid for that hour too.
check('krátká mezera mezi běhy je celá pauza, i když někdo hlásil těsně u jejího kraje', bk_standstill_parts(0, 720, [30, 60, 660, 700]), [[0, 720]]);
check('hlásil-li někdo uprostřed, opozdil se jen cron', [bk_standstill_parts(0, 720, [100, 400]), bk_standstill_parts(0, 300, [61])], [[], []]);
check('hodina, ve které se nikdo nedostal, je pauza celá', bk_standstill_parts(0, 3600, []), [[0, 3600]]);
check('cron stál, web běžel a agent hlásil každých pět minut: žádná pauza', bk_standstill_parts(0, 10800, range(200, 10700, 300)), []);
check('web přestal běžet až po hodině: pauza je jen to, co bylo potom', bk_standstill_parts(0, 10800, range(60, 3600, 60)), [[3600, 10800]]);
check('dvě pauzy v jedné mezeře', bk_standstill_parts(0, 5000, [1000, 1300, 1600]), [[0, 1000], [1600, 5000]]);
check('šest minut ticha mezi dvěma hlášeními ještě pauza není', bk_standstill_parts(0, 1080, [360, 720]), []);

$st_runs = function (array $times, array $reports = [], ?array $rhythm = null): array {
    $rhythm ??= ['at' => null, 'step' => null, 'standstills' => []];
    foreach ($times as $at) {
        $rhythm = bk_rhythm_step($rhythm, $at, fn (int $from, int $to): array => array_values(array_filter($reports, fn ($r) => $r > $from && $r < $to)));
    }
    return $rhythm;
};
check('cron každou minutu', $st_runs(range(0, 600, 60)), ['at' => 600, 'step' => 60, 'standstills' => []]);
check('první běh po přechodu na novou verzi nic netvrdí', $st_runs([5000]), ['at' => 5000, 'step' => null, 'standstills' => []]);
check('hodina bez běhu je pauza', $st_runs([...range(0, 600, 60), 4200])['standstills'], [[600, 4200]]);
check('jeden vynechaný běh pauza není', $st_runs([...range(0, 600, 60), 720, 780])['standstills'], []);
check('dva vynechané už ano', $st_runs([...range(0, 600, 60), 780])['standstills'], [[600, 780]]);
check('cron jednou za hodinu od začátku', $st_runs(range(0, 36000, 3600)), ['at' => 36000, 'step' => 3600, 'standstills' => []]);
$st_slower = $st_runs(range(4200, 20400, 600), [], $st_runs(range(0, 3600, 60)));
check('cron zpomalený z minuty na deset minut se za stojící brzy nepovažuje',
    [$st_slower['step'], $st_slower['standstills']], [600, [[3600, 5400]]]);
check('a zase zrychlený si zvykne zpátky', $st_runs(range(20460, 22260, 60), [], $st_slower)['step'], 60);
// A cron of one and five minutes in turns took every second gap for a standstill.
$st_ragged = [];
for ($st_at = 0; $st_at < 7200; $st_at += 360) {
    array_push($st_ragged, $st_at, $st_at + 60);
}
check('nepravidelný cron, při kterém se ostatní dostanou, žádnou pauzu nemá', $st_runs($st_ragged, range(30, 7200, 60)), ['at' => 6900, 'step' => 150, 'standstills' => []]);
// Two minutes up and five down: after a few rounds the gaps passed for usual.
$st_flapping = [];
for ($st_at = 0; $st_at < 7200; $st_at += 420) {
    array_push($st_flapping, $st_at, $st_at + 60, $st_at + 120);
}
check('hosting, který dvě hodiny padá a vrací se: zapsaná je každá pauza',
    $st_runs($st_flapping)['standstills'], array_map(fn (int $i): array => [$i * 420 + 120, $i * 420 + 420], range(0, 16)));
check('pauza zvykem není: hodina výpadku a běží se dál po minutě', $st_runs([...range(0, 600, 60), ...range(4200, 6000, 60)])['step'], 60);
check('hodiny posunuté zpátky nic nerozbijí', $st_runs([0, 60, 120, 30, 90]), ['at' => 90, 'step' => 60, 'standstills' => []]);
$st_many = array_map(fn (int $i): array => [$i * 1000, $i * 1000 + 300], range(0, 199));
$st_kept = bk_rhythm_step(['at' => 500000, 'step' => 60, 'standstills' => $st_many], 503600, fn (): array => [])['standstills'];
check('drží se posledních 200 pauz', [count($st_kept), $st_kept[0], $st_kept[199]], [200, [1000, 1300], [500000, 503600]]);

check('nová pauza se spojí s tou, která skončila před chvílí', bk_standstill_add([[0, 100], [500, 900]], 950, 2000), [[0, 100], [500, 2000]]);
check('stejná pauza o běh delší je pořád jedna', bk_standstill_add([[500, 900]], 500, 960), [[500, 960]]);
check('starší pauzy zůstanou samy', bk_standstill_add([[0, 100]], 500, 900), [[0, 100], [500, 900]]);
check('krátké pauzy po minutě se spojí nejvýš do hodiny', [bk_standstill_add([[0, 3240]], 3300, 3600), bk_standstill_add([[0, 3300]], 3360, 3660)],
    [[[0, 3600]], [[0, 3300], [3360, 3660]]]);
check('dlouhá pauza, která se s předchozí překrývá, je s ní jedna', bk_standstill_add([[0, 3300]], 3000, 90000), [[0, 90000]]);

$st_failed = fn (?string $ok): array => ['state' => 'failed', 'lastOkAt' => $ok];
$st_ok = strtotime('2026-08-10T12:00:00+02:00');
check('web prochází: nikdo neohluchl', bk_web_deaf_since(['state' => 'ok', 'lastOkAt' => '2026-08-10T12:00:00+02:00'], $st_ok - 7200), null);
check('web není vidět a nikdo se neozval: od poslední dobré kontroly', bk_web_deaf_since($st_failed('2026-08-10T12:00:00+02:00'), $st_ok - 30), $st_ok);
check('kdo se dostal těsně po ní, posune začátek', bk_web_deaf_since($st_failed('2026-08-10T12:00:00+02:00'), $st_ok + 240), $st_ok + 240);
check('kontrola selhává, ale agent se dostane: web slyší', bk_web_deaf_since($st_failed('2026-08-10T12:00:00+02:00'), $st_ok + 301), null);
check('kontrola, která nikdy neprošla, nic nedokazuje', bk_web_deaf_since($st_failed(null), 0), null);
$st_said = fn (int $code, string $body, int $errno = 0): ?int => bk_web_deaf_since(
    $st_failed('2026-08-10T12:00:00+02:00') + ['reason' => bk_self_check_verdict($code, $body, $errno, 'Connection refused')['reason']], $st_ok - 30);
check('web, který kontrolu odmítl nebo poslal pokažený JSON, běží: kdo mlčí, mlčí sám',
    [$st_said(403, '<title>Forbidden</title>'), $st_said(429, ''), $st_said(200, 'Ah{"status":"healthy"}'), $st_said(200, '{"status":"healthy"}')], [null, null, null, null]);
check('web, který neodpověděl, spadl, nestíhá nebo ukázal cizí stránku, neslyší nikoho',
    [$st_said(0, '', 7), $st_said(500, ''), $st_said(503, ''), $st_said(408, ''), $st_said(200, '<title>Suspended</title>'), $st_said(200, '')], array_fill(0, 6, $st_ok));

check('bez zapsané pauzy je ticho celé', [bk_rhythm(), bk_listened_secs(1000, 4700)],
    [['at' => null, 'step' => null, 'standstills' => []], 3700]);
$GLOBALS['system_settings']['collection_rhythm'] = '{"at":4660,"step":120,"standstills":[[1060,4660],[9000,9600]]}';
check('pauza se do ticha nepočítá', bk_listened_secs(1000, 4700), 100);
check('začne-li ticho uprostřed pauzy, odečte se jen zbytek', bk_listened_secs(2000, 4700), 40);
check('pauza před ním nebo po něm nic nemění', [bk_listened_secs(5000, 8000), bk_listened_secs(0, 1000)], [3000, 1000]);
check('odečtou se všechny', bk_listened_secs(1000, 10000), 4800);
check('agent po hodinové pauze nemlčí a pryč není', [bk_agent_is_silent(['agent_last_seen' => 1000], 7600), bk_agent_is_gone(['agent_last_seen' => 1000], 7600)], [false, false]);
check('mlčí, až když ho monitoring padesát minut poslouchal', [bk_agent_is_silent(['agent_last_seen' => 1000], 7601), bk_agent_is_gone(['agent_last_seen' => 1000], 7601)], [true, true]);

// A job that was to report in that time cannot be judged before its next signal.
check('příští hlášení úlohy po pěti minutách, která měla hlásit během pauzy', bk_heartbeat_due(0, 300, 120, [[60, 3660]]), 3900);
check('denní úloha, které pauza padla do její chvíle, má hlásit zítra', bk_heartbeat_due(0, 86400, 3600, [[86000, 89600]]), 172800);
check('pauza uprostřed dne jí nevadí', bk_heartbeat_due(0, 86400, 3600, [[30000, 40000]]), 86400);
check('pauza až po její toleranci také ne', bk_heartbeat_due(0, 86400, 3600, [[90001, 95000]]), 86400);
check('dvě pauzy po sobě', bk_heartbeat_due(0, 86400, 3600, [[86000, 89600], [172000, 180000]]), 259200);
// Two runs of cron left out every night kept a job that died waiting for good.
check('dva vynechané běhy cronu ji omluví jen v její chvíli',
    [bk_heartbeat_due(0, 86400, 3600, [[83000, 83180]]), bk_heartbeat_due(0, 86400, 3600, [[87000, 87180]]), bk_heartbeat_due(0, 86400, 3600, [[86300, 86480]])],
    [86400, 86400, 172800]);
$st_nightly = array_map(fn (int $day): array => [$day * 86400 - 60, $day * 86400 + 120], range(1, 30));
check('když monitoring stojí v její chvíli každou noc, třetí zmeškané hlášení už je výpadek', bk_heartbeat_due(0, 86400, 300, $st_nightly), 259200);
$st_hardly = array_map(fn (int $hour): array => [$hour * 3600 + 60, $hour * 3600 + 3600], range(0, 40));
check('když monitoring skoro neposlouchá, omluví ji nejvýš sedmkrát', bk_heartbeat_due(0, 3600, 600, $st_hardly), 28800);
check('dlouhá pauza je jedna omluva, ať v ní zmeškala hlášení kolik chtěla', bk_heartbeat_due(0, 300, 120, [[200, 260000], [260080, 260500]]), 260700);
// The last Sunday of October has 25 hours, a backup at four comes an hour late.
$st_tz = date_default_timezone_get();
date_default_timezone_set('Europe/Prague');
$st_dst = fn (string $last, int $interval, string $now): string => bk_heartbeat_evaluate(['heartbeat_interval' => $interval, 'heartbeat_grace' => 300,
    'last_heartbeat' => $last, 'heartbeat_last_result' => null, 'heartbeat_last_message' => null], strtotime($now))['status'];
check('konec letního času neudělá z denní úlohy výpadek',
    [$st_dst('2026-10-24 04:00:00', 86400, '2026-10-25 04:05:00'), $st_dst('2026-10-24 04:00:00', 86400, '2026-10-25 04:06:00')], ['up', 'down']);
check('ani z týdenní, ani z té každých šest hodin',
    [$st_dst('2026-10-18 04:00:00', 604800, '2026-10-25 04:05:00'), $st_dst('2026-10-25 00:00:00', 21600, '2026-10-25 06:05:00')], ['up', 'up']);
check('hodinová úloha se hodinami na zdi neřídí', $st_dst('2026-10-25 01:30:00', 3600, '2026-10-25 01:30:00 UTC'), 'down');
check('jindy v roce a na jaře platí limit přesně',
    [$st_dst('2026-06-01 04:00:00', 86400, '2026-06-02 04:06:00'), $st_dst('2026-03-28 04:00:00', 86400, '2026-03-29 05:06:00')], ['down', 'down']);
date_default_timezone_set($st_tz);
$st_job = fn (int $now, array $over = []): array => bk_heartbeat_evaluate(array_merge(['heartbeat_interval' => 300, 'heartbeat_grace' => 120,
    'last_heartbeat' => date('Y-m-d H:i:s', 1000), 'heartbeat_last_result' => null, 'heartbeat_last_message' => null], $over), $now);
check('do svého limitu je úloha v pořádku', $st_job(1420)['status'], 'up');
$st_r = $st_job(4700);
check('po pauze není dole, ale neví se', [$st_r['status'], $st_r['overdue_secs'], $st_r['error']],
    ['unknown', null, 'Když se měla úloha ozvat, monitoring sám nebyl dostupný. Další hlášení čeká do ' . date('j. n. Y H:i', 5020) . '.']);
check('do dalšího hlášení i s tolerancí se čeká', [$st_job(5020)['status'], $st_job(5021)['status'], $st_job(5021)['overdue_secs']], ['unknown', 'down', 1]);
check('ohlášené selhání platí dál, pauza ho neschová', $st_job(4700, ['heartbeat_last_result' => 'fail'])['status'], 'down');
check('úloha, která mlčela už před pauzou, je dole', $st_job(4700, ['last_heartbeat' => date('Y-m-d H:i:s', 500)])['status'], 'down');
unset($GLOBALS['system_settings']);
// In the archive a job's signals are refused. Its monitor used to fall in the
// next minute after it was restored, and everybody was told.
$st_back = ['last_details' => json_encode(['restored_at' => 90000])];
$st_r = $st_job(90060, $st_back);
check('úloha po návratu z archivu dostane na hlášení celý interval', [$st_r['status'], $st_r['overdue_secs'], $st_r['error']],
    ['unknown', null, 'Když se měla úloha ozvat, byl monitor v archivu. Další hlášení čeká do ' . date('j. n. Y H:i', 90420) . '.']);
check('a když se neozve ani pak, je dole', [$st_job(90420, $st_back)['status'], $st_job(90421, $st_back)['status']], ['unknown', 'down']);
check('selhání z doby před archivem je historie', $st_job(90060, $st_back + ['heartbeat_last_result' => 'fail'])['status'], 'unknown');
check('selhání, které je ještě v limitu, platí dál',
    $st_job(1300, ['last_details' => json_encode(['restored_at' => 1200]), 'heartbeat_last_result' => 'fail'])['status'], 'down');
check('hlášení po návratu rozhoduje samo', array_map(fn (int $now): string => $st_job($now, $st_back + ['last_heartbeat' => date('Y-m-d H:i:s', 90100)])['status'],
    [90520, 90521]), ['up', 'down']);
// A run left out because of planned work. Its monitor used to fall the minute
// the window ended, and a nightly job stayed down until the next night.
$st_work = ['maintained' => [[900, 4700]]];
$st_r = $st_job(4701, $st_work);
check('úloha, která měla hlásit při údržbě, po jejím konci nespadne', [$st_r['status'], $st_r['overdue_secs'], $st_r['error']],
    ['unknown', null, 'Když se měla úloha ozvat, probíhala na monitoru údržba. Další hlášení čeká do ' . date('j. n. Y H:i', 5020) . '.']);
check('a když se neozve ani příště, je dole', [$st_job(5020, $st_work)['status'], $st_job(5021, $st_work)['status'], $st_job(5021, $st_work)['overdue_secs']],
    ['unknown', 'down', 1]);
check('úloha, která mlčela už před údržbou, je dole', $st_job(4701, $st_work + ['last_heartbeat' => date('Y-m-d H:i:s', 400)])['status'], 'down');
check('údržba po jejím hlášení nic nemění', $st_job(1400, ['maintained' => [[1100, 1150]]])['status'], 'up');
$GLOBALS['system_settings']['collection_rhythm'] = '{"at":8060,"step":60,"standstills":[[4850,8000]]}';
check('po údržbě hned stál monitoring: omluví ji obojí, jak šlo po sobě', [$st_job(8320, $st_work)['status'], $st_job(8321, $st_work)['status']], ['unknown', 'down']);
unset($GLOBALS['system_settings']);

check('doba v sekundach', bk_format_duration_secs(45), '45 s');
check('doba v minutach', bk_format_duration_secs(300), '5 min');
check('doba v hodinach', bk_format_duration_secs(7320), '2 h 2 min');
check('doba ve dnech', bk_format_duration_secs(180000), '2 d 2 h');

// Token musi byt dost dlouhy a nahodny - je to jedina autorizace endpointu.
$t1 = bk_heartbeat_generate_token();
$t2 = bk_heartbeat_generate_token();
check('token ma 48 hex znaku', strlen($t1), 48);
check_true('token je hex', (bool)preg_match('/^[0-9a-f]+$/', $t1));
check_true('dva tokeny se nerovnaji', $t1 !== $t2);

// --- Cteni metrik z hlaseni agenta ---------------------------------------
//
// Jadro pravidla projektu: chybejici hodnota je NULL, nikdy nula. U zahozenych
// paketu nebo teploty je "nula" uplne jina informace nez "agent to neposlal".
check('cislo se precte', bk_agent_num(['cpu' => 42.5], 'cpu'), 42.5);
check('cislo v retezci se precte', bk_agent_num(['cpu' => '42.5'], 'cpu'), 42.5);
check('nula je platne mereni', bk_agent_num(['fw_dropped' => 0], 'fw_dropped'), 0.0);
check('chybejici klic je NULL, ne nula', bk_agent_num([], 'cpu'), null);
check('JSON null je NULL', bk_agent_num(['cpu' => null], 'cpu'), null);
check('retezec "null" od starsiho agenta je NULL', bk_agent_num(['cpu' => 'null'], 'cpu'), null);
check('prazdny retezec je NULL', bk_agent_num(['cpu' => ''], 'cpu'), null);
check('text neni cislo', bk_agent_num(['cpu' => 'neznamo'], 'cpu'), null);
check('pole neni cislo', bk_agent_num(['cpu' => [1, 2]], 'cpu'), null);
// true by se pretypovalo na 1.0 a tvarilo se jako mereni.
check('true neni cislo', bk_agent_num(['wan_up' => true], 'wan_up'), null);
check('zaporna hodnota projde', bk_agent_num(['lte_rsrp' => -95.5], 'lte_rsrp'), -95.5);

check('celociselna varianta zaokrouhli', bk_agent_int(['x' => 41.6], 'x'), 42);
check('celociselna varianta drzi NULL', bk_agent_int([], 'x'), null);

// --- Skutecna IP navstevnika za proxy ------------------------------------
//
// Bezpecnostni funkce, takze se testuje hlavne to, co se ma ODMITNOUT.
// Kdyby se hlavicce verilo vzdy, muze si kdokoli zapsat do audit logu
// libovolnou adresu a obchazet zamykani uctu tim, ze ji bude menit.
check_true('IPv4 v rozsahu Cloudflare', bk_ip_in_cidr('104.16.5.9', '104.16.0.0/13'));
check_false('IPv4 mimo rozsah', bk_ip_in_cidr('8.8.8.8', '104.16.0.0/13'));
check_true('hranice rozsahu patri dovnitr', bk_ip_in_cidr('104.16.0.0', '104.16.0.0/13'));
check_false('adresa tesne pod rozsahem uz ne', bk_ip_in_cidr('104.15.255.255', '104.16.0.0/13'));

// Prefix, ktery nekonci na cely bajt - tady selze naivni porovnani retezcu.
check_true('prefix /22 uvnitr', bk_ip_in_cidr('103.21.247.1', '103.21.244.0/22'));
check_false('prefix /22 vne', bk_ip_in_cidr('103.21.248.1', '103.21.244.0/22'));

// IPv6 ve zkracenem zapisu - bez binarniho porovnani by neprosla.
check_true('IPv6 v rozsahu Cloudflare', bk_ip_in_cidr('2606:4700::1111', '2606:4700::/32'));
check_false('IPv6 mimo rozsah', bk_ip_in_cidr('2001:4860::8888', '2606:4700::/32'));

// Michani rodin adres je vzdy ne - jinak by IPv4 "prosla" IPv6 rozsahem.
check_false('IPv4 neprojde IPv6 rozsahem', bk_ip_in_cidr('104.16.5.9', '2606:4700::/32'));
check_false('IPv6 neprojde IPv4 rozsahem', bk_ip_in_cidr('2606:4700::1', '104.16.0.0/13'));

check_false('nesmysl misto adresy', bk_ip_in_cidr('neni-adresa', '104.16.0.0/13'));
check_false('CIDR bez lomitka', bk_ip_in_cidr('104.16.5.9', '104.16.0.0'));
check_false('zaporny prefix', bk_ip_in_cidr('104.16.5.9', '104.16.0.0/-1'));
check_false('prilis velky prefix', bk_ip_in_cidr('104.16.5.9', '104.16.0.0/33'));

// --- Escalation of unacknowledged incidents --------------------------------
//
// Escalation wakes a human, so every condition must hold literally. The stamp
// matters most: without it the same incident would be reported on every cron
// run and we would learn to ignore it like the first alert.
$inc_base = [
    'status' => 'investigating',
    'created_at' => null,
    'resolved_at' => null,
    'acknowledged_at' => null,
    'escalated_at' => null,
];
$esc_at = function (string $when) use ($now) { return date('Y-m-d H:i:s', strtotime($when, $now)); };

$r = bk_escalation_due(array_merge($inc_base, ['created_at' => $esc_at('-30 minutes')]), 15, $now);
check_true('nepřevzatý incident po lhůtě eskaluje', $r['escalate']);
check('doba čekání se počítá od vzniku', $r['waiting_secs'], 1800);

$r = bk_escalation_due(array_merge($inc_base, ['created_at' => $esc_at('-10 minutes')]), 15, $now);
check_false('před uplynutím lhůty se neeskaluje', $r['escalate']);

// Exactly at the boundary yes - the period has elapsed.
$r = bk_escalation_due(array_merge($inc_base, ['created_at' => $esc_at('-900 seconds')]), 15, $now);
check_true('přesně po lhůtě se eskaluje', $r['escalate']);

$r = bk_escalation_due(array_merge($inc_base, [
    'created_at' => $esc_at('-2 hours'),
    'acknowledged_at' => $esc_at('-100 minutes'),
]), 15, $now);
check_false('převzatý incident neeskaluje', $r['escalate']);
check('a je řečeno proč', $r['reason'], 'incident někdo převzal');

$r = bk_escalation_due(array_merge($inc_base, [
    'created_at' => $esc_at('-2 hours'),
    'escalated_at' => $esc_at('-1 hour'),
]), 15, $now);
check_false('už eskalovaný incident se neopakuje', $r['escalate']);

$r = bk_escalation_due(array_merge($inc_base, [
    'created_at' => $esc_at('-2 hours'),
    'status' => 'resolved',
]), 15, $now);
check_false('vyřešený incident neeskaluje', $r['escalate']);

$r = bk_escalation_due(array_merge($inc_base, [
    'created_at' => $esc_at('-2 hours'),
    'resolved_at' => $esc_at('-30 minutes'),
]), 15, $now);
check_false('incident s časem vyřešení neeskaluje', $r['escalate']);

// A corrupted or missing creation time: waking a human over a broken record
// is worse than doing nothing.
$r = bk_escalation_due(array_merge($inc_base, ['created_at' => null]), 15, $now);
check_false('bez času vzniku se neeskaluje', $r['escalate']);
check('a je řečeno proč', $r['reason'], 'incident nemá použitelný čas vzniku');

$r = bk_escalation_due(array_merge($inc_base, ['created_at' => $esc_at('-2 hours')]), 0, $now);
check_false('nulová lhůta eskalaci vypíná', $r['escalate']);

// Who switched the maintenance on knows about the outage. Planned for later it
// says nothing about the one that lasts now.
$esc_window = fn (int $from): array => bk_escalation_due(array_merge($inc_base, ['created_at' => $esc_at('-2 hours'), 'maintenance' => 1,
    'maintenance_start' => date('Y-m-d H:i:s', time() + $from), 'maintenance_end' => date('Y-m-d H:i:s', time() + 7200)]), 15, $now);
check('v údržbě se neeskaluje, před naplánovanou ano', [$esc_window(-60)['escalate'], $esc_window(-60)['reason'], $esc_window(3600)['escalate']],
    [false, 'monitor je v údržbě', true]);

// What a webhook's answer proves decides the stamp: `failed` is retried next
// run, `unknown` is not, because the endpoint may already have posted it and
// a retry would post it again every minute.
check('webhook: 2xx je převzetí', bk_webhook_delivery(true, 204, true), 'sent');
check('webhook: odmítnutí i přesměrování jsou selhání',
    [bk_webhook_delivery(true, 429, true), bk_webhook_delivery(true, 301, true)], ['failed', 'failed']);
check('webhook: nedosažitelný je selhání', bk_webhook_delivery(false, 0, false), 'failed');
check('webhook: bez odpovědi po odeslání celé zprávy se neví', bk_webhook_delivery(false, 0, true), 'unknown');

// --- bk_period_minutes: the period window --------------------------------
// Two periods returned a different window than their label claimed: `15m`
// returned an hour and `6h` returned 24 hours (verified in production too).
// You switched the range, the chart changed, and it showed something else.
check('15m je opravdu 15 minut', bk_period_minutes('15m'), 15);
check('1h je hodina', bk_period_minutes('1h'), 60);
check('6h je šest hodin, ne 24', bk_period_minutes('6h'), 360);
check('24h je den', bk_period_minutes('24h'), 1440);
check('7d je týden', bk_period_minutes('7d'), 10080);
check('30d je třicet dní', bk_period_minutes('30d'), 43200);
// Longer periods come from the daily rollup, not raw data - hence null.
check_true('90d jde přes denní agregaci', bk_period_minutes('90d') === null);
check_true('1y jde přes denní agregaci', bk_period_minutes('1y') === null);
check('neznámé období spadne na den', bk_period_minutes('nesmysl'), 1440);

// --- Correlations between metrics (metric_correlations) -------------------
//
// The statistics here are easy to get subtly wrong in ways that still produce
// a plausible-looking number, which is worse than producing none.
$rising = range(1, 20);
$falling = array_reverse($rising);

$r_same = bk_pearson($rising, $rising);
check('dokonalá shoda je r = 1', $r_same['r'], 1.0);
check_true('a nepřeteče přes 1 zaokrouhlením', $r_same['r'] <= 1.0);
check('opačný průběh je r = -1', bk_pearson($rising, $falling)['r'], -1.0);
check('a počítá se ze všech párů', $r_same['pairs'], 20);

// The core honesty rule of this endpoint: a series that never moves has no
// correlation to report. Zero would claim "these two are unrelated",
// which is a different - and unearned - statement.
$flat = array_fill(0, 20, 5.0);
$const = bk_pearson($rising, $flat);
check_true('konstantní řada nemá korelaci (null, ne nula)', $const['r'] === null);
check('a přizná proč', $const['reason'], 'constant');

// Too little data must not yield a coefficient either - with three points
// almost anything correlates.
$few = bk_pearson([1.0, 2.0, 3.0], [2.0, 4.0, 6.0]);
check_true('málo vzorků nedá koeficient', $few['r'] === null);
check('a řekne to', $few['reason'], 'few_samples');

// Pairs are formed only where both metrics measured something; the agent
// may report CPU and skip temperature in the same row.
$with_gaps = $rising;
$with_gaps[3] = null;
$with_gaps[7] = null;
$gapped = bk_pearson($with_gaps, $rising);
check('dvojice s chybějícím měřením se nepočítá', $gapped['pairs'], 18);
check('zbytek dá pořád dokonalou shodu', $gapped['r'], 1.0);

// A real-world shape: related but not identical.
$noisy = array_map(fn($v) => $v * 2 + (($v % 3) - 1), $rising);
$partial = bk_pearson($rising, $noisy);
check_true('zašuměná závislost vyjde vysoká, ale ne dokonalá', $partial['r'] > 0.9 && $partial['r'] < 1.0);

// Counters only grow, so their raw values correlate with everything that
// grows. The panel compares increments instead.
check('počítadlo se převádí na přírůstky', bk_counter_deltas([10.0, 12.0, 15.0]), [null, 2.0, 3.0]);
// A drop means the counter reset (reboot) - that increment is unknowable.
$reset = bk_counter_deltas([10.0, 12.0, 3.0, 5.0]);
check_true('po restartu počítadla je přírůstek neznámý, ne záporný', $reset[2] === null);
check('a další přírůstek se počítá od nové hodnoty', $reset[3], 2.0);
// A missing measurement breaks the chain: the next increment would span
// an unknown stretch of time.
$gap = bk_counter_deltas([10.0, null, 20.0, 22.0]);
check_true('po výpadku měření se přírůstek nedopočítává', $gap[2] === null);
check('a navazuje se až dalším měřením', $gap[3], 2.0);
// The check of a game server adds a row a minute next to the agent's reports.
// A row without the counter is not a gap in it, a long silence still is one.
check('řádek, který píše někdo jiný, řetěz počítadla nepřeruší',
    bk_counter_deltas_among([null, 10.0, null, null, 14.0, null, 15.0, null, 90.0], [0, 60, 120, 180, 360, 420, 660, 720, 9000]),
    [null, null, null, null, 4.0, null, 1.0, null, null]);
check('a počítadlo, které nikdo nehlásí, přírůstky nemá', bk_counter_deltas_among([null, null], [0, 60]), [null, null]);

// --- Trusted host for links in public mail (bk_trusted_link_host) ---------
//
// A confirmation mail goes to an address the requester names, so an arbitrary
// Host header must never end up in its link - that would be a signed phishing
// mail pointing at the attacker.
$allow = ['localhost', '127.0.0.1'];
check('vlastní SERVER_NAME se přijme', bk_trusted_link_host('bloodkings.eu', 'bloodkings.eu', $allow), 'bloodkings.eu');
check_true(
    'cizí Host se zahodí ve prospěch SERVER_NAME',
    bk_trusted_link_host('evil.example', 'bloodkings.eu', $allow) === 'bloodkings.eu'
);
check('povolený vývojový host projde', bk_trusted_link_host('localhost:5273', 'localhost', $allow), 'localhost:5273');
check_true(
    'host mimo allowlist i mimo SERVER_NAME se zahodí',
    bk_trusted_link_host('attacker.test', 'app.internal', $allow) === 'app.internal'
);
check_true('prázdný Host spadne na SERVER_NAME', bk_trusted_link_host('', 'bloodkings.eu', $allow) === 'bloodkings.eu');
// Case-folding: a Host differing only in case must still match SERVER_NAME,
// or the check could be dodged with BloodKings.EU.
check('velikost písmen nerozhoduje', bk_trusted_link_host('BloodKings.EU', 'bloodkings.eu', $allow), 'bloodkings.eu');
// The name before the colon matched, and in a link `bloodkings.eu:@` is a
// user name: the browser would open evil.example. Only host[:port] passes.
check('vlastní jméno s podvrženým zbytkem se zahodí', bk_trusted_link_host('bloodkings.eu:@evil.example', 'bloodkings.eu', $allow), 'bloodkings.eu');
check('port z číslic projde', bk_trusted_link_host('bloodkings.eu:8443', 'bloodkings.eu', $allow), 'bloodkings.eu:8443');

// --- Origin of the site_url setting (bk_site_origin) ------------------------
//
// The digest read site_url as the /status URL, public mails as the bare
// origin; whichever the admin typed, one set of mail links was a 404.
check('URL se /status dá origin', bk_site_origin('https://bloodkings.eu/status'), 'https://bloodkings.eu');
check('holý origin i s lomítkem zůstane', bk_site_origin('https://bloodkings.eu/'), 'https://bloodkings.eu');
check('port a velikost písmen', bk_site_origin(' HTTPS://Status.Example.cz:8443/status/ '), 'https://status.example.cz:8443');
check('bez schématu to URL není', bk_site_origin('bloodkings.eu'), '');
check('jiné schéma než http(s) ne', bk_site_origin('javascript://bloodkings.eu/%0aalert(1)'), '');
check('prázdné nastavení', bk_site_origin(''), '');

// --- R356: the password window and the sensitive settings -------------------
//
// One password covers ten minutes of the profile, 2FA, OAuth, the user
// management and the sensitive settings. A stolen session has no password.
check('heslo právě zadané platí', bk_reauth_fresh(1000, 1000), true);
check('po 599 s ještě ano', bk_reauth_fresh(1000, 1599), true);
check('po 600 s už ne', bk_reauth_fresh(1000, 1600), false);
check('bez potvrzení nic', bk_reauth_fresh(null, 1000), false);
check('čas z budoucnosti nic nedokazuje', bk_reauth_fresh(1001, 1000), false);
bk_test_load_functions(__DIR__ . '/../db.php', ['bk_settings_secret_keys', 'bk_settings_sensitive_keys']);
$rs_sens = bk_settings_sensitive_keys();
check('citlivá jsou všechna tajemství', array_values(array_diff(bk_settings_secret_keys(), $rs_sens)), []);
check('i SMTP server, site_url, OAuth client id a důvěryhodné proxy',
    array_values(array_diff(['smtp_host', 'smtp_user', 'site_url', 'oauth_google_client_id', 'trusted_proxies'], $rs_sens)), []);
// The form posts every field, so only a real change of a sensitive one asks.
$rs_cur = ['smtp_host' => 'mail.example.cz', 'smtp_port' => '587', 'smtp_pass' => 'tajne', 'site_url' => ''];
$rs_ch = fn (array $posted, array $env = []): array =>
    bk_settings_sensitive_changes($posted, $rs_cur, $rs_sens, bk_settings_secret_keys(), $env);
check('celý formulář beze změny citlivých polí heslo nechce', $rs_ch(['site_title' => 'Nový název', 'smtp_host' => 'mail.example.cz',
    'smtp_port' => '587', 'smtp_pass' => '••••••jne', 'site_url' => '', 'alert_confirm_failures' => '3']), []);
check('mezery kolem se ořežou jako při uložení', $rs_ch(['smtp_host' => ' mail.example.cz ']), []);
check('port poslaný jako číslo je tentýž', $rs_ch(['smtp_port' => 587]), []);
check('jiný SMTP server je změna', $rs_ch(['smtp_host' => 'mail.utocnik.example']), ['smtp_host']);
check('nové heslo SMTP je změna', $rs_ch(['smtp_pass' => 'jine']), ['smtp_pass']);
check('smazané heslo SMTP je změna', $rs_ch(['smtp_pass' => '']), ['smtp_pass']);
check('site_url poprvé je změna', $rs_ch(['site_url' => 'https://bloodkings.eu']), ['site_url']);
check('klíč pevně v config.php nic nemění', $rs_ch(['smtp_host' => 'jinde'], ['smtp_host']), []);

// --- LTE backup verdict (bk_lte_backup_state) -------------------------------
//
// The bug this guards: a HiLink modem's interface is "up" with no SIM in it,
// so the interface flag alone must never count as a working backup.
$v = bk_lte_backup_state(['lte_up' => true, 'lte_connected' => true, 'lte_sim_state' => 'ready']);
check_true('přihlášený modem s připravenou SIM = záloha funkční', $v['ok'] === true);

// THE regression: interface up, modem silent - that is not "working".
$v = bk_lte_backup_state(['lte_up' => true, 'lte_connected' => null, 'lte_sim_state' => null]);
check_true('rozhraní up bez slova od modemu není funkční záloha (null, ne true)', $v['ok'] === null);

check_true('žádné LTE = žádný verdikt', bk_lte_backup_state([])['ok'] === null);
check_true('rozhraní up, connected z monitoringu, SIM neznámá = funkční (901 registraci dokazuje)',
    bk_lte_backup_state(['lte_up' => true, 'lte_connected' => true, 'lte_sim_state' => null])['ok'] === true);

foreach (['no_sim', 'pin_required', 'puk_required', 'invalid'] as $bad) {
    $v = bk_lte_backup_state(['lte_up' => true, 'lte_connected' => true, 'lte_sim_state' => $bad]);
    check_true("SIM ve stavu {$bad} = nefunkční i když modem tvrdí 901", $v['ok'] === false && $v['reason'] === $bad);
    check_true("a nese text pro operátora ({$bad})", is_string($v['text']) && $v['text'] !== '');
}
// The real case from the user's Turris: PIN fine (257), yet SimStatus 4 -
// the network rejects the SIM - and the code must be in the text.
$v = bk_lte_backup_state(['lte_up' => true, 'lte_connected' => false, 'lte_sim_state' => 'invalid', 'lte_sim_status_code' => 4]);
check_true('SIM odmítnutá sítí nese SimStatus v textu', $v['reason'] === 'invalid' && str_contains($v['text'], 'SimStatus 4'));

$v = bk_lte_backup_state(['lte_up' => true, 'lte_connected' => true, 'lte_sim_state' => 'pin_required', 'lte_sim_pin_left' => 2]);
check_true('u PINu se hlásí zbývající pokusy', str_contains($v['text'], '2'));

$v = bk_lte_backup_state(['lte_up' => true, 'lte_connected' => false, 'lte_sim_state' => 'ready', 'lte_conn_code' => 902]);
check_true('SIM ok, ale modem odpojen = nefunkční', $v['ok'] === false && $v['reason'] === 'not_connected');
check_true('a stavový kód je v textu', str_contains($v['text'], '902'));

$v = bk_lte_backup_state(['lte_up' => false, 'lte_connected' => null, 'lte_sim_state' => null]);
check_true('vypnuté rozhraní = nefunkční', $v['ok'] === false && $v['reason'] === 'interface_down');

$le = fn (array $over): array => bk_lte_backup_state($over + ['lte_up' => true, 'lte_connected' => true, 'lte_sim_state' => 'ready', 'lte_internet' => false, 'lte_internet_seen' => true]);
check('záloha je v síti, ale data neprojdou', [$le([])['ok'], $le([])['reason']], [false, 'no_internet']);
check_true('operátor, u kterého ping nikdy neprošel, nic neříká', $le(['lte_internet_seen' => false])['ok'] === true);
check('SIM a registrace jsou bližší důvod', [$le(['lte_sim_state' => 'no_sim'])['reason'], $le(['lte_connected' => false])['reason']], ['no_sim', 'not_connected']);
check_true('ping přes modem je důkaz, i když modem mlčí', $le(['lte_connected' => null, 'lte_sim_state' => null, 'lte_internet' => true])['ok'] === true);

// --- WAN link verdict (bk_wan_link_state) -------------------------------------
//
// Mirrors wanLinkState() in apps/monitor/src/lib/wan-link.ts (vitest there).
check_true('bez signálu = bez verdiktu', bk_wan_link_state([])['ok'] === null);
check_true('řetězec "true" není důkaz', bk_wan_link_state(['wan_up' => 'true'])['ok'] === null);
$v = bk_wan_link_state(['wan_up' => false, 'wan_internet' => true]);
check_true('vypnuté rozhraní vyhrává nad pingem', $v['ok'] === false && $v['reason'] === 'interface_down' && str_contains((string)$v['text'], 'WAN'));
$v = bk_wan_link_state(['wan_up' => true, 'wan_internet' => false]);
check_true('nahoře bez pingu = bez internetu', $v['ok'] === false && $v['reason'] === 'no_internet' && str_contains((string)$v['text'], 'ping'));
check_true('starý agent bez wan_internet: rozhraní up = funkční', bk_wan_link_state(['wan_up' => true])['ok'] === true);
// Agents before 0.1.1 sent false for "no interface called wan at all".
check_true('starý agent na AP: wan_up=false bez protokolu i pingu = bez verdiktu', bk_wan_link_state(['wan_up' => false])['ok'] === null);
check_true('ale s protokolem je vypnuté rozhraní opravdu výpadek', bk_wan_link_state(['wan_up' => false, 'wan_proto' => 'dhcp'])['ok'] === false);
check_true('a s pingem false taky (bez protokolu)', bk_wan_link_state(['wan_up' => false, 'wan_internet' => false])['ok'] === false);
check_true('oba signály dobré = funkční', bk_wan_link_state(['wan_up' => true, 'wan_internet' => true])['ok'] === true);
check('po nepovedeném pingu nestačí, že je rozhraní nahoře: bez pingu není verdikt, ping rozhodne',
    array_map(fn (?bool $ping): ?bool => bk_wan_link_state(['wan_up' => true, 'wan_internet' => $ping, 'wan_bad_reason' => 'no_internet'])['ok'], [null, true, false]),
    [null, true, false]);
check_true('po vypnutém rozhraní stačí, že je zase nahoře', bk_wan_link_state(['wan_up' => true, 'wan_bad_reason' => 'interface_down'])['ok'] === true);

// --- PagerDuty event per status (bk_pagerduty_action) ---------------------------
//
// Everything but "down" used to be sent as "resolve": a silent agent, a lost
// WAN or a lost LTE backup CLOSED the open incident instead of paging.
foreach (['down', 'agent_offline', 'wan_lost', 'lte_backup_lost'] as $s) {
    check("{$s} pageuje", bk_pagerduty_action($s), 'trigger');
}
foreach (['up', 'agent_online', 'wan_restored', 'lte_backup_restored'] as $s) {
    check("{$s} uzavírá incident", bk_pagerduty_action($s), 'resolve');
}
foreach (['vps_warning', 'latency_degraded', 'latency_recovered', 'ssl_expiring', 'maintenance', 'config_change'] as $s) {
    check("{$s} do PagerDuty nejde", bk_pagerduty_action($s), null);
}

// --- Outage confirmation (bk_down_is_confirmed) --------------------------------
//
// One failed check is one failed check. With the confirmation at N the verdict
// waits for N in a row - the log records every failure either way.
check_true('při jedné požadované se hlásí hned', bk_down_is_confirmed(1, 1));
check_false('při třech nestačí jedna', bk_down_is_confirmed(1, 3));
check_false('ani dvě', bk_down_is_confirmed(2, 3));
check_true('třetí v řadě potvrzuje', bk_down_is_confirmed(3, 3));
check_true('a víc než dost taky', bk_down_is_confirmed(9, 3));
// Nesmyslné nastavení nesmí výpadky umlčet úplně.
check_true('nula požadovaných se chová jako jedna', bk_down_is_confirmed(1, 0));
check_true('záporná taky', bk_down_is_confirmed(1, -5));

// --- Recovery confirmation (bk_recovery_is_confirmed, bk_confirmed_status) -----
//
// The mirror of the above: with the confirmation at M an outage ends only
// after M passing checks in a row.
check_true('obnovení při jedné požadované hned', bk_recovery_is_confirmed(1, 1));
check_false('při třech nestačí jedna úspěšná', bk_recovery_is_confirmed(1, 3));
check_true('třetí úspěšná v řadě potvrzuje', bk_recovery_is_confirmed(3, 3));
check_true('nula požadovaných obnovení se chová jako jedna', bk_recovery_is_confirmed(1, 0));
check('bez potvrzení se stav mění hned', bk_confirmed_status('down', 'up', ['up', 'down'], 1, 1),
    ['status' => 'up', 'unconfirmed' => null, 'unconfirmed_recovery' => null]);
check('jedna úspěšná při dvou požadovaných výpadek drží', bk_confirmed_status('down', 'up', ['up', 'down'], 1, 2),
    ['status' => 'down', 'unconfirmed' => null, 'unconfirmed_recovery' => [1, 2]]);
check('druhá úspěšná v řadě ho ukončí', bk_confirmed_status('down', 'up', ['up', 'up', 'down'], 1, 2)['status'], 'up');
check('varování se počítá jako úspěšná kontrola', bk_confirmed_status('down', 'warning', ['warning', 'up', 'down'], 1, 2)['status'],
    'warning');
check('údržba výpadek ukončí bez čekání', bk_confirmed_status('down', 'maintenance', ['maintenance', 'down'], 1, 3)['status'],
    'maintenance');
check('výpadek dál čeká na svou řadu', bk_confirmed_status('up', 'down', ['down', 'up'], 2, 3),
    ['status' => 'up', 'unconfirmed' => [1, 2], 'unconfirmed_recovery' => null]);
check('nastavení obnovení výpadek nezdrží', bk_confirmed_status('up', 'down', ['down', 'up'], 1, 3)['status'], 'down');

// 30. 11.: BloodKings.eu, incidents #49 to #66 as runs of failed and passing
// checks, one per minute. Each pair is [failed, passing].
$bk_runs_1130 = [[1, 1], [1, 11], [2, 1], [7, 1], [2, 1], [2, 1], [31, 2], [3, 1], [51, 60]];
$bk_replay = static function (array $runs, int $failures, int $recoveries): int {
    $state = 'up';
    $recent = [];
    $incidents = 0;
    foreach ($runs as [$failed, $passing]) {
        foreach (array_merge(array_fill(0, $failed, 'down'), array_fill(0, $passing, 'up')) as $status) {
            array_unshift($recent, $status);
            $next = bk_confirmed_status($state, $status, $recent, $failures, $recoveries)['status'];
            $incidents += ($next === 'down' && $state !== 'down') ? 1 : 0;
            $state = $next;
        }
    }
    return $incidents;
};
check('30. 11. bez potvrzení: devět incidentů', $bk_replay($bk_runs_1130, 1, 1), 9);
check('jen potvrzení výpadku dvěma: sedm', $bk_replay($bk_runs_1130, 2, 1), 7);
check('výpadek dvěma a obnovení třemi: jeden', $bk_replay($bk_runs_1130, 2, 3), 1);

// --- Alert colour class (bk_alert_color_class) ---------------------------------
//
// The Discord embed used to be green for "up" and red for everything else, so
// a recovered WAN link and an expiring certificate looked like outages.
foreach (['up', 'agent_online', 'wan_restored', 'lte_backup_restored', 'latency_recovered'] as $s) {
    check("{$s} je zelené", bk_alert_color_class($s), 'good');
}
foreach (['maintenance', 'vps_warning', 'latency_degraded', 'ssl_expiring', 'quiet_hours'] as $s) {
    check("{$s} je oranžové", bk_alert_color_class($s), 'warn');
}
foreach (['down', 'agent_offline', 'wan_lost', 'lte_backup_lost'] as $s) {
    check("{$s} je červené", bk_alert_color_class($s), 'bad');
}

// --- Notify on a status change? (bk_should_notify_status_change) ----------------
//
// The end of a planned window is not a recovery - but only when nothing was
// open. An outage that started BEFORE the window still has to be closed and
// announced, otherwise the incident stays open and escalates while the
// service runs.
check_false('konec ohlášené údržby mlčí', bk_should_notify_status_change('maintenance', 'up', false));
check_true('ale s otevřeným incidentem je to skutečné obnovení', bk_should_notify_status_change('maintenance', 'up', true));
check_true('výpadek během údržby se hlásí', bk_should_notify_status_change('maintenance', 'down', false));
check_true('běžný výpadek se hlásí', bk_should_notify_status_change('up', 'down', false));
check_true('běžné obnovení se hlásí', bk_should_notify_status_change('down', 'up', false));
check_true('začátek údržby se hlásí', bk_should_notify_status_change('up', 'maintenance', false));
// One table for every writer (owner, 30 Oct). The first check of a new
// monitor, or an agent that comes back, is no recovery - unless an incident
// is open: then the notice is what closes it (R160, R162).
check_false('první kontrola nového monitoru (unknown -> up) mlčí', bk_should_notify_status_change('unknown', 'up', false));
check_true('unknown -> up s otevřeným incidentem je obnovení', bk_should_notify_status_change('unknown', 'up', true));
check_true('unknown -> down se hlásí', bk_should_notify_status_change('unknown', 'down', false));
check_false('neznámý stav nikoho nebudí', bk_should_notify_status_change('up', 'unknown', true));
check_false('beze změny stavu se nic nehlásí', bk_should_notify_status_change('down', 'down', true));
check_true('obnovení z varování se hlásí', bk_should_notify_status_change('warning', 'up', false));

// --- SSL expiry warning latch (bk_ssl_alert_due) -------------------------------
$now = 1_800_000_000;
check_true('uvnitř okna a nikdy nevarováno = varovat', bk_ssl_alert_due(10, 14, 0, $now));
check_false('mimo okno = nevarovat', bk_ssl_alert_due(20, 14, 0, $now));
check_true('práh z nastavení, ne pevných 14 dní', bk_ssl_alert_due(20, 30, 0, $now));
check_false('varováno před hodinou = mlčet', bk_ssl_alert_due(10, 14, $now - 3600, $now));
check_true('varováno před 25 hodinami = znovu', bk_ssl_alert_due(10, 14, $now - 90000, $now));
check_false('prošlý certifikát řeší výpadek, ne varování', bk_ssl_alert_due(-1, 14, 0, $now));
check_true('poslední den je ještě varování', bk_ssl_alert_due(0, 14, 0, $now));

// --- SMTP encryption (bk_smtp_encryption) ---------------------------------------
// The values PHPMailer's ENCRYPTION_SMTPS and ENCRYPTION_STARTTLS stand for. Its
// auto-upgrade is what would turn "none" into STARTTLS anyway, so it goes off too.
check('SMTP: SSL', bk_smtp_encryption('ssl'), ['ssl', true]);
check('SMTP: STARTTLS', bk_smtp_encryption('tls'), ['tls', true]);
check('SMTP: bez zabezpečení nic nezkouší', bk_smtp_encryption('none'), ['', false]);
check('SMTP: neznámá hodnota šifruje', bk_smtp_encryption(''), ['tls', true]);

// --- Notices of an agent's report in a maintenance window (bk_maintenance_hold) --
$mh_lost = ['wan_lost', 'WAN pryč'];
$mh_back = ['wan_restored', 'WAN zpět'];
check('v okně nejde nic ven a problém se drží', bk_maintenance_hold([$mh_lost], [], true), ['send' => [], 'held' => ['wan_lost' => $mh_lost]]);
check('problém a jeho obnovení v okně se vyruší', bk_maintenance_hold([$mh_back], ['wan_lost' => $mh_lost], true), ['send' => [], 'held' => []]);
check('obnovení alertu z doby před oknem se drží', bk_maintenance_hold([$mh_back], [], true), ['send' => [], 'held' => ['wan_restored' => $mh_back]]);
check('a vyruší se, když se problém vrátí', bk_maintenance_hold([$mh_lost], ['wan_restored' => $mh_back], true), ['send' => [], 'held' => []]);
check('prahy se nedrží', bk_maintenance_hold([['vps_warning', 'CPU'], ['conntrack_full', 'plno']], [], true), ['send' => [], 'held' => []]);
$mh_disk_a = ['storage_failing', 'Disk A'];
$mh_disk_b = ['storage_failing', 'Disk B'];
$mh_hot = fn (string $disk): array => ['storage_warning', "Disk {$disk} má 71 °C", "temp:{$disk}"];
$mh_cool = fn (string $disk): array => ['storage_recovered', "Disk {$disk} zchladl", "temp:{$disk}"];
$mh_disks = bk_maintenance_hold([$mh_disk_a, $mh_disk_b, $mh_hot('C'), $mh_hot('D')], [], true)['held'];
$mh_after = fn (array $pending, array $held): array => array_values((array)bk_maintenance_hold($pending, $held, true)['held']);
check('každý disk má svou položku', array_values($mh_disks), [$mh_disk_a, $mh_disk_b, $mh_hot('C'), $mh_hot('D')]);
check('jeden disk zchladl: zmizí jen varování o něm', $mh_after([$mh_cool('C')], $mh_disks), [$mh_disk_a, $mh_disk_b, $mh_hot('D')]);
check('zchladl disk, o kterém se vědělo už před oknem: řekne se to po něm', $mh_after([$mh_cool('E')], $mh_disks),
    [$mh_disk_a, $mh_disk_b, $mh_hot('C'), $mh_hot('D'), $mh_cool('E')]);
check('a vyruší se, když se v okně znovu rozpálí', $mh_after([$mh_hot('E')], bk_maintenance_hold([$mh_cool('E')], [], true)['held']), []);
$mh_smart = ['storage_recovered', 'Disk A je podle SMART opět v pořádku', null];
check('selhání SMART se jeho koncem neruší, jdou ven oboje', $mh_after([$mh_smart], [$mh_disk_a]), [$mh_disk_a, $mh_smart]);
check('co podržela starší verze, nemá předmět a zůstane', $mh_after([$mh_cool('C')], ['storage_warning:x' => ['storage_warning', 'x']]), [['storage_warning', 'x'], $mh_cool('C')]);
check('agent se vrátil v okně: řekne se to po něm', $mh_after([['agent_online', 'zase hlásí']], []), [['agent_online', 'zase hlásí']]);
check('po okně jde ven, co zbylo, před tím, co přineslo hlášení', bk_maintenance_hold([$mh_back], ['wan_lost' => $mh_lost], false), ['send' => [$mh_lost, $mh_back], 'held' => null]);
check('mimo okno se nic nemění', bk_maintenance_hold([$mh_lost], [], false), ['send' => [$mh_lost], 'held' => null]);

// --- Is the window running now (is_in_maintenance) ------------------------------
$im_at = fn (int $offset): string => date('Y-m-d H:i:s', time() + $offset);
check_false('vypnutá údržba neplatí ani s oknem', is_in_maintenance(['maintenance' => 0, 'maintenance_start' => $im_at(-60), 'maintenance_end' => $im_at(60)]));
check_true('bez okna platí, dokud ji někdo nevypne', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => null, 'maintenance_end' => null]));
check_true('okno, ve kterém jsme', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => $im_at(-60), 'maintenance_end' => $im_at(60)]));
check_false('okno, které teprve začne', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => $im_at(3600), 'maintenance_end' => $im_at(7200)]));
check_false('okno, které skončilo', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => $im_at(-7200), 'maintenance_end' => $im_at(-3600)]));
check_false('jen začátek v budoucnu ještě neplatí', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => $im_at(3600), 'maintenance_end' => null]));
check_true('jen začátek v minulosti platí', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => $im_at(-60), 'maintenance_end' => '']));
check_true('jen konec v budoucnu platí', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => null, 'maintenance_end' => $im_at(60)]));
check_false('jen konec v minulosti už neplatí', is_in_maintenance(['maintenance' => 1, 'maintenance_start' => null, 'maintenance_end' => $im_at(-60)]));

// --- Expired maintenance window (bk_maintenance_window_expired) -----------------
$now = strtotime('2026-09-07 12:00:00');
check_true('okno s koncem v minulosti vypršelo', bk_maintenance_window_expired(['maintenance' => 1, 'maintenance_end' => '2026-09-07 11:00:00'], $now));
check_false('okno s koncem v budoucnu běží', bk_maintenance_window_expired(['maintenance' => 1, 'maintenance_end' => '2026-09-07 13:00:00'], $now));
check_false('bez konce = ruční údržba, nikdy nevyprší', bk_maintenance_window_expired(['maintenance' => 1, 'maintenance_end' => null], $now));
check_false('vypnutá údržba nemá co vypršet', bk_maintenance_window_expired(['maintenance' => 0, 'maintenance_end' => '2026-09-07 11:00:00'], $now));
check_false('řetězcová "1" bez konce', bk_maintenance_window_expired(['maintenance' => '1', 'maintenance_end' => ''], $now));
check_true('řetězcová "1" s prošlým koncem', bk_maintenance_window_expired(['maintenance' => '1', 'maintenance_end' => '2026-09-06 11:00:00'], $now));
check_false('nečitelný konec nevypršel', bk_maintenance_window_expired(['maintenance' => 1, 'maintenance_end' => 'nesmysl'], $now));

// --- Periods on the backup link (bk_pair_link_periods) -------------------------
$w = 1000; $now = 5000;
$r = bk_pair_link_periods([], $w, $now);
check('bez událostí = žádná období', count($r['periods']), 0);
check('a nula sekund', $r['seconds'], 0);
$r = bk_pair_link_periods([['wan_lost', 2000], ['wan_restored', 2600]], $w, $now);
check('výpadek a obnovení = jedno období', count($r['periods']), 1);
check('délka je rozdíl časů', $r['seconds'], 600);
check_true('uzavřené období není otevřené', $r['open'] === false);
$r = bk_pair_link_periods([['wan_lost', 4000]], $w, $now);
check_true('výpadek bez obnovení běží do teď', $r['open'] === true && $r['periods'][0]['to'] === null);
check('a počítá se do teď', $r['seconds'], 1000);
$r = bk_pair_link_periods([['wan_restored', 1500]], $w, $now);
check('obnovení bez výpadku = výpadek před oknem, počítá se od začátku okna', $r['seconds'], 500);
check_true('a začátek je neznámý (null), ne vymyšlený', $r['periods'][0]['from'] === null);
$r = bk_pair_link_periods([['wan_lost', 500], ['wan_restored', 1200]], $w, $now);
check('období přesahující začátek okna se ořízne na okno', $r['seconds'], 200);
$r = bk_pair_link_periods([['wan_lost', 2000], ['wan_lost', 2100], ['wan_restored', 2500]], $w, $now);
check('dvojí výpadek za sebou se nepočítá dvakrát', count($r['periods']), 1);
check('a měří se od prvního', $r['seconds'], 500);

// An outage that started before the window and never ended: its events are
// outside the query, so without the seed the answer was "nikdy".
$r = bk_pair_link_periods([], $w, $now, 200);
check_true('výpadek z doby před oknem stále běží', $r['open'] === true);
check('a počítá se od začátku okna do teď', $r['seconds'], $now - $w);
check('začátek zůstává skutečný, ne oříznutý', $r['periods'][0]['from'], 200);
$r = bk_pair_link_periods([['wan_restored', 1400]], $w, $now, 200);
check('obnovení uvnitř okna ho ukončí', $r['seconds'], 400);
check_true('a už není otevřený', $r['open'] === false);
$r = bk_pair_link_periods([['wan_restored', 1400], ['wan_lost', 4000]], $w, $now, 200);
check('po obnovení může začít další výpadek', count($r['periods']), 2);
check('a sečtou se obě období', $r['seconds'], 400 + ($now - 4000));

// --- Typed agent input (bk_agent_str / bk_agent_bool) --------------------------
check('řetězec se ořízne a zkrátí', bk_agent_str(['h' => '  abc  '], 'h', 2), 'ab');
check_true('pole místo řetězce = null (ne TypeError v trim)', bk_agent_str(['h' => ['x']], 'h') === null);
check_true('"null" od starého agenta = null', bk_agent_str(['h' => 'null'], 'h') === null);
check_true('bool = null', bk_agent_str(['h' => true], 'h') === null);
check('číslo se vrátí jako řetězec', bk_agent_str(['h' => 12], 'h'), '12');
check('porty: jen celá čísla 1-65535, každé jednou a seřazená',
    bk_agent_ports(['ports' => [443, '<img src=x onerror=alert(1)>', '22', 0, 70000, 443, 3.5, '8a', -1, ['x'], null, true]]), [22, 443]);
check('porty: chybějící klíč, null nebo řetězec místo seznamu = neví se, prázdný seznam = nic neposlouchá',
    [bk_agent_ports([]), bk_agent_ports(['ports' => null]), bk_agent_ports(['ports' => '22, 80']), bk_agent_ports(['ports' => []])], [null, null, null, []]);
check_true('true/false projdou', bk_agent_bool(['a' => true], 'a') === true && bk_agent_bool(['a' => false], 'a') === false);
check_true('1/0 a "1"/"0"', bk_agent_bool(['a' => 1], 'a') === true && bk_agent_bool(['a' => '0'], 'a') === false);
check_true('"false" je false, ne true jako u (bool)', bk_agent_bool(['a' => 'false'], 'a') === false);
check_true('pole, null a "maybe" = null', bk_agent_bool(['a' => []], 'a') === null && bk_agent_bool(['a' => null], 'a') === null && bk_agent_bool(['a' => 'maybe'], 'a') === null);

// --- Web check verdict (bk_http_verdict) -----------------------------------
// The body keyword used to be measured and ignored: a suspended-hosting page
// served with 200 stayed green, although the form promises an outage.
/** The verdict over a page of one piece, with the text it must hold and the one it must not. */
$hv = function (int $code, ?string $expected = null, ?string $forbidden = null): array {
    $page = bk_page_to_read($expected, $forbidden);
    bk_page_piece($page, '<h1>Blood Kings</h1>');
    return array_values(bk_http_verdict($code, $page));
};
check('200 bez hledaného textu je up', $hv(200), ['up', null]);
check('200 s nalezeným textem je up', $hv(200, 'Blood Kings'), ['up', null]);
check('200 bez očekávaného textu je výpadek a chyba ho jmenuje', $hv(200, 'Blood Queens'), ['down', 'Stránka odpověděla HTTP 200, ale neobsahuje očekávaný text „Blood Queens“']);
check('prázdný nebo mezerový text se nehledá', [$hv(200, '  ', '  '), $hv(200, '', '')], [['up', null], ['up', null]]);
check('3xx s nalezeným textem je up', $hv(301, 'Blood Kings'), ['up', null]);
check('503 je výpadek i s nalezeným textem a hlásí HTTP kód', $hv(503, 'Blood Kings'), ['down', 'HTTP status kód: 503']);
check('503 hlásí HTTP kód, ne chybějící ani nežádoucí text', [$hv(503, 'Blood Queens'), $hv(503, null, 'Blood Kings')], array_fill(0, 2, ['down', 'HTTP status kód: 503']));
check('žádná odpověď je výpadek', $hv(0)[0], 'down');
check('200 s nežádoucím textem je výpadek a chyba ho jmenuje', $hv(200, null, 'Blood Kings'), ['down', 'Stránka odpověděla HTTP 200, ale obsahuje nežádoucí text „Blood Kings“']);
check('i když na stránce je očekávaný text, nebo když tam chybí', [$hv(200, 'Blood', 'Kings')[1], $hv(200, 'Queens', 'Kings')[1]], array_fill(0, 2, 'Stránka odpověděla HTTP 200, ale obsahuje nežádoucí text „Kings“'));
check('stránka bez nežádoucího textu je up, i s očekávaným', [$hv(200, null, 'Account Suspended'), $hv(200, 'Kings', 'Account Suspended')], [['up', null], ['up', null]]);

// --- A page is read in pieces and not kept (bk_page_piece) -----------------
// One endless page used to fill PHP's memory, and every monitor after it in
// the run went unchecked.
$pg_read = function (string $text, array $pieces, string $unwanted = ''): array {
    $page = bk_page_to_read($text, $unwanted);
    $on = [];
    $kept = 0;
    foreach ($pieces as $piece) {
        $on[] = bk_page_piece($page, $piece);
        $kept = max($kept, strlen($page['tail']));
    }
    return [$page['found'], $on, $kept, $page['spoiled']];
};
check('text v jednom kusu', $pg_read('Blood Kings', ['<h1>Blood Kings</h1>'])[0], true);
check('text přes hranici dvou i tří kusů',
    [$pg_read('Blood Kings', ['<h1>Blood Ki', 'ngs</h1>'])[0], $pg_read('Blood Kings', ['<h1>Blo', 'od K', 'ings</h1>'])[0]], [true, true]);
check('jednoznakový text a text delší než kusy', [$pg_read('K', ['bloo', 'dK'])[0], $pg_read('abcdef', ['ab', 'cd', 'ef'])[0]], [true, true]);
check('text se porovnává přesně, jak ho admin zadal', $pg_read('Blood Kings', ['<h1>blood kings</h1>'])[0], false);
check('kusy, které na sebe nenavazují, text neudělají', $pg_read('Blood Kings', ['Blood', 'x', 'Kings'])[0], false);
$pg_mb = str_repeat('x', 1048576);
check('bez hledaného textu se po dvou MB přestane číst', $pg_read('', [$pg_mb, $pg_mb, $pg_mb])[1], [true, false, false]);
check('nenalezený text se hledá až do konce stránky, ze které se nic nedrží', $pg_read('Kings', [$pg_mb, $pg_mb, $pg_mb]), [false, [true, true, true], 4, false]);
check('nalezený text čtení ukončí, jakmile jsou dva MB pryč',
    $pg_read('Kings', ['Kings', $pg_mb, $pg_mb, $pg_mb])[1], [true, true, false, false]);
check('a text až za dvěma MB se najde', $pg_read('Kings', [$pg_mb, $pg_mb, $pg_mb, 'Blood Kings']), [true, [true, true, true, false], 4, false]);
$pg_bad = 'Account Suspended';
check('nežádoucí text v jednom kusu i přes hranici dvou a tří', [$pg_read('', ["<h1>{$pg_bad}</h1>"], $pg_bad)[3], $pg_read('', ['Account Sus', 'pended'], $pg_bad)[3], $pg_read('', ['Acc', 'ount Suspend', 'ed'], $pg_bad)[3]], [true, true, true]);
check('konec kusu se drží podle delšího z obou textů', [$pg_read('Kings', ['Kings Account Suspende', 'd'], $pg_bad)[3], $pg_read($pg_bad, ['Account Suspende', 'd'], 'K')[0]], [true, true]);
check('nežádoucí text se porovnává přesně a z kusů, které nenavazují, nevznikne', [$pg_read('', ['account suspended'], $pg_bad)[3], $pg_read('', ['Account ', 'x', 'Suspended'], $pg_bad)[3]], [false, false]);
check('jakmile se najde, dál se nečte, ani když očekávaný ještě chybí', [$pg_read('', ['x', $pg_bad], $pg_bad)[1], $pg_read('Kings', ['x', $pg_bad], $pg_bad)[1]], [[true, false], [true, false]]);
check('hledá se, i když se očekávaný už našel, a ten zůstane nalezený', $pg_read('Kings', ['Kings', $pg_bad], $pg_bad), [true, [true, false], 16, true]);
check('bez očekávaného textu se hledá v prvních dvou MB', $pg_read('', [$pg_mb, $pg_mb], $pg_bad)[1], [true, false]);

// What the form refuses: with these two texts the page could never be up.
$pt_clash = 'Text, který na stránce být nesmí, je částí toho, který na ní být musí. Stránka by byla pořád ve výpadku.';
check('nežádoucí text, který je v očekávaném, se odmítne', [bk_page_texts_refused('Blood Kings', 'Blood Kings'), bk_page_texts_refused('Blood Kings', 'Kings')], [$pt_clash, $pt_clash]);
check('naopak to jde, a jde i jen jeden nebo žádný', [bk_page_texts_refused('Blood', 'Blood Kings je v údržbě'), bk_page_texts_refused('Blood', 'Error'), bk_page_texts_refused('Blood', null),
    bk_page_texts_refused(null, 'Error'), bk_page_texts_refused(null, null)], array_fill(0, 5, null));
$pt_long = 'Text hledaný na stránce může mít nejvýš 255 znaků.';
check('délka se počítá ve znacích, u obou stejně', array_map(fn (int $n): array => [bk_page_texts_refused(str_repeat('ž', $n), null), bk_page_texts_refused(null, str_repeat('ž', $n))], [255, 256]), [[null, null], [$pt_long, $pt_long]]);

// --- A failed check measured no response time (check_socket) ---------------
// Every failed check returned response_time 0 and cron logged it: each outage
// was a 0 ms point in the latency charts, the fastest answer on screen. The
// port is bound and released first, so nothing listens on it.
// The other way round, a measured answer is never 0 either: the column is
// whole ms, and a port on the same machine answers in a fraction of one,
// which round() made 0 - the value every reader skips as unmeasured.
bk_test_load_functions(__DIR__ . '/../db.php', ['bk_response_ms']);
$rt_srv = stream_socket_server('tcp://127.0.0.1:0', $rt_errno, $rt_errstr);
$rt_port = $rt_srv ? (int)substr(strrchr((string)stream_socket_get_name($rt_srv, false), ':'), 1) : 0;
check_true('volný port pro test se našel', $rt_port > 0);
$rt_up = check_socket('127.0.0.1', $rt_port, 1);
check('otevřený port na tomtéž stroji má naměřenou odezvu aspoň 1 ms, ne 0',
    [$rt_up['status'], is_int($rt_up['response_time']) && $rt_up['response_time'] >= 1], ['up', true]);
check('port napsaný v cíli platí, i když sloupec říká jiný', check_socket("127.0.0.1:{$rt_port}", 1, 1)['status'], 'up');
if ($rt_srv) {
    fclose($rt_srv);
}
$rt_down = check_socket('127.0.0.1', $rt_port, 1);
check('zavřený port je výpadek bez naměřené odezvy, ne 0 ms',
    [$rt_down['status'], array_key_exists('response_time', $rt_down) ? $rt_down['response_time'] : 'chybí'], ['down', null]);
check_true('a chyba jmenuje port, na který se šlo', str_starts_with((string)check_socket("127.0.0.1:{$rt_port}", 1, 1)['error'], "Port {$rt_port} "));
// The address stood in front of the port without brackets, so everything after
// its first colon was taken for the port and it was down from the start.
$rt_six = @stream_socket_server('tcp://[::1]:0');
if ($rt_six) {
    $rt_six_port = (int)substr(strrchr((string)stream_socket_get_name($rt_six, false), ':'), 1);
    check('port na adrese IPv6, bez závorek, v závorkách i s portem v cíli', [check_socket('::1', $rt_six_port, 1)['status'],
        check_socket('[::1]', $rt_six_port, 1)['status'], check_socket("[::1]:{$rt_six_port}", 1, 1)['status']], ['up', 'up', 'up']);
    fclose($rt_six);
} else {
    echo "  (na tomhle stroji není IPv6, připojení na ni se nezkouší)\n";
}
check('odezva do monitor_logs: kladná pod 1 ms je 1 ms, jinak celé ms',
    [bk_response_ms(0.3), bk_response_ms('0.3'), bk_response_ms(0.5), bk_response_ms(1.4), bk_response_ms('18.6'), bk_response_ms(212)],
    [1, 1, 1, 1, 19, 212]);
check('nic, nula, záporná nebo nečíselná hodnota je NULL, ne 0 ms',
    [bk_response_ms(null), bk_response_ms(0), bk_response_ms('0.0'), bk_response_ms(-2), bk_response_ms('null'),
     bk_response_ms(''), bk_response_ms(true), bk_response_ms([5]), bk_response_ms(INF), bk_response_ms(NAN)],
    array_fill(0, 10, null));
// A probe times an 'up' result after the answer arrived, so its 0 is an
// answer under 1 ms that the probe truncated, not a failed check's 0.
check('nula u odpovědi, která přišla, je 1 ms; záporná ani nečíselná pořád NULL',
    [bk_response_ms(0, true), bk_response_ms('0', true), bk_response_ms(0.4, true), bk_response_ms(150, true),
     bk_response_ms(null, true), bk_response_ms(-2, true), bk_response_ms('null', true)],
    [1, 1, 1, 150, null, null, null]);

// --- monitors.last_details as an array (bk_monitor_details) ----------------
// 44 readers decoded the column inline in idioms that disagreed on a missing
// column, NULL, '' and broken JSON ($md_idioms below). The helper answers []
// for all four, and each reader (??, isset, empty, truthiness or an is_array
// guard) reads that [] as it read what the old idiom gave.
$md_cases = [
    'chybí sloupec' => [],
    'NULL' => ['last_details' => null],
    'prázdný řetězec' => ['last_details' => ''],
    'rozbitý JSON' => ['last_details' => '{"cpu": 12'],
];
$md_object = ['last_details' => '{"cpu":12.5,"agent_last_seen":1767225600,"wan_up":true}'];
check('bez sloupce, NULL, prázdný i rozbitý JSON je prázdné pole',
    array_map('bk_monitor_details', array_values($md_cases)), [[], [], [], []]);
check('objekt i seznam se dekódují celé, prázdný objekt je prázdné pole',
    [bk_monitor_details($md_object), bk_monitor_details(['last_details' => '[1,2]']), bk_monitor_details(['last_details' => '{}'])],
    [['cpu' => 12.5, 'agent_last_seen' => 1767225600, 'wan_up' => true], [1, 2], []]);
// JSON that is no object or list was never written (every writer encodes an
// array); a reader that indexed it would have read nothing anyway.
check('JSON skalár nebo nula není detail',
    [bk_monitor_details(['last_details' => '"text"']), bk_monitor_details(['last_details' => '0']),
     bk_monitor_details(['last_details' => 'null']), bk_monitor_details(['id' => 1, 'last_details' => 42])],
    [[], [], [], []]);
$md_idioms = [
    "?? '{}'" => fn (array $r) => json_decode($r['last_details'] ?? '{}', true),
    "?? ''" => fn (array $r) => json_decode($r['last_details'] ?? '', true),
    '(string)' => fn (array $r) => json_decode((string)($r['last_details'] ?? ''), true),
    'ternár' => fn (array $r) => ($r['last_details'] ?? null) ? json_decode($r['last_details'], true) : null,
    '!empty' => fn (array $r) => !empty($r['last_details']) ? json_decode($r['last_details'], true) : [],
    '?: []' => fn (array $r) => json_decode($r['last_details'] ?? '', true) ?: [],
];
$md_read = fn ($d) => [$d['cpu'] ?? null, isset($d['agent_last_seen']), empty($d['wan_up']), (bool)$d, is_array($d) ? $d : []];
$md_differs = [];
foreach ($md_idioms as $md_name => $md_decode) {
    foreach ($md_cases + ['prázdný objekt' => ['last_details' => '{}'], 'objekt' => $md_object] as $md_case => $md_row) {
        if ($md_read($md_decode($md_row)) !== $md_read(bk_monitor_details($md_row))) {
            $md_differs[] = $md_name . ' / ' . $md_case;
        }
    }
}
check('čtenáři (??, isset, empty, pravdivost, is_array) vidí totéž co dřív', $md_differs, []);
// This guards decodes of a monitor row; a reader that fetches the bare
// column with fetchColumn() decodes that string where it reads it. index.php,
// the one exception (it kept a NULL for bk_get_network_insights()), is an old
// address since D1.
$md_inline = [];
foreach (glob(__DIR__ . '/../*.php') ?: [] as $md_file) {
    foreach (file($md_file) ?: [] as $md_line) {
        if (preg_match('/json_decode\([^;]*last_details/', $md_line)) {
            $md_inline[] = basename($md_file);
        }
    }
}
check('řádek monitoru dekóduje last_details jen přes bk_monitor_details()', $md_inline, []);

// --- Agent backup verdict (bk_agent_backup_says_up) ------------------------
// The fallback turned real outages green: a web with the agent listing 443,
// agent data 50 minutes old, and any monitored process vouching for TeamSpeak.
$now = 1800000000;
$all_ports = ['agent_last_seen' => $now - 60, 'ports' => [80, 443, 9987, 10011, 25565], 'missing_processes' => []];
check_false('web agent nikdy nezachrání (nginx na 443 s mrtvým PHP je výpadek)',
    bk_agent_backup_says_up('web', $all_ports, ['target' => 'https://x.cz'], $now));
check_false('port monitor agent nezachrání', bk_agent_backup_says_up('port', $all_ports, ['port' => 80], $now));
check_true('TeamSpeak s voice portem v čerstvém hlášení je up',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 60, 'ports' => [9987]], ['target' => 'ts.x.cz', 'port' => 10011], $now));
check_false('naslouchající ServerQuery port za TeamSpeak neručí, jen hlasový (R345)',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 60, 'ports' => [10011]], ['target' => 'ts.x.cz', 'port' => 10011], $now));
check_true('voice port se bere z cíle host:port',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 60, 'ports' => [9988]], ['target' => 'ts.x.cz:9988'], $now));
check_true('Docker agent hlásí po 300 s, hlášení staré 6 minut ještě platí',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 360, 'ports' => [9987]], ['target' => 'ts.x.cz'], $now));
check_false('hlášení staré 20 minut nic nedokazuje',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 1200, 'ports' => [9987]], ['target' => 'ts.x.cz'], $now));
$GLOBALS['system_settings']['collection_rhythm'] = json_encode(['standstills' => [[$now - 1100, $now - 200]]]);
check_true('dvacet minut staré hlášení platí, když patnáct z nich stál monitoring sám',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 1200, 'ports' => [9987]], ['target' => 'ts.x.cz'], $now));
unset($GLOBALS['system_settings']);
check_false('agent, který nikdy nehlásil, nic nedokazuje',
    bk_agent_backup_says_up('minecraft', ['ports' => [25565]], ['port' => 25565], $now));
check_true('Minecraft s portem v čerstvém hlášení je up',
    bk_agent_backup_says_up('minecraft', ['agent_last_seen' => $now - 30, 'ports' => ['25565']], ['port' => 25565], $now));
check_false('cizí port Minecraft nezachrání',
    bk_agent_backup_says_up('minecraft', ['agent_last_seen' => $now - 30, 'ports' => [80]], ['port' => 25565], $now));
check('minecraft: port napsaný v cíli platí místo toho ve sloupci', array_map(fn (int $open): bool => bk_agent_backup_says_up('minecraft',
    ['agent_last_seen' => $now - 30, 'ports' => [$open]], ['target' => 'mc.x.cz:25570', 'port' => 25565], $now), [25570, 25565]), [true, false]);
check_true('běžící ts3server v čerstvém hlášení je up',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 60, 'ports' => [], 'missing_processes' => []], ['target' => 'ts.x.cz', 'monitored_processes' => 'ts3server, nginx'], $now));
check_false('chybějící ts3server není up',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 60, 'ports' => [], 'missing_processes' => ['ts3server']], ['target' => 'ts.x.cz', 'monitored_processes' => 'ts3server'], $now));
check_false('běžící nginx neručí za TeamSpeak',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 60, 'ports' => [], 'missing_processes' => []], ['target' => 'ts.x.cz', 'monitored_processes' => 'nginx'], $now));
$bk_unread = ['agent_last_seen' => $now - 60, 'ports' => [], 'missing_processes' => [], 'processes_unknown_since' => $now - 60];
check('nepřečtený seznam procesů za TeamSpeak neručí, port ano', [
    bk_agent_backup_says_up('teamspeak', $bk_unread, ['target' => 'ts.x.cz', 'monitored_processes' => 'ts3server'], $now),
    bk_agent_backup_says_up('teamspeak', ['ports' => [9987]] + $bk_unread, ['target' => 'ts.x.cz', 'monitored_processes' => 'ts3server'], $now),
    bk_agent_backup_says_up('teamspeak', ['processes_unknown_since' => null] + $bk_unread, ['target' => 'ts.x.cz', 'monitored_processes' => 'ts3server'], $now),
], [false, true, true]);
check_false('rozbitá data agenta nic nedokazují',
    bk_agent_backup_says_up('teamspeak', ['agent_last_seen' => $now - 60, 'ports' => 'x'], ['target' => 'ts.x.cz'], $now));

// --- An unread list of processes is not a list of nothing --------------------
// `[]` from a failed `ps` counted as "none of the watched processes runs" and
// took a healthy server DOWN until the next good report.
check('seznam bez jediného jména je nepřečtený', array_map('bk_agent_process_names', [
    [], ['processes' => null], ['processes' => []], ['processes' => [null]], ['processes' => ['', ' ']], ['processes' => 'sshd'], ['processes' => [['sshd']]],
]), array_fill(0, 7, null));
check('co jméno má, to se čte', bk_agent_process_names(['processes' => ['sshd', null, '', 'tmux: server', 42]]), ['sshd', 'tmux: server', '42']);
$wp_old = fn (array $missing, ?int $since = null): array => ['missing_processes' => $missing, 'processes_unknown_since' => $since];
check('přečtený seznam řekne, co chybí, a neznámo skončí', [
    bk_watched_processes('nginx, mysqld', ['nginx', 'sshd'], $wp_old([], $now - 600), $now),
    bk_watched_processes('nginx, mysqld', ['nginx', 'mysqld'], $wp_old(['mysqld'], $now - 600), $now),
], [['missing' => ['mysqld'], 'unknown_since' => null], ['missing' => [], 'unknown_since' => null]]);
check('nepřečtený seznam nic nemění: co chybělo, chybí, co běželo, za chybějící se neprohlásí', [
    bk_watched_processes('nginx, mysqld', null, $wp_old(['mysqld']), $now),
    bk_watched_processes('nginx, mysqld', null, $wp_old([]), $now),
], [['missing' => ['mysqld'], 'unknown_since' => $now], ['missing' => [], 'unknown_since' => $now]]);
check('odkdy seznam chybí, se drží', bk_watched_processes('nginx', null, $wp_old([], $now - 600), $now)['unknown_since'], $now - 600);
check('proces, který už nikdo nehlídá, se nepřenáší', bk_watched_processes('nginx', null, $wp_old(['mysqld']), $now)['missing'], []);
// Details of an older version do not say whether their list was read.
check('z údajů starší verze se nepřenáší nic', [
    bk_watched_processes('nginx', null, ['missing_processes' => ['nginx']], $now),
    bk_watched_processes('nginx', null, [], $now),
], array_fill(0, 2, ['missing' => [], 'unknown_since' => $now]));
check('bez hlídaných procesů není co nevědět', [
    bk_watched_processes('', null, $wp_old(['nginx'], $now), $now), bk_watched_processes(' , ', null, [], $now),
], array_fill(0, 2, ['missing' => [], 'unknown_since' => null]));
check('proces jménem 0 se hlídá taky', bk_watched_processes('0', ['sshd'], [], $now)['missing'], ['0']);

check('služba běží, když je vidět proces nebo port', [
    bk_agent_service_runs(443, 'nginx', [443], ['sshd']), bk_agent_service_runs(443, 'nginx', [22], ['nginx']),
    bk_agent_service_runs(443, 'nginx', null, ['nginx']), bk_agent_service_runs(443, 'nginx', [443], null),
    bk_agent_service_runs(443, '', [443], null), bk_agent_service_runs(null, 'nginx', null, ['nginx']),
], array_fill(0, 6, true));
check('delší jméno procesu služby se najde podle 15 znaků z comm', [
    bk_agent_service_runs(null, 'systemd-resolved', null, ['systemd-resolve']), bk_agent_service_runs(null, 'systemd-resolved', null, ['systemd']),
], [true, false]);
check('že neběží, se řekne jen podle všeho, podle čeho se pozná', [
    bk_agent_service_runs(443, 'nginx', [22], ['sshd']), bk_agent_service_runs(443, '', [], null), bk_agent_service_runs(null, 'nginx', null, ['sshd']),
], array_fill(0, 3, false));
check('když se něco z toho nepřečetlo, neví se', [
    bk_agent_service_runs(443, 'nginx', [22], null), bk_agent_service_runs(443, 'nginx', null, ['sshd']),
    bk_agent_service_runs(null, 'nginx', [443], null), bk_agent_service_runs(443, '', null, ['nginx']), bk_agent_service_runs(null, '', [443], ['nginx']),
], array_fill(0, 5, null));

// --- Per-monitor access (bk_viewer, bk_monitor_scope_sql) --------------------
// Monitors belong to users; an admin sees all, a user the assigned ones, an
// anonymous visitor none through the app. The scope helper must never widen.
$saved_session = $_SESSION ?? null;
$_SESSION = [];
check('anonym není přihlášený ani admin', bk_viewer(), ['logged_in' => false, 'is_admin' => false, 'user_id' => 0]);
$_SESSION = ['admin_logged_in' => true, 'admin_role' => 'user', 'admin_id' => 7];
check('uživatel je přihlášený, ne admin', bk_viewer(), ['logged_in' => true, 'is_admin' => false, 'user_id' => 7]);
$_SESSION = ['admin_logged_in' => true, 'admin_role' => 'admin', 'admin_id' => 1];
check_true('admin je admin', bk_viewer()['is_admin']);
$_SESSION = ['admin_role' => 'admin', 'admin_id' => 1];
check_false('role bez přihlášení nic neznamená', bk_viewer()['is_admin']);
$_SESSION = $saved_session ?? [];
check('admin nemá omezení', bk_monitor_scope_sql(null, 'm.id'), ['1=1', []]);
check('nic přiřazeného = nic, ne všechno', bk_monitor_scope_sql([], 'm.id'), ['1=0', []]);
check('přiřazené monitory jako vázané parametry', bk_monitor_scope_sql([3, '5', 3], 'm.id'), ['m.id IN (?,?)', [3, 5]]);
$threw = false;
try {
    bk_monitor_scope_sql([1], 'm.id) OR (1=1');
} catch (InvalidArgumentException $e) {
    $threw = true;
}
check_true('podvržený název sloupce se odmítne', $threw);

// The subscription form shows what the alert's COALESCE really uses: a monitor
// without a row was shown as 0 to an administrator who got its e-mails.
$se_mon = ['email_notifications' => 1, 'sms_notifications' => null];
$se_user = ['sms_notifications' => 1, 'whatsapp_notifications' => 1];
check('admin bez řádku dostává podle monitoru a profilu', bk_subscription_effective(true, null, $se_mon, $se_user), ['email' => 1, 'sms' => 1, 'whatsapp' => 1, 'telegram' => 1]);
check('uživatel bez řádku nedostává nic', bk_subscription_effective(false, null, $se_mon, $se_user), ['email' => 0, 'sms' => 0, 'whatsapp' => 0, 'telegram' => 0]);
check('řádek má přednost, jeho NULL padá na výchozí', bk_subscription_effective(false, ['email_notifications' => 0, 'sms_notifications' => null, 'whatsapp_notifications' => '0'], $se_mon, $se_user), ['email' => 0, 'sms' => 1, 'whatsapp' => 0, 'telegram' => 1]);

// A save stores only the boxes the account changed against what the form
// showed. Comparing with the no-row values at save time pinned every monitor
// once the profile's WhatsApp switch changed under the open form.
$sr_mon = ['email_notifications' => 1, 'sms_notifications' => 0];
$sr_off = ['sms_notifications' => 0, 'whatsapp_notifications' => 0];
$sr_on = ['sms_notifications' => 0, 'whatsapp_notifications' => 1];
$sr_shown = ['email' => 1, 'sms' => 0, 'whatsapp' => 1];
check('admin s nedotčeným řádkem nic neuloží, i když mezitím vypnul WhatsApp v profilu',
    bk_subscription_row_to_store(true, null, $sr_shown, $sr_shown, $sr_mon, $sr_off), null);
check('zaškrtnutá SMS se uloží sama, nedotčené kanály zůstanou NULL',
    bk_subscription_row_to_store(true, null, ['sms' => 1] + $sr_shown, $sr_shown, $sr_mon, $sr_off),
    ['email_notifications' => null, 'sms_notifications' => 1, 'whatsapp_notifications' => null, 'telegram_notifications' => null]);
check('a WhatsApp zapnutý v profilu po načtení formuláře opravdu chodí',
    bk_subscription_effective(true, bk_subscription_row_to_store(true, null, ['sms' => 1, 'whatsapp' => 0] + $sr_shown, ['whatsapp' => 0] + $sr_shown, $sr_mon, $sr_on), $sr_mon, $sr_on),
    ['email' => 1, 'sms' => 1, 'whatsapp' => 1, 'telegram' => 1]);
$sr_pinned = ['email_notifications' => 0, 'sms_notifications' => null, 'whatsapp_notifications' => 1];
check('nedotčený kanál si drží, co bylo uloženo',
    bk_subscription_row_to_store(true, $sr_pinned, ['email' => 0, 'sms' => 1] + $sr_shown, ['email' => 0] + $sr_shown, $sr_mon, $sr_off),
    ['email_notifications' => 0, 'sms_notifications' => 1, 'whatsapp_notifications' => 1, 'telegram_notifications' => null]);
check('návrat na výchozí hodnotu kanál uvolní a prázdný řádek zmizí',
    bk_subscription_row_to_store(true, ['email_notifications' => null, 'sms_notifications' => 1, 'whatsapp_notifications' => null], $sr_shown, ['sms' => 1] + $sr_shown, $sr_mon, $sr_on), null);
$sr_user_none = ['email' => 0, 'sms' => 0, 'whatsapp' => 0];
check('uživateli se nedotčený kanál zapíše jako 0, NULL by e-mail zapnul přes monitor',
    bk_subscription_row_to_store(false, null, ['sms' => 1] + $sr_user_none, $sr_user_none, $sr_mon, $sr_on),
    ['email_notifications' => 0, 'sms_notifications' => 1, 'whatsapp_notifications' => 0, 'telegram_notifications' => null]);
check('uživatel, který vše odškrtne, řádek nemá',
    bk_subscription_row_to_store(false, ['email_notifications' => 1, 'sms_notifications' => 0, 'whatsapp_notifications' => 0], $sr_user_none, ['email' => 1] + $sr_user_none, $sr_mon, $sr_on), null);

// The own chat in Telegram came later than the rows, so their column says
// nothing about it. It is on then: whoever switches the e-mail off because
// Telegram has taken over must go on hearing about the monitor.
foreach ([[false, 'uživatel'], [true, 'správce']] as [$st_admin, $st_who]) {
    $st_old = ['email_notifications' => 1, 'sms_notifications' => 0, 'whatsapp_notifications' => 0, 'telegram_notifications' => null];
    /** What the account hears after a save that changed $changes against the form, which had these boxes. */
    $st_after = function (?array $stored, array $changes, bool $chat = true) use ($st_admin, $sr_mon, $sr_off): array {
        $shown = array_diff_key(bk_subscription_effective($st_admin, $stored, $sr_mon, $sr_off), $chat ? [] : ['telegram' => 1]);
        $row = bk_subscription_row_to_store($st_admin, $stored, $changes + $shown, $shown, $sr_mon, $sr_off);
        return array_keys(array_filter(bk_subscription_effective($st_admin, $row, $sr_mon, $sr_off)));
    };
    check("Telegram převezme e-mail: {$st_who} odškrtne e-mail a Telegram píše dál", $st_after($st_old, ['email' => 0]), ['telegram']);
    check("{$st_who} odškrtne Telegram a e-mail zůstane", $st_after($st_old, ['telegram' => 0]), ['email']);
    check("{$st_who} odškrtne obojí", $st_after($st_old, ['email' => 0, 'telegram' => 0]), []);
    // Without a chat the form has no such box. Silence chosen there stays one
    // when a chat is linked later, anything else gets it on top.
    check("bez chatu: {$st_who} odškrtne poslední kanál a později propojený Telegram mlčí", $st_after($st_old, ['email' => 0], false), []);
    check("bez chatu: {$st_who} přidá SMS a později propojený Telegram píše", $st_after($st_old, ['sms' => 1], false), ['email', 'sms', 'telegram']);
    check("bez chatu: {$st_who} s vypnutým Telegramem ho uložením formuláře nezapne",
        $st_after(['telegram_notifications' => 0] + $st_old, ['sms' => 1], false), ['email', 'sms']);
}
check('uživatel bez odběru si zapne jen Telegram', bk_subscription_row_to_store(false, null, ['telegram' => 1] + $sr_user_none, ['telegram' => 0] + $sr_user_none, $sr_mon, $sr_off),
    ['email_notifications' => 0, 'sms_notifications' => 0, 'whatsapp_notifications' => 0, 'telegram_notifications' => 1]);
check('uložení nedotčeného formuláře nezaloží řádek ani s Telegramem, ani bez něj', [
    bk_subscription_row_to_store(false, null, $sr_user_none, $sr_user_none, $sr_mon, $sr_off),
    bk_subscription_row_to_store(false, null, ['telegram' => 0] + $sr_user_none, ['telegram' => 0] + $sr_user_none, $sr_mon, $sr_off),
    bk_subscription_row_to_store(true, null, $sr_user_none, $sr_user_none, ['email_notifications' => 0], $sr_off),
    bk_subscription_row_to_store(true, null, ['telegram' => 1] + $sr_shown, ['telegram' => 1] + $sr_shown, $sr_mon, $sr_off),
], [null, null, null, null]);

$pub = bk_public_monitor_details([
    'version' => '3.13.7', 'players_online' => 4, 'cpanel_stats' => ['disk' => ['percent' => 40]],
    'top_cpu_processes' => [['name' => 'mysqld', 'cpu' => 80]], 'processes' => ['sshd', 'nginx'],
    'ts3_process' => ['pid' => 42], 'missing_processes' => ['kresd'], 'discovered_services' => [['name' => 'x']],
    'wan_l3_device' => 'pppoe-wan', 'lte_device' => 'wwan0', 'interfaces' => [['iface' => 'eth0']],
    'net_lte' => 120, 'wan_ipv4' => '203.0.113.9', 'ports' => [22, 443], 'agent_key' => 'x',
    'containers_future_key' => ['db'],
]);
check('veřejné detaily nesou jen hodnoty karty', array_keys($pub), ['version', 'players_online', 'cpanel_stats']);
check('prázdné detaily zůstanou prázdné', bk_public_monitor_details([]), []);
check('z Discordu jdou ven jen počty, ne jména, hry ani kdo kde mluví', bk_public_monitor_details([
    'presence_count' => 37, 'members_listed' => 37,
    'members' => [['username' => 'Anna', 'status' => 'online', 'game' => 'Chess']],
    'voice_channels' => [['name' => 'Lobby', 'users' => ['Anna']], ['name' => 'Raid', 'users' => ['Beata']]],
]), ['presence_count' => 37, 'voice_channels_used' => 2]);

check('HTTP chyba webu zůstane veřejná', bk_public_reason('HTTP status kód: 503', 'web'), 'HTTP status kód: 503');
check('a co o stroji doplní cron, veřejné není', bk_public_reason('HTTP status kód: 503 | Mlčí i agent na stejném stroji, naposledy se ozval 01.01.2026 10:00.', 'web'), 'HTTP status kód: 503');
check('chybějící proces agenta se veřejně nejmenuje', bk_public_reason('Chybí běžící proces: nginx', 'vps'), null);
check('agent-side kontrola nejmenuje proces', bk_public_reason("Agent nehlásí proces 'kresd' ani otevřený port 53.", 'agent_service'), null);
check('zmínka o procesu u jiného typu se také skryje', bk_public_reason('ts3server restartován (PID 1 -> 2)', 'teamspeak'), null);
check('prázdný důvod zůstane prázdný', bk_public_reason(null, 'vps'), null);
check('proč úloha čeká, se veřejně řekne, do kdy ne',
    bk_public_reason('Když se měla úloha ozvat, monitoring sám nebyl dostupný. Další hlášení čeká do 1. 1. 2026 10:00.', 'heartbeat'),
    'Když se měla úloha ozvat, monitoring sám nebyl dostupný');
check('DNS chyba neprozradí jméno hostitele', bk_public_reason('cURL chyba: Could not resolve host: interni.example', 'web'), 'Adresu se nepodařilo přeložit (DNS)');
check('neúspěšné spojení neprozradí hostitele ani port', bk_public_reason("cURL chyba: Failed to connect to 10.0.0.5 port 8443 after 3 ms: Couldn't connect to server", 'web'), 'Spojení selhalo');
check('vypršený čas se pozná', bk_public_reason('cURL chyba: Operation timed out after 10001 milliseconds with 0 bytes received', 'web'), 'Vypršel časový limit spojení');
check('hledaný text stránky se neprozradí', bk_public_reason('Stránka odpověděla HTTP 200, ale neobsahuje očekávaný text „tajne-slovo“', 'web'), 'Stránka odpověděla HTTP 200, ale neobsahuje očekávaný obsah');
check('ani ten, který na ní být nesmí', bk_public_reason('Stránka odpověděla HTTP 200, ale obsahuje nežádoucí text „tajne-slovo“', 'web'), 'Stránka odpověděla HTTP 200, ale s nesprávným obsahem');
check('zavřený port nenese číslo portu', bk_public_reason('Port 2222 je zavřený nebo nedostupný: Connection refused (111)', 'port'), 'Port je zavřený nebo nedostupný');
check('chyba TS3 neprozradí IP hostingu', bk_public_reason('TS3 Query port (10011) nedostupný: Connection timed out (110). Tip: Ujistěte se, že váš VPS neblokuje IP adresu webhostingu (203.0.113.7) ve svém firewallu.', 'teamspeak'), 'TeamSpeak ServerQuery neodpovídá');
check('pevná hláška Minecraftu zůstane', bk_public_reason('Minecraft server je podle API vypnutý.', 'minecraft'), 'Minecraft server je podle API vypnutý.');
check('neznámý text se veřejně neřekne', bk_public_reason('Cíl 10.0.0.1 vrátil něco nečekaného', 'web'), null);
// The checks store Czech sentences. The page around them was English for an
// English visitor and the reason of an outage was not.
check('důvod má jazyk návštěvníka', bk_with_email_lang('en', fn () => array_map(fn (array $said) => bk_public_reason($said[0], $said[1]), [
    ['HTTP status kód: 503 | Mlčí i agent na stejném stroji.', 'web'],
    ['Stránka odpověděla HTTP 200, ale neobsahuje očekávaný text „tajne-slovo“', 'web'],
    ['Stránka odpověděla HTTP 200, ale obsahuje nežádoucí text „tajne-slovo“', 'web'],
    ['cURL chyba: Operation timed out after 10001 milliseconds with 0 bytes received', 'web'],
    ['cURL chyba: Could not resolve host: interni.example', 'web'],
    ['cURL chyba: SSL certificate problem: certificate has expired', 'web'],
    ['Spojení selhalo', 'web'],
    ['Port 2222 je zavřený nebo nedostupný: Connection refused (111)', 'port'],
    ['TS3 Query port (10011) nedostupný: Connection timed out (110).', 'teamspeak'],
    ['Discord API neodpovídá nebo server neexistuje (kód 503).', 'discord'],
    ['Discord API neodpovídá.', 'discord'],
    ['Discord API vrátilo chybu (kód 502).', 'discord'],
    ['Když se měla úloha ozvat, monitoring sám nebyl dostupný. Další hlášení čeká do 1. 1. 2026 10:00.', 'heartbeat'],
    ['Minecraft server je podle API vypnutý.', 'minecraft'],
    ['Prázdná odpověď od MC serveru (timeout nebo nepodporovaný protokol), i po opakovaném pokusu.', 'minecraft'],
    ['Neočekávané ID paketu od MC serveru', 'minecraft'],
    ['Nelze dekódovat JSON stav Minecraft serveru', 'minecraft'],
    ['Heartbeat monitor nemá nastavený interval, takže není podle čeho poznat zpoždění.', 'heartbeat'],
    ['Zatím nepřišel žádný signál - úloha se ještě ani jednou neohlásila.', 'heartbeat'],
])), [
    'HTTP status code: 503', 'The page answered HTTP 200, but without the expected content', 'The page answered HTTP 200, but with the wrong content',
    'The connection timed out', 'The address could not be resolved (DNS)', 'The secure connection (TLS) failed', 'The connection failed',
    'The port is closed or unreachable', 'TeamSpeak ServerQuery is not responding',
    'The Discord API is not responding or the server does not exist', 'The Discord API is not responding', 'The Discord API returned an error (code 502)',
    'The monitoring itself was unavailable when the job was due to report', 'The API says the Minecraft server is switched off.',
    'The Minecraft server sent an empty answer (a timeout or an unsupported protocol), also when asked again.',
    'The Minecraft server answered with an unexpected packet ID', 'The status of the Minecraft server could not be read',
    'The heartbeat monitor has no interval set, so there is nothing to tell a delay by.', 'No signal has arrived yet, the job has never reported.',
]);

check('automatický důvod výpadku zůstane interní', bk_public_incident_update('Automaticky detekován výpadek. Důvod: Chybí běžící proces: nginx'), 'Automaticky detekován výpadek.');
check('převzetí nejmenuje operátora', bk_public_incident_update('Incident převzal: pepe'), 'Incident převzat.');
check('poznámka ztratí jméno autora', bk_public_incident_update('[pepe] Vyměňujeme disk'), 'Vyměňujeme disk');
check('ruční zpráva bez jména zůstane celá', bk_public_incident_update('Pracujeme na opravě'), 'Pracujeme na opravě');
check('zpráva jen se jménem je prázdná', bk_public_incident_update('[pepe] '), null);
// "Řešíme" on the public page counts only what somebody wrote. These are all
// the sentences the app writes into an incident by itself.
foreach ([
    'Automaticky detekován výpadek. Důvod: Chybí běžící proces: nginx',
    'Automaticky detekován výpadek. ',
    'Monitor je opět dostupný - incident uzavřen automaticky.',
    'Monitor byl archivován, incident je uzavřen.',
    'Incident převzal: pepe',
    '[pepe] Incident uzavřen ručně.',
    '[pepe] Incident uzavřen ručně. Monitor byl v tu chvíli stále nedostupný.',
    '[pepe] Postmortem doplněn.',
    '[pepe] Postmortem odstraněn.',
    '[pepe] ',
    null,
] as $iua_own) {
    check('automatická zpráva incidentu: ' . var_export($iua_own, true), bk_incident_update_automatic($iua_own), true);
}
foreach ([
    '[pepe] Vyměňujeme disk',
    'Pracujeme na opravě',
    '[pepe] Restartovali jsme server. Monitor byl v tu chvíli stále nedostupný.',
    '[pepe] Monitor je opět dostupný, sledujeme to',
    // They begin like the app's own sentences and go on.
    '[pepe] Postmortem doplněn. Příčinou byl vadný disk.',
    '[pepe] Incident uzavřen ručně. Restart nepomohl, měníme zdroj.',
    '[pepe] Automaticky detekován výpadek. Jde o plánovaný test.',
] as $iua_word) {
    check('slova člověka: ' . $iua_word, bk_incident_update_automatic($iua_word), false);
}

// The ready sentences go out in the administrator's name, in both languages.
foreach (BK_INCIDENT_SENTENCES as $say_key => $say) {
    check("věta {$say_key} má stav, který incident zná",
        in_array($say['status'], ['investigating', 'identified', 'monitoring', 'resolved'], true), true);
    check("věta {$say_key} je celá věta v obou jazycích",
        [str_ends_with($say['cs'], '.'), str_ends_with($say['en'], '.'), $say['cs'] === $say['en']], [true, true, false]);
    check("nedotčená věta {$say_key} se uloží v obou jazycích, ať ji člověk viděl v kterémkoli",
        [bk_incident_words($say_key, ''), bk_incident_words($say_key, "  {$say['cs']}\n"), bk_incident_words($say_key, $say['en'])],
        [$say, $say, $say]);
}
check('že služba běží, říkají jen poslední dvě', array_keys(array_filter(array_column(BK_INCIDENT_SENTENCES, 'runs'))), [3, 4]);
check('přepsaná věta je jen v jazyce, ve kterém ji člověk napsal, stav zůstane',
    bk_incident_words('watching', 'Běží, ale pomalu.'), ['status' => 'monitoring', 'runs' => false, 'cs' => 'Běží, ale pomalu.', 'en' => null]);
check('vlastní slova stav nemění', bk_incident_words(null, ' Měníme disk. '), ['status' => null, 'runs' => false, 'cs' => 'Měníme disk.', 'en' => null]);
check('prázdný klíč je bez věty', bk_incident_words('', ''), ['status' => null, 'runs' => false, 'cs' => '', 'en' => null]);
check('neznámou větu server nevezme', [bk_incident_words('nic', 'text'), bk_incident_words(['looking'], ''), bk_incident_words(0, '')], [null, null, null]);

$wb = bk_wifi_band_totals([
    ['band' => '2.4GHz', 'clients' => 3, 'clients_6ghz_capable' => 1, 'clients_caps_known' => 3],
    ['band' => '2.4GHz', 'clients' => '2', 'clients_6ghz_capable' => '0', 'clients_caps_known' => '1'],
    ['band' => '5GHz', 'clients' => 4],
    ['band' => '6GHz', 'clients' => 1, 'clients_6ghz_capable' => 1, 'clients_caps_known' => 1],
    ['band' => '60GHz', 'clients' => 9],
    'not a radio',
]);
check('pásma se sčítají po rádiích', [$wb['wifi_clients_24g'], $wb['wifi_clients_5g'], $wb['wifi_clients_6g']], [5, 4, 1]);
check('podpora 6E na 2.4 GHz se sečte i z čísel v textu', [$wb['wifi_6e_capable_24g'], $wb['wifi_6e_known_24g']], [1, 4]);
check('rádio bez údaje o podpoře nechá pásmo neznámé, ne nulové', [$wb['wifi_6e_capable_5g'], $wb['wifi_6e_known_5g']], [null, null]);
$wb_bad = bk_wifi_band_totals([['band' => '2.4GHz', 'clients' => -1, 'clients_6ghz_capable' => 5, 'clients_caps_known' => 2]]);
check('záporný počet ani víc schopných než známých se neuloží', [$wb_bad['wifi_clients_24g'], $wb_bad['wifi_6e_capable_24g'], $wb_bad['wifi_6e_known_24g']], [null, null, null]);
check('bez rádií je všechno neznámé', array_values(array_unique(array_values(bk_wifi_band_totals(null)), SORT_REGULAR)), [null]);
check('pravdivostní hodnota ani desetinné číslo nejsou počet', [bk_wifi_count(true), bk_wifi_count(2.5), bk_wifi_count('7')], [null, null, 7]);
check('počet nad 4096 je chyba parseru, ne dav', [bk_wifi_count(4096), bk_wifi_count(4097), bk_wifi_count('99999')], [4096, null, null]);

// Agent 0.1.7: the air per band, over access-point radios only.
$ap = fn (array $r) => $r + ['mode' => 'ap', 'band' => '5GHz'];
$air = bk_wifi_band_totals([
    $ap(['radio' => 'a', 'noise' => -95, 'busy_pct' => 12.5, 'busy_other_pct' => 2.0]),
    $ap(['radio' => 'b', 'noise' => -80, 'busy_pct' => 60.0, 'busy_other_pct' => null]),
    $ap(['radio' => 'c', 'band' => '2.4GHz', 'noise' => null, 'busy_pct' => null]),
]);
check('šum je nejhorší rádio pásma, ne průměr', [$air['wifi_noise_5g'], $air['wifi_noise_24g'], $air['wifi_noise_6g']], [-80.0, null, null]);
check('cizí provoz se bere z nejvytíženějšího rádia', [$air['wifi_busy_5g'], $air['wifi_busy_other_5g'], $air['wifi_busy_24g']], [60.0, null, null]);
$vaps = bk_wifi_band_totals([
    $ap(['radio' => 'phy0-ap0', 'phy' => 'phy0', 'frequency_mhz' => 5180, 'noise' => -92, 'busy_pct' => 30.0, 'busy_other_pct' => null, 'clients_weak' => 1]),
    $ap(['radio' => 'phy0-ap1', 'phy' => 'phy0', 'frequency_mhz' => 5180, 'noise' => -92, 'busy_pct' => 30.0, 'busy_other_pct' => 11.0, 'clients_weak' => 2]),
]);
check('dvě VAP jednoho rádia jsou jedno měření', [$vaps['wifi_noise_5g'], $vaps['wifi_busy_5g'], $vaps['wifi_busy_other_5g'], $vaps['wifi_weak_clients']], [-92.0, 30.0, 11.0, 3]);

$unserved = fn (array $radios) => bk_wifi_band_totals($radios)['wifi_6e_unserved'];
$sta = fn (int $clients, ?int $known, ?int $capable, string $band = '5GHz') => ['mode' => 'ap', 'band' => $band, 'clients' => $clients, 'clients_caps_known' => $known, 'clients_6ghz_capable' => $capable];
check('wifi_6e_unserved: 2 schopní klienti bez 6GHz rádia → 1, s 6GHz rádiem → 0, bez hostapd → null',
    [$unserved([$sta(4, 4, 2)]), $unserved([$sta(4, 4, 2), $sta(1, null, null, '6GHz')]), $unserved([$sta(4, null, null)])], [1, 0, null]);
check('wifi_6e_unserved: 1 schopný + 2 neznámí → null, ne 0', $unserved([$sta(5, 3, 1)]), null);
check('1 schopný + 0 neznámých → 0', $unserved([$sta(3, 3, 1)]), 0);
check('2 schopní + 3 neznámí → 1', $unserved([$sta(3, 2, 1, '2.4GHz'), $sta(4, 2, 1)]), 1);
check('rádio bez počtu klientů → null, pokud nejsou 2 schopní', [
    $unserved([$sta(3, 3, 1), ['mode' => 'ap', 'band' => '2.4GHz', 'clients' => null, 'clients_caps_known' => 2, 'clients_6ghz_capable' => 0]]),
    $unserved([$sta(3, 3, 1), ['mode' => 'ap', 'band' => '2.4GHz', 'clients' => null, 'clients_caps_known' => 2, 'clients_6ghz_capable' => 1]]),
], [null, 1]);
$uplink = bk_wifi_band_totals([
    ['mode' => 'client', 'band' => '5GHz', 'clients' => 1, 'noise' => -60, 'busy_pct' => 90.0, 'clients_weak' => 1, 'clients_caps_known' => 1, 'clients_6ghz_capable' => 1, 'clients_akm_known' => 1, 'clients_wpa2' => 1],
    ['mode' => 'mesh', 'band' => '6GHz', 'clients' => 2, 'noise' => -70],
    $ap(['noise' => -90, 'clients' => 2, 'clients_weak' => 0, 'clients_caps_known' => 2, 'clients_6ghz_capable' => 2, 'clients_akm_known' => 2, 'clients_wpa2' => 0]),
]);
// The mesh link on 6 GHz is not a 6 GHz network for the clients: still unserved.
check('client/mesh rozhraní se nepočítá', [$uplink['wifi_noise_5g'], $uplink['wifi_noise_6g'], $uplink['wifi_busy_5g'], $uplink['wifi_weak_clients'], $uplink['wifi_wpa2_clients'], $uplink['wifi_6e_unserved']], [-90.0, null, null, 0, 0, 1]);
// R74: the uplink's one "station" is the AP it joined, the mesh peers are no
// clients either - only the access point's two count, and its 6E knowledge.
check('klienti pásma jsou jen klienti přístupového bodu (R74)', [$uplink['wifi_clients_5g'], $uplink['wifi_clients_6g'], $uplink['wifi_6e_known_5g'], $uplink['wifi_6e_capable_5g']], [2, null, 2, 2]);
$silent = bk_wifi_band_totals([$ap(['noise' => null, 'busy_pct' => null, 'clients_weak' => null, 'clients_wpa2' => null, 'clients_akm_known' => null]), ['radio' => 'phy3-ap0', 'band' => null, 'mode' => null]]);
check('samé null zůstane null', array_values(array_unique(array_values($silent), SORT_REGULAR)), [null]);
$wpa = bk_wifi_band_totals([
    $ap(['clients_akm_known' => 3, 'clients_wpa2' => 2]), $ap(['clients_akm_known' => null, 'clients_wpa2' => 5]),
    $ap(['band' => '2.4GHz', 'clients_opclass_known' => 4, 'clients_5ghz_capable' => 3]), $ap(['clients_opclass_known' => 2, 'clients_5ghz_capable' => 2]),
    $ap(['band' => '2.4GHz', 'clients_opclass_known' => null, 'clients_5ghz_capable' => 7]),
]);
check('WPA2 klienti jen z rádií, která zabezpečení znají; podpora 5 GHz jen z 2.4GHz rádií', [$wpa['wifi_wpa2_clients'], $wpa['wifi_5g_capable_24g']], [2, 3]);
check('starší agent bez klíče mode je přístupový bod', bk_wifi_band_totals([['band' => '5GHz', 'channel' => 36, 'noise' => -91, 'busy_pct' => 8]])['wifi_noise_5g'], -91.0);

check('bez archivovaných monitorů se nic nefiltruje', bk_exclude_ids_sql([], 'id'), ['1=1', []]);
check('archivované id se vynechá, jednou a jen kladné', bk_exclude_ids_sql([5, '7', 5, 0, -2], 'm.id'), ['m.id NOT IN (?,?)', [5, 7]]);
$bk_bad_column = false;
try {
    bk_exclude_ids_sql([1], 'id; DROP TABLE monitors');
} catch (InvalidArgumentException $e) {
    $bk_bad_column = true;
}
check_true('neplatný název sloupce se odmítne', $bk_bad_column);
check('router má agenta routeru', bk_agent_label('openwrt'), 'Agent routeru');
check('server má agenta serveru', bk_agent_label('vps'), 'Agent serveru');
check_false('rada u routeru nemluví o VPS', str_contains(bk_agent_silence_hint('OpenWrt'), 'VPS'));

// --- bk_sanitize_wifi_radios / bk_wifi_radio_profile -------------------------
// The radio list used to be stored exactly as sent. Rules read it now, so a
// value out of range must become "not measured" - never the edge of the range.
$band_of = fn ($freq) => bk_sanitize_wifi_radios([['radio' => 'w0', 'frequency_mhz' => $freq, 'band' => '5GHz']])[0]['band'];
check('pásmo se odvodí z frekvence (2412, 5180, 5925, 5955, 7125, 0)',
    array_map($band_of, [2412, 5180, 5925, 5955, 7125, 0]), ['2.4GHz', '5GHz', '6GHz', '6GHz', '6GHz', null]);
$old_agent = bk_sanitize_wifi_radios([
    ['radio' => 'wlan0', 'band' => '2.4GHz', 'channel' => null, 'clients' => null],
    ['radio' => 'wlan1', 'band' => '5GHz', 'channel' => 36, 'clients' => 3],
]);
check('vypnuté rádio agenta 0.1.6 nemá pásmo 2.4GHz', [$old_agent[0]['band'], $old_agent[1]['band']], [null, '5GHz']);
$edge = bk_sanitize_wifi_radios([['radio' => 'w0', 'frequency_mhz' => 5180, 'busy_pct' => 101, 'noise' => 0, 'tx_power' => 41,
    'signal_min' => 0, 'channel' => 0, 'bitrate_tx_avg_mbps' => 0, 'clients' => 5000]])[0];
check('hodnota mimo rozsah je null, ne okraj rozsahu (busy 101, noise 0)',
    [$edge['busy_pct'], $edge['noise'], $edge['tx_power'], $edge['signal_min'], $edge['channel'], $edge['bitrate_tx_avg_mbps'], $edge['clients']],
    [null, null, null, null, null, null, null]);
$inside = bk_sanitize_wifi_radios([['radio' => 'w0', 'frequency_mhz' => 5180, 'busy_pct' => 100, 'noise' => -20, 'tx_power' => 0, 'signal_min' => -1]])[0];
check('okraj rozsahu sám je platné měření', [$inside['busy_pct'], $inside['noise'], $inside['tx_power'], $inside['signal_min']], [100.0, -20, 0, -1]);
$leaky = bk_sanitize_wifi_radios([['radio' => 'w0', 'bssid' => 'x', 'mac' => 'y', 'hwmodes' => ['ax'], 'ssid' => "Do\x07ma"]])[0];
check('neznámý klíč (bssid, hwmodes) se zahodí', array_values(array_intersect(array_keys($leaky), ['bssid', 'mac', 'hwmodes'])), []);
check('řídicí znaky z SSID zmizí', $leaky['ssid'], 'Doma');
$over = bk_sanitize_wifi_radios([['radio' => 'w0', 'clients_6ghz_capable' => 3, 'clients_caps_known' => 2,
    'clients_5ghz_capable' => 1, 'clients_opclass_known' => 4]])[0];
check('capable > known vynuluje obojí', [$over['clients_6ghz_capable'], $over['clients_caps_known'], $over['clients_5ghz_capable'], $over['clients_opclass_known']], [null, null, 1, 4]);
$akm = bk_sanitize_wifi_radios([['radio' => 'w0', 'clients_akm_known' => 3, 'clients_wpa2' => 2, 'clients_wpa3' => 2, 'clients_8021x' => 0]])[0];
check('víc klíčů než stanic se známým zabezpečením vynuluje všechny čtyři', [$akm['clients_akm_known'], $akm['clients_wpa2'], $akm['clients_wpa3'], $akm['clients_8021x']], [null, null, null, null]);
$gen = ['legacy' => 0, 'wifi4' => 1, 'wifi5' => 1, 'wifi6' => 2, 'wifi7' => 1];
$ubus = bk_sanitize_wifi_radios([['radio' => 'w0', 'clients_gen' => ['source' => 'ubus'] + $gen], ['radio' => 'w1', 'clients_gen' => ['source' => 'hostapd_cli'] + $gen],
    ['radio' => 'w2', 'clients_gen' => ['source' => 'guess'] + $gen]]);
check('zdroj ubus vynutí wifi7 = null', [$ubus[0]['clients_gen']['wifi7'], $ubus[0]['clients_gen']['wifi6'], $ubus[1]['clients_gen']['wifi7'], $ubus[2]['clients_gen']], [null, 2, 1, null]);
$many = [];
for ($i = 0; $i < 17; $i++) {
    $many[] = ['radio' => "wlan{$i}"];
}
check('17. rádio se zahodí', count(bk_sanitize_wifi_radios($many)), 16);
check('rádio se jménem mimo vzor se zahodí', array_column(bk_sanitize_wifi_radios([['radio' => 'wlan0; rm'], ['radio' => 'phy0-ap0'], 'x', ['ssid' => 'bez jména']]), 'radio'), ['phy0-ap0']);
check('co není seznam, není hlášení rádií', [bk_sanitize_wifi_radios(null), bk_sanitize_wifi_radios('x'), bk_sanitize_wifi_radios([])], [null, null, []]);
// The app tells an older agent (no key) from "the router could not tell"
// (key = null): the sanitizer must not invent the key.
$sent = bk_sanitize_wifi_radios([['radio' => 'wlan0', 'band' => '5GHz', 'channel' => 36, 'clients' => 2, 'clients_gen' => null]])[0];
check('klíč, který agent neposlal, nevznikne; poslaný null zůstane', [array_key_exists('clients_akm_known', $sent), array_key_exists('clients_gen', $sent), $sent['clients_gen']], [false, true, null]);
$enc = bk_sanitize_wifi_radios([['radio' => 'w0', 'encryption' => 'wpa_wpa2', 'mode' => 'ap', 'busy_state' => 'measured', 'weakest_gen' => 4, 'phy_has_6ghz' => false],
    ['radio' => 'w1', 'encryption' => 'wpa9', 'mode' => 'Master', 'busy_state' => 'ok', 'weakest_gen' => 3, 'phy_has_6ghz' => 0]]);
check('sanitizer hodnotu wpa_wpa2 propustí, neznámou hodnotu šifrování dá null',
    [$enc[0]['encryption'], $enc[1]['encryption'], $enc[1]['mode'], $enc[1]['busy_state'], $enc[1]['weakest_gen'], $enc[0]['phy_has_6ghz'], $enc[1]['phy_has_6ghz']],
    ['wpa_wpa2', null, null, null, null, false, null]);
$foreign = bk_sanitize_wifi_radios([['radio' => 'w0', 'busy_pct' => 10, 'busy_other_pct' => 12], ['radio' => 'w1', 'busy_pct' => null, 'busy_other_pct' => 5],
    ['radio' => 'w2', 'busy_pct' => 10.5, 'busy_other_pct' => 10.5]]);
check('cizí provoz větší než celé vytížení, nebo bez něj, není měření', [$foreign[0]['busy_other_pct'], $foreign[1]['busy_other_pct'], $foreign[2]['busy_other_pct']], [null, null, 10.5]);
$modes = bk_sanitize_wifi_radios([['radio' => 'w0', 'htmode' => 'HE80', 'htmodes_supported' => ['HT20', 'HT20', 'HT40+', 'bogus', 7, 'HE80'], 'phy' => 'phy0'],
    ['radio' => 'w1', 'htmode' => 'AX80', 'htmodes_supported' => 'HE80', 'phy' => 'radio0']]);
check('režimy mimo vzor se ze seznamu vyřadí a opakované sloučí', [$modes[0]['htmodes_supported'], $modes[1]['htmode'], $modes[1]['htmodes_supported'], $modes[1]['phy']], [['HT20', 'HE80'], null, null, null]);

$profile = fn (array $r) => array_values(bk_wifi_radio_profile($r));
check('HE80 → 6/80', array_slice($profile(['htmode' => 'HE80']), 0, 2), [6, 80]);
check('VHT80+80 → 5/160', array_slice($profile(['htmode' => 'VHT80+80']), 0, 2), [5, 160]);
check('NOHT → 0/20', array_slice($profile(['htmode' => 'NOHT']), 0, 2), [0, 20]);
check('neznámý režim nemá generaci ani šířku', array_slice($profile(['htmode' => null]), 0, 2), [null, null]);
$phy_modes = ['HT20', 'HT40', 'VHT20', 'VHT40', 'VHT80', 'VHT160', 'HE20', 'HE40', 'HE80', 'HE160'];
check('podporovaná generace se omezí pásmem (2,4 GHz bez VHT, 6 GHz bez HT/VHT)', [
    array_slice($profile(['band' => '2.4GHz', 'htmodes_supported' => ['HT20', 'HT40', 'VHT20', 'VHT80']]), 2),
    array_slice($profile(['band' => '2.4GHz', 'htmodes_supported' => $phy_modes]), 2),
    array_slice($profile(['band' => '5GHz', 'htmodes_supported' => $phy_modes]), 2),
    array_slice($profile(['band' => '6GHz', 'htmodes_supported' => ['HT20', 'VHT80']]), 2),
    array_slice($profile(['band' => '6GHz', 'htmodes_supported' => ['HT40', 'HE160', 'EHT320']]), 2),
], [[4, 40], [6, 40], [6, 160], [null, null], [7, 320]]);
check('bez pásma není podporovaná generace', array_slice($profile(['htmode' => 'HE80', 'htmodes_supported' => $phy_modes]), 2), [null, null]);

// --- bk_sanitize_storage_disks / bk_disk_key / bk_sanitize_agent_tools --------
$sd_now = 1789553300;
$sd_smart = ['state' => 'ok', 'checked_at' => $sd_now - 97, 'temperature_c' => 67, 'power_on_hours' => 24750, 'passed' => true,
    'serial_number' => 'S3CR3T', 'wwn' => '5 0026b7 000000000', 'model' => 'KINGSTON SUV500MS120G'];
$sd_disk = ['name' => 'sda', 'transport' => 'sata', 'port' => 'ata1', 'model' => 'KINGSTON SUV500M', 'size_bytes' => 120034123776,
    'rotational' => false, 'removable' => false, 'serial_number' => 'S3CR3T', 'wwn' => 'x', 'eui64' => 'y', 'cid' => 'z',
    'partitions' => [['name' => 'sda1', 'size_bytes' => 120033075200, 'mount' => '/', 'fstype' => 'btrfs', 'used_pct' => 19, 'uuid' => 'u']],
    'emmc' => null, 'smart' => $sd_smart];
$sd = bk_sanitize_storage_disks([$sd_disk], $sd_now);
check('klíče serial_number, wwn, eui64, cid se zahodí na disku i ve smart',
    [preg_match('/S3CR3T|0026b7|serial|wwn|eui|"cid"|uuid/i', (string)json_encode($sd)), $sd[0]['smart']['model'], $sd[0]['partitions'][0]['mount']],
    [0, 'KINGSTON SUV500MS120G', '/']);
$sd_temp = fn ($t) => bk_sanitize_storage_disks([['smart' => ['temperature_c' => $t] + $sd_smart] + $sd_disk], $sd_now)[0]['smart']['temperature_c'];
check('teplota 0 a 300 → null', [$sd_temp(0), $sd_temp(300), $sd_temp(-5), $sd_temp(67), $sd_temp(125)], [null, null, null, 67, 125]);
$sd_emmc = bk_sanitize_storage_disks([['name' => 'mmcblk0', 'transport' => 'emmc', 'emmc' => ['life_a' => 12, 'life_b' => 2, 'pre_eol' => 0, 'cid' => 'abc']]], $sd_now)[0];
check('eMMC life 12 → null', $sd_emmc['emmc'], ['life_a' => null, 'life_b' => 2, 'pre_eol' => null]);
$sd_state = fn ($smart) => bk_sanitize_storage_disks([['smart' => $smart] + $sd_disk], $sd_now)[0]['smart']['state'];
check('stav mimo výčet → error', [$sd_state(['state' => 'fine']), $sd_state(null), $sd_state(['state' => 'standby'])], ['error', 'error', 'standby']);
$sd_many = [];
for ($i = 0; $i < 9; $i++) {
    $sd_many[] = ['name' => 'sd' . chr(97 + $i), 'partitions' => array_map(fn ($n) => ['name' => 'sd' . chr(97 + $i) . $n], range(1, 17))];
}
$sd_capped = bk_sanitize_storage_disks($sd_many, $sd_now);
check('9. disk a 17. oddíl se zahodí', [count($sd_capped), count($sd_capped[0]['partitions'])], [8, 16]);
check('loop, mtdblock a zram nejsou disky', array_column(bk_sanitize_storage_disks([['name' => 'loop0'], ['name' => 'mtdblock0'], ['name' => 'zram0'], ['name' => 'mmcblk0boot0'], ['name' => 'nvme0n1'], ['name' => 'sda']], $sd_now), 'name'), ['nvme0n1', 'sda']);
$sd_old = bk_sanitize_storage_disks([['smart' => ['checked_at' => $sd_now - 401 * 86400] + $sd_smart] + $sd_disk, ['name' => 'sdb', 'smart' => ['checked_at' => $sd_now + 2 * 86400] + $sd_smart]], $sd_now);
check('čas čtení SMART starší 400 dní nebo z budoucnosti není čas čtení', [$sd_old[0]['smart']['checked_at'], $sd_old[1]['smart']['checked_at'], $sd[0]['smart']['checked_at']], [null, null, $sd_now - 97]);
check('neznámý transport je other, neplatný port a přípojný bod null', (function () use ($sd_disk, $sd_now) {
    $d = bk_sanitize_storage_disks([['transport' => 'scsi', 'port' => 'ata 1;', 'partitions' => [['name' => 'sda1', 'mount' => 'srv', 'fstype' => 'BTRFS!', 'used_pct' => 101]]] + $sd_disk], $sd_now)[0];
    return [$d['transport'], $d['port'], $d['partitions'][0]['mount'], $d['partitions'][0]['fstype'], $d['partitions'][0]['used_pct']];
})(), ['other', null, null, null, null]);
check('bajty zapsané za život disku se nezaokrouhlí ani nad 2^53', bk_sanitize_storage_disks([['smart' => ['written_bytes' => 9007199254740993] + $sd_smart] + $sd_disk], $sd_now)[0]['smart']['written_bytes'], 9007199254740993);
check('co není seznam, není hlášení disků; prázdný seznam = žádný disk', [bk_sanitize_storage_disks(null, $sd_now), bk_sanitize_storage_disks([], $sd_now)], [null, []]);

$sd_pending = bk_sanitize_storage_disks([['smart' => ['state' => 'pending']] + $sd_disk], $sd_now)[0];
check('stejný před i po prvním čtení SMART', [$sd_pending['key'], strlen($sd[0]['key'])], [$sd[0]['key'], 16]);
$sd_key = fn (array $change) => bk_sanitize_storage_disks([$change + $sd_disk], $sd_now)[0]['key'];
check_true('jiný port nebo velikost → jiný klíč', count(array_unique([$sd[0]['key'], $sd_key(['port' => 'ata2']), $sd_key(['size_bytes' => 240057409536]), $sd_key(['transport' => 'usb'])])) === 4);

$tools = bk_sanitize_agent_tools(['smartctl' => true, 'smart_drivedb' => 1, 'hostapd_cli' => 'yes', 'iw' => false, 'ethtool' => false,
    'pkg_manager' => 'dpkg', 'smart_probe_age_s' => 97, 'smart_probe_running_s' => -1, 'shell' => '/bin/ash']);
check('nástroje routeru: jen přísné true/false, neznámý správce balíčků a záporný čas jsou null',
    $tools, ['smartctl' => true, 'smart_drivedb' => null, 'hostapd_cli' => null, 'iw' => false, 'librespeed_cli' => null, 'ethtool' => false, 'tc' => null,
        'pkg_manager' => null, 'smart_probe_age_s' => 97, 'smart_probe_running_s' => null]);
check('starší agent nástroje neposílá: null, ne samá false', bk_sanitize_agent_tools(null), null);

// --- bk_sanitize_collect_errors: the collectors a run gave up on --------------
// The tags are named in a collection issue on the page, so only the agreed
// grammar `kind:tag[:name]` gets through; everything else is dropped whole.
check('platné tokeny projdou v pořadí od agenta', bk_sanitize_collect_errors([
    'stuck:wifi:phy0-ap0', 'timeout:df_root', 'skipped:wifi:wlan0', 'budget:wifi:phy1-ap0', 'error:ubus_dump',
]), ['stuck:wifi:phy0-ap0', 'timeout:df_root', 'skipped:wifi:wlan0', 'budget:wifi:phy1-ap0', 'error:ubus_dump']);
check('opakovaný token se uloží jednou', bk_sanitize_collect_errors(['timeout:nft', 'timeout:nft', 'timeout:wg']),
    ['timeout:nft', 'timeout:wg']);
check('mimo gramatiku se zahodí celý token, ne jen jeho část', bk_sanitize_collect_errors([
    'crashed:df_root',            // neznámý druh
    'timeout:DF_ROOT',            // tag velkými písmeny
    'timeout:seventeen_letters',  // tag delší než 16 znaků
    'timeout:wifi:phy0/ap0',      // lomítko ve jménu
    'timeout:wifi:' . str_repeat('a', 33),
    "timeout:df_root\n",          // `$` by koncový řádek pustil
    'timeout:',
    'timeout:wifi:phy0:ap0',
    'timeout:wifi:<b>x</b>',
    42, null, true, ['timeout:df_root'],
    'timeout:wifi:phy0-ap0.5_x',
]), ['timeout:wifi:phy0-ap0.5_x']);
check('nejvýš 32 tokenů', count(bk_sanitize_collect_errors(array_map(fn (int $i): string => 'timeout:wifi:r' . $i, range(1, 40)))), 32);
check('a jsou to prvních 32', bk_sanitize_collect_errors(array_map(fn (int $i): string => 'timeout:wifi:r' . $i, range(1, 40)))[31] ?? null,
    'timeout:wifi:r32');
check('klíče objektu se zahodí, zůstane seznam', bk_sanitize_collect_errors(['a' => 'timeout:top', 'b' => 'bad', 'c' => 'stuck:logread']),
    ['timeout:top', 'stuck:logread']);
check('agent bez klíče nic netvrdí (null), prázdný seznam = nic neselhalo',
    [bk_sanitize_collect_errors(null), bk_sanitize_collect_errors('timeout:df_root'), bk_sanitize_collect_errors([])], [null, null, []]);

// --- bk_counter_step / bk_wan_counter_steps: WAN error and drop counters -------
// Stored as STEPS (new events per report). A reset is unknowable, not "the
// value since boot": that number is link bring-up noise and would feed a rule.
check('přírůstek je rozdíl proti minulému hlášení', [bk_counter_step(7, 12, true), bk_counter_step(7, 7, true)], [5, 0]);
check('null na kterékoli straně zůstává null', [bk_counter_step(null, 5, true), bk_counter_step(5, null, true), bk_counter_step(null, null, true)], [null, null, null]);
check('restart routeru: přírůstek je neznámý, ne hodnota od startu', bk_counter_step(120, 4, true), null);

$cnt = fn (int $errors, int $drops = 0, ?int $flaps = 0, ?int $ct = 0) => ['wan_rx_errors' => $errors, 'wan_tx_errors' => 0,
    'wan_rx_dropped' => $drops, 'wan_tx_dropped' => 0, 'conntrack_drop' => $ct, 'wan_carrier_down_count' => $flaps, 'wan_rx_ring_drops' => null];
$first = bk_wan_counter_steps(null, $cnt(7, 120, 3, 1), 'eth2', 5000, null);
check('první hlášení = žádný přírůstek', array_values(array_unique(array_values($first['steps']), SORT_REGULAR)), [null]);
$second = bk_wan_counter_steps($first['state'], $cnt(9, 125, 4, 1), 'eth2', 5060, null);
check('druhé hlášení: chyby, zahození, výpadky linky a odmítnutá spojení jsou přírůstky', $second['steps'],
    ['wan_errors' => 2, 'wan_drops' => 5, 'wan_ring_drops' => null, 'wan_link_flaps' => 1, 'conntrack_drops' => 0,
        'wan_rx_overrun' => null, 'wan_rx_discard' => null, 'wan_crc_errors' => null, 'wan_mac_rx_errors' => null,
        'wan_refill_errors' => null, 'wan_oversize' => null]);
$rebooted = bk_wan_counter_steps($second['state'], $cnt(40, 300, 9, 5), 'eth2', 90, null);
check('restart, po kterém čítač stihl přerůst starou hodnotu, se pozná podle uptime', array_values(array_unique(array_values($rebooted['steps']), SORT_REGULAR)), [null]);
check('po restartu se počítá od nové hodnoty', bk_wan_counter_steps($rebooted['state'], $cnt(41, 300, 9, 5), 'eth2', 150, null)['steps']['wan_errors'], 1);
$moved = bk_wan_counter_steps($second['state'], $cnt(10, 126, 4, 2), 'eth0', 5120, null);
check('jiné WAN zařízení = žádný přírůstek', array_values(array_unique(array_values($moved['steps']), SORT_REGULAR)), [null]);
check('bez známého uptime nejde restart vyloučit: žádný přírůstek', bk_wan_counter_steps($second['state'], $cnt(10), 'eth2', null, null)['steps']['wan_errors'], null);
$one_side = bk_wan_counter_steps($second['state'], ['wan_tx_errors' => null] + $cnt(10, 126, 4, 1), 'eth2', 5120, null);
check('součet směrů je známý, jen když jsou známé oba', [$one_side['steps']['wan_errors'], $one_side['steps']['wan_drops']], [null, 1]);
$gap = bk_wan_counter_steps($second['state'], array_fill_keys(array_keys($cnt(0)), null), 'eth2', 5120, null);
$after_gap = bk_wan_counter_steps($gap['state'], $cnt(12, 125, 4, 1), 'eth2', 5180, null);
check('minuta bez čtení čítačů nic neztratí: další přírůstek ji překlene', [$gap['steps']['wan_errors'], $after_gap['steps']['wan_errors']], [null, 3]);
check('agent, který čítače nečte, žádný stav neukládá', bk_wan_counter_steps(null, [], null, 300, null)['state'], null);

// Ring drops are read once an hour (ethtool -S): a step only with a new reading.
$ring = fn ($prev, ?int $drops, int $uptime, int $checked) => bk_wan_counter_steps($prev, ['wan_rx_ring_drops' => $drops] + $cnt(0), 'eth2', $uptime, $checked);
$r1 = $ring(null, 100, 1000, 1789550000);
$r2 = $ring($r1['state'], 100, 1060, 1789550000);
$r3 = $ring($r2['state'], 140, 4600, 1789553600);
$r4 = $ring($r3['state'], null, 8200, 1789557200);
$r5 = $ring($r4['state'], 150, 11800, 1789560800);
check('zahozené rámce portu: přírůstek jen v hlášení s novým čtením, jinak null', [$r1['steps']['wan_ring_drops'], $r2['steps']['wan_ring_drops'], $r3['steps']['wan_ring_drops']], [null, null, 40]);
check('čtení bez ethtool řetěz přeruší, nula z něj nevznikne', [$r4['steps']['wan_ring_drops'], $r5['steps']['wan_ring_drops']], [null, null]);
// A reboot empties the router's hourly cache, so the first report after it
// carries a fresh reading: no step against the value from before the reboot.
$r_boot = $ring($r3['state'], 5, 60, 1789553700);
check('restart mezi dvěma čteními: první čtení po něm nemá přírůstek, další ano',
    [$r_boot['steps']['wan_ring_drops'], $ring($r_boot['state'], 900, 3660, 1789557300)['steps']['wan_ring_drops']], [null, 895]);

// --- The WAN port's own counters (agent 0.1.13): hourly steps like the ring ----
// They come from the same `ethtool -S` read, so the same gate applies: a step
// only on the report with a NEW wan_path.checked_at. A name the driver does not
// print is null and stays null; a measured 0 is a step of 0.
$pc_cnt = ['wan_rx_errors' => 0, 'wan_tx_errors' => 0, 'wan_rx_dropped' => 0, 'wan_tx_dropped' => 0,
    'conntrack_drop' => 0, 'wan_carrier_down_count' => 0];
$pc_keys = ['wan_rx_overrun', 'wan_rx_discard', 'wan_crc_errors', 'wan_mac_rx_errors', 'wan_refill_errors', 'wan_oversize'];
$pc = fn ($prev, array $port, int $uptime, int $checked) => bk_wan_counter_steps($prev, $port + $pc_cnt, 'eth2', $uptime, $checked);
$pc_steps = fn (array $res): array => array_intersect_key($res['steps'], array_flip($pc_keys));
$pc_a = ['wan_rx_ring_drops' => 7, 'rx_overrun' => 2, 'rx_discard' => 5, 'bad_crc_event' => 3, 'mac_receive_error' => 1,
    'refill_errors' => 4, 'oversize_received' => 0];
$pc1 = $pc(null, $pc_a, 1000, 1789550000);
$pc2 = $pc($pc1['state'], $pc_a, 1060, 1789550000);
$pc3 = $pc($pc2['state'], ['rx_overrun' => 12, 'rx_discard' => 5, 'bad_crc_event' => 3, 'mac_receive_error' => 1,
    'refill_errors' => 9, 'oversize_received' => 0, 'wan_rx_ring_drops' => 17], 4600, 1789553600);
check('čítače portu: první čtení nemá přírůstek, minuta beze změny času také ne',
    [array_unique(array_values($pc_steps($pc1)), SORT_REGULAR), array_unique(array_values($pc_steps($pc2)), SORT_REGULAR)], [[null], [null]]);
check('čítače portu: nové hodinové čtení dá přírůstek každého, změřená nula zůstane nulou',
    $pc_steps($pc3), ['wan_rx_overrun' => 10, 'wan_rx_discard' => 0, 'wan_crc_errors' => 0, 'wan_mac_rx_errors' => 0,
        'wan_refill_errors' => 5, 'wan_oversize' => 0]);
check('čítače portu: prstenec počítá dál stejně jako dřív', $pc3['steps']['wan_ring_drops'], 10);
// A driver that prints only the two ring counters: the other four are unknown.
$pc4 = $pc($pc3['state'], ['rx_overrun' => 13, 'rx_discard' => 6, 'wan_rx_ring_drops' => 19], 8200, 1789557200);
check('čítače portu: název, který ovladač nevypíše, je null, ne nula',
    $pc_steps($pc4), ['wan_rx_overrun' => 1, 'wan_rx_discard' => 1, 'wan_crc_errors' => null, 'wan_mac_rx_errors' => null,
        'wan_refill_errors' => null, 'wan_oversize' => null]);
check('čítače portu: po chybějícím čtení se řetěz obnoví až dalším čtením',
    $pc_steps($pc($pc4['state'], $pc_a + ['bad_crc_event' => 3], 11800, 1789560800))['wan_crc_errors'], null);
check('čítače portu: pokles (restart ovladače) není přírůstek',
    $pc_steps($pc($pc3['state'], ['refill_errors' => 2] + $pc_a, 8200, 1789557200))['wan_refill_errors'], null);
// A state saved by the server before this release knows only the ring: its
// first reading with the new counters starts them, it books no total.
$pc_old = $pc1['state'];
foreach (['rx_overrun', 'rx_discard', 'bad_crc_event', 'mac_receive_error', 'refill_errors', 'oversize_received'] as $pc_k) {
    unset($pc_old[$pc_k]);
}
$pc5 = $pc($pc_old, ['wan_rx_ring_drops' => 9] + $pc_a, 4600, 1789553600);
check('čítače portu: stav z doby před nimi dá první přírůstek null, prstenec pokračuje',
    [array_unique(array_values($pc_steps($pc5)), SORT_REGULAR), $pc5['steps']['wan_ring_drops']], [[null], 2]);

// --- bk_sanitize_wan_path ------------------------------------------------------
$wp = bk_sanitize_wan_path(['checked_at' => 1789553100, 'flow_offloading' => true, 'flow_offloading_hw' => 'false', 'flowtable_active' => 1,
    'packet_steering' => 'unset', 'packet_steering_active' => true, 'wan_rps_mask' => '3', 'wan_threaded_napi' => false, 'wan_rx_ring_drops' => -1,
    'sqm' => [['iface' => 'eth2', 'download_kbps' => 0, 'upload_kbps' => 900000, 'egress_dropped' => null, 'ingress_dropped' => 12, 'script' => 'x'], ['iface' => 'eth2; reboot'], 'x'],
    'lan_port_max_mbit' => 1000, 'lan_port_cap_mbit' => 0, 'lan_conduits' => [['dev' => 'eth1', 'mbit' => 1000, 'mac' => 'x'], ['dev' => null]], 'gateway' => 'x']);
check('cesta WAN: přísné true/false, hodnota mimo rozsah null, neznámé klíče pryč',
    [$wp['flow_offloading'], $wp['flow_offloading_hw'], $wp['flowtable_active'], $wp['wan_rx_ring_drops'], $wp['lan_port_cap_mbit'], array_key_exists('gateway', $wp)],
    [true, null, null, null, null, false]);
check('nulová rychlost fronty SQM znamená neomezený směr, ne 0 kbit/s', $wp['sqm'],
    [['iface' => 'eth2', 'download_kbps' => null, 'upload_kbps' => 900000, 'egress_dropped' => null, 'ingress_dropped' => 12]]);
check('vedení LAN portů nese jen zařízení a rychlost', $wp['lan_conduits'], [['dev' => 'eth1', 'mbit' => 1000]]);
$wp_null = bk_sanitize_wan_path(['sqm' => null, 'lan_conduits' => 'x']);
check('sqm null (nešlo ověřit) se nezmění na prázdný seznam (ověřeno, žádná fronta)', [$wp_null['sqm'], bk_sanitize_wan_path(['sqm' => []])['sqm'], $wp_null['lan_conduits']], [null, [], null]);
check('starší agent cestu WAN neposílá', bk_sanitize_wan_path(null), null);

// Agent 0.1.13: the port's own counters and the SFP module's readings.
$wp13 = bk_sanitize_wan_path(['rx_overrun' => 2, 'rx_discard' => '5', 'bad_crc_event' => 0, 'mac_receive_error' => -1,
    'refill_errors' => 4.5, 'oversize_received' => null, 'sfp_temp_mc' => 49000, 'sfp_temp_max_mc' => 70000,
    'sfp_temp_crit_mc' => 200001, 'sfp_rx_power_uw' => 350, 'sfp_rx_power_min_uw' => 100001, 'sfp_rx_power_lcrit_uw' => 'x',
    'sfp_phy_hwmon' => 'true', 'sfp_serial' => 'ABC123']);
check('čítače portu: celé číslo i jako text, záporné a desetinné null, změřená nula zůstane',
    [$wp13['rx_overrun'], $wp13['rx_discard'], $wp13['bad_crc_event'], $wp13['mac_receive_error'], $wp13['refill_errors'], $wp13['oversize_received']],
    [2, 5, 0, null, null, null]);
check('modul SFP: m°C a µW v rozsahu, mimo něj null; příznak PHY jen přísný bool; sériové číslo pryč',
    [$wp13['sfp_temp_mc'], $wp13['sfp_temp_max_mc'], $wp13['sfp_temp_crit_mc'], $wp13['sfp_rx_power_uw'],
        $wp13['sfp_rx_power_min_uw'], $wp13['sfp_rx_power_lcrit_uw'], $wp13['sfp_phy_hwmon'], array_key_exists('sfp_serial', $wp13)],
    [49000, 70000, null, 350, null, null, null, false]);
check('modul SFP: záporná teplota je měření a false u PHY zůstane false',
    [bk_sanitize_wan_path(['sfp_temp_mc' => -5000, 'sfp_phy_hwmon' => false])['sfp_temp_mc'], bk_sanitize_wan_path(['sfp_phy_hwmon' => false])['sfp_phy_hwmon']],
    [-5000, false]);

// --- bk_sanitize_lan_ports -----------------------------------------------------
$lp = bk_sanitize_lan_ports(['bridge' => 'br-lan', 'clients_total' => 6, 'mac' => 'x',
    'ports' => [
        ['name' => 'lan0', 'link' => true, 'speed_mbit' => 1000, 'duplex' => 'full', 'max_mbit' => 1000, 'partner_max_mbit' => 1000, 'clients' => 3, 'mac' => 'x'],
        ['name' => 'lan1', 'link' => true, 'speed_mbit' => 100, 'duplex' => 'full', 'max_mbit' => 1000, 'partner_max_mbit' => 100, 'clients' => 0],
        // A port with no carrier that still carries a rate: the agent does
        // not send this, a broken one might - and a rate on a dead port
        // reads like a measurement of a live one.
        ['name' => 'lan2', 'link' => false, 'speed_mbit' => 1000, 'duplex' => 'full', 'max_mbit' => 1000, 'partner_max_mbit' => 1000, 'clients' => 0],
        ['name' => 'lan3', 'link' => null, 'speed_mbit' => 'fast', 'duplex' => 'plný', 'max_mbit' => 0, 'partner_max_mbit' => 2000000, 'clients' => 9999],
        ['name' => 'lan4; reboot', 'link' => true],
        ['link' => true],
        'lan5',
    ],
    'conduits' => [['dev' => 'eth1', 'link' => true, 'speed_mbit' => 1000, 'duplex' => 'full'], ['dev' => null], 'x']]);
check('LAN porty: jen známé klíče, jméno musí vypadat jako síťové zařízení',
    [array_column($lp['ports'], 'name'), array_key_exists('mac', $lp), array_key_exists('mac', $lp['ports'][0])],
    [['lan0', 'lan1', 'lan2', 'lan3'], false, false]);
check('LAN port bez linku nemá vyjednanou rychlost, duplex ani protistranu',
    [$lp['ports'][2]['speed_mbit'], $lp['ports'][2]['duplex'], $lp['ports'][2]['partner_max_mbit']], [null, null, null]);
check('LAN port: nečitelná hodnota je null, ne dohad; nula klientů je měření',
    [$lp['ports'][3]['speed_mbit'], $lp['ports'][3]['duplex'], $lp['ports'][3]['max_mbit'],
        $lp['ports'][3]['partner_max_mbit'], $lp['ports'][3]['clients'], $lp['ports'][1]['clients']],
    [null, null, null, null, null, 0]);
check('LAN porty: vedení ke CPU nese jen zařízení, link, rychlost a duplex',
    [$lp['conduits'], $lp['bridge'], $lp['clients_total']],
    [[['dev' => 'eth1', 'link' => true, 'speed_mbit' => 1000, 'duplex' => 'full']], 'br-lan', 6]);
check('starší agent přepínač neposílá a router, který se nemohl podívat, hlásí null',
    [bk_sanitize_lan_ports(null), bk_sanitize_lan_ports(['bridge' => 'br-lan', 'ports' => []]),
        bk_sanitize_lan_ports(['bridge' => 'br-lan', 'conduits' => [], 'clients_total' => 0])],
    [null, null, null]);
// 16 ports is past any board the agent runs on; a longer list is malformed.
$lp_many = bk_sanitize_lan_ports(['ports' => array_map(fn ($i) => ['name' => "lan{$i}", 'link' => false, 'clients' => 0], range(0, 39))]);
check('LAN porty: seznam má strop a přepočítaný součet se nepodsouvá',
    [count($lp_many['ports']), $lp_many['clients_total'], $lp_many['bridge'], $lp_many['conduits']], [16, null, null, []]);

// --- bk_details_fit / bk_ingest_issue_add: nothing is dropped silently ----------
$fit_small = bk_details_fit(['cpu' => 12.5, 'wifi_radios' => [['radio' => 'phy0-ap0']], 'details_dropped' => ['storage_disks']], 60000, ['fs_alerts']);
check('hlášení, které se vejde, seznam zahozených klíčů vynuluje', [$fit_small['dropped'], json_decode($fit_small['json'], true)['details_dropped']], [[], []]);
$fit_big = ['cpu' => 12.5, 'storage_disks' => array_fill(0, 300, str_repeat('d', 100)), 'wifi_radios' => array_fill(0, 200, str_repeat('r', 100)),
    'interfaces' => array_fill(0, 50, 'eth0'), 'fs_alerts' => array_fill(0, 400, str_repeat('f', 100)), 'ingest_issues' => [['type' => 'x']], 'note' => str_repeat('n', 500)];
$fit = bk_details_fit($fit_big, 60000, ['fs_alerts', 'ingest_issues']);
$fit_kept = json_decode($fit['json'], true);
// fs_alerts is the BIGGEST list here and survives anyway: shedding it would
// hide exactly the alert the blob exists for. Unprotected lists go by size.
check('při přetečení jdou největší nechráněné seznamy první a jejich jména se zapíšou', [$fit['dropped'], $fit_kept['details_dropped']], [['storage_disks', 'wifi_radios'], ['storage_disks', 'wifi_radios']]);
check_true('při přetečení zůstane fs_alerts i ingest_issues', isset($fit_kept['fs_alerts'], $fit_kept['ingest_issues'], $fit_kept['cpu']) && strlen($fit['json']) <= 60000);
$fit_str = bk_details_fit(['cpu' => 1, 'blob' => str_repeat('x', 900), 'list' => array_fill(0, 5, 'abcdefgh')], 300, []);
check('když seznamy nestačí, jdou i dlouhé řetězce a skaláry zůstanou', [$fit_str['dropped'], json_decode($fit_str['json'], true)['cpu']], [['list', 'blob'], 1]);

$issues = [];
foreach (range(1, 7) as $n) {
    $issues = bk_ingest_issue_add($issues, 'passthrough_key_limit', "key_{$n}");
}
check('problémů příjmu je nejvýš pět a nesou typ, klíč a velikost', [count($issues), $issues[0], bk_ingest_issue_add([], 'passthrough_too_large', 'big_list', 9000)[0]],
    [5, ['type' => 'passthrough_key_limit', 'key' => 'key_1', 'bytes' => null], ['type' => 'passthrough_too_large', 'key' => 'big_list', 'bytes' => 9000]]);

// --- bk_metric_column_map: the router metrics of releases 0.1.7 and 0.1.9 -----
// A metric missing from the map is stored every minute and read by nobody;
// a metric whose key is longer than metrics_daily.metric_key is rolled up into
// a TRUNCATED key and its chart stays empty for 30 days before anyone notices.
$reg = bk_metric_column_map();
$reg_new = [
    'wifi_noise_24g', 'wifi_noise_5g', 'wifi_noise_6g',
    'wifi_busy_24g', 'wifi_busy_5g', 'wifi_busy_6g',
    'wifi_busy_other_24g', 'wifi_busy_other_5g', 'wifi_busy_other_6g',
    'wifi_weak_clients', 'wifi_wpa2_clients', 'wifi_6e_unserved', 'wifi_5g_capable_24g',
    'cpu_core_max', 'cpu_core_max_softirq', 'wan_rx_mbps', 'wan_tx_mbps',
    'wan_errors', 'wan_drops', 'wan_ring_drops', 'wan_link_flaps', 'conntrack_drops',
    'agent_run_ms', 'clock_skew_s',
    // Agent 0.1.9: the CPU time of the previous run.
    'agent_prev_cpu_ms',
    // Agent 0.1.13: the WAN port's own counters, hourly steps.
    'wan_rx_overrun', 'wan_rx_discard', 'wan_crc_errors', 'wan_mac_rx_errors', 'wan_refill_errors', 'wan_oversize',
];
check('registr metrik: všech 31 metrik routeru v něm je', [count($reg_new), array_values(array_diff($reg_new, array_keys($reg)))], [31, []]);
// schema.sql read as health.php and cron read it (db.php, bk_schema_parse).
bk_test_load_functions(__DIR__ . '/../db.php', ['bk_schema_parse']);
check('schéma: tabulky a sloupce v pořadí souboru, klíče, indexy ani omezení sloupci nejsou', bk_schema_parse(
    "-- komentář\nCREATE TABLE IF NOT EXISTS `a` (\n  `id` INT AUTO_INCREMENT PRIMARY KEY,\n  `jmeno` VARCHAR(5) DEFAULT NULL, -- `x` uvnitř\n"
    . "  KEY `idx_jmeno` (`jmeno`),\n  UNIQUE KEY `u` (`id`),\n  CONSTRAINT `fk` FOREIGN KEY (`id`) REFERENCES `b` (`id`)\n) ENGINE=InnoDB;\n\n"
    . "CREATE TABLE IF NOT EXISTS `b` (\n  `id` INT\n) ENGINE=InnoDB;\nINSERT INTO `a` (`id`) VALUES (1);\n"),
    ['a' => ['id', 'jmeno'], 'b' => ['id']]);
check('schéma: text bez CREATE TABLE nedá žádnou tabulku', bk_schema_parse("SELECT 1;\n"), []);
$schema_tables = bk_schema_parse((string)file_get_contents(__DIR__ . '/../schema.sql'));
check('schéma: schema.sql dá každou svou tabulku, žádnou bez sloupců', [
    count($schema_tables), array_keys(array_filter($schema_tables, fn ($cols) => $cols === [])),
    in_array('metric_annotations', array_keys($schema_tables), true),
], [preg_match_all('/CREATE TABLE IF NOT EXISTS/', (string)file_get_contents(__DIR__ . '/../schema.sql')), [], true]);
// bk_schema_missing() from a copy of db.php in a folder of its own, against
// what a database answers from information_schema. Without a schema.sql to
// compare with it says so (null), and asks the database nothing.
$sm_dir = sys_get_temp_dir() . '/bk_schema_missing_' . bin2hex(random_bytes(4));
@mkdir($sm_dir);
copy(__DIR__ . '/../db.php', $sm_dir . '/db.php');
bk_test_load_functions($sm_dir . '/db.php', ['bk_schema_missing']);
$sm_pdo = new class ('sqlite::memory:') extends PDO {
    public int $queries = 0;
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $this->queries++;
        // Columns come back in MySQL's own case, which may differ from the file's.
        return parent::query("SELECT 'a' AS TABLE_NAME, 'ID' AS COLUMN_NAME UNION ALL SELECT 'c', 'id'");
    }
};
$sm_none = bk_schema_missing($sm_pdo);
file_put_contents($sm_dir . '/schema.sql', "CREATE TABLE IF NOT EXISTS `a` (\n  `id` INT,\n  `nova` INT\n) ENGINE=InnoDB;\n"
    . "CREATE TABLE IF NOT EXISTS `b` (\n  `id` INT\n) ENGINE=InnoDB;\n");
check('schéma: bez schema.sql není s čím srovnat (null, žádný dotaz), jinak chybějící tabulka a sloupec jménem',
    [$sm_none, $sm_pdo->queries, bk_schema_missing($sm_pdo)], [null, 0, ['tables' => ['b'], 'columns' => ['a.nova']]]);
@unlink($sm_dir . '/schema.sql');
@unlink($sm_dir . '/db.php');
@rmdir($sm_dir);
$reg_bad_col = [];
$reg_bad_only = [];
$reg_long = [];
foreach ($reg_new as $reg_key) {
    $reg_def = $reg[$reg_key] ?? [];
    if (($reg_def['col'] ?? null) !== $reg_key || !in_array($reg_key, $schema_tables['vps_metrics'] ?? [], true)) {
        $reg_bad_col[] = $reg_key;
    }
    // The agents of servers say how long they ran and what time they have, too.
    $reg_only = in_array($reg_key, ['agent_run_ms', 'clock_skew_s', 'agent_prev_cpu_ms'], true) ? ['openwrt', 'vps'] : ['openwrt'];
    if (($reg_def['only'] ?? null) !== $reg_only) {
        $reg_bad_only[] = $reg_key;
    }
    // metrics_daily.metric_key is VARCHAR(30).
    if (strlen($reg_key) > 30) {
        $reg_long[] = $reg_key;
    }
}
foreach ($reg as $reg_key => $reg_def) {
    if (!empty($reg_def['counter']) && strlen($reg_key . BK_COUNTER_DAY_SUFFIX) > 30) {
        $reg_long[] = $reg_key;
    }
}
check('registr metrik: klíč = sloupec vps_metrics a sloupec existuje ve schématu', $reg_bad_col, []);
check('registr metrik: nové metriky posílá jen OpenWrt, o běhu agenta i servery', $reg_bad_only, []);
check('registr metrik: klíč se vejde do metrics_daily.metric_key', $reg_long, []);
$reg_steps = [];
foreach ($reg as $reg_key => $reg_def) {
    if (($reg_def['step'] ?? false) === true) {
        $reg_steps[] = $reg_key;
        // A step is already a difference; reading it as a cumulative
        // counter as well would subtract the same minute twice.
        check_true("registr metrik: krokovou metriku {$reg_key} nikdo nečte jako čítač", ($reg_def['counter'] ?? false) === false);
    }
}
check('registr metrik: krokových metrik je přesně dvanáct', $reg_steps,
    ['net_errors', 'wan_errors', 'wan_drops', 'wan_ring_drops', 'wan_link_flaps', 'conntrack_drops',
        'wan_rx_overrun', 'wan_rx_discard', 'wan_crc_errors', 'wan_mac_rx_errors', 'wan_refill_errors', 'wan_oversize']);

// --- Fixture: the user's Turris Omnia (tests/fixtures/omnia_router.php) -------
// Every "must fire / must not fire on this router" test of the router release
// stands on this file, so the file itself is held to the rules of the release:
// masked, honest about what was not measured, and in step with the schema.
{
    $omnia = require __DIR__ . '/fixtures/omnia_router.php';
    $omnia_src = (string)file_get_contents(__DIR__ . '/fixtures/omnia_router.php');
    $omnia_p = $omnia['payload'];
    $table_columns = fn (string $table): array => $schema_tables[$table] ?? [];
    $all_keys = function (array $a) use (&$all_keys): array {
        $keys = [];
        foreach ($a as $k => $v) {
            if (is_string($k)) {
                $keys[] = $k;
            }
            if (is_array($v)) {
                $keys = array_merge($keys, $all_keys($v));
            }
        }
        return $keys;
    };

    check('Omnia: A8 fixture nenese MAC, BSSID ani IP adresu', preg_match('/(?:[0-9a-f]{2}[:-]){5}[0-9a-f]{2}|\b\d{1,3}(?:\.\d{1,3}){3}\b/i', $omnia_src . json_encode($omnia)), 0);
    check('Omnia: A8 žádný klíč nepojmenovává sériové číslo, WWN ani MAC', array_values(preg_grep('/serial|wwn|eui|guid|cid|bssid|^mac/i', $all_keys($omnia))), []);
    check('Omnia: A1 jediný disk je sda a o eMMC není nic nulou', [array_column($omnia_p['storage_disks'], 'name'), $omnia_p['storage_disks'][0]['emmc']], [['sda'], null]);
    check('Omnia: A5 teplota je 67 °C, chybějící atribut 198 zůstává neznámý', [$omnia_p['storage_disks'][0]['smart']['temperature_c'], $omnia_p['storage_disks'][0]['smart']['offline_uncorrectable']], [67, null]);
    check('Omnia: bez ethtool a tc jsou zahozené rámce neznámé, ne nula', [$omnia_p['wan_path']['wan_rx_ring_drops'], $omnia_p['agent_tools']['ethtool'], $omnia_p['agent_tools']['tc']], [null, false, false]);
    check('Omnia: stav portu je z fyzického eth2, 174 zahozených rámců VLAN mu nepatří', [$omnia_p['wan_link_dev'], $omnia_p['wan_link_mbit'], $omnia_p['wan_rx_dropped']], ['eth2', 2500, 0]);
    check('Omnia: LAN porty sdílejí jedno gigabitové vedení eth1', [$omnia_p['wan_path']['lan_port_cap_mbit'], $omnia_p['wan_path']['lan_conduits']], [1000, [['dev' => 'eth1', 'mbit' => 1000]]]);
    $omnia_lan = bk_sanitize_lan_ports($omnia_p['lan_ports']);
    check('Omnia: přepínač má pět portů, dva bez kabelu, a ty nehlásí rychlost ani duplex',
        [array_column($omnia_lan['ports'], 'name'), array_column($omnia_lan['ports'], 'link'),
            array_column($omnia_lan['ports'], 'speed_mbit')],
        [['lan0', 'lan1', 'lan2', 'lan3', 'lan4'], [true, true, false, false, true], [1000, 100, null, null, 1000]]);
    check('Omnia: lan1 jede 100 kvůli protistraně, ne kvůli závadě - port sám umí 1000',
        [$omnia_lan['ports'][1]['partner_max_mbit'], $omnia_lan['ports'][1]['max_mbit'], $omnia_lan['ports'][0]['partner_max_mbit']],
        [100, 1000, 1000]);
    check('Omnia: všech pět portů visí na jednom gigabitovém vedení eth1',
        [$omnia_lan['conduits'], $omnia_lan['bridge']],
        [[['dev' => 'eth1', 'link' => true, 'speed_mbit' => 1000, 'duplex' => 'full']], 'br-lan']);
    check('Omnia: nesečtené počty zařízení zůstávají neznámé, ne nula',
        [$omnia_lan['ports'][0]['clients'], $omnia_lan['clients_total'], $omnia_lan['ports'][2]['clients']], [null, null, 0]);
    check('Omnia: vypnutá sekce SQM není fronta a měření rychlosti žádné není', [$omnia_p['wan_path']['sqm'], $omnia_p['speedtests']], [[], []]);
    check('Omnia: co router nezměřil, je neznámé (špička jádra, zaplnění conntrack, délka běhu)', [$omnia_p['cpu_core_max_pct'], $omnia_p['conntrack_pct'], $omnia_p['agent_run_ms']], [null, null, null]);
    check('Omnia: klíče agenta 0.1.9 starší záznam nezměřil, takže jsou null, ne nula',
        [array_key_exists('agent_prev_cpu_ms', $omnia_p), $omnia_p['agent_prev_cpu_ms'], array_key_exists('runs_skipped_killed', $omnia_p), $omnia_p['runs_skipped_killed']],
        [true, null, true, null]);
    check_false('Omnia: tarif není součástí hlášení, zadává ho až majitel', array_key_exists('wan_plan_down_mbit', $omnia_p));

    // The week and the disk day must fit the tables they are seeded into.
    $metric_map = bk_metric_column_map();
    $vps_columns = $table_columns('vps_metrics');
    $week_without_column = [];
    foreach (array_keys($omnia['week']['metrics']) as $metric_key) {
        $column = $metric_map[$metric_key]['col'] ?? $metric_key;
        if (!in_array($column, $vps_columns, true)) {
            $week_without_column[] = $metric_key;
        }
    }
    check('Omnia: každá týdenní metrika má sloupec ve vps_metrics', $week_without_column, []);
    check('Omnia: klíče metrik se vejdou do metrics_daily.metric_key', array_values(array_filter(array_keys($omnia['week']['metrics']), fn($k) => strlen($k) > 30)), []);
    check('Omnia: denní řádek disku zná jen sloupce storage_disk_daily', array_values(array_diff(array_keys($omnia['disk_day']), $table_columns('storage_disk_daily'))), []);
    check('Omnia: průměrná teplota disku za den je 67 °C', $omnia['disk_day']['temp_sum'] / $omnia['disk_day']['temp_n'], 67);
    check('Omnia: klíč disku je 16 hex znaků z transportu, portu, modelu a velikosti', preg_match('/^[0-9a-f]{16}$/', $omnia['disk_key']), 1);

    // The second radio (REAL_FACTS „Second radio phy3-ap0"): USB adapter,
    // 2,4 GHz, ovladač bez šumu a s prázdným survey. Fixture musí nést přesně
    // to, co agent z reálných záznamů posílá - jinak se serverová pravidla učí
    // na rádiu, které neexistuje.
    check('Omnia: druhé rádio má stejná pole jako první', array_diff(array_keys($omnia_p['wifi_radios'][0]), array_keys($omnia['second_radio'])), []);
    $omnia_r2 = $omnia['second_radio'];
    check('Omnia: druhé rádio je 2,4GHz AP na kanálu 5 s šesti klienty',
        [$omnia_r2['band'], $omnia_r2['channel'], $omnia_r2['frequency_mhz'], $omnia_r2['htmode'], $omnia_r2['clients']],
        ['2.4GHz', 5, 2432, 'HT20', 6]);
    check('Omnia: ovladač druhého rádia nehlásí šum ani obsazenost - null, ne nula',
        [$omnia_r2['noise'], $omnia_r2['snr_min'], $omnia_r2['busy_pct'], $omnia_r2['busy_other_pct'], $omnia_r2['busy_state']],
        [null, null, null, null, 'unsupported']);
    // CORE D11 („[refines REAL_FACTS]"): AP bez HE nikdy [HE] nenastaví, takže
    // stanice bez něj nic nedokazuje - známých je 0, ne 6.
    check('Omnia: na AP bez HE je schopnost 6 GHz neznámá (0 z 0), ne změřená nula ze šesti',
        [$omnia_r2['clients_caps_known'], $omnia_r2['clients_6ghz_capable'], $omnia_r2['clients_opclass_known']],
        [0, 0, 0]);
    check('Omnia: bez AKM řádku je stanice bez [MFP] WPA2 - 3 ze 6, zbytek neznámý',
        [$omnia_r2['clients_akm_known'], $omnia_r2['clients_wpa2'], $omnia_r2['clients_wpa3'], $omnia_r2['clients_8021x']],
        [3, 3, 0, 0]);
    check_true('Omnia: síla signálu druhého rádia se nezachytila, takže zůstává neznámá',
        $omnia_r2['signal_median'] === null && $omnia_r2['signal_min'] === null
        && $omnia_r2['clients_weak'] === null && $omnia_r2['bitrate_tx_avg_mbps'] === null);
    // Obě rádia dohromady: pásma se nesmějí slít a nezměřená hodnota nesmí
    // druhé pásmo vynulovat.
    $omnia_tot = bk_wifi_band_totals(bk_sanitize_wifi_radios(
        array_merge($omnia_p['wifi_radios'], [$omnia['second_radio']])));
    check('Omnia: dvě rádia, dvě pásma - klienti se nesčítají přes pásma',
        [$omnia_tot['wifi_clients_5g'], $omnia_tot['wifi_clients_24g'], $omnia_tot['wifi_clients_6g']],
        [4, 6, null]);
    check('Omnia: pásmo bez měřitelného šumu a obsazenosti zůstává neznámé',
        [$omnia_tot['wifi_noise_24g'], $omnia_tot['wifi_busy_24g'], $omnia_tot['wifi_busy_other_24g']],
        [null, null, null]);
    check('Omnia: 5GHz pásmo si své hodnoty podrží i vedle nezměřeného rádia',
        [$omnia_tot['wifi_noise_5g'], $omnia_tot['wifi_busy_5g'], $omnia_tot['wifi_busy_other_5g']],
        [-92.0, 3.5, 1.2]);
    check('Omnia: druhé rádio přidá tři WPA2 stanice, 6 GHz ale nikdo neobslouží',
        [$omnia_tot['wifi_wpa2_clients'], $omnia_tot['wifi_6e_unserved']], [3, 1]);

    // X9: a top-level key of the report is either stored as a metric or a
    // deliberate exemption of run_agent_metric_lint.php - otherwise the lint
    // turns red the day the agent really sends it.
    $nm_list = require __DIR__ . '/fixtures/agent_not_metrics.php';
    $stored_by_contract = ['wifi_clients_count', 'wan_link_mbit', 'conntrack_count', 'conntrack_pct', 'cpu_core_max_pct', 'cpu_core_max_softirq_pct', 'wan_rx_mbps', 'wan_tx_mbps', 'agent_run_ms', 'agent_prev_cpu_ms',
        // Stored per minute since schema 20260927r022 (vps_metrics.speedtest_active).
        'speedtest_active'];
    check('Omnia: každý klíč hlášení je ukládaná metrika, nebo vědomá výjimka lintu', array_values(array_diff(array_keys($omnia_p), $nm_list, $stored_by_contract)), []);
    check('Omnia: ukládané klíče mezi výjimkami lintu nejsou', array_values(array_intersect($stored_by_contract, $nm_list)), []);
}


// --- bk_pagerduty_dedup_key: a disk incident is not an outage -----------------
//
// Everything used to page under one key `bk-monitor-<id>`, so a WAN flap that
// resolved closed the open incident of a failing disk - and the on-call saw
// nothing until the disk died. The WAN and the LTE backup each have a key too:
// their recoveries closed the page of a server that was still down (R148).
check('storage_failing pageuje pod vlastním klíčem bk-monitor-6-storage',
    bk_pagerduty_dedup_key(6, 'storage_failing'), 'bk-monitor-6-storage');
foreach (['wan_lost' => 'bk-monitor-6-wan', 'wan_restored' => 'bk-monitor-6-wan',
    'lte_backup_lost' => 'bk-monitor-6-lte', 'lte_backup_restored' => 'bk-monitor-6-lte',
    'agent_offline' => 'bk-monitor-6', 'up' => 'bk-monitor-6'] as $s => $pd_key) {
    check("klíč pro {$s}", bk_pagerduty_dedup_key(6, $s, 'openwrt'), $pd_key);
}
check('agent u herního serveru má klíč svůj: jeho návrat ho zavře a výpadku služby se nedotkne',
    array_map(fn (string $s): string => bk_pagerduty_dedup_key(6, $s, 'teamspeak'), ['agent_offline', 'agent_online', 'down', 'up']),
    ['bk-monitor-6-agent', 'bk-monitor-6-agent', 'bk-monitor-6', 'bk-monitor-6']);
check('storage_recovered a storage_warning do PagerDuty nejdou (recovered)', bk_pagerduty_action('storage_recovered'), null);
check('storage_recovered a storage_warning do PagerDuty nejdou (warning)', bk_pagerduty_action('storage_warning'), null);
check('storage_failing pageuje', bk_pagerduty_action('storage_failing'), 'trigger');
check('down má dál klíč bk-monitor-6', bk_pagerduty_dedup_key(6, 'down'), 'bk-monitor-6');

// --- bk_storage_alert_eval: disk rules (CORE 3.5) -------------------------------
//
// The whole point is hysteresis: a disk sits at its limit for months, so an
// alert that fires on every hourly reading is an alert nobody reads.
$sd_now = 1758000000;
$sd_disk = function (array $smart = [], array $over = []): array {
    return array_merge([
        'key' => 'aaaabbbbccccdddd',
        'name' => 'sda',
        'transport' => 'sata',
        'rotational' => false,
        'emmc' => null,
        'smart' => array_merge([
            'state' => 'ok', 'passed' => true, 'checked_at' => 1,
            'model' => 'KINGSTON SUV500MS120G', 'protocol' => 'ATA',
        ], $smart),
    ], $over);
};
/** Event types of one evaluation, in order. */
$sd_types = fn (array $res): array => array_map(fn ($e) => $e['type'], $res['events']);
$sd_key = 'aaaabbbbccccdddd';

// Temperature: the user's SSD idles at 67 °C with a lifetime max of 68.
$sd_a = bk_storage_alert_eval([$sd_disk(['temperature_c' => 67])], [], $sd_now);
$sd_b = bk_storage_alert_eval([$sd_disk(['temperature_c' => 67])], $sd_a['states'], $sd_now + 3600);
check('Omnia: 67 °C dvakrát po sobě neupozorní', array_merge($sd_types($sd_a), $sd_types($sd_b)), []);

$sd_1 = bk_storage_alert_eval([$sd_disk(['temperature_c' => 70])], [], $sd_now);
$sd_2 = bk_storage_alert_eval([$sd_disk(['temperature_c' => 70])], $sd_1['states'], $sd_now + 3600);
$sd_3 = bk_storage_alert_eval([$sd_disk(['temperature_c' => 66])], $sd_2['states'], $sd_now + 7200);
$sd_4 = bk_storage_alert_eval([$sd_disk(['temperature_c' => 65])], $sd_3['states'], $sd_now + 10800);
check('70 °C jednou nic, podruhé varování, 66 °C drží, 65 °C obnoví',
    [$sd_types($sd_1), $sd_types($sd_2), $sd_types($sd_3), $sd_types($sd_4)],
    [[], ['disk_temp_critical'], [], ['disk_temp_normal']]);
check('varování o teplotě má status storage_warning', $sd_2['events'][0]['status'], 'storage_warning');
check('varování a jeho konec mluví o témže disku', array_map('bk_storage_about', [$sd_2['events'][0], $sd_4['events'][0]]), ["temp:{$sd_key}", "temp:{$sd_key}"]);

check('rotační limit 60, NVMe 80',
    [
        bk_disk_temp_limit(['smart' => ['rotation_rpm' => 5400]]),
        bk_disk_temp_limit(['transport' => 'nvme', 'smart' => []]),
        bk_disk_temp_limit(['rotational' => false, 'smart' => []]),
    ], [60, 80, 70]);

// SMART counters. A drive bought with three bad blocks must stay quiet.
$sd_c1 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 3])], [], $sd_now);
check('první pohled na 3 vadné bloky je tichý', $sd_types($sd_c1), []);
check('první pohled si uloží základnu', $sd_c1['states'][$sd_key]['base']['badblk'], 3);

$sd_c2 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 4])], $sd_c1['states'], $sd_now + 3600);
$sd_c3 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 4])], $sd_c2['states'], $sd_now + 7200);
check('3 → 4 vadné bloky = varování, stejné čtení znovu nic',
    [$sd_types($sd_c2), $sd_c2['events'][0]['status'], $sd_types($sd_c3)],
    [['disk_errors_growing'], 'storage_warning', []]);

// The baseline rises only with the alert, so growth during the cooldown is
// reported in full afterwards - never swallowed.
$sd_c4 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 6])], $sd_c2['states'], $sd_now + 10800);
$sd_c5 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 6])], $sd_c4['states'], $sd_now + 3600 + 90000);
check('růst během 24h odkladu se ohlásí po něm',
    [$sd_types($sd_c4), $sd_types($sd_c5)], [[], ['disk_errors_growing']]);
check_true('a ohlásí celý růst 4 → 6', str_contains($sd_c5['events'][0]['message'], '4 → 6'));

$sd_p = bk_storage_alert_eval([$sd_disk(['pending_sectors' => 2])], [], $sd_now);
check('čekající sektory při prvním pohledu = selhání',
    [$sd_types($sd_p), $sd_p['events'][0]['status']], [['disk_errors_growing'], 'storage_failing']);

$sd_d1 = bk_storage_alert_eval([$sd_disk(['reallocated_sectors' => 10])], [], $sd_now);
$sd_d2 = bk_storage_alert_eval([$sd_disk(['reallocated_sectors' => 4])], $sd_d1['states'], $sd_now + 3600);
check('pokles čítače sníží základnu potichu',
    [$sd_types($sd_d2), $sd_d2['states'][$sd_key]['base']['realloc']], [[], 4]);

// --- bk_storage_alert_eval: SMART failure, wear and disk replacement ------------
// exit bit 3 = the disk itself says FAILING, bit 4 = a prefail attribute is at its threshold.
$sd_fail = fn (): array => $sd_disk(['passed' => false, 'exit_bits' => 0x10, 'state' => 'failing']);
$sd_ok = fn (): array => $sd_disk(['passed' => true, 'exit_bits' => 0]);

$sd_f1 = bk_storage_alert_eval([$sd_fail()], [], $sd_now);
$sd_f2 = bk_storage_alert_eval([$sd_ok()], $sd_f1['states'], $sd_now + 3600);
$sd_f3 = bk_storage_alert_eval([$sd_ok()], $sd_f2['states'], $sd_now + 7200);
$sd_f4 = bk_storage_alert_eval([$sd_ok()], $sd_f3['states'], $sd_now + 10800);
check('SMART failed jednou, tři čtení passed po sobě → obnoveno, dvě nestačí',
    [$sd_types($sd_f1), $sd_types($sd_f2), $sd_types($sd_f3), $sd_types($sd_f4)],
    [['disk_smart_failed'], [], [], ['disk_smart_ok']]);
check('obnovení jde jako storage_recovered', $sd_f4['events'][0]['status'], 'storage_recovered');

// A prefail attribute crossing its threshold back and forth on a warm disk
// used to send an hourly failing/recovered pair.
$sd_g1 = bk_storage_alert_eval([$sd_fail()], [], $sd_now);
$sd_g2 = bk_storage_alert_eval([$sd_ok()], $sd_g1['states'], $sd_now + 3600);
$sd_g3 = bk_storage_alert_eval([$sd_fail()], $sd_g2['states'], $sd_now + 7200);
check('failing, ok, failing během 3 hodin = jedno upozornění a žádné obnovení',
    array_merge($sd_types($sd_g1), $sd_types($sd_g2), $sd_types($sd_g3)), ['disk_smart_failed']);

$sd_h = bk_storage_alert_eval([$sd_fail()], $sd_g3['states'], $sd_now + 12 * 3600);
check('nové selhání do 24 h od posledního upozornění se neposílá znovu', $sd_types($sd_h), []);
$sd_h2 = bk_storage_alert_eval([$sd_fail()], $sd_h['states'], $sd_now + 30 * 3600);
check('po 24 h se selhání připomene', $sd_types($sd_h2), ['disk_smart_failed']);

// A disk that hangs, answers with an error or sleeps comes with the values of
// its last reading. The weekly list asked only for the state, so a failing disk
// left it on the day it stopped answering, and the score asked for half of it.
$sd_signs = [
    'verdict' => ['passed' => false],
    'attribute' => ['passed' => true, 'exit_bits' => 0x10],
    'nvme' => ['passed' => null, 'critical_warning' => 0x08],
];
$sd_quiet = ['error', 'stuck', 'standby'];
$sd_rule = fn (array $disk): array => array_map(fn (array $i): array => [$i['id'], $i['severity'], $i['params']['reason']],
    bk_rec_rules_disk_health(['details' => ['storage_disks' => [$disk]]], [])['items']);
foreach ($sd_signs as $sd_reason => $sd_sign) {
    check("vadný disk ({$sd_reason}), který se odmlčel nebo usnul, je dál v týdenním seznamu",
        array_map(fn (string $s): array => $sd_rule($sd_disk(['state' => $s] + $sd_sign)), $sd_quiet),
        array_fill(0, 3, [['disk_smart_failing', 'critical', $sd_reason]]));
    check("a selhání se pošle i z posledního čtení ({$sd_reason})",
        array_map(fn (string $s): array => $sd_types(bk_storage_alert_eval([$sd_disk(['state' => $s] + $sd_sign)], [], $sd_now)), $sd_quiet),
        array_fill(0, 3, ['disk_smart_failed']));
}
check('bit 3 smartctl je verdikt disku, bity 5 až 7 o selhání nemluví',
    array_map(fn (int $bits): bool => bk_disk_fails(['state' => 'stuck', 'passed' => true, 'exit_bits' => $bits]), [0x08, 0x20, 0x40, 0x80, 0]),
    [true, false, false, false, false]);
check('disk bez čtení a dobrý disk, který usnul, vadné nejsou',
    [bk_disk_fails(['state' => 'error', 'passed' => null]), bk_disk_fails([]), bk_disk_fails(['state' => 'standby', 'passed' => true, 'exit_bits' => 0, 'critical_warning' => 0])],
    [false, false, false]);
// smartctl calls the test of an NVMe disk failed for every warning it has, bit 3 of its exit status too.
$sd_nvme = fn (int $warning, int $temp, string $state = 'failing'): array => $sd_disk(['state' => $warning === 0 ? 'ok' : $state, 'passed' => $warning === 0,
    'exit_bits' => $warning === 0 ? 0 : 0x08, 'critical_warning' => $warning, 'temperature_c' => $temp, 'model' => 'Samsung SSD 970', 'protocol' => 'NVMe'],
    ['name' => 'nvme0n1', 'transport' => 'nvme']);
$sd_run = function (array $readings) use ($sd_now): array {
    $states = [];
    $said = [];
    foreach ($readings as $n => $disk) {
        $res = bk_storage_alert_eval([$disk], $states, $sd_now + $n * 3600);
        $states = $res['states'];
        $said[] = implode(' ', array_map(fn (array $e): string => "{$e['type']} -> {$e['status']}: {$e['message']}", $res['events']));
    }
    return $said;
};
check('přehřátý NVMe není disk na výměnu: řekne se teplota, a konec až o pět stupňů níž', $sd_run([$sd_nvme(2, 73), $sd_nvme(2, 72), $sd_nvme(2, 74), $sd_nvme(0, 68), $sd_nvme(0, 67)]), ['',
    'disk_temp_critical -> storage_warning: Disk Samsung SSD 970 (nvme0n1) má 72 °C a sám hlásí teplotu mimo své meze.', '', '',
    'disk_temp_normal -> storage_recovered: Disk Samsung SSD 970 (nvme0n1) zchladl na 67 °C.']);
check('i když u toho usnul nebo se odmlčel', array_map(fn (string $s): string => $sd_run([$sd_nvme(2, 72, $s), $sd_nvme(2, 72, $s)])[1], $sd_quiet),
    array_fill(0, 3, 'disk_temp_critical -> storage_warning: Disk Samsung SSD 970 (nvme0n1) má 72 °C a sám hlásí teplotu mimo své meze.'));
check('přes limit své třídy se řekne limit', $sd_run([$sd_nvme(2, 81), $sd_nvme(2, 81), $sd_nvme(0, 76), $sd_nvme(0, 75)]), ['',
    'disk_temp_critical -> storage_warning: Disk Samsung SSD 970 (nvme0n1) má 81 °C (limit 80 °C).', '',
    'disk_temp_normal -> storage_recovered: Disk Samsung SSD 970 (nvme0n1) zchladl na 75 °C.']);
check('další přehřátí se poměřuje svou mezí, ne tou minulou', array_slice($sd_run([$sd_nvme(2, 72), $sd_nvme(2, 72), $sd_nvme(0, 67), $sd_nvme(2, 81), $sd_nvme(2, 81), $sd_nvme(0, 75)]), 2),
    ['disk_temp_normal -> storage_recovered: Disk Samsung SSD 970 (nvme0n1) zchladl na 67 °C.', '',
    'disk_temp_critical -> storage_warning: Disk Samsung SSD 970 (nvme0n1) má 81 °C (limit 80 °C).',
    'disk_temp_normal -> storage_recovered: Disk Samsung SSD 970 (nvme0n1) zchladl na 75 °C.']);
check('každé jiné varování NVMe je selhání, i spolu s teplotou',
    array_map(fn (int $bit): array => [$sd_types(bk_storage_alert_eval([$sd_nvme(2 | $bit, 72)], [], $sd_now)), bk_disk_fails($sd_nvme($bit, 40)['smart'])], [0x01, 0x04, 0x08, 0x10, 0x20, 0x40]),
    array_fill(0, 6, [['disk_smart_failed'], true]));
check('týdenní seznam přehřátý disk na výměnu neposílá', [$sd_rule($sd_nvme(2, 72)), $sd_rule($sd_nvme(3, 72))], [[], [['disk_smart_failing', 'critical', 'nvme']]]);
check('disk SATA, který neprošel, varování NVMe nemá a selhává dál', [bk_disk_fails($sd_disk(['passed' => false, 'critical_warning' => null])['smart']), bk_disk_says_hot($sd_fail()['smart'])], [true, false]);
// The line of the report: what the disk said last, and "v pořádku" only for one that answers.
$sd_line = fn (string $state, bool $fails): string => (string)bk_with_email_lang('cs', fn (): string => implode('', bk_digest_router_facts_lines(
    ['disks' => [['name' => 'sda', 'smart_state' => $state, 'smart_fails' => $fails]]])));
check('řádek reportu o disku', [$sd_line('stuck', true), $sd_line('ok', true), $sd_line('ok', false), $sd_line('stuck', false)],
    ['sda · SMART hlásí selhání', 'sda · SMART hlásí selhání', 'sda · SMART v pořádku', 'sda']);

$sd_w1 = bk_storage_alert_eval([$sd_disk(['wear_pct' => 89])], [], $sd_now);
$sd_w2 = bk_storage_alert_eval([$sd_disk(['wear_pct' => 90])], $sd_w1['states'], $sd_now + 3600);
$sd_w3 = bk_storage_alert_eval([$sd_disk(['wear_pct' => 95])], $sd_w2['states'], $sd_now + 7200);
check('opotřebení 89 nic, 90 varování, 95 už ne',
    [$sd_types($sd_w1), $sd_types($sd_w2), $sd_types($sd_w3)], [[], ['disk_wear_high'], []]);

$sd_emmc = fn (int $pre_eol): array => $sd_disk(
    ['state' => 'not_applicable', 'passed' => null, 'checked_at' => null],
    ['name' => 'mmcblk0', 'transport' => 'emmc', 'emmc' => ['life_a' => 2, 'life_b' => 1, 'pre_eol' => $pre_eol]]
);
$sd_e2 = bk_storage_alert_eval([$sd_emmc(2)], [], $sd_now);
$sd_e3 = bk_storage_alert_eval([$sd_emmc(3)], $sd_e2['states'], $sd_now + 3600);
check('pre-EOL 2 varování, 3 selhání',
    [$sd_types($sd_e2), $sd_e2['events'][0]['status'], $sd_types($sd_e3), $sd_e3['events'][0]['status']],
    [['disk_wear_high'], 'storage_warning', ['disk_emmc_eol'], 'storage_failing']);
check('eMMC na konci životnosti se nepřipomíná každou hodinu',
    $sd_types(bk_storage_alert_eval([$sd_emmc(3)], $sd_e3['states'], $sd_now + 7200)), []);

// Wear from life_a/b with no pre-EOL reading said "rezervní bloky: v normě" (R52).
$ew_text = fn (?int $pre_eol): string => (string)bk_with_email_lang('cs', fn (): array => bk_router_rec_render(
    bk_rec_item('disk_wear_high', 'disk_wear_high:d:mmc', 'storage', 'warning', ['kind' => 'disk', 'disk_key' => 'mmc', 'name' => 'mmcblk0'],
        ['disk' => 'mmcblk0', 'name' => 'mmcblk0', 'variant' => 'emmc', 'life' => 9, 'pre_eol' => $pre_eol])))['measured'];
check_true('eMMC bez hlášení rezervních bloků netvrdí, že jsou v normě',
    str_contains($ew_text(null), 'rezervní bloky: nehlášeno') && !str_contains($ew_text(null), 'v normě'));
check_true('s hlášením 1 jsou v normě', str_contains($ew_text(1), 'rezervní bloky: v normě'));

// The disk identity is a hash of transport, port, model and size, so an
// identical replacement lands on the same row. Its power-on hours give it
// away, and the old drive's baselines must not judge the new one.
$sd_r1 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 100, 'power_on_hours' => 24750])], [], $sd_now);
$sd_r2 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 3, 'power_on_hours' => 10])], $sd_r1['states'], $sd_now + 3600);
check('výměna disku (hodiny −48) vynuluje základny',
    [$sd_types($sd_r2), $sd_r2['states'][$sd_key]['base']['badblk']], [[], 3]);
$sd_r3 = bk_storage_alert_eval([$sd_disk(['runtime_bad_blocks' => 100, 'power_on_hours' => 24720])], $sd_r1['states'], $sd_now + 3600);
check('hodiny o 30 nižší jsou zaokrouhlení firmwaru, ne nový disk',
    $sd_r3['states'][$sd_key]['base']['badblk'], 100);

// --- bk_storage_gate_open: the hourly pre-filter of CORE 3.4 step 1 -------------
$g_now = 1758000000;
$g_disks = [['key' => 'aaaabbbbccccdddd', 'smart' => ['checked_at' => 500]]];
$g_old = [['key' => 'aaaabbbbccccdddd', 'smart' => ['checked_at' => 500]]];
check_false('stejné checked_at nic nevyhodnotí', bk_storage_gate_open($g_now - 60, $g_disks, $g_old, $g_now));
check_true('novější čtení SMART otevře bránu hned',
    bk_storage_gate_open($g_now - 60, [['key' => 'aaaabbbbccccdddd', 'smart' => ['checked_at' => 900]]], $g_old, $g_now));
check_true('nový disk otevře bránu hned',
    bk_storage_gate_open($g_now - 60, [['key' => 'ffffeeeeddddcccc', 'smart' => ['checked_at' => 500]]], $g_old, $g_now));
check_true('bez předchozího vzorku se jede vždy', bk_storage_gate_open(null, $g_disks, $g_old, $g_now));
check_true('po 55 minutách se jede kvůli zápisům hostitele',
    bk_storage_gate_open($g_now - 3400, $g_disks, $g_old, $g_now));
// The dropped list is exactly the storage_list_dropped case: without this
// it would mean one upsert per disk per minute.
check_false('chybějící starý seznam neznamená, že je každý disk nový',
    bk_storage_gate_open($g_now - 60, $g_disks, null, $g_now));

// --- bk_disk_host_write_delta: host writes between two samples ------------------
$hw_now = 1758000000;
$hw_row = ['last_write_sectors' => 1000, 'last_uptime' => 100000, 'last_sample_ts' => $hw_now - 3600];
check('první vzorek disku nepřičte nic', bk_disk_host_write_delta(null, 1000, 103600, $hw_now), [null, 0]);
check('běžný přírůstek 2048 sektorů = 1 MiB',
    bk_disk_host_write_delta($hw_row, 3048, 103600, $hw_now), [1048576, 0]);
check('restart routeru: počítá se od nuly a den je neúplný',
    bk_disk_host_write_delta($hw_row, 3048, 200, $hw_now), [1560576, 1]);
check('přetečení čítače bez restartu nepřičte nic a den je neúplný',
    bk_disk_host_write_delta($hw_row, 500, 103600, $hw_now), [null, 1]);
check('2 GiB/s není zápis routeru',
    bk_disk_host_write_delta($hw_row, 1000 + 20000000000, 103600, $hw_now), [null, 1]);
$hw_after = fn (int $elapsed, int $uptime): array => bk_disk_host_write_delta(['last_sample_ts' => $hw_now - $elapsed] + $hw_row, 3048, $uptime, $hw_now);
check('zápisy za víc než den nepatří dni, kdy se router ozval, ani po restartu před dvěma dny',
    [$hw_after(3 * 86400, 100000 + 3 * 86400), $hw_after(3 * 86400, 2 * 86400)], [[null, 1], [null, 1]]);
check('od restartu před hodinou se počítají a za jeden den taky', [$hw_after(3 * 86400, 3600), $hw_after(86400, 100000 + 86400)], [[1560576, 1], [1048576, 0]]);

// --- bk_fs_alert_eval: a partition that is filling up (CORE 3.5) ----------------
//
// The root is left to the legacy hdd alert, a squashfs is 100 % full by
// construction, and a partition one point under the limit must not flap daily.
$fs_now = 1758000000;
$fs_one = fn (float $pct, string $mount = '/srv', array $over = []): array => [array_merge(
    ['mount' => $mount, 'device' => '/dev/sda1', 'fstype' => 'btrfs', 'total_kb' => 117217792, 'used_pct' => $pct],
    $over
)];
$fs_types = fn (array $res): array => array_map(fn ($e) => $e['type'], $res['events']);

$fs_1 = bk_fs_alert_eval($fs_one(95.0), [], 90.0, $fs_now);
$fs_2 = bk_fs_alert_eval($fs_one(95.0), $fs_1['state'], 90.0, $fs_now + 60);
$fs_3 = bk_fs_alert_eval($fs_one(95.0), $fs_2['state'], 90.0, $fs_now + 120);
check('dvě hlášení nad limitem',
    [$fs_types($fs_1), $fs_types($fs_2), $fs_types($fs_3)], [[], ['fs_full'], []]);
check('zaplněný oddíl jde jako storage_warning', $fs_2['events'][0]['status'], 'storage_warning');
$fs_win = $fs_one(95.0, 'C:', ['system' => true]);
check('systémový disk Windows hlásí hdd, ne ještě jednou oddíl',
    bk_fs_alert_eval($fs_win, bk_fs_alert_eval($fs_win, [], 90.0, $fs_now)['state'], 90.0, $fs_now + 60)['events'], []);

$fs_hold = bk_fs_alert_eval($fs_one(86.0), $fs_2['state'], 90.0, $fs_now + 180);
$fs_free = bk_fs_alert_eval($fs_one(84.0), $fs_hold['state'], 90.0, $fs_now + 240);
check('uvolnění o 5 bodů',
    [$fs_types($fs_hold), $fs_types($fs_free), $fs_free['events'][0]['status']],
    [[], ['fs_freed'], 'storage_recovered']);

// The same reset the hdd alert does in bk_agent_report() - an admin who
// lowers the limit must be able to be warned again.
$fs_thr = bk_fs_alert_eval($fs_one(95.0), $fs_2['state'], 80.0, $fs_now + 300);
check('změna limitu resetuje', [$fs_types($fs_thr), $fs_thr['state']['/srv']['streak']], [[], 1]);

$fs_skip = [
    ['mount' => '/', 'fstype' => 'ext4', 'total_kb' => 117217792, 'used_pct' => 99.0],
    ['mount' => '/overlay', 'fstype' => 'ext4', 'total_kb' => 117217792, 'used_pct' => 99.0],
    ['mount' => '/rom', 'fstype' => 'squashfs', 'total_kb' => 117217792, 'used_pct' => 100.0],
    ['mount' => '/mnt/img', 'fstype' => 'squashfs', 'total_kb' => 117217792, 'used_pct' => 100.0],
];
$fs_s1 = bk_fs_alert_eval($fs_skip, [], 90.0, $fs_now);
$fs_s2 = bk_fs_alert_eval($fs_skip, $fs_s1['state'], 90.0, $fs_now + 60);
check('/, /overlay, /rom a squashfs se přeskočí',
    [$fs_types($fs_s2), array_keys($fs_s2['state'])], [[], []]);

$fs_tiny = fn (): array => $fs_one(99.0, '/boot', ['fstype' => 'ext4', 'total_kb' => 32768]);
$fs_t1 = bk_fs_alert_eval($fs_tiny(), [], 90.0, $fs_now);
$fs_t2 = bk_fs_alert_eval($fs_tiny(), $fs_t1['state'], 90.0, $fs_now + 60);
check('oddíl pod 64 MB se přeskočí', [$fs_types($fs_t2), array_keys($fs_t2['state'])], [[], []]);

// An unplugged USB disk keeps its latch for a week, then goes, or every
// mount the router ever had would sit in last_details forever.
$fs_gone = bk_fs_alert_eval([], $fs_2['state'], 90.0, $fs_now + 3 * 86400);
check('odpojený oddíl si týden drží záznam', array_keys($fs_gone['state']), ['/srv']);
check('po sedmi dnech záznam zmizí',
    array_keys(bk_fs_alert_eval([], $fs_2['state'], 90.0, $fs_now + 8 * 86400)['state']), []);
check('a po návratu se upozornění neposílá znovu',
    $fs_types(bk_fs_alert_eval($fs_one(95.0), $fs_gone['state'], 90.0, $fs_now + 3 * 86400 + 60)), []);
// --- Která linka nesla měření rychlosti (agent 0.1.11) ------------------------
// Turris spouští noční test bez vazby na rozhraní: při výpadku WAN změřil LTE
// zálohu (47/44 Mbit/s) a stránka to ukázala jako rychlost optiky (393/436).
check('agent: změřená linka, důkaz a protokol projdou',
    bk_speedtest_uplink_fields(['uplink' => 'backup', 'uplink_evidence' => 'counters', 'proto' => 'http']),
    ['uplink' => 'backup', 'uplink_source' => 'counters', 'proto' => 'http']);
check('agent: cokoli mimo smlouvu je neměřeno, ne odhad',
    bk_speedtest_uplink_fields(['uplink' => 'lte', 'uplink_evidence' => 'counters', 'proto' => 'ftp']),
    ['uplink' => null, 'uplink_source' => null, 'proto' => null]);
check('agent: důkaz bez linky se neuloží',
    bk_speedtest_uplink_fields(['uplink_evidence' => 'counters']),
    ['uplink' => null, 'uplink_source' => null, 'proto' => null]);
check('starší agent bez klíčů: tři null',
    bk_speedtest_uplink_fields([]), ['uplink' => null, 'uplink_source' => null, 'proto' => null]);

$ul_down = [[strtotime('2026-09-25 03:15:00'), strtotime('2026-09-25 03:25:00')], [strtotime('2026-09-26 03:10:00'), null]];
check('změřená linka vyhraje nad výpadkem',
    bk_speedtest_attribute(['uplink' => 'wan', 'uplink_source' => 'counters', 'measured_at' => '2026-09-25 03:20:49'], $ul_down),
    ['uplink' => 'wan', 'source' => 'counters']);
check('bez údaje od agenta: test během výpadku WAN je odhadnutá záloha',
    bk_speedtest_attribute(['uplink' => null, 'measured_at' => '2026-09-25 03:20:49'], $ul_down),
    ['uplink' => 'backup', 'source' => 'outage']);
check('výpadek, který ještě trvá, platí také',
    bk_speedtest_attribute(['measured_at' => '2026-09-26 04:00:00'], $ul_down), ['uplink' => 'backup', 'source' => 'outage']);
check('mimo výpadek zůstane linka neznámá, ne WAN',
    bk_speedtest_attribute(['measured_at' => '2026-09-25 12:00:00'], $ul_down), ['uplink' => null, 'source' => null]);
check('konec výpadku do něj už nepatří',
    bk_speedtest_attribute(['measured_at' => '2026-09-25 03:25:00'], $ul_down), ['uplink' => null, 'source' => null]);
check_true('záloha i smíšené měření jsou mimo WAN',
    bk_speedtest_off_wan(['uplink' => 'backup']) && bk_speedtest_off_wan(['uplink' => 'mixed'])
    && !bk_speedtest_off_wan(['uplink' => 'wan']) && !bk_speedtest_off_wan(['uplink' => null]));

$ul_now = strtotime('2026-09-26 12:00:00');
$ul_rows = [
    ['measured_at' => '2026-09-26 11:51:29', 'download_mbps' => 393.09, 'upload_mbps' => 435.67, 'ping_ms' => 3.49, 'uplink' => 'wan'],
    ['measured_at' => '2026-09-25 03:20:49', 'download_mbps' => 47.18, 'upload_mbps' => 44.08, 'ping_ms' => 37.75, 'uplink' => 'backup'],
    ['measured_at' => '2026-09-24 03:20:00', 'download_mbps' => 400.01, 'upload_mbps' => 420.0, 'ping_ms' => 4.0, 'uplink' => null],
    ['measured_at' => '2026-09-23 03:20:00', 'download_mbps' => 200.0, 'upload_mbps' => 200.0, 'ping_ms' => 9.0, 'uplink' => 'mixed'],
];
$ul_avg = bk_speedtest_averages($ul_rows, ['week' => 7], $ul_now);
check('průměr WAN: LTE ani smíšené měření ho nestáhnou dolů',
    [$ul_avg['wan']['week']['samples'], $ul_avg['wan']['week']['downloadMbps'], $ul_avg['wan']['week']['unknownSamples']],
    [2, 396.55, 1]);
check('LTE má vlastní průměr',
    [$ul_avg['backup']['week']['samples'], $ul_avg['backup']['week']['downloadMbps']], [1, 47.18]);
$ul_none = bk_speedtest_averages([], ['week' => 7], $ul_now);
check('bez měření je průměr null, ne nula', [$ul_none['wan']['week']['downloadMbps'], $ul_none['backup']['week']['samples']], [null, 0]);

// --- bk_speedtest_item / _ack / _in_report: příjem měření rychlosti ----------
// W01: agent před 0.1.7 dělil skutečné Mbit/s číslem 125000, takže v tabulce
// leží hodnoty jako 0.0148. Neměřeno je NULL, nikdy vymyšlená nula.
$st_ts = '2026-09-20T05:23:41+02:00';
$st_at = date('Y-m-d H:i:s', (int)strtotime($st_ts));
$st_full = [
    'timestamp' => $st_ts, 'download_mbps' => 1350.12, 'upload_mbps' => 902.4, 'ping_ms' => 2.1, 'jitter_ms' => 0.3,
    'server' => 'Prague, Czech Republic (CESNET)', 'bytes_received' => 2531000000, 'bytes_sent' => 1692000000,
    'started_by' => 'agent', 'iface' => 'eth2', 'tool' => 'go-1.0.12', 'link_mbit' => 2500,
];
$st_one = bk_speedtest_item($st_full);
check('měření se rozpadne na sloupce tabulky', [$st_one['row']['measured_at'], $st_one['row']['download_mbps'],
    $st_one['row']['server_name'], $st_one['row']['iface'], $st_one['row']['tool'], $st_one['row']['link_mbit']],
    [$st_at, 1350.12, 'Prague, Czech Republic (CESNET)', 'eth2', 'go-1.0.12', 2500]);
check('started_by se ukládá do sloupce source', [$st_one['row']['source'],
    bk_speedtest_item(['timestamp' => $st_ts, 'started_by' => 'turris'])['row']['source'],
    bk_speedtest_item(['timestamp' => $st_ts])['row']['source']], ['agent', 'turris', 'turris']);
check('bez času měření se položka odmítne', bk_speedtest_item(['download_mbps' => 5.0]), null);

// The mark of a pre-0.1.7 agent is the missing byte counter.
$st_dmg = bk_speedtest_item(['timestamp' => $st_ts, 'download_mbps' => 0.0148, 'upload_mbps' => 0.05]);
check('poškozená hodnota bez počtu bajtů se uloží jako NULL',
    [$st_dmg['row']['download_mbps'], $st_dmg['row']['upload_mbps']], [null, null]);
$st_slow = bk_speedtest_item(['timestamp' => $st_ts, 'download_mbps' => 0.05, 'bytes_received' => 93750]);
check('stejně malá hodnota S počtem bajtů je měření a zůstane', $st_slow['row']['download_mbps'], 0.05);

check('jednotková totožnost nástroje projde', bk_speedtest_unit_ok(1350.12, 2531000000), true);
check('bajty/s místo Mbit/s totožnost neprojdou', bk_speedtest_unit_ok(0.0148, 2531000000), false);
check('bez jedné ze dvou hodnot se nerozhoduje',
    [bk_speedtest_unit_ok(1350.12, null), bk_speedtest_unit_ok(null, 2531000000), bk_speedtest_unit_ok(0.0, 2531000000)], [null, null, null]);
$st_bad_unit = bk_speedtest_item(['timestamp' => $st_ts, 'download_mbps' => 0.0148, 'bytes_received' => 2531000000]);
check('neshoda jednotek se uloží k výsledku a ohlásí',
    [json_decode($st_bad_unit['row']['diagnostics'], true)['unit_mismatch'], $st_bad_unit['issues'][0][0]], [true, 'unit_mismatch']);

// Diagnostics: only the named keys, re-encoded by the server.
$st_diag = bk_speedtest_item($st_full + ['diagnostics' => ['v' => 1, 'cpu_measured' => true, 'path_verified' => true,
    'client' => ['ip' => '10.0.0.1'], 'samples' => 45, 'gaps' => 0,
    'dl' => ['secs' => 15.0, 'wan_mbps' => 1400.0, 'core' => 0, 'core_busy_pct' => 100.0, 'hostname' => 'omnia'],
    'run' => ['wan_rx_errors' => 0], 'path' => ['flow_offloading' => true]]]);
$st_dec = json_decode($st_diag['row']['diagnostics'], true);
check('diagnostika projde jen seznamem povolených klíčů',
    [isset($st_dec['client']), isset($st_dec['dl']['hostname']), (float)$st_dec['dl']['wan_mbps'], $st_dec['samples'], $st_dec['path']['flow_offloading']],
    [false, false, 1400.0, 45, true]);
check('měření z Turrisu diagnostiku mít nemusí', bk_speedtest_item(['timestamp' => $st_ts])['row']['diagnostics'], null);
$st_huge = bk_speedtest_item(['timestamp' => $st_ts, 'diagnostics' => ['v' => 1, 'dl' => ['wan_mbps' => 1.0], 'run' => array_fill_keys(
    array_map(fn ($n) => "pad_{$n}", range(1, 400)), 1)]]);
check_true('příliš velká diagnostika se zahodí a řekne se to',
    $st_huge['row']['diagnostics'] === null || strlen($st_huge['row']['diagnostics']) <= 2048);
$st_drop = bk_speedtest_diagnostics(['neznamy' => 1, 'jiny' => 'x']);
check('diagnostika bez jediného známého klíče je zahozená položka', [$st_drop['diagnostics'], $st_drop['dropped']], [null, true]);

// The ack is what the agent deletes its files by (WAN 3.1.6).
$st_h = fn (int $n): array => ['ts' => $n, 'raw_ts' => "t{$n}"];
check('potvrzuje se nejnovější zpracovaná položka',
    bk_speedtest_ack([$st_h(10), $st_h(30), $st_h(20)], []), 't30');
check('po chybě zápisu se potvrdí jen to, co je před ní',
    bk_speedtest_ack([$st_h(10), $st_h(20)], [$st_h(20), $st_h(30)]), 't10');
check('když neprošlo nic, nepotvrzuje se nic',
    [bk_speedtest_ack([], [$st_h(10)]), bk_speedtest_ack([], [])], [null, null]);

// X17: the report itself says a test overlapped this minute.
$st_now = 1789891234;
check('výsledek z poslední minuty hlášení označí',
    bk_speedtest_in_report([['timestamp' => date('c', $st_now - 60)]], $st_now), true);
check('starší výsledek ve stejném hlášení nic neoznačuje',
    [bk_speedtest_in_report([['timestamp' => date('c', $st_now - 600)]], $st_now), bk_speedtest_in_report(null, $st_now)], [false, false]);

// --- bk_router_alert_eval: západky a události routeru (X14, list 2.2) --------
// Stejný vzorec jako u WAN a LTE: streak, západka, zotavení. Co hlášení
// neneslo, nechává západku na pokoji - „nevíme" není „je to v pořádku".
$ra_now = 1789891234;
$ra_types = fn (array $res): array => array_map(fn ($e) => $e['type'], $res['events']);
$ra_run = function (array $cur, array $state, int $at) { return bk_router_alert_eval($cur, $state, $at); };

// Link speed of the WAN port: baseline = the highest rate ever seen.
$ra_link = fn (float $mbit): array => ['wan_link_mbit' => $mbit, 'wan_link_dev' => 'eth2'];
$ra_l1 = $ra_run($ra_link(2500.0), [], $ra_now);
check('první rychlost portu WAN je jen základ, žádná událost',
    [$ra_types($ra_l1), $ra_l1['state']['wan_link_baseline']['mbit']], [[], 2500.0]);
$ra_l2 = $ra_run($ra_link(1000.0), $ra_l1['state'], $ra_now + 60);
$ra_l3 = $ra_run($ra_link(1000.0), $ra_l2['state'], $ra_now + 120);
check('dvě pomalejší hlášení ještě poplach nespustí', [$ra_types($ra_l2), $ra_types($ra_l3)], [[], []]);
$ra_l4 = $ra_run($ra_link(1000.0), $ra_l3['state'], $ra_now + 180);
check('třetí pomalejší hlášení ohlásí degradaci s oběma rychlostmi',
    [$ra_types($ra_l4), $ra_l4['events'][0]['status'], $ra_l4['events'][0]['message']],
    [['wan_link_degraded'], 'wan_link_degraded', 'Port WAN (eth2) je spojený rychlostí 1000 Mbit/s, dosud 2500 Mbit/s.']);
check('další pomalé hlášení už mlčí', $ra_types($ra_run($ra_link(1000.0), $ra_l4['state'], $ra_now + 240)), []);
$ra_l5 = $ra_run($ra_link(2500.0), $ra_l4['state'], $ra_now + 300);
check('návrat na plnou rychlost se ohlásí jednou',
    [$ra_types($ra_l5), $ra_l5['state']['wan_link_alert_sent'],
        $ra_types($ra_run($ra_link(2500.0), $ra_l5['state'], $ra_now + 360))],
    [['wan_link_restored'], false, []]);
// Seven days at the lower rate: the ISP really moved the customer, the
// weekly rule takes over and the latch goes out WITHOUT a "restored" lie.
$ra_l6 = $ra_run($ra_link(1000.0), $ra_l4['state'], $ra_now + 8 * 86400);
check('po týdnu na nižší rychlosti se základ přeučí a západka zhasne beze slova',
    [$ra_types($ra_l6), $ra_l6['state']['wan_link_baseline']['mbit'], $ra_l6['state']['wan_link_alert_sent']],
    [[], 1000.0, false]);
check('bez měření rychlosti se západka nemění',
    $ra_run(['wan_link_mbit' => null], $ra_l4['state'], $ra_now + 400)['state']['wan_link_alert_sent'], true);

// Connection table (W09): a refused connection counts only while the
// table really is full - below 90 % a clash is an ordinary clash.
$ra_c1 = $ra_run(['conntrack_pct' => 92.0], [], $ra_now);
$ra_c2 = $ra_run(['conntrack_pct' => 92.0], $ra_c1['state'], $ra_now + 60);
check('plná tabulka spojení se ohlásí až po druhém hlášení',
    [$ra_types($ra_c1), $ra_types($ra_c2), $ra_c2['events'][0]['message']],
    [[], ['conntrack_full'], 'Tabulka spojení routeru je zaplněná z 92 %.']);
$ra_refused = $ra_run(['conntrack_pct' => 95.0, 'conntrack_drops' => 3], [], $ra_now);
check('odmítnuté spojení při plné tabulce ohlásí hned první hlášení a řekne to',
    [$ra_types($ra_refused), $ra_refused['events'][0]['message'] ?? null],
    [['conntrack_full'], 'Tabulka spojení routeru je zaplněná z 95 % a nová spojení odmítá.']);
check('kolize při poloprázdné tabulce nejsou odmítnutá spojení',
    $ra_types($ra_run(['conntrack_pct' => 40.0, 'conntrack_drops' => 3], [], $ra_now)), []);
$ra_c3 = $ra_run(['conntrack_pct' => 88.0], $ra_c2['state'], $ra_now + 120);
$ra_c4 = $ra_run(['conntrack_pct' => 80.0], $ra_c3['state'], $ra_now + 180);
check('mezi 85 a 90 % se nic nemění, pod 85 % se zapíše návrat do normálu',
    [$ra_types($ra_c3), $ra_types($ra_c4), $ra_c4['events'][0]['status']], [[], ['conntrack_normal'], null]);

// Firewall (G20): only a device with a WAN role. On a dumb AP a disabled
// firewall is the recommended setup.
$ra_fw = ['firewall_enabled' => false, 'wan_up' => true];
$ra_f1 = $ra_run($ra_fw, [], $ra_now);
$ra_f2 = $ra_run($ra_fw, $ra_f1['state'], $ra_now + 60);
$ra_f3 = $ra_run($ra_fw, $ra_f2['state'], $ra_now + 120);
check('firewall se ohlásí až po třech hlášeních a pamatuje si čas prvního',
    [$ra_types($ra_f1), $ra_types($ra_f2), $ra_types($ra_f3), $ra_f3['state']['firewall_off_since']],
    [[], [], ['firewall_disabled'], $ra_now]);
$ra_f4 = $ra_run(['firewall_enabled' => true, 'wan_up' => true], $ra_f3['state'], $ra_now + 180);
check('načtená pravidla ohlásí zotavení a zapomenou čas',
    [$ra_types($ra_f4), $ra_f4['state']['firewall_off_since']], [['firewall_restored'], null]);
$ra_ap = ['firewall_enabled' => false, 'wan_up' => null];
$ra_ap3 = $ra_run($ra_ap, $ra_run($ra_ap, $ra_run($ra_ap, [], $ra_now)['state'], $ra_now + 60)['state'], $ra_now + 120);
check('AP bez WAN role poplach o firewallu nedostane', $ra_types($ra_ap3), []);

// Local DNS resolver (G41): judged only while the line itself works.
$ra_dns = ['dns_resolver_ok' => false, 'wan_internet' => true];
$ra_d1 = $ra_run($ra_dns, [], $ra_now);
$ra_d2 = $ra_run($ra_dns, $ra_d1['state'], $ra_now + 60);
check('DNS resolver se ohlásí po druhém neúspěchu',
    [$ra_types($ra_d1), $ra_types($ra_d2), $ra_d2['events'][0]['message']],
    [[], ['dns_resolver_failed'], 'DNS resolver routeru neodpovídá (připojení k internetu funguje).']);
check('při výpadku linky se resolver nesoudí a západka se nemění',
    [$ra_types($ra_run(['dns_resolver_ok' => false, 'wan_internet' => false], $ra_d1['state'], $ra_now + 60)),
        $ra_run(['dns_resolver_ok' => false, 'wan_internet' => null], $ra_d1['state'], $ra_now + 60)['state']['dns_resolver_bad_streak']],
    [[], 1]);
check('odpovídající resolver ohlásí návrat',
    $ra_types($ra_run(['dns_resolver_ok' => true, 'wan_internet' => true], $ra_d2['state'], $ra_now + 120)), ['dns_resolver_restored']);

// Public addresses (IPv6 first, phase 1): judged only on a working line,
// and a loss needs the good state seen first.
check('rozsahy IPv4: veřejná, CGNAT, privátní, speciální, žádná',
    array_map('bk_ipv4_scope', ['203.0.113.10', '100.64.0.1', '100.127.255.254', '100.128.0.1', '10.1.2.3',
        '172.31.0.1', '172.32.0.1', '192.168.8.100', '192.0.0.2', '169.254.1.1', '127.0.0.1', '0.0.0.0',
        '224.0.0.1', '255.255.255.255', '', null, 'abc', '2001:db8::1']),
    ['public', 'cgnat', 'cgnat', 'public', 'private',
        'private', 'public', 'private', 'special', 'special', 'special', 'special',
        'special', 'special', null, null, null, null]);
check('IPv6: globální je jen 2000::/3',
    array_map('bk_ipv6_is_global', ['2001:db8::1', '2a00:1028::1', 'fd00::1', 'fe80::1', '::1', '', null, '203.0.113.10']),
    [true, true, false, false, false, null, null, null]);
$ra_addr = fn (?string $v4, ?string $v6, bool $up = true, ?bool $inet = true): array =>
    ['wan_up' => $up, 'wan_internet' => $inet, 'wan_ipv4' => $v4, 'wan_ipv6' => $v6];
$ra_seq = function (array $reports, array $state) use ($ra_run, $ra_types, $ra_now): array {
    $types = [];
    foreach ($reports as $i => $cur) {
        $res = $ra_run($cur, $state, $ra_now + 60 * $i);
        $state = $res['state'];
        $types[] = $ra_types($res);
    }
    return [$types, $state];
};

[$ra_t, $ra_s] = $ra_seq([$ra_addr('100.64.3.4', null), $ra_addr('100.64.3.4', null)], []);
check('router, který k serveru přišel už za CGNAT, nic neztratil', [$ra_t, $ra_s['public_ipv4_seen']], [[[], []], false]);
[$ra_t, $ra_s] = $ra_seq([$ra_addr('203.0.113.10', '2001:db8::1'), $ra_addr('100.64.3.4', '2001:db8::1'),
    $ra_addr('100.64.3.4', '2001:db8::1'), $ra_addr('100.64.3.4', '2001:db8::1')], []);
check('veřejná IPv4 viděná: ztráta až po druhém hlášení za CGNAT a jen jednou', $ra_t, [[], [], ['public_ipv4_lost'], []]);
$ra_ev4 = $ra_run($ra_addr('100.64.3.4', '2001:db8::1'), ['public_ipv4_seen' => true, 'public_ipv4_bad_streak' => 1], $ra_now)['events'][0];
check('ztráta veřejné IPv4 jde do notifikace a adresu neprozradí',
    [$ra_ev4['status'], str_contains($ra_ev4['message'], 'CGNAT'), str_contains($ra_ev4['message'], '100.64')],
    ['public_ipv4_lost', true, false]);
check('bez funkční linky se nerozhoduje ani o návratu (wan_lost mluví sám)',
    [$ra_types($ra_run($ra_addr('203.0.113.10', null, false), $ra_s, $ra_now)),
        $ra_types($ra_run($ra_addr('203.0.113.10', null, true, false), $ra_s, $ra_now))],
    [[], []]);
[$ra_t, $ra_s2] = $ra_seq([$ra_addr('203.0.113.10', '2001:db8::1'), $ra_addr('203.0.113.10', '2001:db8::1')], $ra_s);
check('veřejná IPv4 zpět se ohlásí jednou', [$ra_t, $ra_s2['public_ipv4_alert_sent']], [[['public_ipv4_restored'], []], false]);

[$ra_t, $ra_s] = $ra_seq([$ra_addr('203.0.113.10', '2001:db8::1'), $ra_addr('203.0.113.10', null),
    $ra_addr('203.0.113.10', null), $ra_addr('203.0.113.10', '2001:db8::1')], []);
check('dvě hlášení bez IPv6 po reconnectu ještě mlčí a návrat sérii vynuluje',
    [$ra_t, $ra_s['wan_ipv6_bad_streak']], [[[], [], [], []], 0]);
[$ra_t, $ra_s] = $ra_seq([$ra_addr('203.0.113.10', '2001:db8::1'), $ra_addr('203.0.113.10', null),
    $ra_addr('203.0.113.10', null), $ra_addr('203.0.113.10', 'fd00::1'), $ra_addr('203.0.113.10', null)], []);
check('třetí hlášení bez globální IPv6 (jen ULA) ohlásí ztrátu jednou', $ra_t, [[], [], [], ['wan_ipv6_lost'], []]);
[$ra_t, $ra_s] = $ra_seq([$ra_addr('203.0.113.10', '2001:db8::2'), $ra_addr('203.0.113.10', '2001:db8::2')], $ra_s);
check('globální IPv6 zpět se ohlásí jednou', [$ra_t, $ra_s['wan_ipv6_alert_sent']], [[['wan_ipv6_restored'], []], false]);
[$ra_t, $ra_s] = $ra_seq(array_fill(0, 4, $ra_addr('203.0.113.10', null)), []);
check('WAN bez vlastní IPv6 (poskytovatel deleguje jen prefix) nikdy nehlásí ztrátu', [$ra_t, $ra_s['wan_ipv6_seen']],
    [[[], [], [], []], false]);

check('upozornění na veřejné adresy: ztráta varuje, návrat je dobrá zpráva, nic nestránkuje',
    [bk_alert_color_class('public_ipv4_lost'), bk_alert_color_class('wan_ipv6_lost'),
        bk_alert_color_class('public_ipv4_restored'), bk_alert_color_class('wan_ipv6_restored'),
        bk_pagerduty_action('public_ipv4_lost'), bk_pagerduty_action('wan_ipv6_restored')],
    ['warn', 'warn', 'good', 'good', null, null]);

// --- bk_machine_alert_eval: co o sobě řekne stroj (agent_alerts.php) ---------
require_once __DIR__ . '/../agent_alerts.php';
$ma_now = 1789891234;
$ma_reads = 0;
// Hlášení serveru, stav z minulého (před pěti minutami) a monitory jeho zařízení.
$ma_run = function (array $cur, array $state = [], array $monitors = [], bool $window = false, ?int $offline = 3000, int $at = 0) use ($ma_now, &$ma_reads): array {
    return bk_machine_alert_eval($cur + ['agent_type' => 'bash'], $state + ['agent_last_seen' => $ma_now + $at - 300], $window,
        function () use ($monitors, &$ma_reads): array {
            $ma_reads++;
            return array_map(fn (array $m): array => $m + ['status' => 'up', 'last_status_change' => '2026-01-01 00:00:00', 'start_sent_at' => null, 'restart_service' => null,
                'maintenance' => 0, 'maintenance_start' => null, 'maintenance_end' => null], $monitors);
        }, $offline, $ma_now + $at);
};
// Co se řekne: typ a stav zprávy, bez stavu jen do historie.
$ma_said = fn (array $res): array => array_map(fn ($e) => $e['type'] . ($e['status'] !== null ? ' -> ' . $e['status'] : ''), $res['events']);
$ma_text = fn (array $res): string => implode(' | ', array_map(fn ($e) => $e['message'] . (isset($e['more']) ? ' + ' . $e['more'] : ''), $res['events']));

// Restart.
$ma_boot = ['uptime' => 180];
$ma_ran = ['uptime' => 400000];
$ma_r = $ma_run($ma_boot, $ma_ran);
check('nečekaný restart serveru se řekne a příčina se netvrdí',
    [$ma_said($ma_r), $ma_text($ma_r), $ma_r['state']['reboot_told_at'], $ma_r['rebooted']],
    [['server_rebooted -> server_rebooted'], 'Server se restartoval (předchozí běh 4 d 15 h, nyní 3 min). Příčinu monitoring nezná.'
        . ' + Další restart v příštích 6 hodinách uvidíte jen v historii.', $ma_now, true]);
$ma_reads = 0;
$ma_r = $ma_run(['uptime' => 400300], $ma_ran);
check('server, který běží dál, se nerestartoval a nikdo se na zařízení neptá', [$ma_said($ma_r), $ma_r['rebooted'], $ma_reads], [[], false, 0]);
check('Windows v noci s hodinou navíc hlásí o hodinu kratší běh, a restart to není', $ma_said($ma_run(['uptime' => 396700], $ma_ran)), []);
check('první hlášení nemá s čím srovnat', $ma_said($ma_run($ma_boot)), []);
check('dvě hlášení krátce po startu nejsou druhý restart', $ma_said($ma_run(['uptime' => 120], ['uptime' => 60, 'agent_last_seen' => $ma_now - 60])), []);
$ma_r = $ma_run($ma_boot + ['agent_type' => 'openwrt'], $ma_ran);
check('restart routeru patří jen do historie', [$ma_said($ma_r), $ma_text($ma_r), $ma_r['state']['reboot_told_at']],
    [['router_rebooted'], 'Router se restartoval (předchozí běh 4 d 15 h, nyní 3 min). Příčinu router nezaznamenává.', null]);
$ma_r = $ma_run($ma_boot, $ma_ran + ['reboot_told_at' => $ma_now - 21599]);
check('další restart do šesti hodin je jen v historii a lhůtu neprodlouží', [$ma_said($ma_r), $ma_r['state']['reboot_told_at']],
    [['server_rebooted'], $ma_now - 21599]);
check('po šesti hodinách se zase řekne', $ma_said($ma_run($ma_boot, $ma_ran + ['reboot_told_at' => $ma_now - 21600])), ['server_rebooted -> server_rebooted']);

$ma_date = fn (int $ago): string => date('Y-m-d H:i:s', $ma_now - $ago);
$ma_known = fn (array $state, array $monitors = [], bool $window = false, ?int $offline = 3000): bool
    => $ma_said($ma_run($ma_boot, $ma_ran + $state, $monitors, $window, $offline)) === ['server_rebooted'];
check('o čem se ví, to je jen v historii', array_map(fn (array $case): bool => $ma_known(...$case), [
    'systém si o restart řekl' => [['reboot_required' => true]],
    'agent mlčel a řeklo se to' => [['agent_alert_sent' => true]],
    'agent mlčel v odstávce' => [['agent_alert_sent' => 'held']],
    'minulé hlášení přišlo v odstávce' => [['maintenance_held' => []]],
    'odstávka serveru běží' => [[], [], true],
    'odstávka webu na serveru běží' => [[], [[], ['maintenance' => 1]]],
    'odstávka právě skončila' => [[], [['status' => 'maintenance']]],
    'web na serveru spadl a řeklo se to' => [[], [[], ['status' => 'down', 'last_status_change' => $ma_date(200)]]],
    'web spadl a už zase běží' => [[], [['last_status_change' => $ma_date(20)]]],
    'zapnul ho panel hostingu' => [[], [['start_sent_at' => $ma_date(240)]]],
    'mlčení nikoho nezajímá' => [['agent_last_seen' => $ma_now - 661], [], false, null],
]), array_fill_keys(['systém si o restart řekl', 'agent mlčel a řeklo se to', 'agent mlčel v odstávce', 'minulé hlášení přišlo v odstávce',
    'odstávka serveru běží', 'odstávka webu na serveru běží', 'odstávka právě skončila', 'web na serveru spadl a řeklo se to',
    'web spadl a už zase běží', 'zapnul ho panel hostingu', 'mlčení nikoho nezajímá'], true));
check('co s restartem nesouvisí, zprávu nezadrží', array_map(fn (array $case): bool => $ma_known(...$case), [
    [['reboot_required' => false, 'agent_alert_sent' => false, 'maintenance_held' => null]],
    [[], [['status' => 'down', 'last_status_change' => $ma_date(86400)]]],
    [[], [['last_status_change' => $ma_date(298)]]],
    [[], [['last_status_change' => null]]],
    [[], [['start_sent_at' => $ma_date(86400)]]],
    [['agent_last_seen' => $ma_now - 660], [], false, null],
    [['agent_last_seen' => $ma_now - 2000]],
]), [false, false, false, false, false, false, false]);

// Memory.
$ma_oom = fn (int $kills, array $cur = [], array $state = [], bool $window = false): array
    => $ma_run($cur + ['uptime' => 400300, 'oom_kills' => $kills], $state + ['uptime' => 400000, 'oom_kills' => 1], [], $window);
$ma_o = $ma_oom(3);
check('ukončené procesy se řeknou a zapíše se čas', [$ma_said($ma_o), $ma_text($ma_o), $ma_o['state']['oom_kill_at'], $ma_o['state']['oom_told_at']],
    [['oom_kill -> oom_kill'], 'Jádro ukončilo 2 procesy pro nedostatek paměti. + Další v příštích 24 hodinách uvidíte jen v historii.', $ma_now, $ma_now]);
check('jeden proces a pět procesů', [substr_count($ma_text($ma_oom(2)), 'ukončilo 1 proces pro'), substr_count($ma_text($ma_oom(6)), 'ukončilo 5 procesů pro')], [1, 1]);
$ma_o = $ma_oom(3, [], ['oom_told_at' => $ma_now - 86399, 'oom_kill_at' => $ma_now - 9000]);
check('další do 24 hodin jsou jen v historii', [$ma_said($ma_o), $ma_o['state']['oom_kill_at'], $ma_o['state']['oom_told_at']], [['oom_kill'], $ma_now, $ma_now - 86399]);
check('po 24 hodinách se zase řeknou', $ma_said($ma_oom(3, [], ['oom_told_at' => $ma_now - 86400])), ['oom_kill -> oom_kill']);
$ma_o = $ma_oom(3, ['agent_type' => 'openwrt']);
check('u routeru jen historie a nález', [$ma_said($ma_o), $ma_o['state']['oom_kill_at'], $ma_o['state']['oom_told_at']], [['oom_kill'], $ma_now, null]);
$ma_o = $ma_oom(3, ['virtualization' => 'lxc']);
check('kontejner vidí i procesy sousedů, tak se nikdo neplaší', [$ma_said($ma_o), $ma_text($ma_o), $ma_o['state']['oom_kill_at']],
    [['oom_kill_host'], 'Jádro hostitele ukončilo 2 procesy pro nedostatek paměti. Tento server je kontejner, mohlo jít i o jiný.', null]);
check('virtuální stroj má jádro svoje', $ma_said($ma_oom(3, ['virtualization' => 'kvm'])), ['oom_kill -> oom_kill']);
// Why reports are missing: the agent says it once, in the first report after the gap.
$rl_day = fn (?array $lost): ?array => $lost['day'] ?? null;
$rl_gap = bk_runs_lost(null, 0, 180, 0, $ma_now - 10800, $ma_now);
$rl_later = fn (?array $lost, int $secs): ?array => bk_runs_lost($lost, 0, 0, 0, $ma_now + $secs - 60, $ma_now + $secs);
check('důvod chybějících hlášení trvá, dokud chybějí: hned, za minutu, za 22,5 h a za den', [
    $rl_day($rl_gap), $rl_day($rl_later($rl_gap, 60)), $rl_day($rl_later($rl_gap, 81000)), $rl_later($rl_gap, 86400),
], [
    ['lock' => 0, 'post' => 180, 'killed' => 0], ['lock' => 0, 'post' => 180, 'killed' => 0], ['lock' => 0, 'post' => 90, 'killed' => 0],
    ['day' => ['lock' => 0, 'post' => 0, 'killed' => 0], 'rows' => []],
]);
$rl_half = null;
for ($rl_at = $ma_now - 2 * 86400; $rl_at < $ma_now; $rl_at += 120) {
    $rl_half = bk_runs_lost($rl_half, 1, 0, null, $rl_at - 120, $rl_at);
}
check('router, který vynechá každou druhou minutu', [abs($rl_half['day']['lock'] - 720) <= 2, $rl_half['day']['killed'], count($rl_half['rows']) <= 26], [true, null, true]);
check('stejné počty podruhé, protože se ztratila odpověď serveru', $rl_day(bk_runs_lost($rl_gap, 0, 181, 0, $ma_now, $ma_now + 60)), ['lock' => 0, 'post' => 182, 'killed' => 0]);
check('po třech dnech bez hlášení chybí jeden den', $rl_day(bk_runs_lost(null, 0, 4320, 0, $ma_now - 3 * 86400, $ma_now)), ['lock' => 0, 'post' => 1440, 'killed' => 0]);
check('agent, který nic nepočítá, a krátký běh bez počítadel', [bk_runs_lost(null, null, null, null, $ma_now - 60, $ma_now),
    $rl_day(bk_runs_lost($rl_gap, null, null, null, $ma_now, $ma_now + 60))], [null, ['lock' => 0, 'post' => 180, 'killed' => 0]]);

// Btrfs keeps its count for good, only a change of it is news.
$ma_btrfs = fn (?int $errors, ?array $seen): ?array => $ma_run(['btrfs_errors' => $errors], ['btrfs_seen' => $seen])['state']['btrfs_seen'];
check('chyby Btrfs: první číslo, stejné číslo, víc chyb a vynulované počítadlo', [
    $ma_btrfs(3, null), $ma_btrfs(3, ['errors' => 3, 'at' => 5000]), $ma_btrfs(4, ['errors' => 3, 'at' => 5000]),
    $ma_btrfs(0, ['errors' => 3, 'at' => 5000]), $ma_btrfs(1, ['errors' => 3, 'at' => 5000]), $ma_btrfs(0, null),
], [
    ['errors' => 3, 'at' => $ma_now], ['errors' => 3, 'at' => 5000], ['errors' => 4, 'at' => $ma_now],
    ['errors' => 0, 'at' => null], ['errors' => 1, 'at' => $ma_now], ['errors' => 0, 'at' => null],
]);
check('chyby Btrfs: hlášení bez čísla nic nezmění', [$ma_btrfs(null, ['errors' => 3, 'at' => 5000]), $ma_btrfs(null, null)], [['errors' => 3, 'at' => 5000], null]);
check('stejný počet a chybějící počet nic neznamenají', [$ma_said($ma_oom(1)), $ma_said($ma_run(['uptime' => 400300, 'oom_kills' => null], ['oom_kills' => 1])),
    $ma_said($ma_run(['oom_kills' => 4]))], [[], [], []]);
check('po restartu se počítá od nuly', [$ma_said($ma_run($ma_boot + ['oom_kills' => 0], $ma_ran + ['oom_kills' => 5])),
    $ma_text($ma_run($ma_boot + ['oom_kills' => 1], $ma_ran + ['oom_kills' => 5, 'reboot_told_at' => $ma_now, 'oom_told_at' => $ma_now]))],
    [['server_rebooted -> server_rebooted'], 'Server se restartoval (předchozí běh 4 d 15 h, nyní 3 min). Příčinu monitoring nezná.'
        . ' + Další restart v příštích 6 hodinách uvidíte jen v historii. | Jádro ukončilo 1 proces pro nedostatek paměti.'
        . ' + Další v příštích 24 hodinách uvidíte jen v historii.']);
$ma_o = $ma_oom(3, [], [], true);
check('v odstávce jen historie a lhůta nezačne', [$ma_said($ma_o), $ma_o['state']['oom_told_at']], [['oom_kill'], null]);

// Disks.
check('co říkají agenti o discích', array_map('bk_smart_failing', ['OK', 'WARNING (Disk /dev/sda, /dev/nvme0n1 selhal v SMART)',
    'WARNING (Disk Samsung SSD 870 hlasi stav Warning)', 'WARNING (Disk WDC WD10 hlasi stav Unhealthy)',
    'WARNING (Disk Msft Virtual Disk hlasi stav Unknown)', 'N/A (SMART nedostupné pro /dev/vda)', 'N/A (smartctl chybí)', '', null]),
    [[], ['/dev/sda' => 'Disk /dev/sda hlásí selhání SMART.', '/dev/nvme0n1' => 'Disk /dev/nvme0n1 hlásí selhání SMART.'],
        ['Samsung SSD 870 (Warning)' => 'Windows hlásí u disku Samsung SSD 870 stav Warning.'],
        ['WDC WD10 (Unhealthy)' => 'Windows hlásí u disku WDC WD10 stav Unhealthy.'], null, null, null, null, null]);
$ma_hot = fn (string $hot, string $failing = ''): string => "WARNING (Disk {$hot} hlásí teplotu mimo své meze" . ($failing !== '' ? ", {$failing} selhal v SMART" : '') . ')';
check('přehřátý disk není selhávající a selhávající vedle něj se neztratí',
    array_map(fn (string $s): array => [array_keys((array)bk_smart_failing($s)), bk_smart_hot($s)], [$ma_hot('/dev/nvme0n1'), $ma_hot('/dev/nvme0n1, /dev/nvme1n1'),
        $ma_hot('/dev/nvme0n1, /dev/nvme1n1', '/dev/sda, /dev/sdb'), 'WARNING (Disk /dev/sda selhal v SMART)', 'OK', 'N/A (smartctl chybí)']),
    [[[], ['/dev/nvme0n1']], [[], ['/dev/nvme0n1', '/dev/nvme1n1']], [['/dev/sda', '/dev/sdb'], ['/dev/nvme0n1', '/dev/nvme1n1']],
        [['/dev/sda'], []], [[], []], [[], null]]);
$ma_steps = [];
$ma_state = [];
foreach ([$ma_hot('/dev/nvme0n1'), $ma_hot('/dev/nvme0n1'), 'N/A (smartctl chybí)', $ma_hot('/dev/nvme0n1', '/dev/sda'), $ma_hot('/dev/nvme0n1, /dev/nvme1n1', '/dev/sda'),
    'WARNING (Disk /dev/nvme0n1, /dev/nvme1n1 selhal v SMART)', 'OK', $ma_hot('/dev/nvme0n1'), 'OK'] as $ma_smart) {
    $ma_d = $ma_run(['smart' => $ma_smart], $ma_state);
    $ma_state = $ma_d['state'];
    $ma_steps[] = [$ma_said($ma_d), $ma_text($ma_d)];
}
check('přehřátý disk serveru se řekne jednou, další zvlášť, a konec jen tam, kde nastal', $ma_steps, [
    [['disk_temp_critical -> storage_warning'], 'Disk /dev/nvme0n1 hlásí teplotu mimo své meze. Zkontrolujte chlazení.'],
    [[], ''],
    [[], ''],
    [['disk_smart_failed -> storage_failing'], 'Disk /dev/sda hlásí selhání SMART. Zálohujte data a počítejte s výměnou.'],
    [['disk_temp_critical -> storage_warning'], 'Disk /dev/nvme1n1 hlásí teplotu mimo své meze. Zkontrolujte chlazení.'],
    [['disk_smart_failed -> storage_failing'], 'Disk /dev/nvme0n1 hlásí selhání SMART. Disk /dev/nvme1n1 hlásí selhání SMART. Zálohujte data a počítejte s výměnou.'],
    [['disk_smart_ok -> storage_recovered'], 'Disky serveru už žádné selhání nehlásí.'],
    [['disk_temp_critical -> storage_warning'], 'Disk /dev/nvme0n1 hlásí teplotu mimo své meze. Zkontrolujte chlazení.'],
    [['disk_temp_normal -> storage_recovered'], 'Disky serveru už teplotu mimo své meze nehlásí.'],
]);
$ma_disks = fn (?string $names): ?string => $names === null ? null : ($names === '' ? 'OK' : "WARNING (Disk {$names} selhal v SMART)");
$ma_steps = [];
$ma_state = [];
foreach (['/dev/sda', '/dev/sda', '/dev/sda, /dev/sdb', null, '/dev/sdb', '', '', '/dev/sda'] as $ma_names) {
    $ma_d = $ma_run(['smart' => $ma_disks($ma_names)], $ma_state);
    $ma_state = $ma_d['state'];
    $ma_steps[] = [$ma_said($ma_d), $ma_text($ma_d)];
}
check('vadný disk se řekne jednou, další zvlášť, a konec až když jsou v pořádku všechny', $ma_steps, [
    [['disk_smart_failed -> storage_failing'], 'Disk /dev/sda hlásí selhání SMART. Zálohujte data a počítejte s výměnou.'],
    [[], ''],
    [['disk_smart_failed -> storage_failing'], 'Disk /dev/sdb hlásí selhání SMART. Zálohujte data a počítejte s výměnou.'],
    [[], ''],
    [[], ''],
    [['disk_smart_ok -> storage_recovered'], 'Disky serveru už žádné selhání nehlásí.'],
    [[], ''],
    [['disk_smart_failed -> storage_failing'], 'Disk /dev/sda hlásí selhání SMART. Zálohujte data a počítejte s výměnou.'],
]);

// Power. Each step is a report: seconds from the start, what NUT says, what is said.
$ma_power = function (array $steps, array $cur = []) use ($ma_run, $ma_said, $ma_text): array {
    $state = [];
    $out = [];
    foreach ($steps as [$at, $ups, $charge]) {
        $res = $ma_run($cur + ['ups_status' => $ups, 'ups_battery_pct' => $charge], $state, [], false, 3000, $at);
        $state = $res['state'];
        $out[] = $ma_said($res) === [] ? '' : $res['events'][0]['status'] . ': ' . $ma_text($res);
    }
    return $out;
};
check('na baterii, na slabé a zpátky na síti', $ma_power([[0, 'OL', 100], [300, 'OB DISCHRG', 97], [360, 'OB DISCHRG', 93], [420, 'OB DISCHRG', 88], [480, 'OB DISCHRG', 60],
    [540, 'OB DISCHRG LB', 12], [600, 'OB DISCHRG', 13], [720, 'OB DISCHRG', 13], [780, 'OL CHRG LB', 14], [840, null, null], [900, 'OL CHRG', 20], [960, 'OL', 30]]), [
    '', '', '', 'ups_on_battery: Server běží na baterii (UPS), zbývá 88 %.', '', 'ups_on_battery: Baterie UPS dochází (12 %), server se může brzy vypnout.',
    '', '', '', '', 'ups_power_back: Server je zase napájený ze sítě.', '']);
check('zkouška baterie, která za chvíli skončí, nikoho nebudí, ani když se opakuje',
    $ma_power([[0, 'OB DISCHRG', 99], [60, 'OL', 99], [150, 'OB DISCHRG', 99], [210, 'OL CHRG', 98]]), ['', '', '', '']);
check('krátký návrat sítě není konec výpadku', $ma_power([[0, 'OB', 90], [120, 'OB', 80], [180, 'OL', 80], [240, 'OB', 79], [330, 'OL', 79], [450, 'OL', 81]]),
    ['', 'ups_on_battery: Server běží na baterii (UPS), zbývá 80 %.', '', '', '', 'ups_power_back: Server je zase napájený ze sítě.']);
check('slabá baterie nečeká a router je router', $ma_power([[0, 'OB LB', null], [1, 'OB LB', null]], ['agent_type' => 'openwrt']),
    ['ups_on_battery: Baterie UPS dochází, router se může brzy vypnout.', '']);
check('baterie bez údaje o nabití', $ma_power([[0, 'OB', null], [120, 'OB', null]]), ['', 'ups_on_battery: Server běží na baterii (UPS).']);
check('notebook s Windows na baterii není výpadek proudu', $ma_power([[0, 'OB', 80], [600, 'OB', 70]], ['agent_type' => 'powershell']), ['', '']);

// Services. Each step is a report: seconds from the start and the states.
$ma_services = function (array $steps, array $monitors = [], array $state = []) use ($ma_run, $ma_said, $ma_text): array {
    $out = [];
    foreach ($steps as [$at, $states]) {
        $res = $ma_run(['restart_services' => $states === null ? null
            : array_map(fn ($name, $is) => ['name' => $name, 'state' => $is], array_keys($states), $states)], $state, $monitors, false, 3000, $at);
        $state = $res['state'];
        $out[] = $ma_said($res) === [] ? '' : implode(' | ', array_column($res['events'], 'status')) . ': ' . $ma_text($res);
    }
    return $out;
};
$ma_reads = 0;
check('spadlá služba se řekne po dvou minutách, jednou, a pak její návrat', $ma_services([[0, ['nginx' => 'failed']], [119, ['nginx' => 'failed']],
    [120, ['nginx' => 'failed']], [180, ['nginx' => 'failed']], [240, ['nginx' => 'activating']], [300, ['nginx' => null]], [360, ['nginx' => 'active']], [420, ['nginx' => 'active']]]),
    ['', '', 'service_failed: Služba nginx skončila chybou a neběží. + Restartovat ji můžete v nastavení monitoru na záložce Rozšíření a agent.', '', '', '', 'service_restored: Služba nginx zase běží.', '']);
check('na monitory zařízení se ptá jen tehdy, když je co říct', $ma_reads, 1);
check('víc služeb je jedna zpráva', $ma_services([[0, ['a' => 'failed', 'b' => 'failed', 'c' => 'failed', 'd' => 'active']], [120, ['a' => 'failed', 'b' => 'failed', 'c' => 'failed', 'd' => 'active']],
    [180, ['a' => 'active', 'b' => 'active', 'c' => 'inactive', 'd' => 'active']]]),
    ['', 'service_failed: Služby a, b a c skončily chybou a neběží. + Restartovat je můžete v nastavení monitoru na záložce Rozšíření a agent.', 'service_restored: Služby a a b zase běží.']);
check('službu, kterou někdo zastavil, nikdo nehlásí', $ma_services([[0, ['nginx' => 'inactive']], [600, ['nginx' => 'inactive']], [1200, ['nginx' => 'masked']], [1800, ['nginx' => 'missing']]]), ['', '', '', '']);
check('služba, u které systemd žádný proces nevidí, může běžet jinde: selhání není ani ho neprodlužuje', $ma_services([[0, ['ts' => 'exited']], [600, ['ts' => 'exited']],
    [660, ['ts' => 'failed']], [780, ['ts' => 'failed']], [840, ['ts' => 'exited']], [900, ['ts' => 'failed']], [1020, ['ts' => 'failed']]]), ['', '', '',
    $ma_ts = 'service_failed: Služba ts skončila chybou a neběží. + Restartovat ji můžete v nastavení monitoru na záložce Rozšíření a agent.', '', '', $ma_ts]);
check('co se zvedlo dřív, než se to řeklo, nemá ani konec', $ma_services([[0, ['nginx' => 'failed']], [60, ['nginx' => 'active']], [180, ['nginx' => 'failed']], [240, ['nginx' => 'failed']]]), ['', '', '', '']);
check('služba, kterou server přestal nabízet, se zapomene', $ma_services([[0, ['nginx' => 'failed']], [120, ['nginx' => 'failed']], [180, null], [240, ['nginx' => 'active']]])[3], '');
$ma_watch = [['restart_service' => 'nginx']];
check('hlídaná služba má napřed čtvrt hodiny na svůj monitor', [$ma_services([[0, ['nginx' => 'failed']], [600, ['nginx' => 'failed']], [899, ['nginx' => 'failed']]], $ma_watch),
    str_starts_with($ma_services([[0, ['nginx' => 'failed']], [900, ['nginx' => 'failed']]], $ma_watch)[1], 'service_failed: ')], [['', '', ''], true]);
check('monitor, který je dole nebo v odstávce, mluví sám', array_map(fn (array $monitor): string => $ma_services([[0, ['nginx' => 'failed']], [90000, ['nginx' => 'failed']]],
    [$monitor + ['restart_service' => 'nginx']])[1], [['status' => 'down'], ['status' => 'maintenance'], ['maintenance' => 1]]), ['', '', '']);
check('monitor jiné služby nic nezadrží', str_starts_with($ma_services([[0, ['nginx' => 'failed']], [120, ['nginx' => 'failed']]],
    [['restart_service' => 'mysql', 'status' => 'down']])[1], 'service_failed: '), true);

// Units of systemd. Each step is a report: seconds from the start, the failed units, in a window.
$ma_units = function (array $steps, array $cur = []) use ($ma_run, $ma_said, $ma_text): array {
    $state = [];
    $out = [];
    foreach ($steps as $step) {
        [$at, $units] = $step;
        $res = $ma_run($cur + ['failed_units' => $units === null ? null : bk_failed_units_read(['total' => $step[3] ?? count($units), 'units' => $units])],
            $state, [], $step[2] ?? false, 3000, $at);
        $state = $res['state'];
        $out[] = $ma_said($res) === [] ? '' : implode(' | ', array_column($res['events'], 'status')) . ': ' . implode(' | ', array_column($res['events'], 'message'));
    }
    return $out;
};
check('co agent pošle jako selhané jednotky', array_map('bk_failed_units_read', [null, 'x', ['total' => 1], ['units' => []],
    ['total' => 2, 'units' => ['a.service', 'dev-disk-by\\x2duuid.mount', 'a.service', '<b>', '', 7, ['x']]], ['total' => 30, 'units' => array_map(fn ($i) => "u{$i}.service", range(1, 25))]]),
    [null, null, null, ['total' => 0, 'units' => []], ['total' => 2, 'units' => ['a.service', 'dev-disk-by\\x2duuid.mount']],
        ['total' => 30, 'units' => array_map(fn ($i) => "u{$i}.service", range(1, 20))]]);
check('co selhalo dřív než přišel nový agent, se nehlásí, nové selhání po dvou minutách jednou a konec po deseti',
    $ma_units([[0, ['old.service']], [60, ['old.service', 'new.service']], [120, ['old.service', 'new.service']], [180, ['old.service', 'new.service']],
        [240, ['old.service', 'new.service']], [300, []], [899, []], [900, []]]),
    ['', '', '', 'unit_failed: Služba new.service na serveru selhala.', '', '', '', 'unit_restored: Služba new.service už selhání nehlásí.']);
check('úloha časovače, která selhává při každém pokusu, se řekne jednou',
    $ma_units([[0, []], [60, ['t.service']], [180, ['t.service']], [240, []], [300, ['t.service']], [900, ['t.service']], [960, []], [1020, ['t.service']]]),
    ['', '', 'unit_failed: Služba t.service na serveru selhala.', '', '', '', '', '']);
// A job of a timer that fails at its end for four nights and then is repaired. The agent reports every five minutes.
$ma_nights = function (int $minutes) use ($ma_units): array {
    $steps = [];
    for ($at = 0; $at < 6 * 86400; $at += 300) {
        [$night, $since] = [intdiv($at, 86400), $at % 86400 - 7200];
        $failed = $since < 0 ? $night > 0 && $night <= 4 : ($since >= $minutes * 60 && $night < 4);
        $steps[] = [$at, $failed ? ['backup.service'] : []];
    }
    return array_map(fn (string $said): string => (string)strstr($said, ':', true), array_values(array_filter($ma_units($steps))));
};
check('noční úloha, která selhává, se řekne jednou, a poběží-li déle než deset minut, nejvýš jednou navíc',
    array_map($ma_nights, [4, 9, 14, 25, 200]), [...array_fill(0, 2, ['unit_failed', 'unit_restored']), ...array_fill(0, 3, ['unit_failed', 'unit_restored', 'unit_failed', 'unit_restored'])]);
check('opravená služba, která za pár hodin selže znovu, se řekne znovu a její konec si počká den',
    $ma_units([[0, []], [60, ['a.service']], [180, ['a.service']], [240, []], [840, []], [18000, ['a.service']], [18060, ['a.service']], [18120, ['a.service']],
        [18180, []], [18780, []], [104579, []], [104580, []], [190980, []]]),
    ['', '', 'unit_failed: Služba a.service na serveru selhala.', '', 'unit_restored: Služba a.service už selhání nehlásí.', '', '',
        'unit_failed: Služba a.service na serveru selhala.', '', '', '', 'unit_restored: Služba a.service už selhání nehlásí.', '']);
check('co se zvedlo do dvou minut, se neřekne vůbec', $ma_units([[0, []], [60, ['a.service']], [120, []], [180, ['a.service']], [240, ['a.service']]]), ['', '', '', '', '']);
check('seznam, který agent nepřečetl, nic nemění', $ma_units([[0, []], [60, ['a.service']], [120, null], [180, ['a.service']], [240, null], [900, null]])
    , ['', '', '', 'unit_failed: Služba a.service na serveru selhala.', '', '']);
check('ze zkráceného seznamu konec neplyne', $ma_units([[0, []], [60, ['a.service']], [180, ['a.service']], [240, ['b.service'], false, 30], [900, ['b.service'], false, 30]])[4],
    'unit_failed: Služba b.service na serveru selhala.');
check('služba z RESTART_SERVICES má pravidlo svoje', $ma_units([[0, []], [60, ['nginx.service']], [600, ['nginx.service']]], ['restart_services' => [['name' => 'nginx', 'state' => null]]]), ['', '', '']);
check('v odstávce se mlčí a po ní se řekne, co pořád selhává', $ma_units([[0, []], [60, ['a.service'], true], [600, ['a.service'], true], [660, ['a.service']]]),
    ['', '', '', 'unit_failed: Služba a.service na serveru selhala.']);

// A disk that turned read-only. Each step: seconds, mount => read-only, in a window.
$ma_mounts = function (array $steps) use ($ma_run, $ma_said, $ma_text): array {
    $state = [];
    $out = [];
    foreach ($steps as $step) {
        [$at, $mounts] = $step;
        $cur = ['filesystems' => $mounts === null ? null : array_map(fn ($m, $ro) => ['mount' => $m, 'ro' => $ro], array_keys($mounts), $mounts)];
        $res = $ma_run($cur, $state, [], $step[2] ?? false, 3000, $at);
        // agent_report.php stores the list only when the report has one.
        $state = $res['state'] + array_filter($cur, 'is_array') + $state;
        if ($mounts !== null) {
            $state['filesystems'] = $cur['filesystems'];
        }
        $out[] = $ma_said($res) === [] ? '' : implode(' | ', $ma_said($res)) . ': ' . implode(' | ', array_column($res['events'], 'message'));
    }
    return $out;
};
check('oddíl, na který přestalo jít zapisovat, se řekne po dvou minutách jednou, a pak jeho konec',
    $ma_mounts([[0, ['/' => false]], [60, ['/' => true]], [120, ['/' => true]], [180, ['/' => true]], [240, null], [300, ['/' => true]], [360, ['/' => false]], [420, ['/' => false]]]),
    ['', '', '', 'fs_readonly -> storage_failing: Na oddíl / už nejde zapisovat, je jen pro čtení.', '', '', 'fs_writable -> storage_recovered: Na oddíl / jde zase zapisovat.', '']);
check('co je jen pro čtení odjakživa, a agent, který režim neposílá, nic nehlásí',
    [$ma_mounts([[0, ['/rom' => true]], [600, ['/rom' => true]]]), $ma_mounts([[0, ['/' => null]], [60, ['/' => true]], [600, ['/' => true]]])], [['', ''], ['', '', '']]);
check('více oddílů je jedna zpráva', $ma_mounts([[0, ['/' => false, '/srv' => false]], [60, ['/' => true, '/srv' => true]], [180, ['/' => true, '/srv' => true]]])[2],
    'fs_readonly -> storage_failing: Na oddíly / a /srv už nejde zapisovat, jsou jen pro čtení.');
check('přepnutí v odstávce se řekne po ní', $ma_mounts([[0, ['/' => false]], [60, ['/' => true], true], [600, ['/' => true], true], [660, ['/' => true]]])[3],
    'fs_readonly -> storage_failing: Na oddíl / už nejde zapisovat, je jen pro čtení.');

// The window of the agent's own monitor.
$ma_broken = ['smart' => $ma_disks('/dev/sda'), 'ups_status' => 'OB LB', 'restart_services' => [['name' => 'nginx', 'state' => 'failed']]];
$ma_before = ['smart_told' => ['/dev/sdb'], 'ups_told' => 'battery', 'services_failed' => ['nginx' => ['since' => $ma_now - 600, 'told' => false]]];
$ma_w = $ma_run($ma_broken, $ma_before, [], true);
check('v odstávce se o discích, baterii a službách mlčí a nic se nezapomene',
    [$ma_said($ma_w), array_intersect_key($ma_w['state'], $ma_before)], [[], $ma_before]);
check('co je po ní pořád špatně, se řekne hned', $ma_said($ma_run($ma_broken, $ma_before)),
    ['disk_smart_failed -> storage_failing', 'ups_on_battery -> ups_on_battery', 'service_failed -> service_failed']);

// --- bk_reports_24h_expected / bk_wireguard_peer_count ----------------------
$rq_now = 1789891234;
check('za celý den se čeká 1440 minutových hlášení',
    bk_reports_24h_expected(['status' => 'up'], null, $rq_now)['expected'], 1440);
check('router nahozený před dvěma hodinami dluží jen dvě hodiny',
    bk_reports_24h_expected(['status' => 'up'], $rq_now - 7200, $rq_now)['expected'], 120);
check('vypnutý (pozastavený) monitor nedluží nic',
    bk_reports_24h_expected(['status' => 'paused'], null, $rq_now)['expected'], 0);
check('nový agent nedluží hlášení z doby před prvním (R152)',
    bk_reports_24h_expected(['status' => 'up'], null, $rq_now, $rq_now - 1800)['expected'], 30);
check('první hlášení před oknem nic nemění',
    bk_reports_24h_expected(['status' => 'up'], null, $rq_now, $rq_now - 5 * 86400)['expected'], 1440);
$GLOBALS['system_settings']['collection_rhythm'] = json_encode(['standstills' => [[$rq_now - 90000, $rq_now - 84600], [$rq_now - 7200, $rq_now - 3600]]]);
check('hlášení z doby, kdy stál monitoring sám, se nečekají',
    bk_reports_24h_expected(['status' => 'up'], null, $rq_now)['expected'], 1440 - 30 - 60);
unset($GLOBALS['system_settings']);
check('naplánovaná údržba se z očekávání odečte, nejvýš do nuly',
    array_map(fn (int $planned): int => bk_reports_24h_expected(['status' => 'up'], null, $rq_now, null, $planned)['expected'], [3600, 90000]), [1380, 0]);
check('okna údržby ze záznamů cronu: jeden vynechaný běh okno nerozdělí, dva ano', [
    bk_maintenance_stretches([600, 660, 780, 840], 60), bk_maintenance_stretches([600, 780, 840], 60),
    bk_maintenance_stretches([600, 1200], 300), bk_maintenance_stretches([], 60),
], [[[540, 840]], [[540, 600], [720, 840]], [[300, 1200]], []]);

check('seznam protějšků WireGuardu se do sloupce ukládá jako počet',
    [bk_wireguard_peer_count([['public_key' => 'a'], ['public_key' => 'b']]), bk_wireguard_peer_count([]),
        bk_wireguard_peer_count(3), bk_wireguard_peer_count(null), bk_wireguard_peer_count('x')], [2, 0, 3, null, null]);

// --- Pořadí doporučení routeru (CORE 3.7) --------------------------------
// The order is what the reader of the weekly e-mail sees first, and it is
// NOT alphabetical: a disk that is losing power must come before an optional
// self-test, whatever their keys are.

$mk = fn (string $id, string $area, string $sev, string $key = ''): array =>
    bk_rec_item($id, $key === '' ? $id : $key, $area, $sev, ['kind' => 'disk']);
$ids = fn (array $items): array => array_map(fn ($i) => $i['key'], $items);

check('závažnost rozhoduje první',
    $ids(bk_rec_sort_items([$mk('disk_selftest_never', 'storage', 'info'), $mk('disk_smart_failing', 'storage', 'critical')])),
    ['disk_smart_failing', 'disk_selftest_never']);

check('při stejné závažnosti jde úložiště před wifi a wifi před balíčky',
    $ids(bk_rec_sort_items([$mk('pkg_iw', 'packages', 'info'), $mk('wifi_noise_high', 'wifi', 'info'), $mk('disk_selftest_never', 'storage', 'info')])),
    ['disk_selftest_never', 'wifi_noise_high', 'pkg_iw']);

// The reason the rank list exists: alphabetically `disk_selftest_never`
// would come first, and „router loses power" would be under it.
check('pořadí pravidel není abecední',
    $ids(bk_rec_sort_items([$mk('disk_selftest_never', 'storage', 'info'), $mk('disk_unclean_shutdowns', 'storage', 'info')])),
    ['disk_unclean_shutdowns', 'disk_selftest_never']);

check('dvě instance téhož pravidla řadí klíč',
    $ids(bk_rec_sort_items([$mk('disk_temp_warm', 'storage', 'warning', 'disk_temp_warm:d:b'), $mk('disk_temp_warm', 'storage', 'warning', 'disk_temp_warm:d:a')])),
    ['disk_temp_warm:d:a', 'disk_temp_warm:d:b']);

check('každé id ze seznamu pravidel má svůj rank',
    count(bk_router_rec_thresholds()['rank']), count(array_unique(bk_router_rec_thresholds()['rank'])));

check_true('položka jen pro stránku to o sobě řekne',
    !empty(bk_rec_item('wan_cpu_packet_path', 'wan_cpu_packet_path', 'wan', 'info', [], [], true)['page_only'])
    && !array_key_exists('page_only', bk_rec_item('disk_temp_warm', 'k', 'storage', 'info', [])));


// --- Pravidla Wi-Fi (CORE 3.7) ---------------------------------------------
// Každé z dvanácti pravidel má trojici „spustí se" / „těsně pod hranicí se
// nespustí" / „drží, dokud je aktivní": bez držení by hodnota na hranici
// blikala v pondělním e-mailu týden co týden.

$wf_win = bk_router_rec_window(date('Y-m-d'));
// One constant value on every day of a window slice. `samples` decides
// whether the day counts at all (CORE: >= 360).
$wf_series = function (array $days, $value, int $samples = 1440): array {
    $out = [];
    foreach ($days as $day) {
        $out[$day] = ['min' => $value, 'avg' => $value, 'max' => $value, 'samples' => $samples];
    }
    return $out;
};
$wf_radio = function (array $over = []): array {
    return array_merge([
        'radio' => 'phy0-ap0', 'ssid' => 'Test 5', 'mode' => 'ap', 'band' => '5GHz',
        'channel' => 36, 'htmode' => 'HE80', 'htmodes_supported' => ['HT20', 'VHT80', 'HE80'],
        'encryption' => 'wpa2_wpa3', 'encryption_enterprise' => false, 'phy_has_6ghz' => false,
        'clients' => 2, 'clients_weak' => 0, 'signal_min' => -50, 'snr_min' => 40,
        'weakest_gen' => 6, 'bitrate_tx_avg_mbps' => 500.0,
        'clients_caps_known' => 2, 'clients_6ghz_capable' => 0,
    ], $over);
};
// One evaluation of the Wi-Fi group: radios, weekly metrics, saved state.
$wf_run = function (array $radios, array $metrics, array $state = [], array $details = []) use ($wf_win): array {
    $win = $wf_win;
    $win['metrics'] = $metrics;
    return bk_rec_rules_wifi([
        'window' => $win,
        'details' => array_merge(['wifi_radios' => $radios], $details),
        'monitor' => ['id' => 1, 'type' => 'openwrt'],
        'now' => time(),
    ], $state);
};
// rule id => severity, so a test reads like the e-mail.
$wf_fired = function (array $res): array {
    $out = [];
    foreach ($res['items'] as $item) {
        $out[(string)$item['id']] = (string)$item['severity'];
    }
    ksort($out);
    return $out;
};
$wf_active = fn (string $key, string $sev = 'info'): array => [$key => ['active' => 1, 'severity' => $sev]];
// Which of the LISTED rules answered "not measured" instead of silently
// passing - the difference between "nothing found" and "nothing measured".
$wf_skipped = fn (array $res, array $ids): array =>
    array_values(array_intersect($ids, array_values($res['not_evaluated'])));

// --- wifi_channel_busy: cizí provoz má vlastní (nižší) práh, protože
//     vlastní stahování změnou kanálu nezmizí.
$wf_busy = fn (float $other, ?float $total = 20.0): array => array_merge(
    ['wifi_busy_other_5g' => $wf_series($wf_win['days'], $other)],
    $total === null ? [] : ['wifi_busy_5g' => $wf_series($wf_win['days'], $total)]);
check('Wi-Fi: cizí provoz 35 % na kanálu se ozve', $wf_fired($wf_run([$wf_radio()], $wf_busy(35.0))),
    ['wifi_channel_busy' => 'info']);
check('Wi-Fi: cizí provoz 34,9 % je ticho', $wf_fired($wf_run([$wf_radio()], $wf_busy(34.9))), []);
check('Wi-Fi: rozdělaný kanál drží na 30 %, pod 30 % končí',
    [$wf_fired($wf_run([$wf_radio()], $wf_busy(30.0), $wf_active('wifi_channel_busy:5g'))),
        $wf_fired($wf_run([$wf_radio()], $wf_busy(29.9), $wf_active('wifi_channel_busy:5g')))],
    [['wifi_channel_busy' => 'info'], []]);
check('Wi-Fi: cizí provoz 55 % je varování, 50 % s uloženým varováním drží',
    [$wf_fired($wf_run([$wf_radio()], $wf_busy(55.0))),
        $wf_fired($wf_run([$wf_radio()], $wf_busy(50.0), $wf_active('wifi_channel_busy:5g', 'warning')))],
    [['wifi_channel_busy' => 'warning'], ['wifi_channel_busy' => 'warning']]);
check('Wi-Fi: bez cizího provozu platí práh celkové obsazenosti 50 %',
    [$wf_fired($wf_run([$wf_radio()], ['wifi_busy_5g' => $wf_series($wf_win['days'], 50.0)])),
        $wf_fired($wf_run([$wf_radio()], ['wifi_busy_5g' => $wf_series($wf_win['days'], 49.9)]))],
    [['wifi_channel_busy' => 'info'], []]);
check('Wi-Fi: pásmo bez survey se nevyhodnocuje, nemlčí jako v pořádku',
    $wf_skipped($wf_run([$wf_radio()], []),
        ['wifi_channel_busy', 'wifi_noise_high', 'wifi_week_degraded']),
    ['wifi_channel_busy', 'wifi_noise_high', 'wifi_week_degraded']);

// --- wifi_noise_high: hranice jsou „fair" / „poor" z aplikace.
$wf_noise = fn (float $dbm): array => ['wifi_noise_5g' => $wf_series($wf_win['days'], $dbm)];
check('Wi-Fi: šum −84 dBm se ozve, −85 dBm ne',
    [$wf_fired($wf_run([$wf_radio()], $wf_noise(-84.0))), $wf_fired($wf_run([$wf_radio()], $wf_noise(-85.0)))],
    [['wifi_noise_high' => 'info'], []]);
check('Wi-Fi: šum drží do −87 dBm, pod ním končí',
    [$wf_fired($wf_run([$wf_radio()], $wf_noise(-86.0), $wf_active('wifi_noise_high:5g'))),
        $wf_fired($wf_run([$wf_radio()], $wf_noise(-87.0), $wf_active('wifi_noise_high:5g')))],
    [['wifi_noise_high' => 'info'], []]);
check('Wi-Fi: šum −79 dBm je varování, −82 s uloženým varováním drží',
    [$wf_fired($wf_run([$wf_radio()], $wf_noise(-79.0))),
        $wf_fired($wf_run([$wf_radio()], $wf_noise(-81.0), $wf_active('wifi_noise_high:5g', 'warning')))],
    [['wifi_noise_high' => 'warning'], ['wifi_noise_high' => 'warning']]);

// --- wifi_week_degraded: jen prostředí, ne klienti - jinak by týden
//     prázdného bytu vypadal jako závada.
$wf_two_weeks = function (array $w_vals, array $p_vals) use ($wf_win, $wf_series): array {
    $out = [];
    foreach ($w_vals as $key => $v) {
        $out[$key] = $wf_series($wf_win['days'], $v);
    }
    foreach ($p_vals as $key => $v) {
        $out[$key] = ($out[$key] ?? []) + $wf_series($wf_win['prev_days'], $v);
    }
    return $out;
};
check('Wi-Fi: šum o 8 dB výš a nad −88 dBm je zhoršené prostředí',
    $wf_fired($wf_run([$wf_radio()], $wf_two_weeks(['wifi_noise_5g' => -87.0], ['wifi_noise_5g' => -95.0]))),
    ['wifi_week_degraded' => 'info']);
check('Wi-Fi: stejný růst, ale pořád pod −88 dBm, je ticho',
    $wf_fired($wf_run([$wf_radio()], $wf_two_weeks(['wifi_noise_5g' => -89.0], ['wifi_noise_5g' => -97.0]))), []);
check('Wi-Fi: zhoršený šum i cizí provoz najednou je varování',
    $wf_fired($wf_run([$wf_radio()], $wf_two_weeks(
        ['wifi_noise_5g' => -87.0, 'wifi_busy_other_5g' => 31.0],
        ['wifi_noise_5g' => -95.0, 'wifi_busy_other_5g' => 10.0]))),
    ['wifi_week_degraded' => 'warning']);
check('Wi-Fi: cizí provoz o 15 bodů výš, ale pod 30 %, prostředí nezhorší',
    $wf_fired($wf_run([$wf_radio()], $wf_two_weeks(
        ['wifi_busy_other_5g' => 29.0], ['wifi_busy_other_5g' => 10.0]))), []);
check('Wi-Fi: bez předchozího týdne se zhoršení nevyhodnocuje, šum ano',
    $wf_skipped($wf_run([$wf_radio()], $wf_noise(-92.0)),
        ['wifi_noise_high', 'wifi_week_degraded']), ['wifi_week_degraded']);

// --- wifi_weak_encryption / wifi_wpa2_only: konfigurace jedné sítě.
$wf_enc = fn (string $enc, array $over = []): array =>
    $wf_fired($wf_run([$wf_radio(array_merge(['encryption' => $enc], $over))], $wf_noise(-92.0)));
check('Wi-Fi: WEP a WPA1 jsou kritické, otevřená síť varování',
    [$wf_enc('wep'), $wf_enc('wpa'), $wf_enc('open')],
    [['wifi_weak_encryption' => 'critical'], ['wifi_weak_encryption' => 'critical'],
        ['wifi_weak_encryption' => 'warning']]);
check('Wi-Fi: WPA/WPA2 je varování a nikdy „jen WPA2"', $wf_enc('wpa_wpa2'),
    ['wifi_weak_encryption' => 'warning']);
check('Wi-Fi: OWE ani WPA2/WPA3 se za slabé nepovažuje',
    [$wf_enc('owe'), $wf_enc('wpa2_wpa3')], [[], []]);
check('Wi-Fi: samotné WPA2 je informace, podnikové WPA2 ne',
    [$wf_enc('wpa2'), $wf_enc('wpa2', ['encryption_enterprise' => true])],
    [['wifi_wpa2_only' => 'info'], []]);

// --- wifi_wpa3_ready: nejpřísnější pravidlo, zve majitele vypnout WPA2.
$wf_wpa3 = function (array $days_over = [], int $clients = 4) use ($wf_win, $wf_series, $wf_radio, $wf_run): array {
    $days = $wf_series($wf_win['days'], 0);
    foreach ($days_over as $idx => $row) {
        $days[$wf_win['days'][$idx]] = $row;
    }
    return $wf_run([$wf_radio()], ['wifi_wpa2_clients' => $days,
        'wifi_clients' => $wf_series($wf_win['days'], $clients)]);
};
check('Wi-Fi: celý týden bez jediného WPA2 klienta nabídne čisté WPA3',
    $wf_fired($wf_wpa3()), ['wifi_wpa3_ready' => 'info']);
check('Wi-Fi: jedna stanice přes WPA2 v jediném dni nabídku zruší',
    $wf_fired($wf_wpa3([3 => ['min' => 0, 'avg' => 0.1, 'max' => 1, 'samples' => 1440]])), []);
check('Wi-Fi: den s mezerou v datech se nevyhodnotí, místo aby prošel',
    [$wf_fired($wf_wpa3([3 => ['min' => 0, 'avg' => 0, 'max' => 0, 'samples' => 1295]])),
        $wf_skipped($wf_wpa3([3 => ['min' => 0, 'avg' => 0, 'max' => 0, 'samples' => 1295]]),
            ['wifi_wpa3_ready'])],
    [[], ['wifi_wpa3_ready']]);
check('Wi-Fi: týden bez jediného klienta se na WPA3 nepřepíná', $wf_fired($wf_wpa3([], 0)), []);

// --- wifi_mode_below_card / wifi_channel_narrow / wifi_24_wide_channel:
//     co karta na TOMTO pásmu opravdu umí (REAL_FACTS: na 2,4 GHz je HT
//     maximum, i když ovladač hlásí „ac").
check('Wi-Fi: HT80 na kartě s HE je varování a navrhne HE80',
    $wf_fired($wf_run([$wf_radio(['htmode' => 'HT80'])], $wf_noise(-92.0))),
    ['wifi_mode_below_card' => 'warning']);
check('Wi-Fi: na 2,4 GHz je stejný nález jen informace',
    $wf_fired($wf_run([$wf_radio(['band' => '2.4GHz', 'channel' => 6, 'htmode' => 'NOHT',
        'htmodes_supported' => ['HT20', 'HT40']])], $wf_noise(-92.0))),
    ['wifi_mode_below_card' => 'info']);
check('Wi-Fi: HT20 na 2,4 GHz kartě hlásící „ac" je maximum pásma, ne nález',
    $wf_fired($wf_run([$wf_radio(['band' => '2.4GHz', 'channel' => 6, 'htmode' => 'HT20',
        'htmodes_supported' => ['HT20', 'HT40', 'VHT80']])], $wf_noise(-92.0))), []);
// The suggestion keeps the width the radio runs NOW: widening the channel
// is a different rule with a different guard.
$wf_suggested = function (array $res, string $id): ?string {
    foreach ($res['items'] as $item) {
        if ((string)$item['id'] === $id) {
            return (string)($item['params']['suggested'] ?? '');
        }
    }
    return null;
};
check('Wi-Fi: navržený režim si nechá současnou šířku kanálu',
    $wf_suggested($wf_run([$wf_radio(['htmode' => 'HT40'])], $wf_noise(-92.0)), 'wifi_mode_below_card'),
    'HE40');
check('Wi-Fi: 40 MHz na 5 GHz s kartou na 80 MHz je úzký kanál',
    $wf_fired($wf_run([$wf_radio(['htmode' => 'HE40'])], $wf_noise(-92.0))),
    ['wifi_channel_narrow' => 'info']);
check('Wi-Fi: na obsazeném kanálu se rozšíření nedoporučuje',
    $wf_fired($wf_run([$wf_radio(['htmode' => 'HE40'])],
        ['wifi_busy_5g' => $wf_series($wf_win['days'], 40.0)])), []);
check('Wi-Fi: 20 MHz na 2,4 GHz je správně, 40 MHz je nález',
    [$wf_fired($wf_run([$wf_radio(['band' => '2.4GHz', 'channel' => 5, 'htmode' => 'HT20',
        'htmodes_supported' => ['HT20', 'HT40']])], $wf_noise(-92.0))),
        $wf_fired($wf_run([$wf_radio(['band' => '2.4GHz', 'channel' => 5, 'htmode' => 'HT40',
            'htmodes_supported' => ['HT20', 'HT40']])], $wf_noise(-92.0)))],
    [[], ['wifi_24_wide_channel' => 'info']]);

// --- wifi_6ghz_unserved: počítá jen klienty připojené k TOMUTO routeru.
$wf_6e = fn (float $share): array => ['wifi_6e_unserved' => $wf_series($wf_win['days'], $share)]
    + ['wifi_busy_5g' => $wf_series($wf_win['days'], 3.5)];
$wf_r6 = fn (array $over = []): array => $wf_radio(array_merge(
    ['clients_caps_known' => 4, 'clients_6ghz_capable' => 2, 'bitrate_tx_avg_mbps' => 736.8], $over));
check('Wi-Fi: dva klienti s 6 GHz půlku týdne se ozvou, 0,49 ne',
    [$wf_fired($wf_run([$wf_r6()], $wf_6e(0.50))), $wf_fired($wf_run([$wf_r6()], $wf_6e(0.49)))],
    [['wifi_6ghz_unserved' => 'info'], []]);
check('Wi-Fi: jeden večer bez nich (0,30) běžící nález neukončí, 0,20 ano',
    [$wf_fired($wf_run([$wf_r6()], $wf_6e(0.30), $wf_active('wifi_6ghz_unserved'))),
        $wf_fired($wf_run([$wf_r6()], $wf_6e(0.20), $wf_active('wifi_6ghz_unserved')))],
    [['wifi_6ghz_unserved' => 'info'], []]);
check('Wi-Fi: 0,30 bez uloženého nálezu nález nezačne',
    $wf_fired($wf_run([$wf_r6()], $wf_6e(0.30))), []);
check('Wi-Fi: vlastní rádio na 6 GHz nález ukončí, i když podíl zůstal vysoký',
    $wf_fired($wf_run([$wf_r6(), $wf_radio(['band' => '6GHz', 'channel' => 37, 'ssid' => 'Domov 6'])],
        $wf_6e(0.90), $wf_active('wifi_6ghz_unserved'))), []);
check('Wi-Fi: WAN 2500 Mbit/s dostane větu o smyslu Wi-Fi nad 1 Gbit/s, 1000 Mbit/s vedle 736,8 nic',
    [$wf_run([$wf_r6()], $wf_6e(0.90), [], ['wan_link_mbit' => 2500])['items'][0]['params']['wan_variant'],
        $wf_run([$wf_r6()], $wf_6e(0.90), [], ['wan_link_mbit' => 1000])['items'][0]['params']['wan_variant'],
        $wf_run([$wf_r6()], $wf_6e(0.90), [], ['wan_link_mbit' => 300])['items'][0]['params']['wan_variant']],
    ['fast', null, 'slow']);

// --- wifi_weak_client: informace, a jen když je pásmo tiché.
$wf_weak = fn (float $mean, float $noise = -92.0): array =>
    ['wifi_weak_clients' => $wf_series($wf_win['days'], $mean)] + $wf_noise($noise);
$wf_rw = fn (array $over = []): array => $wf_radio(array_merge(
    ['clients_weak' => 1, 'signal_min' => -75, 'snr_min' => 17, 'weakest_gen' => 4], $over));
check('Wi-Fi: slabý klient většinu týdne se ozve, 0,49 ne',
    [$wf_fired($wf_run([$wf_rw()], $wf_weak(0.5))), $wf_fired($wf_run([$wf_rw()], $wf_weak(0.49)))],
    [['wifi_weak_client' => 'info'], []]);
check('Wi-Fi: klient přesně na hranici −75 dBm nebliká - drží do 0,25',
    [$wf_fired($wf_run([$wf_rw()], $wf_weak(0.45), $wf_active('wifi_weak_client'))),
        $wf_fired($wf_run([$wf_rw()], $wf_weak(0.20), $wf_active('wifi_weak_client')))],
    [['wifi_weak_client' => 'info'], []]);
check('Wi-Fi: v zarušeném pásmu mluví o rušení, ne o vzdálenosti',
    $wf_fired($wf_run([$wf_rw()], $wf_weak(1.0, -82.0))), ['wifi_noise_high' => 'info']);
check('Wi-Fi: bez změřeného šumu pásma se o vzdálenosti nic netvrdí',
    $wf_fired($wf_run([$wf_rw()], ['wifi_weak_clients' => $wf_series($wf_win['days'], 1.0)])), []);

// --- wifi_5ghz_clients_on_24: jen když opravdu běží obě pásma.
$wf_24 = fn (array $over = []): array => $wf_radio(array_merge(
    ['band' => '2.4GHz', 'channel' => 5, 'htmode' => 'HT20', 'ssid' => 'Domov 2G',
        'htmodes_supported' => ['HT20', 'HT40']], $over));
$wf_cap = fn (float $n): array => ['wifi_5g_capable_24g' => $wf_series($wf_win['days'], $n)] + $wf_noise(-92.0);
check('Wi-Fi: jedno zařízení s 5 GHz na 2,4 GHz se ozve, 0,99 ne',
    [$wf_fired($wf_run([$wf_radio(), $wf_24()], $wf_cap(1.0))),
        $wf_fired($wf_run([$wf_radio(), $wf_24()], $wf_cap(0.99)))],
    [['wifi_5ghz_clients_on_24' => 'info'], []]);
check('Wi-Fi: drží do 0,75, pod ní končí',
    [$wf_fired($wf_run([$wf_radio(), $wf_24()], $wf_cap(0.75), $wf_active('wifi_5ghz_clients_on_24'))),
        $wf_fired($wf_run([$wf_radio(), $wf_24()], $wf_cap(0.74), $wf_active('wifi_5ghz_clients_on_24')))],
    [['wifi_5ghz_clients_on_24' => 'info'], []]);
check('Wi-Fi: bez druhého pásma se přechod na 5 GHz nedoporučuje',
    $wf_fired($wf_run([$wf_24()], $wf_cap(2.0))), []);

// --- Klíč rádia. REAL_FACTS: totéž USB rádio bylo phy3-ap0 i phy1-ap0,
//     takže ztlumení klíčované jménem rozhraní by se po restartu ztratilo.
$wf_key = fn (array $over): string => (string)$wf_run([$wf_radio(array_merge(['encryption' => 'wpa2'], $over))],
    $wf_noise(-92.0))['items'][0]['key'];
check('Wi-Fi: přejmenované rozhraní klíč nezmění, jiná síť ano',
    [$wf_key(['radio' => 'phy3-ap0']) === $wf_key(['radio' => 'phy1-ap0']),
        $wf_key(['radio' => 'phy0-ap0']) === $wf_key(['ssid' => 'Jiná'])],
    [true, false]);
check('Wi-Fi: jméno rozhraní zůstává popiskem v subjektu, ne klíčem',
    $wf_run([$wf_radio(['encryption' => 'wpa2', 'radio' => 'phy3-ap0'])], $wf_noise(-92.0))['items'][0]['subject'],
    ['kind' => 'radio', 'radio' => 'phy3-ap0', 'band' => '5GHz']);
check('Wi-Fi: položka nese pásmo jako hodnotu, ne jako přeložený popisek',
    array_intersect_key($wf_run([$wf_radio(['encryption' => 'wpa2'])], $wf_noise(-92.0))['items'][0]['params'],
        ['band_id' => 1, 'ch' => 1]),
    ['band_id' => '5GHz', 'ch' => 36]);

// --- Rádia mimo režim AP nemají majitelova klienta ani jeho síť.
check('Wi-Fi: klientské ani vypnuté rádio žádné doporučení nevydá',
    [$wf_fired($wf_run([$wf_radio(['mode' => 'sta', 'encryption' => 'open'])], $wf_noise(-70.0))),
        $wf_fired($wf_run([$wf_radio(['mode' => null, 'encryption' => 'open'])], $wf_noise(-70.0)))],
    [[], []]);

// --- Pravidla WAN, systému a balíčků (rule sheet 2.1, WAN 3.5) --------------
// Každé pravidlo má dvojici „spustí se" / „těsně pod hranicí se nespustí"
// a tam, kde má pár enter/hold, i test držení: bez něj by metrika na hranici
// blikala v pondělním e-mailu každý týden.

$rw_days = bk_router_rec_window(date('Y-m-d'))['days'];
// A full week of reports: every rule that reads the week needs four days
// with data, so the base fixture has seven.
$rw_series = function (string $key, array $values, int $samples = 1440) use ($rw_days): array {
    $out = [];
    foreach ($rw_days as $i => $day) {
        $v = $values[$i] ?? null;
        if ($v === null) {
            continue;
        }
        $out[$day] = ['min' => $v, 'avg' => $v / max(1, $samples), 'max' => $v, 'samples' => $samples];
    }
    return [$key => $out];
};
// A step metric's DAILY value is avg * samples, so a day carrying `n` is
// written as avg = n / samples.
$rw_step = function (string $key, array $totals) use ($rw_days): array {
    $out = [];
    foreach ($rw_days as $i => $day) {
        $t = $totals[$i] ?? null;
        if ($t === null) {
            continue;
        }
        $out[$day] = ['min' => 0.0, 'avg' => $t / 1440.0, 'max' => $t, 'samples' => 1440];
    }
    return [$key => $out];
};
$rw_base = $rw_series('cpu', array_fill(0, 7, 10.0));
$rw_in = fn (array $metrics, array $over = []): array => $over + [
    'window' => ['days' => $rw_days, 'metrics' => $metrics + $rw_base, 'prev_days' => [], 'days30' => []],
    'details' => ['wan_link_dev' => 'eth2'],
    'monitor' => ['wan_plan_down_mbit' => 2000, 'wan_plan_up_mbit' => 1000],
    'rx_packets' => [], 'events' => [], 'speedtests' => [], 'server_max' => [],
    'forwarding_minutes' => null, 'conntrack_days' => null, 'now' => time(),
];
$rw_ids = function (array $res): array {
    return array_map(fn (array $i): string => (string)$i['id'], $res['items']);
};
$rw_active = fn (string $key): array => [$key => ['active' => 1, 'severity' => 'warning', 'rule_id' => $key]];

// R-W6: a day counts when even its best minute was below the plan.
$rw_link = fn (int $below): array =>
    $rw_series('wan_link_mbit', array_merge(array_fill(0, $below, 1000.0), array_fill(0, 7 - $below, 2500.0)));
check_true('port pod tarifem 6 dní ze 7 = doporučení, 5 dní ne',
    in_array('wan_link_below_plan', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_link(6)), [])), true)
    && !in_array('wan_link_below_plan', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_link(5)), [])), true));
check_true('port pod tarifem 5 dní: trvající doporučení zůstává, nové nevznikne',
    in_array('wan_link_below_plan', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_link(5)), $rw_active('wan_link_below_plan'))), true)
    && !in_array('wan_link_below_plan', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_link(4)), $rw_active('wan_link_below_plan'))), true));
check('bez tarifu se port pod tarifem nevyhodnocuje',
    bk_rec_rules_wan_week($rw_in($rw_link(7), ['monitor' => []]), [])['not_evaluated']['wan_link_below_plan'] ?? null,
    'wan_link_below_plan');

// R-W9, the error branch: a week sum AND enough distinct days.
$rw_err = fn (array $per_day): array => $rw_step('wan_errors', $per_day);
check_true('100 chyb ve 3 dnech = doporučení, 99 nebo 2 dny ne',
    in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_err([40.0, 40.0, 20.0])), [])), true)
    && !in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_err([40.0, 40.0, 19.0])), [])), true)
    && !in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_err([60.0, 60.0])), [])), true));
check_true('50 chyb ve 2 dnech drží jen aktivní doporučení',
    in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_err([25.0, 25.0])), $rw_active('wan_port_errors'))), true)
    && !in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_err([25.0, 25.0])), [])), true));

// R-W9, the ring branch: a share of the week's received packets, never a
// bare count - and sysfs drops alone never raise the rule.
$rw_ring = fn (array $per_day, float $rx): array =>
    $rw_in($rw_step('wan_ring_drops', $per_day), ['rx_packets' => array_fill_keys($rw_days, $rx / 7.0)]);
check_true('kruhový buffer: 0,1 % paketů ve 2 dnech = doporučení, v 1 dni ne',
    in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_ring([600.0, 600.0], 1000000.0), [])), true)
    && !in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_ring([1200.0], 1000000.0), [])), true));
// The sysfs counter is evidence only: on mvneta it counts junk frames of
// protocols nobody asked for, and a week of them must not raise the rule
// even when the days would be there.
check_true('R-W9 nevzniká ze samotných sysfs dropů',
    !in_array('wan_port_errors', $rw_ids(bk_rec_rules_wan_week($rw_in(
        $rw_step('wan_drops', [5000.0, 5000.0, 5000.0]) + $rw_step('wan_errors', [1.0, 1.0, 1.0])), [])), true));

// R-W10: the step is null across a reboot, so those outages cannot count.
check_true('3 výpadky linky za týden = doporučení, 2 ne',
    in_array('wan_link_flaps', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_step('wan_link_flaps', [1.0, 1.0, 1.0])), [])), true)
    && !in_array('wan_link_flaps', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_step('wan_link_flaps', [1.0, 1.0])), [])), true));
check_true('2 výpadky drží jen aktivní doporučení',
    in_array('wan_link_flaps', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_step('wan_link_flaps', [1.0, 1.0])), $rw_active('wan_link_flaps'))), true)
    && !in_array('wan_link_flaps', $rw_ids(bk_rec_rules_wan_week($rw_in($rw_step('wan_link_flaps', [1.0])), $rw_active('wan_link_flaps'))), true));
check('výpadky přes restart routeru se nepočítají (krok je null)',
    bk_rec_rules_wan_week($rw_in($rw_step('wan_link_flaps', [])), [])['not_evaluated']['wan_link_flaps'] ?? null,
    'wan_link_flaps');
// wan_link_below_plan, wan_link_flaps and the three keys of wan_port_errors.
check('méně než 4 dny dat týdenní pravidla nevyhodnotí',
    count(bk_rec_rules_wan_week($rw_in($rw_series('cpu', [10.0, 10.0, 10.0])), [])['not_evaluated']), 5);

// --- The weekly WAN and clock rules read only W --------------------------------
// The inputs batch loads thirty days (the disk wear trend reads that far) and
// bk_rec_week_stat sums whatever it is handed. Each case puts the same numbers
// once inside W (fires) and once on days30 outside W with W itself quiet
// (must not fire): "on N of the last 7 days" has to be true.
$w1_win = bk_router_rec_window(date('Y-m-d'));
$w1_out = array_values(array_diff($w1_win['days30'], $w1_win['days']));
// A step metric's day: avg * samples = the day's total.
$w1_step = function (string $key, array $totals): array {
    $out = [];
    foreach ($totals as $day => $total) {
        $out[$day] = ['min' => 0.0, 'avg' => $total / 1440.0, 'max' => $total, 'samples' => 1440];
    }
    return [$key => $out];
};
$w1_quiet = array_fill_keys($w1_win['days'], 0.0);
$w1_in = function (array $metrics, array $over = []) use ($rw_in, $w1_win): array {
    $in = $rw_in($metrics, $over);
    $in['window']['days30'] = $w1_win['days30'];
    return $in;
};
$w1_fires = fn (string $id, array $res): bool => in_array($id, $rw_ids($res), true);
$w1_three_in = array_fill_keys(array_slice($w1_win['days'], 0, 3), 40.0) + $w1_quiet;
$w1_three_out = array_fill_keys(array_slice($w1_out, 0, 3), 40.0) + $w1_quiet;
check('chyby portu WAN: 3 × 40 v týdnu = doporučení, tytéž dny mimo týden ne',
    [$w1_fires('wan_port_errors', bk_rec_rules_wan_week($w1_in($w1_step('wan_errors', $w1_three_in)), [])),
        $w1_fires('wan_port_errors', bk_rec_rules_wan_week($w1_in($w1_step('wan_errors', $w1_three_out)), []))],
    [true, false]);
// The ring share divides by the week's packets; 1,200 drops on two days
// outside W used to be divided by the packets of W alone.
$w1_ring = fn (array $totals): array => $w1_in($w1_step('wan_ring_drops', $totals),
    ['rx_packets' => array_fill_keys($w1_win['days'], 1000000.0 / 7.0)]);
check('zahozené rámce portu: 2 × 1200 v týdnu = doporučení, mimo týden ne',
    [$w1_fires('wan_port_errors', bk_rec_rules_wan_week($w1_ring(array_fill_keys(array_slice($w1_win['days'], 0, 2), 1200.0) + $w1_quiet), [])),
        $w1_fires('wan_port_errors', bk_rec_rules_wan_week($w1_ring(array_fill_keys(array_slice($w1_out, 0, 2), 1200.0) + $w1_quiet), []))],
    [true, false]);
check('výpadky linky: 3 v týdnu = doporučení, mimo týden ne',
    [$w1_fires('wan_link_flaps', bk_rec_rules_wan_week($w1_in($w1_step('wan_link_flaps',
        array_fill_keys(array_slice($w1_win['days'], 0, 3), 1.0) + $w1_quiet)), [])),
        $w1_fires('wan_link_flaps', bk_rec_rules_wan_week($w1_in($w1_step('wan_link_flaps',
            array_fill_keys(array_slice($w1_out, 0, 3), 1.0) + $w1_quiet)), []))],
    [true, false]);
// Clock: 30 s on the 23 days before W and 5 s in W. A month's mean would
// be 24 s and fire; the week's is 5 s.
$w1_skew = [];
foreach ($w1_win['days30'] as $day) {
    $secs = in_array($day, $w1_win['days'], true) ? 5.0 : 30.0;
    $w1_skew[$day] = ['min' => $secs, 'avg' => $secs, 'max' => $secs, 'samples' => 1440];
}
$w1_gap = fn (array $skew): array => bk_rec_rules_gap(['window' => $w1_in(['clock_skew_s' => $skew])['window'],
    'details' => ['wan_up' => true], 'monitor' => [], 'events' => [], 'now' => time()], []);
check('hodiny: 30 s před týdnem a 5 s v něm doporučení nevydá, 30 s v týdnu ano',
    [$w1_fires('clock_skew', $w1_gap($w1_skew)),
        $w1_fires('clock_skew', $w1_gap(array_map(fn (array $r): array => ['min' => 30.0, 'avg' => 30.0, 'max' => 30.0, 'samples' => 1440], $w1_skew)))],
    [false, true]);
$w1_month = array_values(array_filter(bk_rec_rules_wan_week($w1_in($w1_step('wan_errors',
    array_fill_keys($w1_win['days30'], 40.0))), [])['items'], fn (array $i): bool => $i['id'] === 'wan_port_errors'));
check('chyby portu WAN: měsíc chyb dá v textu 7 dní a součet týdne',
    [$w1_month[0]['params']['days'] ?? null, $w1_month[0]['params']['errors'] ?? null], [7, 280.0]);

// --- The WAN port finding names the measured cause ------------------------------
// On mvneta rx_errors mixes damaged frames from the line with frames the router
// could not take in, so the finding used to blame "the SFP module, the fibre or
// its connector" whatever happened. With the port's own counters (agent
// 0.1.13) it names what was measured; without them it says it cannot tell and
// gives the command that can. A line fault and an MTU mismatch are items of
// their own, so a mute of today's unexplained finding never hides them.
$pe_win = bk_router_rec_window(date('Y-m-d'));
$pe_days = $pe_win['days'];
// The day before W: the split covers a day only when it also has a
// reading from the day before (the upgrade day holds older errors).
$pe_before = $pe_win['days30'][22];
$pe_step = function (string $key, array $totals): array {
    $out = [];
    foreach ($totals as $day => $total) {
        $out[$day] = ['min' => 0.0, 'avg' => $total / 24.0, 'max' => $total, 'samples' => 24];
    }
    return [$key => $out];
};
$pe_split_keys = ['crc' => 'wan_crc_errors', 'mac_rx' => 'wan_mac_rx_errors', 'overrun' => 'wan_rx_overrun',
    'discard' => 'wan_rx_discard', 'refill' => 'wan_refill_errors', 'oversize' => 'wan_oversize'];
// $errors: the W days' error totals; $split: counter => total on the FIRST
// W day, every other covered day reads 0. $cover: the days the split has rows.
$pe_in = function (array $errors, ?array $split, array $over = [], ?array $cover = null)
    use ($rw_in, $pe_win, $pe_days, $pe_before, $pe_step, $pe_split_keys): array {
    $metrics = $pe_step('wan_errors', array_combine(array_slice($pe_days, 0, count($errors)), $errors));
    if ($split !== null) {
        $cover ??= array_merge([$pe_before], $pe_days);
        foreach ($pe_split_keys as $name => $metric) {
            $totals = array_fill_keys($cover, 0.0);
            if (in_array($pe_days[0], $cover, true)) {
                $totals[$pe_days[0]] = (float)($split[$name] ?? 0);
            }
            $metrics += $pe_step($metric, $totals);
        }
    }
    $in = $rw_in($metrics, $over);
    $in['window']['days30'] = $pe_win['days30'];
    // rw_in adds its cpu days for W only; the day before needs no cpu row.
    return $in;
};
$pe_item = function (array $in, array $state = []): ?array {
    foreach (bk_rec_rules_wan_week($in, $state)['items'] as $item) {
        if ($item['id'] === 'wan_port_errors') {
            return $item;
        }
    }
    return null;
};
$pe_shape = fn (?array $i): array => $i === null ? [] : [$i['key'], $i['severity'], $i['params']['cause'], $i['params']['branch']];
// `??` cannot tell a missing param from an honest null.
$pe_param = fn (?array $i, string $k) => is_array($i) && array_key_exists($k, $i['params']) ? $i['params'][$k] : 'chybí';
$pe_text = fn (string $lang, ?array $i, string $part): string => $i === null ? '' : (string)bk_with_email_lang($lang,
    fn (): array => bk_router_rec_render($i))[$part];
$pe_120 = [40.0, 40.0, 40.0];

check('příčina: CRC nad prahem = závada linky pod vlastním klíčem, varování',
    $pe_shape($pe_item($pe_in($pe_120, ['crc' => 8, 'mac_rx' => 4]))),
    ['wan_port_errors:line', 'warning', 'physical', 'errors']);
// The floor is max(10, 10 % of the week's errors): 100 errors -> 10, 200 -> 20.
$pe_cause = fn (array $errors, array $split): ?string => $pe_item($pe_in($errors, $split))['params']['cause'] ?? null;
check('příčina: práh linky je max(10, 10 % chyb) - 9 a 10 ze 100, 19 a 24 ze 200',
    [$pe_cause([40.0, 40.0, 20.0], ['crc' => 9]), $pe_cause([40.0, 40.0, 20.0], ['crc' => 10]),
        $pe_cause([80.0, 80.0, 40.0], ['crc' => 19]), $pe_cause([80.0, 80.0, 40.0], ['crc' => 24])],
    ['unknown', 'physical', 'unknown', 'physical']);
// Router load needs the same bar as a line fault: some rx_errors sources
// have no counter at all, so a single overrun explains nothing.
check('příčina: přetečení FIFO a nedoplněné buffery nad prahem = zátěž routeru, jen informace; pod prahem neznámá',
    [$pe_shape($pe_item($pe_in($pe_120, ['overrun' => 50]))), $pe_cause($pe_120, ['refill' => 3, 'crc' => 11]),
        $pe_cause($pe_120, ['overrun' => 11]), $pe_cause($pe_120, ['overrun' => 12]), $pe_cause($pe_120, ['overrun' => 6, 'refill' => 6]),
        $pe_cause([400.0, 400.0, 200.0], ['crc' => 90, 'overrun' => 1])],
    [['wan_port_errors', 'info', 'capacity', 'errors'], 'unknown', 'unknown', 'capacity', 'capacity', 'unknown']);
// A step sum read back from a FLOAT column: 10 CRC over 22 hourly rows is
// 22 x 0.454545 = 9.99999, and it still meets the floor of 10.
$pe_float = $pe_in([40.0, 40.0, 20.0], ['crc' => 10]);
$pe_float['window']['metrics']['wan_crc_errors'][$pe_days[0]] = ['min' => 0.0, 'avg' => 0.454545, 'max' => 1.0, 'samples' => 22];
check('příčina: součet kroků z FLOAT se zaokrouhlí na celé číslo, 9,99999 CRC splní práh 10',
    [$pe_item($pe_float)['params']['cause'] ?? null, $pe_item($pe_float)['params']['crc'] ?? null], ['physical', 10.0]);
check('příčina: příliš dlouhé rámce = nesoulad MTU pod vlastním klíčem',
    $pe_shape($pe_item($pe_in($pe_120, ['oversize' => 30, 'overrun' => 5]))),
    ['wan_port_errors:mtu', 'warning', 'config', 'errors']);
check('příčina: počítadla, která nic nevysvětlí, = neznámá, varování jako dřív',
    $pe_shape($pe_item($pe_in($pe_120, ['discard' => 400]))), ['wan_port_errors', 'warning', 'unknown', 'errors']);
// Coverage: an error day without a reading, or the day of the upgrade.
$pe_gap = $pe_in($pe_120, ['crc' => 30], [], array_merge([$pe_before], [$pe_days[0], $pe_days[1]]));
$pe_upgrade = $pe_in($pe_120, ['crc' => 30], [], $pe_days);
check('příčina: den s chybami bez čtení počítadel nebo den nasazení = neznámá, bez rozpadu',
    [$pe_shape($pe_item($pe_gap)), $pe_param($pe_item($pe_gap), 'crc'), $pe_param($pe_item($pe_upgrade), 'cause')],
    [['wan_port_errors', 'warning', 'unknown', 'errors'], null, 'unknown']);
check('starší agent bez počítadel: neznámá příčina, varování, rozpad null',
    [$pe_shape($pe_item($pe_in($pe_120, null))), $pe_param($pe_item($pe_in($pe_120, null)), 'overrun')],
    [['wan_port_errors', 'warning', 'unknown', 'errors'], null]);

// Hysteresis spans the three keys: a finding that moves from "unknown" to
// a line fault holds at the hold threshold instead of starting over.
check('trvající :line drží 60 chyb ve 2 dnech, neaktivní ne',
    [$pe_item($pe_in([30.0, 30.0], ['crc' => 20]), ['wan_port_errors:line' => ['active' => 1]])['key'] ?? null,
        $pe_item($pe_in([30.0, 30.0], ['crc' => 20]), ['wan_port_errors' => ['active' => 1]])['key'] ?? null,
        $pe_item($pe_in([30.0, 30.0], ['crc' => 20]))],
    ['wan_port_errors:line', 'wan_port_errors:line', null]);
check('nevyhodnocený týden nechá na pokoji všechny tři klíče',
    array_keys(array_filter(bk_rec_rules_wan_week($rw_in($rw_series('cpu', [10.0, 10.0, 10.0])), [])['not_evaluated'],
        fn ($rule) => $rule === 'wan_port_errors')),
    ['wan_port_errors', 'wan_port_errors:line', 'wan_port_errors:mtu']);

// A mute of today's unexplained finding covers its own key only.
$pe_muted = ['wan_port_errors' => ['active' => 1, 'muted_at' => '2026-09-20 10:00:00', 'muted_severity' => 'warning']];
$pe_split_of = fn (?array $i): array => array_map(fn (array $x): string => $x['key'],
    bk_router_rec_split([$i], $pe_muted)['items']);
check('ztlumení neznámé příčiny neschová pozdější závadu linky',
    [$pe_split_of($pe_item($pe_in($pe_120, ['crc' => 30]))), $pe_split_of($pe_item($pe_in($pe_120, null)))],
    [['wan_port_errors:line'], []]);

// The ring branch alone: a share of the week's packets, and only a
// MEASURED overrun may say "could not keep up".
$pe_ring = function (?array $split) use ($pe_in, $pe_days, $pe_step, $rw_in, $pe_win, $pe_before, $pe_split_keys): array {
    $in = $pe_in([1.0], $split, ['rx_packets' => array_fill_keys($pe_days, 1000000.0 / 7.0)]);
    $in['window']['metrics'] += $pe_step('wan_ring_drops', [$pe_days[0] => 700.0, $pe_days[1] => 700.0]);
    return $in;
};
$pe_r_old = $pe_item($pe_ring(null));
$pe_r_ovr = $pe_item($pe_ring(['overrun' => 200, 'discard' => 1200]));
$pe_r_one = $pe_item($pe_ring(['overrun' => 1, 'discard' => 1399]));
check('jen fronta: bez rozpadu neznámá, s přetečením nad prahem zátěž, vždy jen informace',
    [$pe_shape($pe_r_old), $pe_shape($pe_r_ovr), $pe_r_old['params']['days'] ?? null],
    [['wan_port_errors', 'info', 'unknown', 'ring'], ['wan_port_errors', 'info', 'capacity', 'ring'], 2]);
// The ring's floor is max(10, 10 % of the week's ring drops): 140 of 1400.
check('jen fronta: práh přetečení je 10 % zahozených - 139 ne, 140 ano, 1 z 1400 neznámá s příkazem',
    [$pe_item($pe_ring(['overrun' => 139, 'discard' => 1261]))['params']['cause'] ?? null,
        $pe_item($pe_ring(['overrun' => 140, 'discard' => 1260]))['params']['cause'] ?? null,
        $pe_shape($pe_r_one), str_contains($pe_text('en', $pe_r_one, 'action'), 'ethtool -S eth2')],
    ['unknown', 'capacity', ['wan_port_errors', 'info', 'unknown', 'ring'], true]);
check_true('jen fronta ze starých řádků: "zahozeno (filtr adres…)", nikdy "nestíhal"',
    str_contains($pe_text('en', $pe_r_old, 'measured'), 'discarded 1400 received frames')
    && !preg_match('/keep up|could not take frames/', $pe_text('en', $pe_r_old, 'measured'))
    && !str_contains($pe_text('cs', $pe_r_old, 'measured'), 'nestíhal')
    && str_contains($pe_text('en', $pe_r_old, 'action'), 'harmless filtering'));
check_true('jen fronta s rozpadem: zahozené a ztracené rámce zvlášť, nestíhání jen u naměřeného přetečení',
    str_contains($pe_text('en', $pe_r_ovr, 'measured'), 'The port discarded 1200 frames (address filter or lack of room). Frames lost to a full receive FIFO: 200, the router could not keep up')
    && str_contains($pe_text('cs', $pe_r_ovr, 'measured'), 'plné přijímací frontě FIFO: 200, router nestíhal'));
check_true('chyby se starou frontou: zahozené rámce bez tvrzení o přetečení',
    str_contains($pe_text('en', $pe_item($pe_in($pe_120, null, [])), 'measured'), 'logged 120 receive errors on 3 of the last 7 days')
    && !str_contains($pe_text('en', $pe_item($pe_in($pe_120, null)), 'measured'), 'dropped packets'));

// Texts by cause. Fibre is never claimed; copper only on proof.
$pe_phys = $pe_item($pe_in($pe_120, ['crc' => 30, 'overrun' => 4]));
$pe_copper = $pe_item($pe_in($pe_120, ['crc' => 30], ['details' => ['wan_link_dev' => 'eth2',
    'wan_path' => ['sfp_phy_hwmon' => true, 'sfp_temp_mc' => 49000, 'sfp_temp_max_mc' => 70000,
        'sfp_rx_power_uw' => 350, 'sfp_rx_power_min_uw' => 50]]]));
$pe_optic = $pe_item($pe_in($pe_120, ['crc' => 30], ['details' => ['wan_link_dev' => 'eth2',
    'wan_path' => ['sfp_phy_hwmon' => false, 'sfp_rx_power_uw' => 350, 'sfp_rx_power_min_uw' => 50]]]));
check_true('závada linky: rozpad počítadel ve větě, akce jmenuje optiku i metaliku',
    str_contains($pe_text('en', $pe_phys, 'measured'), "The port's own counters: 30 CRC errors, 0 MAC receive errors, 4 receive FIFO overruns")
    && str_contains($pe_text('en', $pe_phys, 'action'), 'fibre or cable'));
check_true('metalický modul: akce bez optiky, s teplotou modulu proti jeho vlastní mezi, bez dBm',
    !preg_match('/fibre|optick/i', $pe_text('en', $pe_copper, 'action') . $pe_text('cs', $pe_copper, 'action'))
    && str_contains($pe_text('en', $pe_copper, 'action'), 'copper (RJ45)')
    // The port sees its link to the module, so the module comes first.
    && str_contains($pe_text('en', $pe_copper, 'action'), 'reseat the module and watch its temperature first, then replace the patch cable')
    && str_contains($pe_text('cs', $pe_copper, 'action'), 'nejdřív znovu zasuňte modul')
    && str_contains($pe_text('en', $pe_copper, 'measured'), 'The SFP module reads 49 °C, its own warning limit is 70 °C.')
    && !str_contains($pe_text('en', $pe_copper, 'measured'), 'dBm'));
check('modul bez PHY: výkon v dBm proti vlastní spodní mezi, optika se netvrdí',
    [$pe_optic['params']['module'], $pe_optic['params']['sfp_rx_dbm'], $pe_optic['params']['sfp_rx_min_dbm'],
        str_contains($pe_text('en', $pe_optic, 'measured'), 'The module receives -4.6 dBm, its own low warning is -13.0 dBm.')],
    [null, -4.6, -13.0, true]);
check_true('nesoulad MTU a zátěž: vlastní akce, žádná výměna hardwaru',
    str_contains($pe_text('en', $pe_item($pe_in($pe_120, ['oversize' => 30])), 'action'), 'MTU')
    && str_contains($pe_text('en', $pe_item($pe_in($pe_120, ['overrun' => 30])), 'action'), 'Nothing needs replacing'));
$pe_unknown = $pe_item($pe_in($pe_120, null));
check('neznámá příčina: příkaz v akci i v bloku stránky, známá příčina příkaz nemá',
    [bk_rec_command($pe_unknown), str_contains($pe_text('en', $pe_unknown, 'action'), (string)bk_rec_command($pe_unknown)),
        bk_rec_command($pe_phys)],
    ["ethtool -S eth2 | grep -E 'bad_crc_event|mac_receive_error|oversize_received|rx_overrun|rx_discard|refill_errors'", true, null]);

// Speed-test minutes: the scan's own numbers; NULL flags are "not recorded".
$pe_st = fn (?array $minutes): string => $pe_text('en', $pe_item($pe_in($pe_120, null, ['wan_error_minutes' => $minutes])), 'measured');
check('test rychlosti: věty z vlastních čísel minutového průchodu',
    [str_contains($pe_st(['errors' => 130, 'during' => 90, 'unknown' => 10]), 'Of the 130 errors counted minute by minute, 90 fell in minutes with a speed test running or just finished. For 10 of them it is not recorded'),
        str_contains($pe_st(['errors' => 120, 'during' => 0, 'unknown' => 120]), 'For the 120 errors counted minute by minute it is not recorded whether a speed test was running.'),
        str_contains($pe_st(['errors' => 120, 'during' => 0, 'unknown' => 120]), 'Of the'),
        str_contains($pe_st(null), 'speed test')],
    [true, true, false, false]);

// Speed tests are advised against only where the minute scan put errors
// in them; the ring text shows no scan numbers and never advises it.
$pe_cap = fn (?array $minutes): ?array => $pe_item($pe_in($pe_120, ['overrun' => 30], ['wan_error_minutes' => $minutes]));
$pe_cap_st = $pe_cap(['errors' => 120, 'during' => 90, 'unknown' => 0]);
$pe_cap_none = $pe_cap(['errors' => 120, 'during' => 0, 'unknown' => 0]);
check('zátěž: rada o testech rychlosti jen s chybami v minutách testu, jinak a u fronty bez ní',
    [str_contains($pe_text('en', $pe_cap_st, 'action'), 'Fewer or shorter speed tests lower the part counted in speed-test minutes'),
        str_contains($pe_text('cs', $pe_cap_st, 'action'), 'Méně časté nebo kratší testy'),
        (bool)preg_match('/speed.test/i', $pe_text('en', $pe_cap_none, 'action')), str_contains($pe_text('cs', $pe_cap_none, 'action'), 'test'),
        (bool)preg_match('/speed.test/i', $pe_text('en', $pe_cap(null), 'action')),
        (bool)preg_match('/speed.test/i', $pe_text('en', $pe_r_ovr, 'action')), str_contains($pe_text('cs', $pe_r_ovr, 'action'), 'test'),
        str_contains($pe_text('en', $pe_cap_none, 'action'), 'Nothing needs replacing.')],
    [true, true, false, false, false, false, false, true]);

// What a mute of an unexplained finding does: with the counters a later
// line fault gets its own key once they cover the week; without them it
// stays under the muted key, and the text must not promise otherwise.
$pe_unknown_split = $pe_item($pe_in($pe_120, ['discard' => 400]));
$pe_no_flag = fn (string $lang): string => (string)bk_with_email_lang($lang, fn (): array => bk_rec_wan_port_texts(
    ['name' => 'eth2', 'branch' => 'errors', 'cause' => 'unknown', 'errors' => 120.0, 'days' => 3], 'eth2'))[1];
check('neznámá příčina: slib o ztlumení jen s počítadly, bez nich varování, bez příznaku nic',
    [$pe_unknown_split['params']['line_counters'] ?? null, $pe_unknown['params']['line_counters'] ?? null,
        str_contains($pe_text('en', $pe_unknown_split, 'action'), "Once the port's counters cover the whole week, a line fault they show clearly is reported as its own item even if you mute this one. A weaker one stays under this item."),
        str_contains($pe_text('en', $pe_unknown_split, 'action'), 'has not sent'),
        str_contains($pe_text('en', $pe_unknown, 'action'), 'has not sent the counters that tell a line fault apart'),
        str_contains($pe_text('en', $pe_unknown, 'action'), 'its own item'),
        str_contains($pe_text('cs', $pe_unknown, 'action'), 'by schovalo i pozdější závadu linky'),
        (bool)preg_match('/its own item|has not sent/', $pe_no_flag('en')), (bool)preg_match('/samostatná|neposlal/', $pe_no_flag('cs'))],
    [true, false, true, false, true, false, true, false, false]);

// Every variant in both languages: no placeholder left, no double space,
// and the two languages differ.
$pe_variants = ['physical' => $pe_phys, 'copper' => $pe_copper, 'optic' => $pe_optic, 'unknown' => $pe_unknown,
    'unknown_split' => $pe_unknown_split,
    'config' => $pe_item($pe_in($pe_120, ['oversize' => 30])), 'capacity' => $pe_item($pe_in($pe_120, ['overrun' => 30])),
    'capacity_st' => $pe_cap_st, 'capacity_none' => $pe_cap_none,
    'ring_old' => $pe_r_old, 'ring_overrun' => $pe_r_ovr, 'ring_one' => $pe_r_one,
    'speedtest' => $pe_item($pe_in($pe_120, null, ['wan_error_minutes' => ['errors' => 130, 'during' => 90, 'unknown' => 10]])),
    'no_dev' => $pe_item($pe_in($pe_120, null, ['details' => []]))];
$pe_bad = [];
foreach ($pe_variants as $pe_name => $pe_v) {
    foreach (['measured', 'action'] as $pe_part) {
        foreach (['cs', 'en'] as $pe_lang) {
            $pe_t = $pe_text($pe_lang, $pe_v, $pe_part);
            if ($pe_t === '' || preg_match('/%\d*\$?[sd]/', $pe_t) || str_contains($pe_t, '  ') || str_starts_with($pe_t, 'rr_')) {
                $pe_bad[] = "{$pe_lang}:{$pe_name}:{$pe_part}";
            }
        }
        if ($pe_text('cs', $pe_v, $pe_part) === $pe_text('en', $pe_v, $pe_part)) {
            $pe_bad[] = "same:{$pe_name}:{$pe_part}";
        }
    }
}
check('každá varianta nálezu na portu WAN je v obou jazycích celá', $pe_bad, []);

// --- The WAN port finding gives errors per million packets of the port ---------
// Evidence only: the rate never decides whether the finding fires. It counts
// only the days whose errors were measured (a day without an errors row is
// unknown, not zero), and each of them needs the WAN port's own packet count.
if (isset($pe_in, $pe_item, $pe_text)) {
    $pm_rx = fn (array $days): array => ['rx_packets_iface' => ['eth2' => array_fill_keys($days, 20000000.0),
        'br-lan' => array_fill_keys($pe_days, 90000000.0)]];
    // Errors measured on 3 days, the port's packets on all 7: 120 / 60 M.
    $pm_full = $pe_item($pe_in($pe_120, null, $pm_rx($pe_days)));
    $pm_gap = $pe_item($pe_in($pe_120, null, $pm_rx(array_slice($pe_days, 1))));
    $pm_quiet_gap = $pe_item($pe_in($pe_120, null, $pm_rx(array_diff($pe_days, [$pe_days[6]]))));
    // Four more days MEASURED at zero errors do enter it: 120 / 140 M; one of
    // them without the port's packets leaves no rate at all.
    $pm_zeros = [40.0, 40.0, 40.0, 0.0, 0.0, 0.0, 0.0];
    $pm_zero = $pe_item($pe_in($pm_zeros, null, $pm_rx($pe_days)));
    $pm_zero_gap = $pe_item($pe_in($pm_zeros, null, $pm_rx(array_diff($pe_days, [$pe_days[6]]))));
    check('chyby na milion paketů portu: jen dny se změřenými chybami, jen pakety portu WAN',
        [round((float)($pm_full['params']['per_million'] ?? 0.0), 4), $pe_param($pm_gap, 'per_million'),
            round((float)($pm_quiet_gap['params']['per_million'] ?? 0.0), 4),
            round((float)($pm_zero['params']['per_million'] ?? 0.0), 4), $pe_param($pm_zero_gap, 'per_million')],
        [2.0, null, 2.0, round(120 / 140, 4), null]);
    check_true('chyby na milion paketů: věta v obou jazycích, bez věty, když den s chybami chybí',
        str_contains($pe_text('en', $pm_full, 'measured'), 'That is 2.0 errors per million packets the port received.')
        && str_contains($pe_text('cs', $pm_full, 'measured'), 'Chyby na milion paketů, které port přijal: 2,0.')
        && str_contains($pe_text('en', $pm_zero, 'measured'), 'That is 0.86 errors per million packets the port received.')
        && !str_contains($pe_text('en', $pm_gap, 'measured'), 'per million'));
    check('chyby na milion paketů: počet řádů podle velikosti, nikdy 0,00',
        [bk_with_email_lang('en', fn () => bk_rec_wan_port_texts(['name' => 'eth2', 'errors' => 60.0, 'days' => 2, 'per_million' => 0.004], 'eth2')[0]),
            bk_with_email_lang('en', fn () => bk_rec_wan_port_texts(['name' => 'eth2', 'errors' => 60.0, 'days' => 2, 'per_million' => 12.34], 'eth2')[0])],
        ['The WAN port (eth2) logged 60 receive errors on 2 of the last 7 days. That is 0.004 errors per million packets the port received.',
            'The WAN port (eth2) logged 60 receive errors on 2 of the last 7 days. That is 12 errors per million packets the port received.']);
}


// A router with a full week of data and three agreeing probes below the
// plan, outside both goodput plateaus, from two proven servers.
$rt_row = function (int $id, int $days_ago, float $dl, string $server, array $phase = [], array $diag = []): array {
    return ['id' => $id, 'measured_at' => date('Y-m-d H:i:s', time() - $days_ago * 86400),
        'download_mbps' => $dl, 'upload_mbps' => null, 'link_mbit' => 2500, 'source' => 'agent',
        'server_name' => $server, 'diagnostics' => json_encode($diag + [
            'cpu_measured' => true, 'path_verified' => true,
            'background_dl_mbps' => 0.0, 'background_ul_mbps' => 0.0,
            'dl' => $phase + ['secs' => 15.0, 'wan_mbps' => 0.0, 'core' => 0, 'core_busy_pct' => 20.0,
                'core_user_pct' => 5.0, 'core_system_pct' => 5.0, 'core_irq_softirq_pct' => 10.0,
                'hot_share' => 0.1, 'all_cores_avg_pct' => 12.0, 'softnet_time_squeeze' => 0.0,
                'softnet_dropped' => 0.0, 'rx_packets' => 1000000.0, 'retrans_pct' => 0.1],
            'ul' => null, 'run' => ['wan_rx_ring_drops' => 0]])];
};
$rt_in = fn (array $over = []): array => $over + [
    'window' => ['days' => $rw_days, 'metrics' => $rw_base, 'prev_days' => [], 'days30' => []],
    'details' => ['wan_link_dev' => 'eth2', 'wan_link_mbit' => 2500, 'wan_path' => []],
    'monitor' => ['wan_plan_down_mbit' => 2000, 'wan_plan_up_mbit' => 1000],
    'speedtests' => [], 'server_max' => ['Praha A' => ['dl' => 1900.0, 'ul' => null],
        'Praha B' => ['dl' => 1900.0, 'ul' => null]],
    'rx_packets' => [], 'events' => [], 'forwarding_minutes' => null, 'conntrack_days' => null,
    'now' => time(),
];
$rt_ids = fn (array $res): array => array_map(fn (array $i): string => (string)$i['id'], $res['items']);
$rt_three = [$rt_row(1, 1, 700.0, 'Praha A'), $rt_row(2, 3, 710.0, 'Praha B'), $rt_row(3, 5, 705.0, 'Praha A')];

check_true('shoda tří sond pod tarifem = doporučení o pomalé lince',
    in_array('wan_line_below_plan', $rt_ids(bk_rec_rules_wan_tests($rt_in(['speedtests' => $rt_three]), [])), true));
check_true('jediná sonda na doporučení o lince nestačí',
    !in_array('wan_line_below_plan', $rt_ids(bk_rec_rules_wan_tests($rt_in(['speedtests' => [$rt_three[0]]]), [])), true));
check_true('dva servery na 940 při tarifu 2000 linku neobviní',
    !in_array('wan_line_below_plan', $rt_ids(bk_rec_rules_wan_tests($rt_in([
        'speedtests' => [$rt_row(1, 1, 905.0, 'Praha A'), $rt_row(2, 3, 910.0, 'Praha B'),
            $rt_row(3, 5, 900.0, 'Praha A')]]), [])), true));

// R-W3: the port ceiling, and the negative CORE 7 asks for.
// The port ceiling can only be the answer where the plan is HIGHER than it:
// with a 2000 Mbit plan on a 2500 Mbit port, 2200 Mbit/s is the plan being
// delivered, and rule 1 has to win.
check_true('rychlost u stropu portu = doporučení o portu, ne o lince',
    in_array('wan_port_limited', $rt_ids(bk_rec_rules_wan_tests($rt_in([
        'monitor' => ['wan_plan_down_mbit' => 5000, 'wan_plan_up_mbit' => 1000],
        'speedtests' => [$rt_row(1, 1, 2200.0, 'Praha A'), $rt_row(2, 3, 2210.0, 'Praha B'),
            $rt_row(3, 5, 2205.0, 'Praha A')]]), [])), true));
check_true('port 2500 a tarif 2000: port není limit',
    $rt_ids(bk_rec_rules_wan_tests($rt_in(['speedtests' => $rt_three]), [])) === ['wan_line_below_plan']);

// R-W4: only a shaper set WELL below the plan is worth a sentence.
$rt_sqm = fn (int $kbps): array => $rt_in([
    'details' => ['wan_link_dev' => 'eth2', 'wan_link_mbit' => 2500,
        'wan_path' => ['sqm' => [['iface' => 'eth2', 'download_kbps' => $kbps, 'upload_kbps' => $kbps]]]],
    'speedtests' => [$rt_row(1, 1, 85.0, 'Praha A', [], ['path' => ['sqm_dl_kbps' => $kbps]]),
        $rt_row(2, 3, 84.0, 'Praha B', [], ['path' => ['sqm_dl_kbps' => $kbps]]),
        $rt_row(3, 5, 85.5, 'Praha A', [], ['path' => ['sqm_dl_kbps' => $kbps]])]]);
check_true('zapnuté SQM na 85 Mbit při tarifu 2000 se doporučí',
    in_array('wan_sqm_limited', $rt_ids(bk_rec_rules_wan_tests($rt_sqm(85000), [])), true));
check_true('Omnia: vypnuté SQM nic nedoporučí; zapnuté 85 Mbit při tarifu 2000 ano',
    !in_array('wan_sqm_limited', $rt_ids(bk_rec_rules_wan_tests($rt_in([
        'speedtests' => [$rt_row(1, 1, 85.0, 'Praha A'), $rt_row(2, 3, 84.0, 'Praha B'),
            $rt_row(3, 5, 85.5, 'Praha A')]]), [])), true)
    && in_array('wan_sqm_limited', $rt_ids(bk_rec_rules_wan_tests($rt_sqm(85000), [])), true));

// R-W7 and the X12 flag it controls.
$rt_fwd = fn (int $minutes, array $over = []): array =>
    $rt_in($over + ['forwarding_minutes' => $minutes]);
check_true('10 minut vytíženého jádra = doporučení, 9 ne',
    in_array('wan_forwarding_core_saturated', $rt_ids(bk_rec_rules_wan_tests($rt_fwd(10), [])), true)
    && !in_array('wan_forwarding_core_saturated', $rt_ids(bk_rec_rules_wan_tests($rt_fwd(9), [])), true));
check_true('5 minut drží jen aktivní doporučení',
    in_array('wan_forwarding_core_saturated', $rt_ids(bk_rec_rules_wan_tests($rt_fwd(5),
        ['wan_forwarding_core_saturated' => ['active' => 1]])), true)
    && !in_array('wan_forwarding_core_saturated', $rt_ids(bk_rec_rules_wan_tests($rt_fwd(5), [])), true));

// R-W11: only drops from a table that was really full.
$rt_ct = fn (array $days): array => $rt_in(['conntrack_days' => $days]);
check_true('odmítnutá spojení ve 2 dnech = doporučení, v 1 dni ne',
    in_array('conntrack_drops', $rt_ids(bk_rec_rules_wan_tests($rt_ct(
        ['2026-09-14' => ['drops' => 5.0, 'pct' => 99.0], '2026-09-15' => ['drops' => 3.0, 'pct' => 97.0]]), [])), true)
    && !in_array('conntrack_drops', $rt_ids(bk_rec_rules_wan_tests($rt_ct(
        ['2026-09-14' => ['drops' => 50.0, 'pct' => 99.0]]), [])), true));
check_true('1 den drží jen aktivní doporučení',
    in_array('conntrack_drops', $rt_ids(bk_rec_rules_wan_tests($rt_ct(
        ['2026-09-14' => ['drops' => 5.0, 'pct' => 99.0]]), ['conntrack_drops' => ['active' => 1]])), true));
check_true('kolize při poloprázdné tabulce nejsou odmítnutá spojení',
    !in_array('conntrack_drops', $rt_ids(bk_rec_rules_wan_tests($rt_ct([]), [])), true));

// WAN 3.4: the evidence row. `early_drop` reaches the SENTENCE, never the
// count - an evicted connection was not refused. It arrives in details as
// a counter since boot (the ingest types it), and stays out of the text
// when the router did not report it.
$rt_ct_days = ['2026-09-14' => ['drops' => 5.0, 'pct' => 99.0], '2026-09-15' => ['drops' => 3.0, 'pct' => 97.0]];
$rt_ct_item = function (array $details) use ($rt_in, $rt_ct_days): array {
    foreach (bk_rec_rules_wan_tests($rt_in(['conntrack_days' => $rt_ct_days, 'details' => $details]), [])['items'] as $i) {
        if ((string)$i['id'] === 'conntrack_drops') {
            return $i;
        }
    }
    return [];
};
$rt_ct_det = ['wan_link_dev' => 'eth2', 'wan_link_mbit' => 2500, 'wan_path' => []];
check('vytlačená spojení se berou z hlášení routeru',
    $rt_ct_item($rt_ct_det + ['conntrack_early_drop' => 18])['params']['evicted'] ?? 'chybí', 18.0);
check('a nepřičítají se k odmítnutým',
    $rt_ct_item($rt_ct_det + ['conntrack_early_drop' => 18])['params']['drops'] ?? null, 8.0);
$rt_ct_none = $rt_ct_item($rt_ct_det)['params'] ?? [];
check('nezměřený čítač zůstane null, ne nula',
    [array_key_exists('evicted', $rt_ct_none), $rt_ct_none['evicted']], [true, null]);
$rt_ct_text = fn (string $lang, array $details): string => bk_with_email_lang($lang, fn (): string =>
    (string)bk_router_rec_render($rt_ct_item($details))['measured']);
check_true('věta o vytlačených spojeních je v obou jazycích a říká od kdy',
    str_contains($rt_ct_text('cs', $rt_ct_det + ['conntrack_early_drop' => 18]), 'Vytlačeno kvůli místu: 18 spojení od startu routeru.')
    && str_contains($rt_ct_text('en', $rt_ct_det + ['conntrack_early_drop' => 18]), 'Evicted to make room: 18 connections since boot.'));
check_true('bez změřeného čítače se věta nevykreslí (ani s nulou v textu)',
    !str_contains($rt_ct_text('cs', $rt_ct_det), 'Vytlačeno')
    && !str_contains($rt_ct_text('en', $rt_ct_det), 'Evicted'));
// A measured zero is a measurement, not a missing value - it stays visible.
check_true('změřená nula je výsledek, ne prázdno',
    str_contains($rt_ct_text('cs', $rt_ct_det + ['conntrack_early_drop' => 0]), 'Vytlačeno kvůli místu: 0 spojení'));

// R-W8: the capability, never the rate the ports happen to link at.
$rt_lan = fn (?int $cap, ?int $max): array => $rt_in([
    'details' => ['wan_link_dev' => 'eth2', 'wan_link_mbit' => 2500,
        'wan_path' => ['lan_port_cap_mbit' => $cap, 'lan_port_max_mbit' => $max]]]);
check_true('gigabitové porty LAN při tarifu 2000 = informace',
    in_array('lan_wired_ceiling', $rt_ids(bk_rec_rules_wan_tests($rt_lan(1000, 1000), [])), true));
check_true('neznámá schopnost portů LAN mlčí, i když jsou spojené na gigabitu',
    !in_array('lan_wired_ceiling', $rt_ids(bk_rec_rules_wan_tests($rt_lan(null, 1000), [])), true));

// The evidence the switch adds (0.1.8): the conduit that is really shared
// and how many devices share it. It is evidence, never a second rule.
$rt_lanp = function (?array $lan) use ($rt_in): array {
    $in = $rt_in([]);
    $in['details'] = ['wan_link_dev' => 'eth2', 'wan_link_mbit' => 2500,
        'wan_path' => ['lan_port_cap_mbit' => 1000, 'lan_port_max_mbit' => 1000]];
    if ($lan !== null) {
        $in['details']['lan_ports'] = $lan;
    }
    return $in;
};
$rt_lan_item = function (?array $lan) use ($rt_lanp): array {
    foreach (bk_rec_rules_wan_tests($rt_lanp($lan), [])['items'] as $it) {
        if (($it['id'] ?? '') === 'lan_wired_ceiling') {
            return $it;
        }
    }
    return [];
};
// Two linked conduits: the SLOWER one is what every wired client shares.
$rt_lan_two = ['clients_total' => 6, 'ports' => [['name' => 'lan0']], 'conduits' => [
    ['dev' => 'eth1', 'link' => true, 'speed_mbit' => 1000],
    ['dev' => 'eth0', 'link' => true, 'speed_mbit' => 2500],
    ['dev' => 'eth5', 'link' => false, 'speed_mbit' => 100]]];
check('sdílené vedení je to nejpomalejší spojené, nespojené se nepočítá',
    [$rt_lan_item($rt_lan_two)['params']['conduit'], $rt_lan_item($rt_lan_two)['params']['clients']], [1000.0, 6]);
check('bez údajů z přepínače zůstanou čísla domácnosti neznámá',
    [$rt_lan_item(null)['params']['conduit'], $rt_lan_item(null)['params']['clients']], [null, null]);
check('jedno zařízení nic nesdílí, proto se nepočítá',
    $rt_lan_item(['clients_total' => 1, 'conduits' => [['dev' => 'eth1', 'link' => true, 'speed_mbit' => 1000]]])['params']['clients'], null);
$rt_lan_text = fn (string $lang, ?array $lan): string => bk_with_email_lang($lang, fn (): string =>
    (string)bk_router_rec_render($rt_lan_item($lan))['measured']);
check_true('věta o sdíleném vedení je v obou jazycích a nese obě čísla',
    str_contains($rt_lan_text('cs', $rt_lan_two), 'Kabelem je připojeno 6 zařízení a všechna sdílejí jedno vedení do routeru o rychlosti 1000 Mbit/s.')
    && str_contains($rt_lan_text('en', $rt_lan_two), '6 wired devices are connected and all of them share one 1000 Mbit/s line to the router.'));
check_true('chybí-li jedno z čísel, věta se nevykreslí vůbec',
    !str_contains($rt_lan_text('cs', null), 'sdílejí')
    && !str_contains($rt_lan_text('en', ['clients_total' => 6, 'conduits' => []]), 'share one'));


$rg_in = fn (array $over = []): array => $over + [
    'window' => ['days' => $rw_days, 'metrics' => $rw_base, 'prev_days' => [], 'days30' => []],
    'details' => ['wan_up' => true], 'monitor' => [], 'events' => [], 'now' => time(),
];
$rg_ids = fn (array $res): array => array_map(fn (array $i): string => (string)$i['id'], $res['items']);
$rg_days = fn (int $n, int $per_day): array => array_slice(array_combine($rw_days,
    array_map(fn (string $d): array => ['n' => $per_day, 'last_at' => $d . ' 03:00:00'], $rw_days)), 0, $n);

// R-F1. Never for a device without a WAN role: a dumb AP has no firewall.
check_true('nenačtená pravidla firewallu jsou kritické doporučení',
    in_array('firewall_off', $rg_ids(bk_rec_rules_gap($rg_in([
        'details' => ['wan_up' => true, 'firewall_off_since' => time() - 3600]]), [])), true));
check_true('AP bez role WAN doporučení o firewallu nedostane',
    !in_array('firewall_off', $rg_ids(bk_rec_rules_gap($rg_in([
        'details' => ['firewall_off_since' => time() - 3600]]), [])), true));

// R-S1 / R-D1: events, counted per day.
check_true('3 restarty za týden = doporučení, 2 ne',
    in_array('router_restarts', $rg_ids(bk_rec_rules_gap($rg_in(['events' => ['router_rebooted' => $rg_days(3, 1)]]), [])), true)
    && !in_array('router_restarts', $rg_ids(bk_rec_rules_gap($rg_in(['events' => ['router_rebooted' => $rg_days(2, 1)]]), [])), true));
check_true('2 restarty drží jen aktivní doporučení',
    in_array('router_restarts', $rg_ids(bk_rec_rules_gap($rg_in(['events' => ['router_rebooted' => $rg_days(2, 1)]]),
        ['router_restarts' => ['active' => 1]])), true));
check_true('věta o nečistých vypnutích jen tam, kde to doporučení opravdu stojí',
    !empty(bk_rec_rules_gap($rg_in(['events' => ['router_rebooted' => $rg_days(3, 1)]]),
        ['disk_unclean_shutdowns:d:a' => ['active' => 1]])['items'][0]['params']['unclean'])
    && empty(bk_rec_rules_gap($rg_in(['events' => ['router_rebooted' => $rg_days(3, 1)]]),
        ['disk_unclean_shutdowns:d:a' => ['active' => 1, 'muted_at' => '2026-01-01']])['items'][0]['params']['unclean']));
check_true('resolver selhal ve 3 dnech = doporučení, ve 2 ne',
    in_array('dns_resolver_failing', $rg_ids(bk_rec_rules_gap($rg_in(['events' => ['dns_resolver_failed' => $rg_days(3, 2)]]), [])), true)
    && !in_array('dns_resolver_failing', $rg_ids(bk_rec_rules_gap($rg_in(['events' => ['dns_resolver_failed' => $rg_days(2, 9)]]), [])), true));
check('počet výpadků v textu je počet událostí, ne minuty',
    bk_rec_rules_gap($rg_in(['events' => ['dns_resolver_failed' => $rg_days(3, 2)]]), [])['items'][0]['params']['count'], 6);
check_true('2 dny drží jen aktivní doporučení',
    in_array('dns_resolver_failing', $rg_ids(bk_rec_rules_gap($rg_in(['events' => ['dns_resolver_failed' => $rg_days(2, 1)]]),
        ['dns_resolver_failing' => ['active' => 1]])), true));

// R-S2: the column stores the ABSOLUTE skew, so the weekly mean is a real
// distance and a week of +21 s and -21 s does not cancel itself out.
$rg_skew = function (float $secs) use ($rw_days, $rw_base): array {
    $days = [];
    foreach ($rw_days as $day) {
        $days[$day] = ['min' => $secs, 'avg' => $secs, 'max' => $secs, 'samples' => 1440];
    }
    return ['clock_skew_s' => $days] + $rw_base;
};
$rg_skew_in = fn (float $secs): array => $rg_in([
    'window' => ['days' => $rw_days, 'metrics' => $rg_skew($secs), 'prev_days' => [], 'days30' => []]]);
check_true('průměrný rozdíl hodin 21 s = doporučení, 20 s ne',
    in_array('clock_skew', $rg_ids(bk_rec_rules_gap($rg_skew_in(21.0), [])), true)
    && !in_array('clock_skew', $rg_ids(bk_rec_rules_gap($rg_skew_in(20.0), [])), true));
check_true('16 s drží jen aktivní doporučení, 15 s ho ukončí',
    in_array('clock_skew', $rg_ids(bk_rec_rules_gap($rg_skew_in(16.0), ['clock_skew' => ['active' => 1]])), true)
    && !in_array('clock_skew', $rg_ids(bk_rec_rules_gap($rg_skew_in(15.0), ['clock_skew' => ['active' => 1]])), true));

// Packages: a strict false only, never a missing key.
check_true('chybějící balíček se doporučí, netestovaný ne',
    $rg_ids(bk_rec_rules_gap($rg_in(['details' => ['wan_up' => true, 'agent_tools' => ['iw' => false]]]), [])) === ['pkg_iw']
    && $rg_ids(bk_rec_rules_gap($rg_in(['details' => ['wan_up' => true, 'agent_tools' => ['smartctl' => true]]]), [])) === []);
// R103: the install hint reads the package manager where the agent sends it.
$rg_pkg = bk_rec_rules_gap($rg_in(['details' => ['wan_up' => true, 'agent_tools' => ['iw' => false, 'pkg_manager' => 'apk']]]), []);
check('rada k instalaci zná správce balíčků z agent_tools', $rg_pkg['items'][0]['params']['pkg_manager'] ?? 'chybí', 'apk');
check_true('pkg_librespeed_cli: jen se zapnutým měřením a chybějícím programem',
    in_array('pkg_librespeed_cli', $rg_ids(bk_rec_rules_gap($rg_in([
        'details' => ['wan_up' => true, 'agent_tools' => ['librespeed_cli' => false]],
        'monitor' => ['wan_probe_enabled' => 1]]), [])), true)
    && !in_array('pkg_librespeed_cli', $rg_ids(bk_rec_rules_gap($rg_in([
        'details' => ['wan_up' => true, 'agent_tools' => ['librespeed_cli' => false]],
        'monitor' => ['wan_probe_enabled' => 0]]), [])), true));

// --- Texty 15 nových pravidel v obou jazycích (CORE 6.2 / WAN 3.7) ----------
// Pravidlo bez textu vykreslí své id; tenhle blok je to jediné, co takovou
// chybu najde dřív než čtenář pondělního e-mailu.
$rr_params = [
    // The twelve Wi-Fi ids of CORE 3.7. Each one is rendered in both
    // languages below, so a missing text or an unreplaced placeholder is
    // a failure here and not a blank line in the Monday e-mail.
    'wifi_6ghz_unserved' => ['hw' => 'none', 'capable' => 2, 'known' => 4, 'share' => 90.0,
        'band_id' => '5GHz', 'rate' => 736.8, 'busy' => 3.5, 'wan_variant' => 'fast', 'wan_mbit' => 2500.0],
    'wifi_channel_busy' => ['band_id' => '2.4GHz', 'ch' => 5, 'variant' => 'other',
        'other' => 41.0, 'busy' => 62.0],
    'wifi_noise_high' => ['band_id' => '5GHz', 'noise' => -79.0],
    'wifi_week_degraded' => ['band_id' => '5GHz', 'changes' => [
        ['what' => 'noise', 'from' => -95.0, 'to' => -87.0],
        ['what' => 'busy_other', 'from' => 10.0, 'to' => 31.0]]],
    'wifi_weak_encryption' => ['band_id' => '2.4GHz', 'ch' => 5, 'what' => 'legacy', 'enc' => 'WEP'],
    'wifi_wpa2_only' => ['band_id' => '5GHz', 'ch' => 36],
    'wifi_wpa3_ready' => ['radios' => [['band' => '5GHz', 'ch' => 36]],
        'from' => '2026-09-14', 'to' => '2026-09-20'],
    'wifi_mode_below_card' => ['band_id' => '5GHz', 'ch' => 36, 'cur' => 4, 'best' => 6,
        'htmode' => 'HT80', 'suggested' => 'HE80'],
    'wifi_channel_narrow' => ['band_id' => '5GHz', 'ch' => 36, 'w' => 40, 'suggested' => 'HE80'],
    'wifi_24_wide_channel' => ['band_id' => '2.4GHz', 'ch' => 5, 'w' => 40, 'suggested' => 'HT20'],
    'wifi_weak_client' => ['band_id' => '5GHz', 'ch' => 36, 'signal' => -75.0, 'snr' => 17,
        'gen' => 4, 'noise' => -92.0],
    'wifi_5ghz_clients_on_24' => ['n' => 1.4],
    'wan_link_below_plan' => ['name' => 'eth2', 'mbit' => 1000.0, 'plan' => 2000.0, 'days' => 6],
    'wan_port_errors' => ['name' => 'eth2', 'errors' => 120.0, 'drops' => 5.0, 'days' => 3, 'ring' => 7.0],
    'wan_link_flaps' => ['name' => 'eth2', 'flaps' => 3.0],
    'wan_line_below_plan' => ['dir' => 'dl', 'mbps' => 700.0, 'plan' => 2000.0, 'core' => 20.0,
        'link' => 2500.0, 'agree' => 3, 'span_days' => 3, 'servers' => 2, 'ok_pct' => 85],
    'wan_port_limited' => ['dir' => 'ul', 'mbps' => 2200.0, 'name' => 'eth2', 'link' => 2500.0],
    'wan_sqm_limited' => ['dir' => 'dl', 'mbps' => 85.0, 'sqm' => 85.0, 'plan' => 2000.0],
    'wan_cpu_packet_path' => ['dir' => 'dl', 'mbps' => 900.0, 'core_busy' => 98.0, 'net_share' => 95.0,
        'all_cores' => 52.0, 'agree' => 3, 'tests' => 3, 'link' => 2500.0, 'with_forwarding' => true,
        'steering_off' => true],
    'wan_forwarding_core_saturated' => ['minutes' => 12, 'softirq' => 85.0, 'mbps' => 300.0,
        'steering_off' => true, 'offloading_off' => true],
    'conntrack_drops' => ['drops' => 40.0, 'pct' => 99.0, 'days' => 2, 'evicted' => 18.0],
    'lan_wired_ceiling' => ['plan' => 2000.0, 'cap' => 1000.0],
    'firewall_off' => ['since' => 1758000000],
    'router_restarts' => ['count' => 3, 'last_at' => '2026-09-20 03:00:00', 'unclean' => true],
    'dns_resolver_failing' => ['days' => 3, 'count' => 6],
    'clock_skew' => ['secs' => 21.4],
    'pkg_smartmontools' => ['pkg' => 'smartmontools', 'pkg_manager' => 'opkg'],
    'pkg_smart_drivedb' => ['pkg' => 'smartmontools-drivedb', 'pkg_manager' => 'opkg'],
    'pkg_hostapd_utils' => ['pkg' => 'hostapd-utils', 'pkg_manager' => 'apk'],
    'pkg_iw' => ['pkg' => 'iw', 'pkg_manager' => null],
    'pkg_librespeed_cli' => ['pkg' => 'librespeed-cli', 'pkg_manager' => 'opkg'],
];
$rr_bad = [];
$rr_same = [];
foreach ($rr_params as $rr_id => $rr_p) {
    $rr_out = [];
    foreach (['cs', 'en'] as $rr_lang) {
        $rr_out[$rr_lang] = bk_with_email_lang($rr_lang, fn (): array =>
            bk_router_rec_render(bk_rec_item($rr_id, $rr_id, bk_rec_area_of($rr_id), 'info', [], $rr_p)));
        foreach (['title', 'measured', 'action'] as $rr_part) {
            $rr_text = (string)$rr_out[$rr_lang][$rr_part];
            // A literal per-cent sign is fine (`%%` in the source); an
            // UNREPLACED placeholder is the bug this looks for.
            if ($rr_text === '' || $rr_text === $rr_id || preg_match('/%\d*\$?[sd]/', $rr_text)
                || str_starts_with($rr_text, 'rr_') || str_contains($rr_text, '  ')) {
                $rr_bad[] = $rr_lang . ':' . $rr_id . ':' . $rr_part;
            }
        }
    }
    if ($rr_out['cs']['measured'] === $rr_out['en']['measured']) {
        $rr_same[] = $rr_id;
    }
}
check('každé nové pravidlo má v obou jazycích titulek, měření i akci', $rr_bad, []);
check('český a anglický text se liší', $rr_same, []);
// N9 / CORE 7.3: nothing on this card may propose enabling a band the
// MT7915E cannot serve. The regex runs over every rendered action.
$rr_band = [];
foreach ($rr_params as $rr_id => $rr_p) {
    foreach (['cs', 'en'] as $rr_lang) {
        $rr_act = (string)bk_with_email_lang($rr_lang, fn (): array =>
            bk_router_rec_render(bk_rec_item($rr_id, $rr_id, bk_rec_area_of($rr_id), 'info', [], $rr_p)))['action'];
        if (preg_match('/(zapn|enable)[^.]{0,40}(2[,.]4|5) ?GHz/i', $rr_act)) {
            $rr_band[] = $rr_lang . ':' . $rr_id;
        }
    }
}
check('žádný text neobsahuje výzvu zapnout 2,4 GHz / 5 GHz', $rr_band, []);
// CORE 3.7: every rule says WHAT WAS MEASURED, not a bare instruction. A
// text that loses its number reads like a leaflet and cannot be acted on,
// so each Wi-Fi sentence is checked against the value it was given.
$rr_values = [
    'wifi_6ghz_unserved' => ['2 z 4', '90 %'], 'wifi_channel_busy' => ['Kanál 5', '41,0 %', '62,0 %'],
    'wifi_noise_high' => ['-79 dBm'], 'wifi_week_degraded' => ['-95', '-87', '10,0', '31,0'],
    'wifi_weak_encryption' => ['WEP'], 'wifi_wpa2_only' => ['5 GHz, kanál 36'],
    'wifi_wpa3_ready' => ['2026-09-14', '2026-09-20'], 'wifi_mode_below_card' => ['HT80', 'Wi-Fi 4', 'Wi-Fi 6'],
    'wifi_channel_narrow' => ['40 MHz'], 'wifi_24_wide_channel' => ['40 MHz'],
    'wifi_weak_client' => ['-75 dBm', '17 dB', '-92 dBm'], 'wifi_5ghz_clients_on_24' => ['1,4'],
];
$rr_missing = [];
foreach ($rr_values as $rr_id => $rr_needles) {
    $rr_text = bk_with_email_lang('cs', fn (): array =>
        bk_router_rec_render(bk_rec_item($rr_id, $rr_id, 'wifi', 'info', [], $rr_params[$rr_id])))['measured'];
    foreach ($rr_needles as $rr_needle) {
        if (!str_contains($rr_text, $rr_needle)) {
            $rr_missing[] = $rr_id . ': ' . $rr_needle;
        }
    }
}
check('každé pravidlo Wi-Fi říká, co bylo naměřeno', $rr_missing, []);
// One sentence, one minus sign: bk_rec_num() writes an ASCII one, so a
// typographic one in the literal text would sit next to it.
$rr_minus = [];
foreach (array_keys($rr_values) as $rr_id) {
    foreach (['cs', 'en'] as $rr_lang) {
        $rr_one = bk_with_email_lang($rr_lang, fn (): array =>
            bk_router_rec_render(bk_rec_item($rr_id, $rr_id, 'wifi', 'info', [], $rr_params[$rr_id])));
        if (str_contains(implode(' ', $rr_one), "\u{2212}")) {
            $rr_minus[] = $rr_lang . ':' . $rr_id;
        }
    }
}
check('texty píšou mínus stejně jako čísla', $rr_minus, []);
check('Omnia: zapnutý flow offloading větu o offloadingu nepřidá',
    str_contains((string)bk_router_rec_render(bk_rec_item('wan_forwarding_core_saturated',
        'wan_forwarding_core_saturated', 'wan', 'warning', [],
        ['minutes' => 12, 'softirq' => 85.0, 'mbps' => 300.0, 'offloading_off' => false]))['action'],
        'offloading'), false);

// --- bk_wan_test_verdict: jeden test, jeden směr (WAN 3.4) ------------------
// Klasifikátor je jen na serveru: aplikace vykresluje, co dostane. Proto se
// tady zkouší každé pravidlo i každá branka - špatný verdikt by poslal
// majitele reklamovat linku, která je v pořádku.

// Čistá fáze: CPU změřené, cesta ověřená, žádné ztráty ani pozadí.
$wphase = fn (array $over = []): array => $over + [
    'secs' => 15.0, 'wan_mbps' => 0.0, 'core' => 0, 'core_busy_pct' => 20.0,
    'core_user_pct' => 5.0, 'core_system_pct' => 5.0, 'core_irq_softirq_pct' => 10.0,
    'hot_share' => 0.1, 'all_cores_avg_pct' => 12.0, 'softnet_time_squeeze' => 0.0,
    'softnet_dropped' => 0.0, 'rx_packets' => 1000000.0, 'retrans_pct' => 0.1,
];
$wdiag = fn (array $dl = [], array $over = []): array => $over + [
    'cpu_measured' => true, 'path_verified' => true,
    'background_dl_mbps' => 0.0, 'background_ul_mbps' => 0.0,
    'dl' => $dl, 'ul' => null, 'run' => ['wan_rx_ring_drops' => 0],
];
$wtest = fn (?float $dl, array $diag, array $over = []): array => $over + [
    'id' => 1, 'measured_at' => date('Y-m-d H:i:s'), 'download_mbps' => $dl,
    'upload_mbps' => null, 'link_mbit' => 2500, 'source' => 'agent',
    'server_name' => 'Praha A', 'diagnostics' => $diag,
];
$wdl = fn (array $test, array $ctx = []): array => bk_wan_test_verdict($test, $ctx)['dl'];

// S = vyšší z obou měření: nástroj počítá i rozjezd, fáze ne.
$win = bk_wan_dir_inputs($wtest(800.0, $wdiag($wphase(['wan_mbps' => 1000.0]))), $wdiag($wphase(['wan_mbps' => 1000.0])), 'dl', []);
check('S je vyšší z nástroje a 0,95× fázové rychlosti', round($win['s'], 1), 950.0);
check('G je 0,93 × rychlost portu', round($win['g'], 1), 2325.0);
check('bez tarifu není žádný strop', $win['cap'], null);
check('výchozí podíl tarifu je 85 %', $win['k'], 0.85);

$wctx = ['plan_down' => 2000, 'plan_up' => 1000];
$win2 = bk_wan_dir_inputs($wtest(800.0, []), $wdiag($wphase(), ['path' => ['sqm_dl_kbps' => 500000]]), 'dl', $wctx);
check('strop je menší z tarifu a tvarovače', $win2['cap'], 500.0);
check('vlastní podíl tarifu se použije',
    bk_wan_dir_inputs([], [], 'dl', ['plan_ok_pct' => 60])['k'], 0.6);
check('podíl mimo rozsah spadne na 85 %',
    bk_wan_dir_inputs([], [], 'dl', ['plan_ok_pct' => 5])['k'], 0.85);

// Pravidlo 1: tarif dosažen - nic se nehledá dál.
$v = $wdl($wtest(1800.0, $wdiag($wphase())), $wctx);
check('dosažený tarif není úzké hrdlo', [$v['class'], $v['reason']], ['none', 'plan_reached']);
check_true('u dosaženého tarifu se nehlásí nedostatek CPU', !isset($v['numbers']['no_cpu_headroom']));

// Stejný výsledek, ale jádro je vytížené: dnes to stačí, rezerva žádná.
$v = $wdl($wtest(1800.0, $wdiag($wphase(['core_busy_pct' => 96.0, 'core_irq_softirq_pct' => 80.0]))), $wctx);
check('tarif dosažen s vytíženým jádrem hlásí chybějící rezervu',
    [$v['reason'], $v['numbers']['no_cpu_headroom'] ?? null, $v['numbers']['also'][0] ?? null],
    ['plan_reached', true, 'packet_path']);

// Pravidlo 2: tvarovač SQM je záměrný strop.
$v = $wdl($wtest(480.0, $wdiag($wphase(), ['path' => ['sqm_dl_kbps' => 500000]])), $wctx);
check('rychlost na hraně SQM je záměrný strop', [$v['class'], $v['reason']], ['link_limited', 'sqm_shaper']);

// Pravidlo 3: port WAN. 0,90 × G = 2092,5 při lince 2500.
$v = $wdl($wtest(2200.0, $wdiag($wphase())), ['plan_down' => 4000]);
check('rychlost u stropu portu je limit portu', [$v['class'], $v['reason']], ['link_limited', 'wan_port']);

// Pravidlo 4: zahlcená síťová cesta v jádře.
$v = $wdl($wtest(900.0, $wdiag($wphase(['core_busy_pct' => 98.0, 'core_irq_softirq_pct' => 85.0, 'core_user_pct' => 8.0]))), $wctx);
check('vytížené jádro v softirq je síťová cesta', [$v['class'], $v['reason']], ['cpu_limited', 'packet_path']);
check('verdikt nese číslo nejvytíženějšího jádra', $v['numbers']['core'], 0);

// Pravidlo 5: totéž jádro, ale práci dělá klient testu.
$v = $wdl($wtest(900.0, $wdiag($wphase(['core_busy_pct' => 98.0, 'core_irq_softirq_pct' => 20.0, 'core_user_pct' => 70.0]))), $wctx);
check('vytížené jádro v uživatelském čase je klient testu', [$v['class'], $v['reason']], ['cpu_limited', 'test_client']);
$v = $wdl($wtest(900.0, $wdiag($wphase(['hot_share' => 0.6, 'core_irq_softirq_pct' => 20.0, 'core_user_pct' => 20.0]))), $wctx);
check('jedno jádro nad polovinou práce bez převahy je smíšené', [$v['class'], $v['reason']], ['cpu_limited', 'mixed']);

// Pravidlo 6: pod tarifem s klidným jádrem a bez ztrát.
$v = $wdl($wtest(900.0, $wdiag($wphase())), $wctx);
check('pod tarifem s klidným routerem je limit linka', [$v['class'], $v['reason']], ['line_limited', 'below_plan']);
check('jednotlivý test o lince má nízkou důvěru', $v['confidence'], 'low');
$v = $wdl($wtest(900.0, $wdiag($wphase(['retrans_pct' => 2.0]))), $wctx);
check('retransmise nad procento ukazují na ztráty výš', $v['reason'], 'upstream_loss');

// ... ale zahozený paket v routeru to zastaví: to není vina linky.
$v = $wdl($wtest(900.0, $wdiag($wphase(['softnet_dropped' => 3.0]))), $wctx);
check('zahozené pakety brání verdiktu o lince', $v['class'], 'inconclusive');
check('bez pojmenovatelné příčiny se důvod nevymýšlí', $v['reason'], null);
$v = $wdl($wtest(900.0, $wdiag($wphase(), ['run' => ['wan_rx_ring_drops' => 5]])), $wctx);
check('přetečený kruhový buffer brání verdiktu o lince', $v['class'], 'inconclusive');

// Branky. Bez výsledku a bez ověřené cesty se neřekne nic; ostatní tři
// nechají projít jen pravidla 1-3 (dolní mez, která dosáhne stropu, ho
// dosáhla), nikdy ne „pomalá linka".
$v = $wdl($wtest(null, $wdiag($wphase())), $wctx);
check('bez naměřené rychlosti není verdikt', [$v['class'], $v['reason']], ['inconclusive', 'no_result']);
$v = $wdl($wtest(900.0, $wdiag($wphase(), ['path_verified' => false])), $wctx);
check('neověřená cesta zastaví i rychlý výsledek', [$v['class'], $v['reason']], ['inconclusive', 'path_unverified']);

$v = $wdl($wtest(900.0, $wdiag($wphase(), ['background_dl_mbps' => 120.0])), $wctx);
check('provoz na pozadí zakáže verdikt o lince', [$v['class'], $v['reason']], ['inconclusive', 'background_traffic']);
$v = $wdl($wtest(1800.0, $wdiag($wphase(), ['background_dl_mbps' => 120.0])), $wctx);
check('provoz na pozadí nebrání potvrdit dosažený tarif', [$v['class'], $v['reason']], ['none', 'plan_reached']);

$v = $wdl($wtest(900.0, $wdiag($wphase()), ['source' => 'turris']), $wctx);
check('test od Turrisu nemá data o CPU', [$v['class'], $v['reason']], ['inconclusive', 'cpu_not_measured']);
$v = $wdl($wtest(1800.0, $wdiag($wphase()), ['source' => 'turris']), $wctx);
check('test od Turrisu smí potvrdit dosažený tarif', $v['reason'], 'plan_reached');
$v = $wdl($wtest(900.0, $wdiag($wphase(['secs' => 4.0]))), $wctx);
check('fáze kratší než deset sekund se pro CPU nepočítá', $v['reason'], 'cpu_not_measured');
$v = $wdl($wtest(900.0, $wdiag($wphase(), ['minute_overlap_secs' => 0])), $wctx);
check('bez překryvu s minutovým během branka nepadne', $v['reason'], 'below_plan');
$ov = $wphase();
$ov['minute_overlap_secs'] = 3.0;
$v = $wdl($wtest(900.0, $wdiag($ov)), $wctx);
check('minutový běh přes fázi zakáže verdikt o lince', $v['reason'], 'minute_run_overlap');

// Pravidlo 7.
$v = $wdl($wtest(900.0, $wdiag($wphase(['core_busy_pct' => 85.0]))), $wctx);
check('jádro mezi 80 a 90 % je hraniční', [$v['class'], $v['reason']], ['inconclusive', 'cpu_borderline']);
$v = $wdl($wtest(900.0, $wdiag($wphase())), []);
check('bez tarifu se o lince nerozhoduje', [$v['class'], $v['reason']], ['inconclusive', 'no_plan_known']);
check('verdikt nese id testu, o který se opírá', $v['basis'], [1]);

// --- bk_wan_bottleneck: shoda posledních sond (WAN 3.4, agregace) -----------
$wnow = time();
$wat = fn (int $days_ago): string => date('Y-m-d H:i:s', $wnow - $days_ago * 86400);
// Test „pod tarifem, router v klidu" - základ agregace.
$wrow = function (int $id, int $days_ago, float $dl, string $server, array $over = []) use ($wphase, $wdiag): array {
    return $over + ['id' => $id, 'measured_at' => date('Y-m-d H:i:s', time() - $days_ago * 86400),
        'download_mbps' => $dl, 'upload_mbps' => null, 'link_mbit' => 2500, 'source' => 'agent',
        'server_name' => $server, 'diagnostics' => $wdiag($wphase())];
};
$wc = ['plan_down' => 2000, 'plan_up' => 1000, 'now' => $wnow,
    'server_max' => ['Praha A' => ['dl' => 1900.0, 'ul' => null], 'Praha B' => ['dl' => 1900.0, 'ul' => null]]];

$agg = bk_wan_bottleneck([$wrow(1, 1, 900.0, 'Praha A')], $wc)['dl'];
check('jedna sonda na verdikt nestačí', [$agg['reason'], $agg['numbers']['needed']], ['not_enough_tests', 1]);

// Hodnoty leží mimo obě náhorní plošiny (880-950 a 2200-2380 Mbit/s),
// jinak by je čtvrtá pojistka poslala na `port_plateau` - což je vlastní
// kontrola o kus níž.
$three = [$wrow(1, 1, 700.0, 'Praha A'), $wrow(2, 3, 710.0, 'Praha B'), $wrow(3, 5, 705.0, 'Praha A')];
$agg = bk_wan_bottleneck($three, $wc)['dl'];
check('tři shodné sondy dají vysokou důvěru',
    [$agg['class'], $agg['reason'], $agg['confidence']], ['line_limited', 'below_plan', 'high']);
check('agregace jmenuje všechny testy, o které se opírá', $agg['basis'], [1, 2, 3]);

// The plan is reached, and one core gave everything it had for it. The card
// says so from the newest of the three.
$pinned = ['diagnostics' => $wdiag($wphase(['core_busy_pct' => 96.0, 'core_irq_softirq_pct' => 80.0]))];
$headroom = [];
foreach ([[$pinned, $pinned], [[], $pinned]] as [$newest, $older]) {
    $agg = bk_wan_bottleneck([$wrow(1, 1, 1900.0, 'Praha A', $newest), $wrow(2, 3, 1900.0, 'Praha B', $older),
        $wrow(3, 5, 1900.0, 'Praha A', $older)], $wc)['dl'];
    $headroom[] = [$agg['reason'], $agg['numbers']['no_cpu_headroom']];
}
check('i ze tří měření je vidět, že router při dosaženém tarifu neměl volné jádro',
    $headroom, [['plan_reached', true], ['plan_reached', false]]);

// Dvě ze tří: střední důvěra.
$mixed = [$wrow(1, 1, 700.0, 'Praha A'), $wrow(2, 3, 710.0, 'Praha B'),
    $wrow(3, 5, 1900.0, 'Praha A')];
$agg = bk_wan_bottleneck($mixed, $wc)['dl'];
check('dvě ze tří shodných dají střední důvěru', [$agg['class'], $agg['confidence']], ['line_limited', 'medium']);

// Tři různé verdikty: nerozhodnuto, ne „většina".
// Tři RŮZNÉ verdikty: pod tarifem, tarif dosažen a hraniční jádro. Dvě
// hodnoty nad tarifem by byly shoda dvou ze tří, ne neshoda.
$dis = [$wrow(1, 1, 700.0, 'Praha A'), $wrow(2, 3, 1900.0, 'Praha B'),
    $wrow(3, 5, 705.0, 'Praha A', ['diagnostics' => $wdiag($wphase(['core_busy_pct' => 85.0]))])];
$agg = bk_wan_bottleneck($dis, $wc)['dl'];
check('tři neshodné sondy nerozhodnou nic', [$agg['class'], $agg['reason']], ['inconclusive', 'tests_disagree']);

// Turrisovy soubory do agregace nikdy nevstupují.
$turris = [$wrow(1, 1, 900.0, 'Praha A', ['source' => 'turris']),
    $wrow(2, 3, 910.0, 'Praha B', ['source' => 'turris']),
    $wrow(3, 5, 905.0, 'Praha A', ['source' => 'turris'])];
$agg = bk_wan_bottleneck($turris, $wc)['dl'];
check('měření od Turrisu se do agregace nepočítají', $agg['reason'], 'not_enough_tests');

// Neplatná jednotka: výsledek neznámého rozměru se neprůměruje.
$bad = $three;
$bad[0]['diagnostics'] = $wdiag($wphase(), ['unit_mismatch' => true]);
$agg = bk_wan_bottleneck($bad, $wc)['dl'];
check('test s neshodou jednotek do agregace nepatří', $agg['numbers']['tests'], 2);

// Release contract section 4: this is the state of the user's router at
// release - the probe is wave 2 and no result has ever been stored, so
// both directions must say so instead of guessing.
$empty = bk_wan_bottleneck([], $wc);
check('Omnia: bez jediného měření je verdikt neprůkazný',
    [$empty['dl']['class'], $empty['dl']['reason'], $empty['ul']['class'], $empty['ul']['reason']],
    ['inconclusive', 'not_enough_tests', 'inconclusive', 'not_enough_tests']);
check('bez měření karta ví, kolik jich ještě chybí', $empty['dl']['numbers']['needed'], 2);

// X27: a probe measured while an ordinary minute run was collecting does
// not count towards the three. Without this the aggregate would stand on
// a rate the router's own telemetry was competing with.
$overlap = $three;
$ov3 = $wphase();
$ov3['minute_overlap_secs'] = 4.0;
$overlap[2]['diagnostics'] = $wdiag($ov3);
check('test rušený minutovým během se do verdiktu nepočítá',
    bk_wan_bottleneck($overlap, $wc)['dl']['numbers']['tests'], 2);

// Starší než 21 dní.
$old = [$wrow(1, 1, 900.0, 'Praha A'), $wrow(2, 25, 910.0, 'Praha B'), $wrow(3, 30, 905.0, 'Praha A')];
$agg = bk_wan_bottleneck($old, $wc)['dl'];
check('sonda starší tří týdnů se nepočítá', $agg['reason'], 'not_enough_tests');

// --- Čtyři pojistky verdiktu „limit je linka" (WAN 3.4) ---------------------
// Shoda sama o sobě nedokazuje, že limituje linka: dva servery můžou narazit
// do stejného stropu, který linka není.
$one = [$wrow(1, 1, 900.0, 'Praha A'), $wrow(2, 3, 910.0, 'Praha A'), $wrow(3, 5, 905.0, 'Praha A')];
$agg = bk_wan_bottleneck($one, $wc)['dl'];
check('jediný testovací server na verdikt o lince nestačí', $agg['reason'], 'single_server');

$sameday = [$wrow(1, 1, 900.0, 'Praha A'), $wrow(2, 1, 910.0, 'Praha B')];
$agg = bk_wan_bottleneck($sameday, $wc)['dl'];
check('dvě měření z jednoho dne nejsou dvě pozorování', $agg['reason'], 'not_enough_tests');

$far = [$wrow(1, 1, 500.0, 'Praha A'), $wrow(2, 3, 900.0, 'Praha B'), $wrow(3, 5, 505.0, 'Praha A')];
$agg = bk_wan_bottleneck($far, $wc)['dl'];
check('servery lišící se o víc než 15 % měřily něco jiného', $agg['reason'], 'server_limited');
check('rychlejší server je pak dolní mez linky', $agg['numbers']['s_lower_bound_mbps'], 900.0);

$unproven = $wc;
$unproven['server_max'] = ['Praha A' => ['dl' => 940.0, 'ul' => null], 'Praha B' => ['dl' => 940.0, 'ul' => null]];
$agg = bk_wan_bottleneck([$wrow(1, 1, 900.0, 'Praha A'), $wrow(2, 3, 910.0, 'Praha B'),
    $wrow(3, 5, 905.0, 'Praha A')], $unproven)['dl'];
check('server, který stropu nikdy nedosáhl, verdikt neunese', $agg['reason'], 'server_capacity_unproven');
check('pojistka řekne, jaký strop se nepodařilo doložit', $agg['numbers']['cap_mbit'], 2000.0);

// Plató gigabitového portu pod tarifem: v cestě je něco s pomalejším portem.
$plateau = $wc;
$plateau['server_max'] = ['Praha A' => ['dl' => 2000.0, 'ul' => null], 'Praha B' => ['dl' => 2000.0, 'ul' => null]];
$agg = bk_wan_bottleneck([$wrow(1, 1, 930.0, 'Praha A'), $wrow(2, 3, 940.0, 'Praha B'),
    $wrow(3, 5, 935.0, 'Praha A')], $plateau)['dl'];
check('plató gigabitového portu pod tarifem nesvádí na linku', $agg['reason'], 'port_plateau');

// A když projdou všechny čtyři, verdikt padne.
$agg = bk_wan_bottleneck([$wrow(1, 1, 700.0, 'Praha A'), $wrow(2, 3, 710.0, 'Praha B'),
    $wrow(3, 5, 705.0, 'Praha A')], $plateau)['dl'];
check('po všech pojistkách verdikt o lince padne',
    [$agg['class'], $agg['reason'], $agg['confidence']], ['line_limited', 'below_plan', 'high']);
check('agregace uvádí rozptyl dní a počet serverů',
    [$agg['numbers']['span_days'], $agg['numbers']['servers']], [3, 2]);

// --- Doporučení na drát: příkaz, chybějící balíčky, oblast, tvar (CORE 3.9) --

check('rostoucí chyby disku nabídnou dlouhý test',
    bk_rec_command(['id' => 'disk_errors_growing', 'params' => ['name' => 'sda']]),
    'smartctl -t long /dev/sda');
check('nikdy nespuštěný test nabídne krátký',
    bk_rec_command(['id' => 'disk_selftest_never', 'params' => ['name' => 'mmcblk0']]),
    'smartctl -t short /dev/mmcblk0');
check('chybějící balíček nabídne instalaci podle správce balíčků',
    bk_rec_command(['id' => 'pkg_librespeed_cli', 'params' => ['pkg_manager' => 'opkg']]),
    bk_rec_install_cmd('opkg', 'librespeed-cli'));
check('pravidlo bez příkazu žádný nevymýšlí',
    bk_rec_command(['id' => 'disk_temp_warm', 'params' => ['name' => 'sda']]), null);
check('podezřelé jméno zařízení se do příkazu nedostane',
    bk_rec_command(['id' => 'disk_selftest_never', 'params' => ['name' => 'sda; rm -rf /']]), null);

check('chybí jen to, co agent opravdu hledal a nenašel',
    bk_rec_missing_packages(['smartctl' => true, 'iw' => false, 'ethtool' => false, 'tc' => true]),
    ['iw', 'ethtool']);
check('bez objektu nástrojů se nic netvrdí', bk_rec_missing_packages(null), []);

$areas = [];
foreach (bk_router_rec_thresholds()['rank'] as $rid) {
    $areas[bk_rec_area_of($rid)] = true;
}
check('každé id pravidla má svou oblast', count($areas), 6);
check('oblast disku i souborového systému je úložiště',
    [bk_rec_area_of('disk_temp_warm'), bk_rec_area_of('fs_nearly_full')], ['storage', 'storage']);
check('conntrack a strop LAN patří k WAN',
    [bk_rec_area_of('conntrack_drops'), bk_rec_area_of('lan_wired_ceiling')], ['wan', 'wan']);

$json = bk_rec_item_json([
    'id' => 'disk_temp_warm', 'key' => 'disk_temp_warm:d:abc', 'area' => 'storage',
    'severity' => 'warning', 'subject' => ['kind' => 'disk', 'disk_key' => 'abc', 'name' => 'sda'],
    'params' => [], 'openSince' => '2026-09-01',
], ['muted_at' => '2026-09-02 10:00:00', 'muted_by' => 'pepe', 'mute_reason' => '', 'muted_severity' => 'info'], false);
check('klíč disku jde na drát v camelCase', $json['subject']['diskKey'], 'abc');
check('ztlumená položka, která už nehoří, nemá texty',
    [$json['title'], $json['measured'], $json['action'], $json['active']], [null, null, null, false]);
check('prázdný důvod ztlumení je null, ne prázdný řetězec', $json['mute']['reason'], null);
check('ztlumení si pamatuje závažnost, při které vzniklo', $json['mute']['severity'], 'info');

// --- Daily reminder: what counts as broken --------------------------------
// The feature exists because of a four-day outage nobody was told about: the
// alert goes out on a CHANGE of state and then never again. These tests guard
// the one decision the whole reminder rests on - what gets into it, and what
// must never, because a message that cries wolf daily is a message nobody reads.

// Each recipient reads only their own part: the report used to be rendered
// once and sent to everybody, so a user with one monitor read the names,
// error texts and incidents of all the others.
$ds_report = [
    'outages' => [['id' => 1, 'name' => 'Web'], ['id' => 2, 'name' => 'Server']],
    'silent' => [['id' => 2, 'name' => 'Server'], ['id' => 0, 'name' => 'bez id']],
    'incidents' => [['id' => 7, 'monitor_id' => 1], ['id' => 8, 'monitor_id' => 2], ['id' => 9, 'monitor_id' => null]],
    'cron' => ['last' => null, 'age_secs' => null, 'stale' => true],
    'problem_count' => 7,
];
check('administrátor (null) čte všechno', bk_daily_reminder_scoped($ds_report, null), $ds_report);
$ds_one = bk_daily_reminder_scoped($ds_report, [1]);
check('uživatel s monitorem 1: jen jeho výpadek a incident, nic bez monitoru',
    [array_column($ds_one['outages'], 'id'), $ds_one['silent'], array_column($ds_one['incidents'], 'id'), $ds_one['problem_count']],
    [[1], [], [7], 2]);
check('bez monitorů nic', bk_daily_reminder_scoped($ds_report, [])['problem_count'], 0);
$ds_told = ['kind' => 'runs', 'type' => 'port', 'serverId' => 2, 'serverType' => 'vps', 'server' => 'Server'];
$ds_known = ['outages' => [$ds_report['outages'][0] + ['advice' => $ds_told], $ds_report['outages'][1] + ['advice' => null]]] + $ds_report;
$ds_names = fn (?array $scope): array => array_map(fn (array $item): mixed => $item['advice']['server'] ?? null, bk_daily_reminder_scoped($ds_known, $scope)['outages']);
check('radu o serveru dostane každý, jeho jméno jen ten, kdo se o serveru dozvídá', [$ds_names(null), $ds_names([1, 2]), $ds_names([1]), bk_daily_reminder_scoped($ds_known, [1])['outages'][0]['advice']['kind']],
    [['Server', null], ['Server', null], [null], 'runs']);
$ds_quiet = bk_daily_reminder_scoped($ds_report, [1, 2], false);
check('bez tichého sběru zůstanou výpadky a incidenty',
    [count($ds_quiet['outages']), $ds_quiet['silent'], count($ds_quiet['incidents']), $ds_quiet['problem_count']],
    [2, [], 2, 4]);

// Relative to the real clock, not a fixed date: the selection asks
// bk_get_collection_issues(), which reads time() itself (it is shared with
// the app and the public page). With a frozen "now" the fixtures would age
// against the real clock and a suite that passed at nine would fail at noon.
$dr_now = time();
$dr_at = fn (int $secs_ago): string => date('Y-m-d H:i:s', $dr_now - $secs_ago);
$dr_monitor = fn (array $over): array => array_merge([
    'id' => 1, 'name' => 'Web', 'type' => 'web', 'status' => 'up',
    'last_checked' => $dr_at(60), 'last_status_change' => $dr_at(3600),
    'maintenance' => 0, 'archived_at' => null, 'details' => [], 'last_error' => null,
], $over);
// The message texts come from lang/, so the selection runs inside the
// e-mail language exactly as the cron does.
$dr_select = fn (array $monitors, array $incidents = [], ?string $cron = null): array =>
    bk_with_email_lang('cs', fn (): array => bk_daily_reminder_select($monitors, $incidents, $cron, 900, $dr_now));

// Nothing wrong = nothing to send. Without this the reminder would arrive
// every morning saying "all good" and be filtered within a week.
$dr_ok = $dr_select([$dr_monitor([])]);
check('zdravý systém nemá co hlásit', $dr_ok['problem_count'], 0);
check('a ani jednu sekci', [count($dr_ok['outages']), count($dr_ok['silent']), count($dr_ok['incidents'])], [0, 0, 0]);

$dr_down = $dr_select([$dr_monitor([
    'status' => 'down', 'last_status_change' => $dr_at(4 * 86400), 'last_error' => 'HTTP 502',
])]);
check('výpadek se hlásí', count($dr_down['outages']), 1);
check('i s uloženým důvodem', $dr_down['outages'][0]['reason'], 'HTTP 502');
check('a s délkou trvání', $dr_down['outages'][0]['duration_secs'], 4 * 86400);
check_false('výpadek není varování', $dr_down['outages'][0]['warning']);

// A slow service and an expiring certificate are warnings, not outages -
// the same classification the alert e-mail uses.
$dr_warn = $dr_select([$dr_monitor(['status' => 'latency_degraded'])]);
check_true('zhoršená odezva se hlásí jako varování', $dr_warn['outages'][0]['warning'] ?? false);

// Longest first: the four-day outage must not end up under the ten-minute one.
$dr_order = $dr_select([
    $dr_monitor(['id' => 1, 'name' => 'Krátký', 'status' => 'down', 'last_status_change' => $dr_at(600)]),
    $dr_monitor(['id' => 2, 'name' => 'Dlouhý', 'status' => 'down', 'last_status_change' => $dr_at(4 * 86400)]),
    $dr_monitor(['id' => 3, 'name' => 'Neznámý', 'status' => 'down', 'last_status_change' => null]),
]);
check('nejdéle trvající výpadek je první',
    array_column($dr_order['outages'], 'name'), ['Dlouhý', 'Krátký', 'Neznámý']);
check('neznámá délka se nevymýšlí', $dr_order['outages'][2]['duration_secs'], null);

// Maintenance is a planned outage: announcing it daily would teach the
// reader that the message is usually about nothing.
check('monitor v údržbě se nehlásí',
    $dr_select([$dr_monitor(['status' => 'down', 'maintenance' => 1])])['problem_count'], 0);
check('ani stav maintenance',
    $dr_select([$dr_monitor(['status' => 'maintenance'])])['problem_count'], 0);
// By the clock on the wall, as is_in_maintenance() reads it.
$dr_window = fn (int $from): array => ['status' => 'down', 'maintenance' => 1,
    'maintenance_start' => date('Y-m-d H:i:s', time() + $from), 'maintenance_end' => date('Y-m-d H:i:s', time() + 7 * 86400)];
check('údržba naplánovaná na později dnešní výpadek neschová',
    [$dr_select([$dr_monitor($dr_window(86400))])['problem_count'], $dr_select([$dr_monitor($dr_window(-60))])['problem_count']], [1, 0]);
// Archived = out of service for good; trigger_notifications() ignores it too.
check('archivovaný monitor se nehlásí',
    $dr_select([$dr_monitor(['status' => 'down', 'archived_at' => $dr_at(86400)])])['problem_count'], 0);
check('nezměřený a pozastavený monitor není porucha', [
    $dr_select([$dr_monitor(['status' => 'unknown', 'last_checked' => null])])['problem_count'],
    $dr_select([$dr_monitor(['status' => 'paused', 'last_checked' => null])])['problem_count'],
], [0, 0]);

// The case that started the whole feature: nothing crashed, the data just
// stopped arriving. It has its own section - merged into the outages it
// would be buried among them again.
$dr_silent = $dr_select([$dr_monitor([
    'type' => 'vps', 'status' => 'up', 'details' => ['agent_last_seen' => $dr_now - 7200],
])]);
check('mlčící agent se hlásí', count($dr_silent['silent']), 1);
check('a NE mezi výpadky', count($dr_silent['outages']), 0);
check('sekce zná svůj druh problému', $dr_silent['silent'][0]['issue'], 'agent_silent');
// Cron puts a silent agent's monitor down: that is one problem, an outage
// with cron's words. It stood in the silent section, under the sentence that
// nothing has crashed.
$dr_silent_down = $dr_select([$dr_monitor([
    'type' => 'vps', 'status' => 'down', 'last_error' => 'Agent neodpovídá', 'details' => ['agent_last_seen' => $dr_now - 7200],
])]);
check('server dole, protože jeho agent zmlkl, je jeden výpadek a mlčení je jeho důvod',
    [array_column($dr_silent_down['outages'], 'reason'), array_column($dr_silent_down['outages'], 'also'), $dr_silent_down['silent'], $dr_silent_down['problem_count']],
    [['Agent neodpovídá'], [[]], [], 1]);
// Checked from outside, TeamSpeak is down whatever its agent does. The reason
// of the outage was lost once the agent on the machine went quiet as well.
$dr_ts_down = $dr_select([$dr_monitor([
    'type' => 'teamspeak', 'status' => 'down', 'last_error' => 'Port 10011 neodpovídá', 'details' => ['agent_last_seen' => $dr_now - 7200],
])]);
check('TeamSpeak dole i s mlčícím agentem je výpadek se svým důvodem a agent stojí pod ním',
    [array_column($dr_ts_down['outages'], 'reason'), count($dr_ts_down['outages'][0]['also'] ?? []), $dr_ts_down['silent'], $dr_ts_down['problem_count']],
    [['Port 10011 neodpovídá'], 1, [], 1]);
check('když TeamSpeak běží a mlčí jen agent, je to tichý sběr', array_column($dr_select([$dr_monitor([
    'type' => 'teamspeak', 'status' => 'up', 'details' => ['agent_last_seen' => $dr_now - 7200],
])])['silent'], 'issue'), ['agent_silent']);
// Timeout 0 switches the detection off: the reminder used to list every
// agent that ever reported as silent, every morning.
$GLOBALS['system_settings'] = ['agent_offline_timeout' => '0'];
check('vypnutá detekce: připomínka mlčení agenta nehlásí', $dr_select([$dr_monitor([
    'type' => 'vps', 'status' => 'up', 'details' => ['agent_last_seen' => $dr_now - 172800],
])])['problem_count'], 0);
unset($GLOBALS['system_settings']);

// A heartbeat past interval + grace: cron puts it down and everybody hears
// about an outage, so the reminder calls it one too. Before cron has got to it
// it is a silent one.
$dr_hb_late = ['type' => 'heartbeat', 'status' => 'down', 'last_checked' => null, 'last_status_change' => $dr_at(7200),
    'heartbeat_interval' => 3600, 'heartbeat_grace' => 300, 'last_heartbeat' => $dr_at(7200), 'last_error' => 'Úloha se neozvala 2 h'];
$dr_hb = $dr_select([$dr_monitor($dr_hb_late)]);
check('úloha po lhůtě je jeden výpadek se svým důvodem',
    [array_column($dr_hb['outages'], 'reason'), $dr_hb['silent'], $dr_hb['problem_count']], [['Úloha se neozvala 2 h'], [], 1]);
$dr_hb = $dr_select([$dr_monitor(['status' => 'up'] + $dr_hb_late)]);
check('dokud ji cron neoznačí, je to tichý sběr', [array_column($dr_hb['silent'], 'issue'), $dr_hb['outages']], [['heartbeat_overdue'], []]);
// A job that reported its own failure DID fail - that belongs to the outages.
$dr_hb_fail = $dr_select([$dr_monitor([
    'type' => 'heartbeat', 'status' => 'down', 'last_checked' => null,
    'heartbeat_interval' => 3600, 'heartbeat_grace' => 300, 'last_heartbeat' => $dr_at(120),
    'heartbeat_last_result' => 'fail', 'last_error' => 'Záloha skončila chybou',
])]);
check('ohlášené selhání úlohy je výpadek, ne ticho',
    [count($dr_hb_fail['outages']), count($dr_hb_fail['silent'])], [1, 0]);

// Two rules, one monitor: the heartbeat is past its grace period AND the
// checks stopped running, so nobody has put it down either (this is how it
// looked in the e2e message - "Zaloha NAS" twice, counted as two problems).
// One subject, one row, and the second finding stays readable under the first.
$dr_dup = $dr_select([$dr_monitor([
    'id' => 7, 'name' => 'Záloha NAS', 'type' => 'heartbeat', 'status' => 'up',
    'last_checked' => $dr_at(300 * 60), 'last_status_change' => $dr_at(7200),
    'heartbeat_interval' => 3600, 'heartbeat_grace' => 300, 'last_heartbeat' => $dr_at(18000),
])]);
check('jeden monitor je v tichém sběru jednou, i když ho našla dvě pravidla',
    [count($dr_dup['silent']), $dr_dup['problem_count']], [1, 1]);
check('hlavní nález je ten od heartbeatu', $dr_dup['silent'][0]['issue'], 'heartbeat_overdue');
check('a druhý nález se neztratil, jen nepočítá znovu',
    array_column($dr_dup['silent'][0]['also'], 'issue'), ['checks_stalled']);
check_true('text druhého nálezu zůstal celý',
    str_contains($dr_dup['silent'][0]['also'][0]['message'] ?? '', '300'));
// Řádek si nechává to delší ticho - kratší věk by poruchu zlehčil.
check('řádek hlásí delší z obou dob ticha', $dr_dup['silent'][0]['age_secs'], 300 * 60);

// Down as well, it is one row among the outages.
$dr_dup3 = $dr_select([$dr_monitor([
    'id' => 9, 'name' => 'Web', 'status' => 'down', 'last_checked' => $dr_at(300 * 60), 'last_error' => 'HTTP 502',
])]);
check('výpadek, jehož kontroly stojí, je jeden řádek a stojící kontroly jsou pod ním',
    [count($dr_dup3['outages']), str_contains($dr_dup3['outages'][0]['also'][0] ?? '', '300'), $dr_dup3['silent'], $dr_dup3['problem_count']], [1, true, [], 1]);

// The same rule for two collection issues on one monitor.
$dr_dup2 = $dr_select([$dr_monitor([
    'id' => 8, 'name' => 'VPS', 'type' => 'vps', 'status' => 'up', 'last_checked' => $dr_at(60),
    'details' => [
        'agent_last_seen' => $dr_now - 7200,
        'cpanel_stats_error' => ['error' => 'HTTP 403', 'since' => $dr_at(9000)],
    ],
])]);
check('dva výpadky sběru na jednom monitoru jsou jeden problém',
    [count($dr_dup2['silent']), count($dr_dup2['silent'][0]['also']), $dr_dup2['problem_count']], [1, 1, 1]);

// Two monitors stay two problems - the deduplication is per monitor, not per section.
$dr_two = $dr_select([
    $dr_monitor(['id' => 1, 'name' => 'A', 'type' => 'vps', 'details' => ['agent_last_seen' => $dr_now - 7200]]),
    $dr_monitor(['id' => 2, 'name' => 'B', 'type' => 'vps', 'details' => ['agent_last_seen' => $dr_now - 7200]]),
]);
check('dva mlčící monitory jsou dva problémy',
    [count($dr_two['silent']), $dr_two['problem_count']], [2, 2]);

// R140: missing minute reports reach the reminder for a router only. A
// server agent runs every 5 minutes as installed; a count cron stored for
// it earlier would say "1152 of 1440 missing" every morning.
$dr_rep = ['agent_last_seen' => $dr_now - 60, 'reports_24h' => ['expected' => 1440, 'received' => 288, 'checked_at' => $dr_now - 600]];
$dr_reports = $dr_select([
    $dr_monitor(['id' => 1, 'name' => 'Router', 'type' => 'openwrt', 'details' => $dr_rep + ['agent_type' => 'openwrt']]),
    $dr_monitor(['id' => 2, 'name' => 'VPS', 'type' => 'vps', 'details' => $dr_rep + ['agent_type' => 'bash']]),
]);
check('chybějící minuty routeru jdou do připomínky, serverového agenta ne',
    array_map(fn (array $s): array => [$s['name'], $s['issue']], $dr_reports['silent']), [['Router', 'reports_missing']]);

// Unacknowledged incidents, oldest first.
$dr_inc = $dr_select([$dr_monitor([])], [
    ['id' => 5, 'title' => 'Nový', 'impact' => 'minor', 'status' => 'investigating', 'created_at' => $dr_at(600), 'monitor_name' => null],
    ['id' => 4, 'title' => 'Starý', 'impact' => 'major', 'status' => 'identified', 'created_at' => $dr_at(86400), 'monitor_name' => 'Web'],
]);
check('nepřevzaté incidenty se hlásí od nejstaršího',
    array_column($dr_inc['incidents'], 'title'), ['Starý', 'Nový']);
check('a znají svůj věk', $dr_inc['incidents'][0]['age_secs'], 86400);
// A healthy monitor plus two incidents: the reminder goes out for the
// incidents alone, nothing else is needed.
check('incidenty se počítají mezi problémy', $dr_inc['problem_count'], 2);

// The collection stamp is context, never a reason to send: this code runs
// FROM cron, so "the collector is late" alone would be a message from the
// machine proving it runs.
$dr_cron = $dr_select([$dr_monitor([])], [], $dr_at(4 * 3600));
check('starý běh sběru sám o sobě zprávu nevyvolá', $dr_cron['problem_count'], 0);
check_true('ale je označený jako zastaralý', $dr_cron['cron']['stale']);
check('a ví, jak je starý', $dr_cron['cron']['age_secs'], 4 * 3600);
check_true('žádný dokončený běh = taky zastaralý', $dr_select([$dr_monitor([])], [], null)['cron']['stale']);
check('čerstvý běh zastaralý není',
    $dr_select([$dr_monitor([])], [], $dr_at(120))['cron']['stale'], false);
// The limit is the collection watchdog's own (collection_max_age_secs), not
// a second number invented here: the e-mail and the app must not disagree
// about whether collection is alive.
check('hranice zastaralosti se řídí nastavením hlídače', bk_with_email_lang('cs', fn (): bool =>
    bk_daily_reminder_select([$dr_monitor([])], [], $dr_at(1200), 1800, $dr_now)['cron']['stale']), false);

// --- Daily reminder: the once-a-day guard ---------------------------------
// The router's cron runs every minute. Without the stamp the reminder would
// go out nine hundred times a day, and the next real one would be filtered.
$dr_day = mktime(8, 0, 0, 9, 21, 2026);
check_false('před nastavenou hodinou se nic neposílá', bk_daily_reminder_due('', 8, $dr_day - 60));
check_true('od nastavené hodiny ano', bk_daily_reminder_due('', 8, $dr_day));
check_false('podruhé týž den už ne', bk_daily_reminder_due('2026-09-21', 8, $dr_day + 3600));
check_true('a další den zase ano', bk_daily_reminder_due('2026-09-21', 8, $dr_day + 86400));
check_true('pozdě večer se dnešek ještě dožene', bk_daily_reminder_due('2026-09-20', 8, $dr_day + 14 * 3600));
// A nonsensical hour must not silence the reminder forever - it falls back
// to the documented default, the same one get_setting() hands out.
check_true('nesmyslná hodina spadne na výchozích 8:00', bk_daily_reminder_due('', 99, $dr_day));
check_false('a před osmou pak taky mlčí', bk_daily_reminder_due('', -5, $dr_day - 60));

// A whole day of a per-minute cron sends exactly once.
$dr_last = '';
$dr_sends = 0;
for ($dr_min = 0; $dr_min < 48 * 60; $dr_min++) {
    $dr_ts = mktime(0, 0, 0, 9, 21, 2026) + $dr_min * 60;
    if (bk_daily_reminder_due($dr_last, 8, $dr_ts)) {
        $dr_sends++;
        $dr_last = date('Y-m-d', $dr_ts);
    }
}
check('cron každou minutu odešle za dva dny právě dvakrát', $dr_sends, 2);


// --- Přejímka na routeru majitele (INDEX 4, CORE 7.2-7.4) -------------------
// Celý engine nad fixture, ne jedna skupina pravidel: tohle je seznam, který
// majitel dostane v pondělním e-mailu. „Nespustilo se" musí znamenat, že
// pravidlo hodnotu VIDĚLO a řeklo ne - ne že chybí.

if (is_readable(__DIR__ . '/fixtures/omnia_router.php')) {
    $ac = require __DIR__ . '/fixtures/omnia_router.php';
    $ac_win = bk_router_rec_window(date('Y-m-d'));
    // The fixture's one day of metrics_daily, repeated over the whole week.
    $ac_metrics = [];
    foreach ($ac['week']['metrics'] as $ac_key => $ac_vals) {
        foreach ($ac_win['days'] as $ac_day) {
            $ac_metrics[$ac_key][$ac_day] = ['min' => $ac_vals[0], 'avg' => $ac_vals[1],
                'max' => $ac_vals[2], 'samples' => $ac['week']['samples']];
        }
    }
    $ac_win['metrics'] = $ac_metrics;
    // The disk as the server stores it: the payload plus the derived key.
    $ac_details = $ac['payload'];
    $ac_details['storage_disks'][0]['key'] = $ac['disk_key'];
    $ac_details['agent_version'] = '0.1.7';
    $ac_daily = [];
    foreach ($ac_win['days'] as $ac_i => $ac_day) {
        // power_on_hours is the LAST day's value; a day back is 24 hours less.
        $ac_daily[$ac_day] = ['day' => $ac_day] + $ac['disk_day'];
        $ac_daily[$ac_day]['power_on_hours'] = $ac['disk_day']['power_on_hours']
            - (count($ac_win['days']) - 1 - $ac_i) * 24;
    }
    $ac_run = fn (array $details, array $state = []): array => bk_router_rec_evaluate([
        'monitor' => ['id' => 6, 'type' => 'openwrt'],
        'details' => $details,
        'window' => $ac_win,
        'disks' => [$ac['disk_key'] => ['row' => ['disk_key' => $ac['disk_key']], 'daily' => $ac_daily]],
        'state' => $state,
        'now' => time(),
    ]);
    $ac_res = $ac_run($ac_details);
    $ac_ids = array_values(array_map(fn (array $i): string => (string)$i['id'], $ac_res['items']));
    $ac_sev = [];
    foreach ($ac_res['items'] as $ac_item) {
        $ac_sev[(string)$ac_item['id']] = (string)$ac_item['severity'];
    }
    $ac_of = function (string $id) use ($ac_res): ?array {
        foreach ($ac_res['items'] as $item) {
            if ((string)$item['id'] === $id) {
                return $item;
            }
        }
        return null;
    };
    $ac_text = fn (string $id, string $lang = 'cs'): array => bk_with_email_lang($lang,
        fn (): array => bk_router_rec_render((array)$ac_of($id)));

    check_true('Omnia: doporučení se vůbec vyhodnocují', $ac_res['applicable'] === true && $ac_res['reason'] === null);
    // F1-F5 and their order (CORE 7.2): severity, then area, then rank -
    // NOT the alphabetical order of the keys, which would give F2, F4, F3.
    // `wifi_wpa3_ready` stands between F1 and F5 because the seeded week
    // already IS the clean week of CORE 7.4 V1 (`wifi_wpa2_clients` max 0 on
    // all seven days, 1,440 samples each, four clients) - the variant needs no
    // change to the fixture. Its rank puts it after F1 and before F5.
    check('Omnia: F1-F5 se spustí právě jednou a ve správném pořadí', $ac_ids,
        ['disk_temp_warm', 'disk_unclean_shutdowns', 'disk_selftest_never',
            'wifi_6ghz_unserved', 'wifi_wpa3_ready', 'wifi_weak_client']);
    check('Omnia: F2 je varování, ostatní informace', $ac_sev,
        ['disk_temp_warm' => 'warning', 'disk_unclean_shutdowns' => 'info',
            'disk_selftest_never' => 'info', 'wifi_6ghz_unserved' => 'info',
            'wifi_wpa3_ready' => 'info', 'wifi_weak_client' => 'info']);

    // N1-N6, N8: silent because the rule LOOKED. A rule that is missing or
    // that could not be evaluated would pass a bare "is not in the list", so
    // both halves are asserted: not fired AND not in `not_evaluated`.
    $ac_evaluated_no = function (array $ids) use ($ac_res, $ac_sev): array {
        $bad = [];
        foreach ($ids as $id) {
            if (isset($ac_sev[$id])) {
                $bad[] = $id . ': spustilo se';
            } elseif (in_array($id, $ac_res['not_evaluated'], true)) {
                $bad[] = $id . ': nevyhodnoceno';
            }
        }
        return $bad;
    };
    check('Omnia: N1, N2 - kanál ani šum se neozvou, protože 3,5 % a −92 dBm změřeny byly',
        $ac_evaluated_no(['wifi_channel_busy', 'wifi_noise_high']), []);
    check('Omnia: N3-N5 - smíšené WPA2/WPA3, HE80 a karta na HE nedávají nález',
        $ac_evaluated_no(['wifi_wpa2_only', 'wifi_channel_narrow', 'wifi_24_wide_channel',
            'wifi_mode_below_card']), []);
    check('Omnia: N6 - SMART prošel, 183 stojí na 3, opotřebení 0 %',
        $ac_evaluated_no(['disk_smart_failing', 'disk_errors_growing', 'disk_wear_high',
            'disk_wear_fast', 'disk_heavy_writes', 'disk_smart_unreadable']), []);
    check('Omnia: N8 - jediné pásmo, 19 % zaplnění, WPA2/WPA3 a beze změny prostředí',
        $ac_evaluated_no(['wifi_5ghz_clients_on_24', 'fs_nearly_full', 'wifi_weak_encryption',
            'wifi_week_degraded']), []);
    check('Omnia: N7 - všechny nástroje jsou nainstalované',
        $ac_evaluated_no(['pkg_smartmontools', 'pkg_smart_drivedb', 'pkg_hostapd_utils', 'pkg_iw']), []);

    // F1: the measured sentence names 2 of 4 clients and the 90 % share, the
    // action quotes the 736.8 Mbit/s link rate and the 3.5 % airtime, carries
    // the 2500 Mbit/s WAN sentence with its caveat and invites a mute.
    $ac_f1 = $ac_text('wifi_6ghz_unserved');
    check_true('Omnia: F1 měření jmenuje 2 ze 4 klientů a 90 % času',
        str_contains($ac_f1['measured'], '2 z 4') && str_contains($ac_f1['measured'], '90 %'));
    check_true('Omnia: F1 říká, že žádné rádio 6 GHz nenabízí',
        str_contains($ac_f1['measured'], 'kanály 6 GHz nenabízí'));
    check_true('Omnia: F1 cituje 736,8 Mbit/s a 3,5 % obsazenosti',
        str_contains($ac_f1['action'], '736,8') && str_contains($ac_f1['action'], '3,5 %'));
    check_true('Omnia: F1 nese větu o WAN 2500 Mbit/s i s výhradou o procesoru a lince',
        str_contains($ac_f1['action'], '2500 Mbit/s')
        && str_contains($ac_f1['action'], 'procesoru routeru nebo v samotné lince'));
    check_true('Omnia: F1 zmíní WPA3 na 6 GHz, kratší dosah a nabídne ztlumení',
        str_contains($ac_f1['action'], 'WPA3') && str_contains($ac_f1['action'], 'kratší dosah')
        && str_contains($ac_f1['action'], 'ztlumte'));
    check_false('Omnia: F1 neslibuje, co zapnout - karta 6 GHz nemá',
        str_contains($ac_f1['action'], 'Přidejte síť na 6 GHz'));

    // F5: information, not a fault. It names the signal, the SNR, the client's
    // generation and the band's noise, and it never offers another band on a
    // card that cannot serve one (N9).
    $ac_f5 = $ac_text('wifi_weak_client');
    check_true('Omnia: F5 jmenuje -75 dBm, odstup 17 dB a Wi-Fi 4',
        str_contains($ac_f5['measured'], '-75 dBm') && str_contains($ac_f5['measured'], 'odstup od šumu 17 dB')
        && str_contains($ac_f5['measured'], 'umí jen Wi-Fi 4'));
    check_true('Omnia: F5 nazve šum -92 dBm v pořádku a mluví o vzdálenosti',
        str_contains($ac_f5['measured'], '-92 dBm') && str_contains($ac_f5['measured'], 'v pořádku')
        && str_contains($ac_f5['measured'], 'o vzdálenost'));
    check_true('Omnia: F5 je podaná jako informace a 6 GHz podle ní nepomůže',
        str_contains($ac_f5['action'], 'informace, ne závada')
        && str_contains($ac_f5['action'], '6 GHz tomuto zařízení nepomůže'));
    check('Omnia: N9 - žádný text F1 ani F5 nenavrhuje zapnout jiné pásmo karty',
        array_values(array_filter([$ac_f1['action'], $ac_f5['action'], $ac_f1['measured'], $ac_f5['measured']],
            fn (string $txt): bool => (bool)preg_match('/(zapn|enable)[^.]{0,40}(2[,.]4|5) ?GHz/i', $txt))), []);
    check_true('Omnia: anglický text F5 je jiný a stejně konkrétní',
        str_contains($ac_text('wifi_weak_client', 'en')['measured'], '17 dB above the noise')
        && $ac_text('wifi_weak_client', 'en')['measured'] !== $ac_f5['measured']);

    // V3 / V4 / V13 / V14: the two thresholds that keep the Monday e-mail from
    // flapping. A share that fell to 0.30 keeps a RUNNING item; the same 0.30
    // never starts one.
    $ac_share = function (float $share) use ($ac_win, $ac_metrics): array {
        $win = $ac_win;
        $win['metrics'] = $ac_metrics;
        foreach ($win['days'] as $day) {
            $win['metrics']['wifi_6e_unserved'][$day] = ['min' => 0, 'avg' => $share, 'max' => 1, 'samples' => 1440];
        }
        return $win;
    };
    $ac_wifi = function (array $win, array $state) use ($ac_details): array {
        $res = bk_rec_rules_wifi(['window' => $win, 'details' => $ac_details,
            'monitor' => ['id' => 6, 'type' => 'openwrt'], 'now' => time()], $state);
        return array_map(fn (array $i): string => (string)$i['id'], $res['items']);
    };
    $ac_active = fn (string $key): array => [$key => ['active' => 1, 'severity' => 'info']];
    check('Omnia: V3 klienti na jiném AP (0,30) běžící F1 neukončí, 0,20 ano',
        [in_array('wifi_6ghz_unserved', $ac_wifi($ac_share(0.30), $ac_active('wifi_6ghz_unserved')), true),
            in_array('wifi_6ghz_unserved', $ac_wifi($ac_share(0.20), $ac_active('wifi_6ghz_unserved')), true)],
        [true, false]);
    check_false('Omnia: V4 jediný večer (0,30) F1 nezačne',
        in_array('wifi_6ghz_unserved', $ac_wifi($ac_share(0.30), []), true));
    // V13 / V14: the real weak-client week. The client sits exactly ON the
    // -75 dBm boundary, so the weekly mean hovers around 0.5 (REAL_FACTS).
    $ac_weak = function (float $mean) use ($ac_win, $ac_metrics): array {
        $win = $ac_win;
        $win['metrics'] = $ac_metrics;
        foreach ($win['days'] as $day) {
            $win['metrics']['wifi_weak_clients'][$day] = ['min' => 0, 'avg' => $mean, 'max' => 1, 'samples' => 1440];
        }
        return $win;
    };
    check('Omnia: V13 týden s průměrem 0,45 drží F5, V14 bez uloženého nálezu nezačne',
        [in_array('wifi_weak_client', $ac_wifi($ac_weak(0.45), $ac_active('wifi_weak_client')), true),
            in_array('wifi_weak_client', $ac_wifi($ac_weak(0.45), []), true),
            in_array('wifi_weak_client', $ac_wifi($ac_weak(0.20), $ac_active('wifi_weak_client')), true)],
        [true, false, false]);

    // V5 / V6: the mute path of a Wi-Fi item. The key is what the API stores
    // and what the engine produces the next week, so both are checked at once.
    $ac_mute_state = ['wifi_6ghz_unserved' => ['muted_at' => '2026-06-01 09:00:00',
        'muted_by' => 'pepe', 'muted_severity' => 'info',
        'mute_reason' => '6 GHz obsluhuje jiný přístupový bod', 'first_seen' => '2026-05-25 09:00:00']];
    $ac_split = bk_router_rec_split($ac_res['items'], $ac_mute_state);
    check('Omnia: V5 ztlumené F1 zmizí ze seznamu a zůstane s důvodem v ztlumených',
        [array_map(fn (array $i): string => (string)$i['id'], $ac_split['muted']),
            in_array('wifi_6ghz_unserved', array_map(fn (array $i): string => (string)$i['id'], $ac_split['items']), true),
            (string)$ac_split['muted'][0]['muteReason']],
        [['wifi_6ghz_unserved'], false, '6 GHz obsluhuje jiný přístupový bod']);
    check('Omnia: klíče Wi-Fi položek projdou kontrolou ztlumení v API',
        array_values(array_filter(array_map(fn (array $i): string => (string)$i['key'], $ac_res['items']),
            fn (string $k): bool => !preg_match('/^[a-z0-9_]{3,40}(:[A-Za-z0-9._:-]{1,39})?$/', $k)
                || !in_array(explode(':', $k, 2)[0], bk_router_rec_thresholds()['rank'], true))), []);
    // V6: a 6 GHz radio of the router's own ends F1 at once - the share is 0
    // by construction, and the rule is EVALUATED, not skipped.
    $ac_with6 = $ac_details;
    $ac_with6['wifi_radios'][] = ['radio' => 'wlan6', 'ssid' => 'Domov 6 GHz', 'mode' => 'ap',
        'band' => '6GHz', 'frequency_mhz' => 5955, 'channel' => 1, 'htmode' => 'HE80',
        'htmodes_supported' => ['HE20', 'HE40', 'HE80'], 'phy_has_6ghz' => true,
        'encryption' => 'wpa2_wpa3', 'encryption_enterprise' => false, 'clients' => 2,
        'clients_caps_known' => 2, 'clients_6ghz_capable' => 2];
    $ac_res6 = $ac_run($ac_with6, $ac_active('wifi_6ghz_unserved'));
    check('Omnia: V6 vlastní rádio na 6 GHz F1 ukončí a nezůstane nevyhodnocené',
        [in_array('wifi_6ghz_unserved', array_map(fn (array $i): string => (string)$i['id'], $ac_res6['items']), true),
            in_array('wifi_6ghz_unserved', $ac_res6['not_evaluated'], true)],
        [false, false]);
    // V11: a week with too little data is "not measured", never "nothing found".
    $ac_short = $ac_win;
    $ac_short['metrics'] = $ac_metrics;
    foreach (array_slice($ac_win['days'], 0, 5) as $ac_day) {
        foreach (array_keys($ac_short['metrics']) as $ac_key) {
            unset($ac_short['metrics'][$ac_key][$ac_day]);
        }
    }
    $ac_res11 = bk_rec_rules_wifi(['window' => $ac_short, 'details' => $ac_details,
        'monitor' => ['id' => 6, 'type' => 'openwrt'], 'now' => time()], []);
    check('Omnia: V11 dva dny dat znamenají „nezměřeno", ne „nic jsme nenašli"',
        [array_map(fn (array $i): string => (string)$i['id'], $ac_res11['items']),
            array_values(array_intersect(['wifi_6ghz_unserved', 'wifi_weak_client'],
                array_values($ac_res11['not_evaluated'])))],
        [[], ['wifi_6ghz_unserved', 'wifi_weak_client']]);
}

// --- Dostupnost v čase, ne v řádcích (W1-B1) ----------------------------------
// Dostupnost bývala „řádky up / všechny řádky". Mlčící agent zapíše jediný
// řádek 'down' a pak nic, takže třídenní výpadek byl jeden řádek z tisíců
// a měsíc pořád ukazoval ~99,99 %. Teď každý řádek platí do dalšího (nejvýš
// 2,5 intervalu) a nepokrytý čas je u agenta výpadek, u aktivní kontroly
// neměřeno.
{
    $ut_now = 1_790_000_000;
    $ut_from = $ut_now - 30 * 86400;
    $ut_rows = [];
    for ($t = $ut_from; $t <= $ut_now - 3 * 86400; $t += 300) {
        $ut_rows[] = [$t, 'up'];
    }
    $ut_iv = bk_uptime_interval(array_column($ut_rows, 0));
    check('interval se čte z vlastních řádků (medián mezer)', $ut_iv, 300);

    $ut_agent = bk_uptime_summary(bk_uptime_segments($ut_rows, $ut_from, $ut_now, $ut_iv, true), $ut_from, $ut_now);
    check_true('27 dní hlášení a 3 dny ticha u agenta: pod 91 %', $ut_agent['pct'] !== null && $ut_agent['pct'] < 91 && $ut_agent['pct'] > 89);
    check_true('ticho agenta je výpadek, ne neměřeno', $ut_agent['silent'] > 3 * 86400 - 1000 && $ut_agent['unmeasured'] === 0);
    check('výpadek v sekundách = ticho + řádky down', $ut_agent['outage'], $ut_agent['silent'] + $ut_agent['down']);

    // cron.php zapíše po padesáti minutách ticha jeden řádek 'down' - v řádcích
    // to byla 1 z 7 777 kontrol (99,99 %), v čase to na výsledku nic nemění.
    $ut_rows_cron = $ut_rows;
    $ut_rows_cron[] = [$ut_now - 3 * 86400 + 3000, 'down'];
    $ut_rows_count = count(array_filter($ut_rows_cron, fn ($r) => $r[1] === 'up')) / count($ut_rows_cron) * 100;
    check_true('starý výpočet po řádcích by ukázal přes 99,9 %', $ut_rows_count > 99.9);
    $ut_cron = bk_uptime_summary(bk_uptime_segments($ut_rows_cron, $ut_from, $ut_now, $ut_iv, true), $ut_from, $ut_now);
    check_true('s řádkem down z cronu pořád pod 91 %', $ut_cron['pct'] < 91);

    $ut_active = bk_uptime_summary(bk_uptime_segments($ut_rows, $ut_from, $ut_now, $ut_iv, false), $ut_from, $ut_now);
    check('aktivní kontrola: když cron neběží, nic se neměřilo - 100 % z naměřeného', $ut_active['pct'], 100.0);
    check_true('a ty tři dny jsou neměřené, ne výpadek', $ut_active['unmeasured'] > 3 * 86400 - 1000 && $ut_active['outage'] === 0);

    check('bez řádků není dostupnost 100, ale null', bk_uptime_summary(bk_uptime_segments([], $ut_from, $ut_now, 300, true), $ut_from, $ut_now)['pct'], null);
    check('agent, o kterém nevíme, že kdy hlásil: ticho je neměřeno', bk_uptime_summary(bk_uptime_segments([], $ut_from, $ut_now, 300, true), $ut_from, $ut_now)['silent'], 0);
    check('agent, který hlásil před oknem a celé okno mlčí: 0 %', bk_uptime_summary(bk_uptime_segments([], $ut_from, $ut_now, 300, true, true), $ut_from, $ut_now)['pct'], 0.0);
    // Poslední řádek před oknem (stav, ve kterém okno začíná) se počítá jen do okna.
    $ut_carry = bk_uptime_summary(bk_uptime_segments([[$ut_from - 100, 'down'], [$ut_from + 200, 'up']], $ut_from, $ut_from + 260, 60, false), $ut_from, $ut_from + 260);
    check('řádek před oknem kryje jen začátek okna', [$ut_carry['down'], $ut_carry['up']], [50, 60]);

    // The monitoring itself stood still: an agent's silence in that time is
    // nobody's outage, and right after it the next report is only on its way.
    $ut_still = array_map(fn (int $t): array => [$t, 'up'], [...range(0, 3000, 300), ...range(7200, 9000, 300)]);
    $ut_sum = function (array $rows, array $stood, int $to = 9000): array {
        $s = bk_uptime_summary(bk_uptime_segments($rows, 0, $to, 300, true, false, $stood), 0, $to);
        return [$s['pct'], $s['silent'], $s['unmeasured']];
    };
    check('hodina bez monitoringu bez zapsané pauzy: výpadek agenta', $ut_sum($ut_still, []), [61.667, 3450, 0]);
    check('se zapsanou pauzou je neměřená', $ut_sum($ut_still, [[3100, 6700]]), [100.0, 0, 3450]);
    check('server, který umřel před ní a nevrátil se, je dole až na tu pauzu',
        $ut_sum(array_slice($ut_still, 0, 11), [[6750, 8000]], 20000), [20.833, 3000 + 11250, 2000]);

    // Výpadek v minutách jsou skutečné minuty, ne počet řádků.
    $ut_min = [];
    for ($i = 0; $i < 60; $i++) {
        $ut_min[] = [$ut_now - 3600 + $i * 60, ($i >= 20 && $i < 30) ? 'down' : 'up'];
    }
    $ut_min_sum = bk_uptime_summary(bk_uptime_segments($ut_min, $ut_now - 3600, $ut_now, 60, false), $ut_now - 3600, $ut_now);
    check('deset minutových řádků down je 600 s výpadku', $ut_min_sum['outage'], 600);
    check('a dostupnost 50 z 60 minut', $ut_min_sum['pct'], 83.333);

    // agent_service, jehož agent zmlkl: cron zapíše 'unknown'. Ten čas je
    // neměřený, ale monitor ze SLA nevypadne - naměřený den v něm zůstane.
    $ut_svc = [];
    for ($t = $ut_now - 2 * 86400; $t < $ut_now - 86400; $t += 60) {
        $ut_svc[] = [$t, 'up'];
    }
    $ut_svc[] = [$ut_now - 86400, 'unknown'];
    $ut_svc_sum = bk_uptime_summary(bk_uptime_segments($ut_svc, $ut_now - 2 * 86400, $ut_now, 60, false), $ut_now - 2 * 86400, $ut_now);
    check('služba s neznámým stavem zůstane v SLA s naměřeným časem', $ut_svc_sum['pct'], 100.0);
    check_true('a neznámý den je neměřený', $ut_svc_sum['unmeasured'] >= 86400 - 150);

    // Údržba stojí mimo zlomek: nesnižuje ani nezvyšuje.
    $ut_maint = bk_uptime_summary(bk_uptime_segments([[$ut_now - 600, 'up'], [$ut_now - 300, 'maintenance']], $ut_now - 600, $ut_now, 300, false), $ut_now - 600, $ut_now);
    check('údržba se do dostupnosti nepočítá', [$ut_maint['pct'], $ut_maint['maintenance']], [100.0, 300]);
    // C-7 / CR-4: degraded time counts as available everywhere, as in the day strip; it stays visible as 'warning'.
    $ut_warn = bk_uptime_summary([[0, 60, 'up'], [60, 120, 'warning']], 0, 120);
    check('warning je dostupnost (C-7), zhoršený čas zůstane vidět zvlášť', [$ut_warn['pct'], $ut_warn['warning'], $ut_warn['outage']], [100.0, 60, 0]);
    check('výpadek dostupnost snižuje, warning ne', bk_uptime_summary([[0, 60, 'down'], [60, 120, 'warning']], 0, 120)['pct'], 50.0);

    check('jedna dlouhá mezera medián nepohne', bk_uptime_interval([0, 60, 120, 180, 180 + 3 * 86400, 180 + 3 * 86400 + 60]), 60);
    check('málo řádků: výchozích 300 s', bk_uptime_interval([0, 60]), 300);
    check('sondy z více míst nezkrátí interval pod minutu', bk_uptime_interval([0, 5, 10, 15, 20]), 60);

    // Úsek přes půlnoc se rozdělí na dva dny a součet sedí.
    $ut_mid = strtotime('2026-09-10 00:00:00');
    $ut_days = bk_uptime_by_day([[$ut_mid - 600, $ut_mid + 1200, 'silent']], $ut_mid - 3600, $ut_mid + 3600);
    check('úsek přes půlnoc: 600 s do prvního dne, 1 200 s do druhého', [$ut_days['2026-09-09']['silent'] ?? null, $ut_days['2026-09-10']['silent'] ?? null], [600, 1200]);
}

// --- The days a report is about ------------------------------------------------
// Months are counted from their first day: "a month back" from the 31st is the
// 1st of the same month. The days summer time begins and ends stay whole days.
{
    $rp_zone = date_default_timezone_get();
    date_default_timezone_set('Europe/Prague');
    $rp = function (int $days, ?string $month, string $now): ?array {
        $p = bk_report_period($days, $month, (int)strtotime($now));
        return $p === null ? null : [$p['from'], $p['to'], $p['days'], $p['closed'], date('Y-m-d H:i:s', $p['start']), date('Y-m-d H:i:s', $p['end'])];
    };
    check('výkaz: posledních 30 dní končí dneškem', $rp(30, null, '2026-12-29 13:00:00'), ['2026-11-30', '2026-12-29', 30, false, '2026-11-30 00:00:00', '2026-12-30 00:00:00']);
    check('výkaz: jeden den je dnešek', $rp(1, null, '2026-12-29 00:00:00'), ['2026-12-29', '2026-12-29', 1, false, '2026-12-29 00:00:00', '2026-12-30 00:00:00']);
    check('výkaz: běžící měsíc končí dneškem', $rp(30, '2026-12', '2026-12-29 13:00:00'), ['2026-12-01', '2026-12-29', 29, false, '2026-12-01 00:00:00', '2026-12-30 00:00:00']);
    check('výkaz: poslední den ještě běží', $rp(30, '2026-12', '2026-12-31 23:59:59'), ['2026-12-01', '2026-12-31', 31, false, '2026-12-01 00:00:00', '2027-01-01 00:00:00']);
    check('výkaz: o půlnoci je měsíc uzavřený', $rp(30, '2026-12', '2027-01-01 00:00:00'), ['2026-12-01', '2026-12-31', 31, true, '2026-12-01 00:00:00', '2027-01-01 00:00:00']);
    check('výkaz: a začíná nový', $rp(30, '2027-01', '2027-01-01 00:00:00'), ['2027-01-01', '2027-01-01', 1, false, '2027-01-01 00:00:00', '2027-01-02 00:00:00']);
    check('výkaz: přestupný únor', $rp(30, '2028-02', '2028-03-31 12:00:00'), ['2028-02-01', '2028-02-29', 29, true, '2028-02-01 00:00:00', '2028-03-01 00:00:00']);
    check('výkaz: měsíc se začátkem a koncem letního času', [$rp(30, '2026-03', '2026-12-29 12:00:00')[2], $rp(30, '2026-10', '2026-12-29 12:00:00')[2], $rp(7, null, '2026-03-30 12:00:00')[0]], [31, 31, '2026-03-24']);
    check('výkaz: co není měsíc nebo ještě nezačal', array_map(fn (string $m) => $rp(30, $m, '2026-12-29 12:00:00'), ['2027-01', '2026-13', '2026-00', '2026-1', '1999-12', 'prosinec', '', "2026-12\n", '2026-12-01']), array_fill(0, 9, null));

    // The digest is of the last whole week or month, whichever day it is built.
    // One of the last seven days, sent on Monday at eight, never told what
    // happened on a Monday later than that.
    $ds = function (string $period, ?string $since, string $now): array {
        $span = bk_digest_span($period, $since === null ? null : (int)strtotime($since), (int)strtotime($now));
        return [date('Y-m-d H:i:s', $span['from']), date('Y-m-d H:i:s', $span['to'])];
    };
    check('souhrn: týden od pondělí do neděle, ať se sestaví kdykoli v tom dalším', array_map(fn (string $now): array => $ds('weekly', '2020-01-01', $now),
        ['2026-12-28 00:00:00', '2026-12-28 08:00:00', '2026-12-30 17:00:00', '2027-01-03 23:59:59']), array_fill(0, 4, ['2026-12-21 00:00:00', '2026-12-28 00:00:00']));
    check('souhrn: týden, ve kterém se mění čas i rok', array_map(fn (string $now): array => $ds('weekly', '2020-01-01', $now),
        ['2026-03-30 08:00:00', '2026-10-26 08:00:00', '2027-01-04 08:00:00']),
        [['2026-03-23 00:00:00', '2026-03-30 00:00:00'], ['2026-10-19 00:00:00', '2026-10-26 00:00:00'], ['2026-12-28 00:00:00', '2027-01-04 00:00:00']]);
    check('souhrn: měsíc od prvního do posledního, ať má dní kolik chce', array_map(fn (string $now): array => $ds('monthly', '2020-01-01', $now),
        ['2027-01-01 08:00:00', '2026-12-31 23:59:59', '2027-03-31 12:00:00', '2028-03-01 00:00:00']),
        [['2026-12-01 00:00:00', '2027-01-01 00:00:00'], ['2026-11-01 00:00:00', '2026-12-01 00:00:00'], ['2027-02-01 00:00:00', '2027-03-01 00:00:00'], ['2028-02-01 00:00:00', '2028-03-01 00:00:00']]);
    check('souhrn: co ještě předtím nikdo nehlídal, z toho je ten běžící', [$ds('weekly', '2026-12-28 00:00:00', '2026-12-30 17:00:00'), $ds('weekly', '2026-12-27 23:59:59', '2026-12-30 17:00:00'),
        $ds('monthly', '2026-12-28 09:00:00', '2026-12-30 17:00:00'), $ds('monthly', '2026-12-28 09:00:00', '2027-01-01 08:00:00'), $ds('weekly', null, '2026-12-30 17:00:00')],
        [['2026-12-28 00:00:00', '2026-12-30 17:00:01'], ['2026-12-21 00:00:00', '2026-12-28 00:00:00'],
         ['2026-12-01 00:00:00', '2026-12-30 17:00:01'], ['2026-12-01 00:00:00', '2027-01-01 00:00:00'], ['2026-12-28 00:00:00', '2026-12-30 17:00:01']]);
    date_default_timezone_set($rp_zone);
}

// --- Zaokrouhlení výpadek neschová ---------------------------------------------
// Den s výpadkem kratším než 43 s (0,05 % dne) se zaokrouhlil na 100,0 a pás
// ukázal červený den s popiskem „100 % dostupnost". Totéž tři desetinná místa
// u třiceti dní: pět sekund výpadku bylo 100,0.
{
    // 1440 minutových kontrol, jedna selže a další přijde za 30 s.
    $pr_day = [];
    for ($i = 0; $i < 1440; $i++) {
        $pr_day[] = [$i * 60, 'up'];
    }
    $pr_day[] = [720 * 60 + 30, 'up'];
    $pr_day[720] = [720 * 60, 'down'];
    usort($pr_day, fn ($a, $b) => $a[0] <=> $b[0]);
    $pr_sum = bk_uptime_summary(bk_uptime_segments($pr_day, 0, 86400, 60, false), 0, 86400);
    check('den s 30 s výpadku: 30 s down', $pr_sum['down'], 30);
    check('den s 30 s výpadku: na jedno desetinné místo 99,9, ne 100', bk_uptime_pct_round($pr_sum['pct'], 1, true), 99.9);
    check('čistý den zůstane 100', bk_uptime_pct_round(100.0, 1), 100.0);
    check('jinak se zaokrouhluje normálně', [bk_uptime_pct_round(57.25, 1), bk_uptime_pct_round(99.94, 1), bk_uptime_pct_round(99.95, 1)], [57.3, 99.9, 99.9]);
    check('selhaná kontrola bez zapsaného času: pod 100', bk_uptime_pct_round(100.0, 1, true), 99.9);
    check('nic neměřeno zůstane null', bk_uptime_pct_round(null, 1, true), null);
    $pr_month = bk_uptime_totals([['up' => 30 * 86400 - 5, 'down' => 5]]);
    check('třicet dní s 5 s výpadku: 99,999, ne 100,0', $pr_month['pct'], 99.999);
    check('třicet dní bez výpadku: 100,0', bk_uptime_totals([['up' => 30 * 86400]])['pct'], 100.0);
}

// --- Chybějící data nikdy nedají 100 % (W1-B3) ----------------------------------
// Tři ze čtyř částí skóre zdraví dávaly za nic plný počet: web nemá cpu/ram/hdd
// (prahy 100), monitor bez časového razítka byl „čerstvý" (100) a latence bez
// měření měla v infra skóre 100. Neměřená část teď vypadne a váhy se přepočtou;
// když se nenaměřilo nic, je výsledek null („nedostatek dat").
if (!defined('BK_DEFAULT_THRESHOLDS')
    && preg_match('/\nconst BK_DEFAULT_THRESHOLDS = [^;]+;/', (string)file_get_contents(__DIR__ . '/../functions.php'), $hs_const)) {
    eval(trim($hs_const[0]));
}
{
    check('latence bez měření: null, ne 100', bk_latency_score(null), null);
    check('rychlá latence dál 100', bk_latency_score(80), 100.0);
    check('infra skóre bez dostupnosti i latence: nedostatek dat', bk_infra_score(null, null, 0, 0, 0), null);
    // 90 % dostupnosti bez latence: (90·0,55 + 100·0,15 + 100·0,10) / 0,80 = 93
    check('infra skóre bez latence se přepočte, nepřičte 100 za latenci', bk_infra_score(90.0, null, 0, 0, 0), 93);
    check('infra skóre se vším naměřeným beze změny', bk_infra_score(100.0, 100, 0, 0, 0), 100);

    // The asset score itself is bk_health_score() now (N-1, the w2m block
    // below keeps these rules: nothing measured = null, a stale check never
    // 100). What stays here are the limits it reads.
    // Výchozí prahy jsou jedny (BK_DEFAULT_THRESHOLDS): RAM 95, disk 90.
    check('výchozí prahy: cpu 90, ram 95, disk 90', BK_DEFAULT_THRESHOLDS, ['cpu' => 90, 'ram' => 95, 'hdd' => 90]);
    $hs_vps = ['id' => 9, 'type' => 'vps', 'status' => 'up', 'cpu_threshold' => null, 'ram_threshold' => null, 'hdd_threshold' => null, 'preset_id' => null];
    check('monitor bez vlastních prahů: null (výchozí doplní až ten, kdo čte)', bk_monitor_thresholds(null, $hs_vps), ['cpu' => null, 'ram' => null, 'hdd' => null]);
    check('práh monitoru přebije výchozí', bk_monitor_thresholds(null, ['hdd_threshold' => 95] + $hs_vps)['hdd'], 95);
}


// --- Veřejná stránka ukazuje vybranou sadu (W1-G3) -------------------------------
// Indexovaná veřejná stránka jmenovala každý server i domácí router. Servery,
// router a služby pod agentem jsou teď mimo ni, dokud je vlastník nezapne;
// weby a herní služby na ní zůstávají. NULL = nikdy nevybráno, rozhoduje typ.
if (!defined('BK_PRIVATE_BY_DEFAULT_TYPES')
    && preg_match('/\nconst BK_PRIVATE_BY_DEFAULT_TYPES = [^;]+;/', (string)file_get_contents(__DIR__ . '/../functions.php'), $pub_const)) {
    eval(trim($pub_const[0]));
}
{
    check_true('web bez volby je veřejný', bk_monitor_is_public(null, 'web'));
    check_true('herní server bez volby je veřejný', bk_monitor_is_public(null, 'minecraft'));
    check_false('server (vps) bez volby veřejný není', bk_monitor_is_public(null, 'vps'));
    check_false('domácí router bez volby veřejný není', bk_monitor_is_public(null, 'openwrt'));
    check_false('služba pod agentem bez volby veřejná není', bk_monitor_is_public(null, 'agent_service'));
    check_false('typ se čte bez ohledu na velikost písmen', bk_monitor_is_public(null, 'OpenWrt'));
    check_true('vlastník může router na stránku dát', bk_monitor_is_public(1, 'openwrt'));
    check_false('a web z ní sundat', bk_monitor_is_public('0', 'web'));
    check_true('prázdná hodnota = nikdy nevybráno, rozhodne typ', bk_monitor_is_public('', 'discord'));
}

// --- Jeden celkový verdikt (W1-B4) ------------------------------------------------
// public_status i odznak říkaly „v pořádku", dokud nic nebylo dole: zhoršený
// monitor, neznámý stav i zastavený sběr dat se tvářily jako vše v pořádku.
{
    $vd = fn (string $status, ?string $checked = '2026-09-23 10:00:00', int $maint = 0): array
        => ['status' => $status, 'last_checked' => $checked, 'maintenance' => $maint];
    check('vše běží a sběr je čerstvý: v pořádku', bk_overall_verdict([$vd('up'), $vd('up')], true)['verdict'], 'healthy');
    check('jeden zhoršený monitor: zhoršeno', bk_overall_verdict([$vd('up'), $vd('warning')], true)['verdict'], 'degraded');
    check('výpadek přebije zhoršení', bk_overall_verdict([$vd('warning'), $vd('down')], true)['verdict'], 'down');
    check('neznámý stav změřeného monitoru: zhoršeno, ne v pořádku', bk_overall_verdict([$vd('up'), $vd('unknown')], true)['verdict'], 'degraded');
    check('údržba: údržba, ne v pořádku', bk_overall_verdict([$vd('up'), $vd('up', null, 1)], true)['verdict'], 'maintenance');
    // Next week's window hid today's outage from the headline and the badge.
    $vd_window = fn (string $status, int $from): array => $vd($status, maint: 1)
        + ['maintenance_start' => date('Y-m-d H:i:s', time() + $from), 'maintenance_end' => date('Y-m-d H:i:s', time() + $from + 3600)];
    check('údržba naplánovaná na později výpadek neschová a z běžícího monitoru údržbu nedělá', array_map(
        fn (array $m): string => bk_overall_verdict([$vd('up'), $m], true)['verdict'],
        [$vd_window('down', 86400), $vd_window('up', 86400), $vd_window('down', -60)]), ['down', 'healthy', 'maintenance']);
    check('zastavený sběr: neznámý, ne v pořádku', bk_overall_verdict([$vd('up')], false)['verdict'], 'unknown');
    check('zastavený sběr výpadek neschová', bk_overall_verdict([$vd('down')], false)['verdict'], 'down');
    check('prázdná sada: neznámý', bk_overall_verdict([], true)['verdict'], 'unknown');
    check('nový monitor bez první kontroly verdikt nekazí', bk_overall_verdict([$vd('up'), $vd('unknown', null)], true)['verdict'], 'healthy');
    check('sada jen z nezměřených monitorů: neznámý', bk_overall_verdict([$vd('unknown', null)], true)['verdict'], 'unknown');
    // cron stamps last_checked on a job on every run, heard or not: one that had
    // not reported yet made the whole page and the badge "degraded".
    check('úloha, která čeká na hlášení, verdikt nekazí, i když ji cron zkontroloval',
        bk_overall_verdict([$vd('up'), ['type' => 'heartbeat'] + $vd('unknown')], true),
        ['verdict' => 'healthy', 'counts' => ['up' => 1, 'down' => 0, 'warning' => 0, 'maintenance' => 0, 'unknown' => 0, 'unmeasured' => 1]]);
    check('typ, který nikdo nekontroluje, verdikt nekazí, i když ho cron orazítkoval',
        bk_overall_verdict([$vd('up'), ['type' => 'dns'] + $vd('unknown')], true)['verdict'], 'healthy');
    check('počty podle stavů',
        bk_overall_verdict([$vd('up'), $vd('down'), $vd('warning'), $vd('unknown'), $vd('unknown', null), $vd('maintenance')], true)['counts'],
        ['up' => 1, 'down' => 1, 'warning' => 1, 'maintenance' => 1, 'unknown' => 1, 'unmeasured' => 1]);
}


// --- Řádky chyb z logu routeru (W1-C3) --------------------------------------------
// Agent 0.1.8 posílá posledních pět chybových řádků, zamaskovaných už na
// routeru. Server masky opakuje (starší nebo cizí agent), drží nejvýš pět
// řádků po 200 znacích a s vypnutým přepínačem monitoru neuloží nic.
{
    check('IPv4 se zamaskuje', bk_mask_log_line('DHCPACK(br-lan) 192.168.1.23 to host'), 'DHCPACK(br-lan) <ipv4> to host');
    check('MAC se zamaskuje', bk_mask_log_line('station aa:bb:cc:dd:ee:0f left'), 'station <mac> left');
    check('IPv6 se zamaskuje', bk_mask_log_line('route to fe80::1c2:3ff:fe44:5566 failed'), 'route to <ipv6> failed');
    check('čas 12:34:56 IPv6 není', bk_mask_log_line('at 12:34:56 retry'), 'at 12:34:56 retry');
    check('e-mail se zamaskuje', bk_mask_log_line('mail for jan.novak@example.com bounced'), 'mail for <email> bounced');
    check('místní jméno se zamaskuje', bk_mask_log_line('lookup nas.lan failed'), 'lookup <host> failed');
    check('dlouhé hex id se zamaskuje', bk_mask_log_line('serial 0123456789abcdef bad'), 'serial <id> bad');
    check('netisknutelný bajt je otazník', bk_mask_log_line("bad\x01byte"), 'bad?byte');
    check('řádek nad 200 znaků se zkrátí a řekne to', strlen(bk_mask_log_line(str_repeat('a ', 150))), 200);
    check_true('a končí třemi tečkami', str_ends_with(bk_mask_log_line(str_repeat('a ', 150)), '...'));

    $ll = bk_sanitize_log_lines([
        ['ts' => 1758600000, 'prog' => 'netifd', 'msg' => 'Interface wan is down', 'count' => 3],
        ['ts' => 'x', 'prog' => 'bad prog!', 'msg' => 'kernel: oops', 'count' => 0],
        ['ts' => 1, 'prog' => 'a', 'msg' => 42],
        'není objekt',
        ['msg' => '   '],
    ]);
    check('položka bez textu a neplatné kusy vypadnou', count($ll), 2);
    check('platná položka projde beze změny', $ll[0], ['ts' => 1758600000, 'prog' => 'netifd', 'msg' => 'Interface wan is down', 'count' => 3]);
    check('neplatný čas, program a počet: null, null, 1', [$ll[1]['ts'], $ll[1]['prog'], $ll[1]['count']], [null, null, 1]);
    check('nejvýš pět řádků', count(bk_sanitize_log_lines(array_fill(0, 9, ['msg' => 'x']))), 5);
    check('prázdný seznam = log přečten, chyba žádná', bk_sanitize_log_lines([]), []);
    check('nečitelný seznam je null', bk_sanitize_log_lines('řádky'), null);
    check('mapa místo seznamu je null', bk_sanitize_log_lines(['a' => ['msg' => 'x']]), null);

    $ld_report = ['log_errors_recent' => [['msg' => 'boom 10.0.0.1']], 'log_window_secs' => 7200, 'log_lines_state' => 'on'];
    check('zapnuto: řádky, okno i stav se uloží',
        bk_log_lines_details($ld_report, true),
        ['log_errors_recent' => [['ts' => null, 'prog' => null, 'msg' => 'boom <ipv4>', 'count' => 1]], 'log_window_secs' => 7200, 'log_lines_state' => 'on']);
    check('vypnuto u monitoru: žádný řádek, stav řekne proč',
        bk_log_lines_details($ld_report, false),
        ['log_errors_recent' => null, 'log_window_secs' => 7200, 'log_lines_state' => 'off_monitor']);
    check('vypnuto na routeru zůstane vypnuto na routeru',
        bk_log_lines_details(['log_errors_recent' => null, 'log_lines_state' => 'off_router'], false)['log_lines_state'], 'off_router');
    check('starší agent bez klíčů nic nezanechá', bk_log_lines_details(['cpu' => 5], true), []);
    check('záporné okno a neznámý stav jsou null',
        bk_log_lines_details(['log_window_secs' => -5, 'log_lines_state' => 'maybe'], true), ['log_window_secs' => null, 'log_lines_state' => null]);
}

// --- Cloudflare Worker locations (cloudflare_colos.php) ----------------------
// Until agents e13a2d4 the Worker put its egress IP's country (US) on every
// colo: "🇺🇸 Mumbai, US". db.php rewrites that history from the server's copy
// of the Worker's map, so the copy must say what the Worker says.
require_once __DIR__ . '/../cloudflare_colos.php';
$cf_worker_file = __DIR__ . '/../../../agents/cloudflare-agent.js';
$cf_worker = is_readable($cf_worker_file) ? (string)file_get_contents($cf_worker_file) : '';
check_true('Worker agents/cloudflare-agent.js je k přečtení (submodul agents)', $cf_worker !== '');
$cf_body = preg_match('/\bconst COLO = \{(.*?)\n\};/s', $cf_worker, $cf_m) ? $cf_m[1] : '';
preg_match_all('/\b([A-Z]{3})\s*:\s*\[\s*[\'"]([^\'"]+)[\'"]\s*,\s*[\'"]([^\'"]*)[\'"]\s*\]/u', $cf_body, $cf_entries, PREG_SET_ORDER);
$cf_js = [];
foreach ($cf_entries as $cf_e) {
    $cf_js[$cf_e[1]] = [$cf_e[2], $cf_e[3]];
}
check('Workerova mapa se celá přečetla (každý kód má město i zemi)', count($cf_js), preg_match_all('/\b[A-Z]{3}\s*:/', $cf_body));
$cf_php = bk_cf_colos();
ksort($cf_js);
ksort($cf_php);
check('mapa kolokací na serveru = COLO ve Workeru', $cf_php, $cf_js);
// The label the server rebuilds is the one the Worker builds.
check_true('Worker skládá místo z města a země kolokace',
    str_contains($cf_worker, "const geo = [city, cc].filter(Boolean).join(', ');")
    && str_contains($cf_worker, '`${countryFlag(cc)} ${geo} (AS13335 Cloudflare)`'));
check_true('Worker kreslí vlajku stejně (dvě regionální písmena, jinak glóbus)',
    str_contains($cf_worker, "if (!code || code.length !== 2) return '🌐';")
    && str_contains($cf_worker, '0x1F1E6 + c.charCodeAt(0) - 65'));
check_true('Worker bez kolokace místo netvrdí, neznámý kód nechá pod glóbem',
    str_contains($cf_worker, "const EDGE_UNKNOWN = '" . BK_CF_EDGE_UNKNOWN . "';")
    && str_contains($cf_worker, 'if (!/^[A-Z]{3}$/.test(colo)) return EDGE_UNKNOWN;')
    && str_contains($cf_worker, "const [city, cc] = COLO[colo] ?? [colo, ''];"));

$cf_city_cc = [];
$cf_bad = [];
foreach ($cf_php as $cf_colo => [$cf_city, $cf_cc]) {
    if (!preg_match('/^[A-Z]{2}$/', $cf_cc) || (isset($cf_city_cc[$cf_city]) && $cf_city_cc[$cf_city] !== $cf_cc)) {
        $cf_bad[] = $cf_colo;
    }
    $cf_city_cc[$cf_city] = $cf_cc;
}
check('každá kolokace má dvoupísmennou zemi a město leží v jedné zemi', $cf_bad, []);

check('vlajka DE', bk_cf_country_flag('DE'), '🇩🇪');
check('vlajka z malých písmen jako ve Workeru', bk_cf_country_flag('us'), '🇺🇸');
check('bez země glóbus', bk_cf_country_flag(''), '🌐');
check('štítek kolokace', bk_cf_location_label('Frankfurt', 'DE'), '🇩🇪 Frankfurt, DE (AS13335 Cloudflare)');
check('neznámá kolokace: kód a glóbus', bk_cf_location_label('XYZ', ''), '🌐 XYZ (AS13335 Cloudflare)');

$cf_cases = [
    // What production showed: the right city, the US next to it.
    '🇺🇸 Mumbai, US (AS13335 Cloudflare)' => '🇮🇳 Mumbai, IN (AS13335 Cloudflare)',
    '🇺🇸 Frankfurt, US (AS13335 Cloudflare)' => '🇩🇪 Frankfurt, DE (AS13335 Cloudflare)',
    '🇺🇸 Zürich, US (AS13335 Cloudflare)' => '🇨🇭 Zürich, CH (AS13335 Cloudflare)',
    // Flag and country disagree either way round.
    '🇩🇪 Frankfurt, US (AS13335 Cloudflare)' => '🇩🇪 Frankfurt, DE (AS13335 Cloudflare)',
    '🇺🇸 Frankfurt, DE (AS13335 Cloudflare)' => '🇩🇪 Frankfurt, DE (AS13335 Cloudflare)',
    // The trace had no country: the city alone under a globe.
    '🌐 Frankfurt (AS13335 Cloudflare)' => '🇩🇪 Frankfurt, DE (AS13335 Cloudflare)',
    // Colos the old map lacked were posted as their code.
    '🇺🇸 TXL, US (AS13335 Cloudflare)' => '🇩🇪 Berlin, DE (AS13335 Cloudflare)',
    '🇺🇸 SLC, US (AS13335 Cloudflare)' => '🇺🇸 Salt Lake City, US (AS13335 Cloudflare)',
    // A code the map does not know: the code under a globe, no country.
    '🇺🇸 XYZ, US (AS13335 Cloudflare)' => '🌐 XYZ (AS13335 Cloudflare)',
    // The trace named no colo: only the egress country, or nothing at all.
    '🇺🇸 US (AS13335 Cloudflare)' => '🌐 Cloudflare Edge (AS13335 Cloudflare)',
    '🇩🇪 DE (AS13335 Cloudflare)' => '🌐 Cloudflare Edge (AS13335 Cloudflare)',
    '🌐  (AS13335 Cloudflare)' => '🌐 Cloudflare Edge (AS13335 Cloudflare)',
    // Left alone: already right, another provider, a city the map does not know.
    '🇺🇸 Seattle, US (AS13335 Cloudflare)' => null,
    '🇺🇸 Washington DC, US (AS13335 Cloudflare)' => null,
    '🇩🇪 Frankfurt am Main, DE (RackNerd, LLC)' => null,
    '🇺🇸 Frankfurt, US (RackNerd, LLC)' => null,
    '🇺🇸 Prague, CZ (AS13335 Cloudflare, Inc.)' => null,
    '🇺🇸 Ashburn, US (AS13335 Cloudflare)' => null,
    '🇺🇸 Ab, US (AS13335 Cloudflare)' => null,
    '🌐 Cloudflare Edge (AS13335 Cloudflare)' => null,
    '🌐 XYZ (AS13335 Cloudflare)' => null,
    'Frankfurt, US (AS13335 Cloudflare)' => null,
    'Main Server' => null,
    '' => null,
];
foreach ($cf_cases as $cf_in => $cf_out) {
    check("opravený štítek: {$cf_in}", bk_cf_corrected_label((string)$cf_in), $cf_out);
}
$cf_again = [];
foreach ($cf_php as $cf_colo => [$cf_city, $cf_cc]) {
    if (bk_cf_corrected_label(bk_cf_location_label($cf_city, $cf_cc)) !== null) {
        $cf_again[] = $cf_colo;
    }
}
foreach ([BK_CF_EDGE_UNKNOWN, bk_cf_location_label('XYZ', '')] as $cf_now) {
    if (bk_cf_corrected_label($cf_now) !== null) {
        $cf_again[] = $cf_now;
    }
}
check('co dnes posílá Worker, zůstane beze změny (oprava je idempotentní)', $cf_again, []);

// --- UX wave 2, server half -------------------------------------------------
// C-7: a strip day says how much of it was measured, and warning is available.
$dc = fn (array $secs): array => bk_uptime_totals([$secs]);
$c = bk_uptime_day_cell(null, null);
check('den bez řádku: nodata, žádné procento', [$c['status'], $c['uptimePct']], ['nodata', null]);
$c = bk_uptime_day_cell($dc(['unmeasured' => 86400]), null);
check('den celý neměřený: nodata s pokrytím 0', [$c['status'], $c['coveragePct']], ['nodata', 0.0]);
$c = bk_uptime_day_cell($dc(['up' => 86400]), ['up' => 288, 'down' => 0, 'warning' => 0]);
check('celý den v pořádku: up, 100 %, pokrytí 100', [$c['status'], $c['uptimePct'], $c['coveragePct']], ['up', 100.0, 100.0]);
$c = bk_uptime_day_cell($dc(['up' => 50400, 'unmeasured' => 36000]), ['up' => 168, 'down' => 0, 'warning' => 0]);
check('14 h z 24 h měřeno: partial, ne zelený den', [$c['status'], $c['coveragePct'], $c['measuredSecs'], $c['expectedSecs']], ['partial', 58.3, 50400, 86400]);
check('a popis říká, kolik se měřilo', [$c['detailKey'], $c['detailArgs']], ['day_partial_detail', [50400, 86400]]);
$c = bk_uptime_day_cell($dc(['up' => 1800]), ['up' => 6, 'down' => 0, 'warning' => 0]);
check('monitor založený večer: celé jeho půlhodina změřená je up', [$c['status'], $c['coveragePct']], ['up', 100.0]);
$c = bk_uptime_day_cell($dc(['up' => 82800, 'warning' => 3600]), ['up' => 276, 'down' => 0, 'warning' => 12]);
check('varování se počítá jako dostupnost, minuty zhoršení zvlášť', [$c['status'], $c['uptimePct'], $c['degradedMin']], ['warning', 100.0, 60]);
$c = bk_uptime_day_cell($dc(['up' => 84600, 'down' => 1800]), ['up' => 282, 'down' => 6, 'warning' => 0]);
check('výpadek: down, 30 min, dostupnost bez něj', [$c['status'], $c['downMin'], $c['uptimePct']], ['down', 30, 97.9]);
$c = bk_uptime_day_cell($dc(['up' => 30000, 'silent' => 7200, 'unmeasured' => 49200]), ['up' => 100, 'down' => 1, 'warning' => 0]);
check('mlčení agenta je výpadek i při děravém dni', [$c['status'], $c['detailKey']], ['down', 'day_silent_detail']);
$c = bk_uptime_day_cell($dc(['up' => 3600, 'maintenance' => 82800]), ['up' => 12, 'down' => 0, 'warning' => 0]);
check('údržba přes většinu dne: maintenance', $c['status'], 'maintenance');
$c = bk_uptime_day_cell(bk_uptime_totals([['up' => 86400]]) + ['approx' => 1], ['up' => 1, 'down' => 0, 'warning' => 0]);
check('den dopočítaný z počtů kontrol: pokrytí neznámé, ne 100', [$c['status'], $c['coveragePct'], $c['expectedSecs']], ['up', null, null]);
// No check rows for a measured day (the log was pruned first): the sentence follows the seconds, never "0 checks".
$c = bk_uptime_day_cell(bk_uptime_totals([['up' => 86400]]), null);
check('den bez řádků kontrol: „Bez výpadku“, ne „Všech 0 kontrol“', [$c['status'], $c['detailKey'], $c['detailArgs']], ['up', 'day_up_time_detail', []]);
$c = bk_uptime_day_cell(bk_uptime_totals([['up' => 84600, 'down' => 1800]]), null);
check('výpadek bez řádků kontrol: délka ze sekund', [$c['status'], $c['detailKey'], $c['detailArgs'][0]], ['down', 'day_down_time_detail', 1800]);
$c = bk_uptime_day_cell(bk_uptime_totals([['up' => 82800, 'warning' => 3600]]), ['up' => 0, 'down' => 0, 'warning' => 0]);
check('zhoršení bez řádků kontrol: délka ze sekund', [$c['status'], $c['detailKey'], $c['detailArgs']], ['warning', 'day_warning_time_detail', [3600]]);

// C-11: one status vocabulary; "unknown" is two different things.
check('down česky', bk_status_label('down', true, 'cs'), ['key' => 'down', 'label' => 'Výpadek', 'tone' => 'down', 'icon' => 'circle-x']);
check('údržba je info, ne OK', [bk_status_label('maintenance', true, 'cs')['label'], bk_status_label('maintenance', true)['tone']], ['Údržba', 'info']);
check('nikdy nehlásil: čeká na data, neutrální', [bk_status_label('unknown', false, 'cs')['label'], bk_status_label('unknown', false)['key'], bk_status_label('unknown', false)['tone']], ['Čeká na data', 'unknown_new', 'neutral']);
check('hlásil a zmlkl: agent mlčí, varování', [bk_status_label('unknown', true, 'cs')['label'], bk_status_label('unknown', true)['tone']], ['Agent mlčí', 'warning']);
check('neví se: strana varování', bk_status_label('unknown', null)['key'], 'unknown_stale');
check('neznámé slovo je unknown, ne OK', bk_status_label('garbage', true)['key'], 'unknown_stale');
check('anglicky', bk_status_label('paused', true, 'en')['label'], 'Paused');
check('velká písmena nevadí', bk_status_label('UP', true, 'cs')['key'], 'up');
// CR-3: cron stamps last_checked on a heartbeat every run - only a ping counts as reporting.
check('heartbeat bez jediného signálu čeká na data (ne „agent mlčí“)',
    bk_monitor_has_reported(['type' => 'heartbeat', 'last_checked' => '2026-09-24 08:00:00', 'last_heartbeat' => null], []), false);
check('heartbeat se signálem hlásil', bk_monitor_has_reported(['type' => 'heartbeat', 'status' => 'up', 'last_checked' => null, 'last_heartbeat' => '2026-09-24 07:59:00'], []), true);
check('a ve stavu, kdy čeká na další, také čeká na data',
    bk_monitor_has_reported(['type' => 'heartbeat', 'status' => 'unknown', 'last_checked' => '2026-09-24 08:00:00', 'last_heartbeat' => '2026-09-24 07:59:00'], []), false);
check('ostatní typy dál podle poslední kontroly', bk_monitor_has_reported(['type' => 'web', 'last_checked' => '2026-09-24 08:00:00'], []), true);
// An old import of services left types that nobody checks. Cron stamps
// last_checked on them all the same, and they read as a silent agent.
check('typ, který nikdo nekontroluje, čeká na data, dokud do něj nehlásí agent',
    [bk_monitor_has_reported(['type' => 'dns', 'last_checked' => '2026-09-24 08:00:00'], []),
        bk_monitor_has_reported(['type' => 'DNS', 'last_checked' => '2026-09-24 08:00:00'], ['agent_last_seen' => 1790000000])], [false, true]);

// charts-06/15: counters as increments, nothing across a reset or a gap in time.
$cp = [[1000, 100], [1060, 110], [1120, 125], [1180, 5], [1240, 20], [5000, 900], [5060, 910]];
check('přírůstky čítače: reset i mezera bez bodu', bk_counter_delta_points($cp), [[1060, 10.0], [1120, 15.0], [1240, 15.0], [5060, 10.0]]);
check('bez časů se chová jako dřív', bk_counter_deltas([1.0, 3.0, null, 4.0, 6.0]), [null, 2.0, null, null, 2.0]);
check('s časy mezera ve čase přeruší řetěz', bk_counter_deltas([1.0, 3.0, 10.0, 12.0], [0, 60, 900, 960]), [null, 2.0, null, 2.0]);
check('prázdná řada', bk_counter_delta_points([]), []);

// v0.1.7: the charts of a long period are written as JSON while their rows are
// read. A counter's own readings are 1000, 1060, 1180 and 1240 here, the row
// between them is of somebody who does not know it.
$sj_rows = [
    ['ts' => 1000, 'cpu' => 5.0, 'ram' => '12.50', 'fw' => 100, 'nikdy' => null],
    ['ts' => 1060, 'cpu' => null, 'ram' => '-13.00', 'fw' => 110, 'nikdy' => null],
    ['ts' => '1120', 'cpu' => 0.25, 'ram' => null, 'fw' => null, 'nikdy' => null],
    ['ts' => 1180, 'cpu' => 0, 'ram' => null, 'fw' => 125, 'nikdy' => null],
    ['ts' => 1240, 'cpu' => null, 'ram' => null, 'fw' => 5, 'nikdy' => null],
];
check('společné časy: sloupec má hodnotu ke každému, null tam, kde nic není',
    bk_series_json($sj_rows, ['cpu', 'ram', 'fw', 'nikdy'], ['fw'], true),
    ['times' => '1000,1060,1120,1180,1240', 'columns' => ['cpu' => '5,null,0.25,0,null', 'ram' => '12.5,-13,null,null,null', 'fw' => 'null,10,null,15,null', 'nikdy' => '']]);
check('bez společných časů nese každá hodnota svůj čas',
    bk_series_json($sj_rows, ['cpu', 'ram', 'fw', 'nikdy'], ['fw'], false),
    ['times' => '', 'columns' => ['cpu' => '[1000,5],[1120,0.25],[1180,0]', 'ram' => '[1000,12.5],[1060,-13]', 'fw' => '[1060,10],[1180,15]', 'nikdy' => '']]);
check('okno bez jediného řádku', bk_series_json([], ['cpu', 'fw'], ['fw'], true), ['times' => '', 'columns' => ['cpu' => '', 'fw' => '']]);
$sj_mixed = array_map(static fn (int $i): array => ['ts' => 1000 + $i * 60 + ($i > 40 ? 7200 : 0), 'fw' => $i % 7 === 3 ? null : ($i * 37) % 90 + $i * 11.13], range(0, 80));
check('počítadlo má stejné přírůstky jako v grafu jedné metriky',
    json_decode('[' . bk_series_json($sj_mixed, ['fw'], ['fw'], false)['columns']['fw'] . ']', true),
    json_decode((string)json_encode(bk_counter_delta_points(array_values(array_map(
        static fn (array $r): array => [$r['ts'], $r['fw']], array_filter($sj_mixed, static fn (array $r): bool => $r['fw'] !== null))))), true));
// A week of a router that reports every minute. Its rows held at once took
// more than two hundred megabytes, and a hosting that allows less answered
// with an error in place of every chart.
$sj_columns = array_map(static fn (int $i): string => "c{$i}", range(1, 99));
$sj_week = static function () use ($sj_columns): Generator {
    for ($i = 0; $i < 10080; $i++) {
        $row = ['ts' => 1766000000 + $i * 60];
        foreach ($sj_columns as $n => $column) {
            $row[$column] = (($i * ($n + 3)) % 1000) / 10;
        }
        yield $row;
    }
};
memory_reset_peak_usage();
$sj_before = memory_get_usage();
$sj_read = bk_series_json($sj_week(), $sj_columns, array_slice($sj_columns, 0, 20), true);
$sj_took = (memory_get_peak_usage() - $sj_before) / 1048576;
check_true('týden routeru se přečte v desítkách megabajtů, ne ve stovkách (' . round($sj_took) . ' MB)', $sj_took < 32);
check('a nic z něj nechybí', [substr_count($sj_read['times'], ','), substr_count($sj_read['columns']['c99'], ','), substr_count($sj_read['columns']['c1'], ',')], [10079, 10079, 10079]);
unset($sj_read, $sj_mixed);

// v0.1.6: an hour or a day of a counter is the sum of its increments. Highest
// minus lowest was all the counter had reached before the restart in it.
check('hodina i den počítadla jsou součet přírůstků, restart uprostřed nepřidá nic',
    bk_counter_sums([1000.0, 1010.0, 1025.0, 5.0, 20.0, 27.0], [0, 60, 120, 180, 240, 300], ['a', 'a', 'a', 'a', 'b', 'b']),
    ['a' => ['sum' => 25.0, 'min' => 10.0, 'max' => 15.0, 'count' => 2], 'b' => ['sum' => 22.0, 'min' => 7.0, 'max' => 15.0, 'count' => 2]]);
check('přírůstek patří tomu, kdo ho přečetl, a hodina bez jediného přírůstku chybí',
    bk_counter_sums([5.0, 9.0], [3540, 3600], ['a', 'b']), ['b' => ['sum' => 4.0, 'min' => 4.0, 'max' => 4.0, 'count' => 1]]);
check('co přibylo během dlouhého ticha, se žádné hodině nepřipíše',
    bk_counter_sums([1.0, 2.0, 3.0, 500.0], [0, 60, 120, 7200], ['a', 'a', 'a', 'c']), ['a' => ['sum' => 2.0, 'min' => 1.0, 'max' => 1.0, 'count' => 2]]);
$cd_row = static fn (string $day, string $key, float $low, float $avg, float $high, int $samples = 1440): array =>
    ['day' => $day, 'metric_key' => $key, 'min_val' => $low, 'avg_val' => $avg, 'max_val' => $high, 'samples' => $samples];
$cd_days = static fn (array $rows): array => array_map(static fn (array $of): array => [date('m-d', $of[0]), $of[1]], bk_counter_day_points($rows));
check('den počítadla je průměrný přírůstek krát počet', $cd_days([$cd_row('2026-12-01', 'fw_dropped_inc', 0, 2.5, 90, 1438)]), [['12-01', 3595.0]]);
check('starý den s restartem uprostřed v grafu chybí, dny kolem něj zůstanou', $cd_days([
    $cd_row('2026-11-01', 'fw_dropped', 100, 150, 200), $cd_row('2026-11-02', 'fw_dropped', 200, 300, 350),
    $cd_row('2026-11-03', 'fw_dropped', 0, 200, 400), $cd_row('2026-11-04', 'fw_dropped', 90, 120, 150), $cd_row('2026-11-05', 'fw_dropped', 150, 200, 260),
]), [['11-01', 100.0], ['11-02', 150.0], ['11-04', 60.0], ['11-05', 110.0]]);
check('první starý den se pozná podle toho druhého', $cd_days([
    $cd_row('2026-11-01', 'fw_dropped', 0, 900, 5000), $cd_row('2026-11-02', 'fw_dropped', 40, 60, 90),
]), [['11-02', 50.0]]);
check('den, který má obojí, platí podle přírůstků', $cd_days([
    $cd_row('2026-11-01', 'fw_dropped', 100, 150, 200), $cd_row('2026-11-02', 'fw_dropped', 0, 150, 900), $cd_row('2026-11-02', 'fw_dropped_inc', 0, 2, 9, 30),
    $cd_row('2026-11-03', 'fw_dropped_inc', 0, 1, 9, 40),
]), [['11-01', 100.0], ['11-02', 60.0], ['11-03', 40.0]]);
check('bez řádků není žádný den', bk_counter_day_points([]), []);

// charts-29: a metric is not correlated with its own family.
check('load 1/5/15 jsou jedna rodina', array_map('bk_metric_family', ['load1', 'load5', 'load15']), ['load', 'load', 'load']);
check('paměť je jedna rodina', array_map('bk_metric_family', ['ram', 'ram_used_mb', 'ram_available_mb']), ['ram', 'ram', 'ram']);
check('iowait má rodinu sám pro sebe', bk_metric_family('iowait'), 'iowait');
check('šum Wi-Fi napříč pásmy', bk_metric_family('wifi_noise_5g'), 'wifi_noise');

// charts-22: every metric has an English name, and a counter says it is an increment.
$en_names = bk_metric_labels_en();
$missing_en = array_values(array_diff(array_keys(bk_metric_column_map()), array_keys($en_names)));
check('každá metrika má anglický název', $missing_en, []);
$stale_en = array_values(array_diff(array_keys($en_names), array_keys(bk_metric_column_map()), ['response_time']));
check('žádný anglický název bez metriky', $stale_en, []);
check('česky zůstává český název', bk_metric_label('cpu', 'Využití CPU', false, 'cs'), 'Využití CPU');
check('anglicky anglický název', bk_metric_label('cpu', 'Využití CPU', false, 'en'), 'CPU usage');
check('čítač česky: přírůstek', bk_metric_label('fw_dropped', 'Firewall - zahozeno', true, 'cs'), 'Firewall - zahozeno (přírůstek)');
check('čítač anglicky: increase', bk_metric_label('fw_dropped', 'Firewall - zahozeno', true, 'en'), 'Firewall - dropped (increase)');
check('latency je odezva', bk_metric_label('latency', 'Doba odezvy (HTTP/Ping)', false, 'en'), 'Response time (HTTP/Ping)');
check('neznámý klíč: český název, nikdy prázdno', bk_metric_label('nic_takoveho', 'Něco', false, 'en'), 'Něco');

// C-3: the previous window's mean, null where too little was measured.
check('průměr bodů', bk_series_mean([[1, 1], [2, 2.5], [3, 4.5]]), 2.667);
check('null body se nepočítají', bk_series_mean([[1, 1], [2, null], [3, 3], [4, 5]]), 3.0);
check('méně než 3 vzorky: null', bk_series_mean([[1, 10], [2, 20]]), null);
check('prázdná řada: null, ne nula', bk_series_mean([]), null);
check('SQL průměr jako řetězec', bk_aggregate_mean('12', '41.23456'), 41.235);
check('SQL bez vzorků: null', bk_aggregate_mean('0', null), null);
check('SQL se 2 vzorky: null', bk_aggregate_mean(2, '7.0'), null);
check('SQL nulový průměr je změřená nula', bk_aggregate_mean(5, '0'), 0.0);

// charts-15: which day an interface's bytes belong to.
check('první čtení je základ, ne dnešní provoz', bk_iface_traffic_booking(null, 5e12, false, null), 0.0);
check('předchozí čtení dnes: celý přírůstek', bk_iface_traffic_booking(1000.0, 5000.0, true, 7200), 4000.0);
check('přes půlnoc krátce: přírůstek se připíše', bk_iface_traffic_booking(1000.0, 1500.0, false, 90), 500.0);
check('přes půlnoc po dlouhé mezeře: nikam', bk_iface_traffic_booking(1000.0, 8e11, false, 3 * 86400), 0.0);
check('restart: jen co se napočítalo od něj', bk_iface_traffic_booking(9000.0, 300.0, true, 60), 300.0);
check('strop dne pro 1 Gbit/s', bk_iface_day_ceiling_bytes(1000.0), 1.08e13);
check('neznámá rychlost: 10 Gbit/s', bk_iface_day_ceiling_bytes(null), 1.08e14);

// C-12: the attention reasons, the same rules as the dashboard used.
$ar = fn (array $m): array => array_map(fn ($r) => $r['kind'] . '/' . $r['severity'], bk_attention_reasons($m));
check('výpadek je kritický', $ar(['status' => 'down', 'has_reported' => true]), ['status_down/critical']);
check('varování je varování', $ar(['status' => 'warning', 'has_reported' => true]), ['status_warning/warning']);
check('agent mlčí je varování', $ar(['status' => 'unknown', 'has_reported' => true]), ['status_unknown_stale/warning']);
check('čeká na data: žádný nález', $ar(['status' => 'unknown', 'has_reported' => false]), []);
check('údržba: žádný nález', $ar(['status' => 'maintenance', 'has_reported' => true]), []);
check('privátní cíl aktivní kontroly', $ar(['status' => 'up', 'type' => 'web', 'target' => 'https://192.168.1.1/']), ['unreachable/warning']);
check('jméno stroje taky, veřejná adresa, číslo Discordu, proces agenta ani prázdný cíl ne', array_map(fn (array $t): array => $ar(['status' => 'up', 'type' => $t[0], 'target' => $t[1]]),
    [['teamspeak', 'donald'], ['teamspeak', 'ts.example.org:8200'], ['discord', '123456789012345678'], ['agent_service', 'ts3server'], ['teamspeak', '']]),
    [['unreachable/warning'], [], [], [], []]);
// The days are rounded down: 0 are the last 24 hours, in which it still holds.
check('certifikát: vypršel kritický, brzy i poslední den varování, daleko nic', [
    $ar(['status' => 'up', 'ssl_days' => -1, 'ssl_alert_days' => 14]),
    $ar(['status' => 'up', 'ssl_days' => 0, 'ssl_alert_days' => 14]),
    $ar(['status' => 'up', 'ssl_days' => 5, 'ssl_alert_days' => 14]),
    $ar(['status' => 'up', 'ssl_days' => 40, 'ssl_alert_days' => 14]),
], [['ssl_expired/critical'], ['ssl_expiring/warning'], ['ssl_expiring/warning'], []]);
check('certifikát: poslední den se neříká „zbývá dní 0"', array_map(
    fn (int $days): ?string => bk_attention_reason_text(bk_attention_reasons(['status' => 'up', 'ssl_days' => $days])[0])['detail'], [1, 0]),
    ['Zbývá dní: 1.', 'Zbývá méně než 24 hodin.']);
check('metrika nad limitem, neměřená nic', $ar(['status' => 'up', 'metrics' => [
    'cpu' => ['value' => 95.2, 'limit' => 90], 'ram' => ['value' => null, 'limit' => 95], 'hdd' => ['value' => 40, 'limit' => 90]]]), ['metric_high/warning']);
check('parametry metriky: jméno, hodnota, limit', bk_attention_reasons(['status' => 'up', 'metrics' => ['hdd' => ['value' => 91.6, 'limit' => 90]]])[0]['params'], ['Disk', 92, 90]);
check('nový agent je informace', $ar(['status' => 'up', 'agent_version' => '0.1.7', 'agent_latest' => '0.1.8']), ['agent_update/info']);
check('aktuální agent nic', $ar(['status' => 'up', 'agent_version' => '0.1.8', 'agent_latest' => '0.1.8']), []);
// Why an agent that updates itself still runs without that version.
$ar_tried = fn (mixed $failed): array => bk_attention_reasons(['status' => 'up', 'agent_version' => '0.1.7', 'agent_latest' => '0.1.8', 'update_failed' => $failed])[0];
$ar_why = fn (string $why): array => ['version' => '0.1.8', 'why' => $why, 'need_kb' => $why === 'space' ? 424 : null, 'free_kb' => $why === 'space' ? 60 : null];
check('nový agent, který se nenainstaloval, řekne proč', array_map(fn (string $why): ?string => bk_attention_reason_text($ar_tried($ar_why($why)))['detail'],
    ['space', 'write', 'download', 'checksum', 'refused']), [
    'Běží verze 0.1.7. Nová verze se na disk nevejde: je potřeba 424 kB a volných je 60 kB. Uvolněte místo, agent to pak do šesti hodin zkusí znovu.',
    'Běží verze 0.1.7. Novou verzi nejde zapsat vedle té staré. Zkontrolujte, jestli se na disk dá zapisovat. Agent to do šesti hodin zkusí znovu.',
    'Běží verze 0.1.7. Novou verzi se nepovedlo stáhnout, agent to do hodiny zkusí znovu.',
    'Běží verze 0.1.7. Nová verze se stáhla poškozená, agent to do hodiny zkusí znovu.',
    'Běží verze 0.1.7. Nová verze tu neobstála: neprošla kontrolou, nebo se z ní nedostalo žádné hlášení. Agent zůstal u staré a čeká na další.']);
check('i anglicky, a je to dál jen informace', [bk_with_email_lang('en', fn (): ?string => bk_attention_reason_text($ar_tried($ar_why('space')))['detail']), $ar_tried($ar_why('space'))['severity']],
    ['Running version 0.1.7. The new version does not fit on the disk: it needs 424 kB and 60 kB are free. Make some room, the agent then tries again within six hours.', 'info']);
check('co o nabízené verzi nic neříká, se nečte', array_map(fn (mixed $failed): array => $ar_tried($failed)['params'], [null, 'space', [], ['version' => '0.1.9'] + $ar_why('write'),
    ['version' => ['0.1.8']] + $ar_why('write'), ['why' => null] + $ar_why('write'), ['why' => 'jinak'] + $ar_why('write'), ['need_kb' => null] + $ar_why('space'), ['free_kb' => -1] + $ar_why('space')]),
    array_fill(0, 9, ['0.1.8', '0.1.7']));
check('červený postřeh je varování, ne kritický', bk_insight_severity(['color' => 'var(--color-red)']), 'warning');
check('žlutý varování', bk_insight_severity(['color' => 'var(--color-yellow)']), 'warning');
check('zelený je informace', bk_insight_severity(['color' => 'var(--color-green)']), 'info');
check('bez barvy informace', bk_insight_severity([]), 'info');

// --- What waits to be updated ----------------------------------------------
// The counts come from the system's own package lists, so the age of the lists
// decides whether they say anything at all. Unknown is null, never 0.
$ou_now = 1766588400;
$ou_day = 86400;
$ou = fn (array $raw, $old = null): ?array => bk_os_updates_read($raw + ['manager' => 'apt', 'pending' => 12, 'security' => 3,
    'listed_at' => $ou_now - 3600, 'auto' => true], $old, $ou_now);
check('agent bez bloku updates: null', bk_os_updates_read(null, null, $ou_now), null);
check('čerstvý seznam: počty jako čísla a od kdy čeká bezpečnostní', $ou(['pending' => '12']),
    ['manager' => 'apt', 'pending' => 12, 'security' => 3, 'listed_at' => $ou_now - 3600, 'auto' => true, 'security_since' => $ou_now]);
check('od kdy čeká drží z minulého hlášení', $ou([], ['security_since' => $ou_now - 5 * $ou_day])['security_since'] ?? null, $ou_now - 5 * $ou_day);
check('nula bezpečnostních počítání ukončí', $ou(['security' => 0], ['security_since' => $ou_now - 5 * $ou_day]),
    ['manager' => 'apt', 'pending' => 12, 'security' => 0, 'listed_at' => $ou_now - 3600, 'auto' => true, 'security_since' => null]);
foreach (['starší než týden' => $ou_now - 8 * $ou_day, 'bez data' => null, 'z příštího měsíce' => $ou_now + 30 * $ou_day] as $ou_label => $ou_at) {
    $ou_got = $ou(['listed_at' => $ou_at, 'security' => 0], ['security_since' => $ou_now - $ou_day]);
    check("seznam {$ou_label}: počty jsou neznámé, ne nula", [$ou_got['pending'], $ou_got['security'], $ou_got['security_since']], [null, null, null]);
}
check('záporný počet není počet', [$ou(['pending' => -1])['pending'] ?? null, $ou(['security' => -1])['security'] ?? null], [null, null]);
check('zapnuto je jen ano nebo ne', array_map(fn ($v) => $ou(['auto' => $v])['auto'] ?? null, [true, 0, '1', 'zapnuto', null]), [true, false, true, null, null]);

$ur_all = fn (array $d, int $seen = 60): array => bk_update_reasons($d + ['agent_last_seen' => $ou_now - $seen], $ou_now);
$ur = fn (array $d, int $seen = 60): array => array_column($ur_all($d, $seen), 'kind');
$ur_os = fn (array $u): array => $ur(['updates' => $u + ['manager' => 'apt', 'pending' => 12, 'security' => 3, 'listed_at' => $ou_now - 3600,
    'auto' => true, 'security_since' => $ou_now - 2 * $ou_day]]);
check('čeká na restart: informace a od kdy', $ur_all(['reboot_required' => true, 'reboot_required_since' => $ou_now - $ou_day]),
    [['kind' => 'reboot_pending', 'severity' => 'info', 'params' => [], 'since' => $ou_now - $ou_day]]);
check('nečeká, nebo se neví: nic', [$ur(['reboot_required' => false]), $ur(['reboot_required' => null]), $ur([])], [[], [], []]);
check('aktualizace se neinstalují samy: jeden řádek, i se starým seznamem',
    [$ur_os(['auto' => false]), $ur_os(['auto' => false, 'listed_at' => $ou_now - 90 * $ou_day, 'pending' => null, 'security' => null])], [['os_updates_off'], ['os_updates_off']]);
check('seznam nikdo neobnovuje', $ur_os(['listed_at' => $ou_now - 8 * $ou_day, 'pending' => null, 'security' => null]), ['os_lists_stale']);
check('instalují se samy: dva dny čekání jsou běžné, devět ne', [$ur_os([]), $ur_os(['security_since' => $ou_now - 9 * $ou_day])], [[], ['os_security_stuck']]);
check('neví se, jestli se instalují samy: bezpečnostní hned, ostatní nic',
    [$ur_os(['auto' => null]), $ur_os(['auto' => null, 'security' => 0]), $ur_os(['auto' => null, 'security' => null])], [['os_security_waiting'], [], []]);
check('balíčky routeru: počet, nula ani neznámo nic, server ne', [
    array_column($ur_all(['agent_type' => 'openwrt', 'upgradable_packages' => 37]), 'params'),
    $ur(['agent_type' => 'openwrt', 'upgradable_packages' => 0]), $ur(['agent_type' => 'openwrt', 'upgradable_packages' => null]),
    $ur(['agent_type' => 'bash', 'upgradable_packages' => 37])], [[[37]], [], [], []]);
$ur_full = ['reboot_required' => true, 'agent_type' => 'openwrt', 'upgradable_packages' => 5, 'updates' => ['auto' => false]];
check('kdo se den neozval, o tom se nic netvrdí', [count($ur($ur_full)), $ur($ur_full, 90000), bk_update_reasons($ur_full, $ou_now)], [3, [], []]);
check('nic z toho není problém', array_values(array_unique(array_column($ur_all($ur_full), 'severity'))), ['info']);

$ur_words = [
    ['kind' => 'reboot_pending', 'params' => []], ['kind' => 'os_updates_off', 'params' => [12, 3, 'apt']], ['kind' => 'os_updates_off', 'params' => [null, null, 'apk']],
    ['kind' => 'os_lists_stale', 'params' => []], ['kind' => 'os_security_waiting', 'params' => [3]], ['kind' => 'os_security_stuck', 'params' => [3]],
    ['kind' => 'router_packages', 'params' => [37]],
];
$ur_text = fn (string $lang): array => bk_with_email_lang($lang, fn () => array_map('bk_attention_reason_text', $ur_words));
check('česky: vypnuté aktualizace s počty a jménem balíčku', $ur_text('cs')[1], ['title' => 'Server si aktualizace neinstaluje sám',
    'detail' => 'Čekající aktualizace: 12. Z toho bezpečnostní: 3. Automaticky je instaluje balíček unattended-upgrades.']);
check('neznámý počet se řekne, neznámý balíček ne', $ur_text('cs')[2]['detail'], 'Kolik aktualizací čeká, nejde zjistit.');
check('nula bezpečnostních se nevypisuje', bk_with_email_lang('cs', fn () => bk_os_updates_off_detail([12, 0, 'pacman'])), 'Čekající aktualizace: 12.');
check('routeru nikdo neradí aktualizovat po balíčcích', $ur_text('cs')[6], ['title' => 'Balíčky s novější verzí: 37',
    'detail' => 'Jen pro přehled. Balíčky ručně neaktualizujte, nové verze přináší aktualizace celého systému.']);
$ur_bad = [];
foreach (['cs', 'en'] as $ur_lang) {
    foreach ($ur_text($ur_lang) as $ur_i => $ur_t) {
        foreach (['title', 'detail'] as $ur_part) {
            $ur_s = (string)$ur_t[$ur_part];
            // A raw key, an unfilled placeholder, or Czech in the English text.
            if ($ur_s === '' || preg_match('/finding_|%/', $ur_s) || ($ur_lang === 'en' && preg_match('/[^\x00-\x7F]/', $ur_s))) {
                $ur_bad[] = "{$ur_lang} {$ur_words[$ur_i]['kind']} {$ur_part}: {$ur_s}";
            }
        }
    }
}
check('každý druh má název i vysvětlení v obou jazycích', $ur_bad, []);

// --- First-run installer (site W1-5): installer.php ------------------------
// Only function definitions and a direct-access guard; db.php is not needed
// for the pure helpers tested here.
require_once __DIR__ . '/../installer.php';
check('SQL: středník v řetězci, v komentáři a v identifikátoru příkaz nerozdělí',
    bk_install_split_sql("-- a; b\nCREATE TABLE `x;y` (a INT); # c; d\nINSERT INTO t VALUES ('1;2', \"it''s; \\\\'x\", 'a\\'b;');\n/* e; f */ SELECT 1;"),
    ["CREATE TABLE `x;y` (a INT)", "INSERT INTO t VALUES ('1;2', \"it''s; \\\\'x\", 'a\\'b;')", 'SELECT 1']);
check('SQL: "--" bez mezery není komentář (MySQL)', bk_install_split_sql("SELECT 1--2;"), ['SELECT 1--2']);
check('SQL: komentář uvnitř příkazu zmizí, hodnoty zůstanou',
    bk_install_split_sql("INSERT INTO t VALUES\n('a', '1'), -- první\n('b', '2');"), ["INSERT INTO t VALUES\n('a', '1'), \n('b', '2')"]);
$in_schema = (string)file_get_contents(__DIR__ . '/../schema.sql');
$in_statements = bk_install_split_sql($in_schema);
// Defaults live in bk_settings_defaults() and the installer stores the
// version after the import: schema.sql is tables and nothing else.
check('schema.sql: každá tabulka, žádný zápis nastavení',
    [count($in_statements), array_values(array_filter($in_statements, fn ($s) => !str_starts_with($s, 'CREATE TABLE')))],
    [preg_match_all('/CREATE TABLE IF NOT EXISTS/', $in_schema), []]);

[$in_cfg, $in_err] = bk_install_validate(['host' => 'localhost', 'port' => '', 'database' => 'user_status', 'user' => 'user_bk', 'password' => '']);
check('prázdný port = 3306, prázdné heslo projde', [$in_err, $in_cfg['port'] ?? null, $in_cfg['password'] ?? null], [null, 3306, '']);
foreach ([
    [['host' => 'db;unix_socket=/x'], 'invalid_host'],
    [['host' => ''], 'invalid_host'],
    [['port' => '70000'], 'invalid_port'],
    [['port' => ['x']], 'invalid_port'],
    [['database' => 'a;b'], 'invalid_database'],
    [['user' => ''], 'invalid_user'],
    [['password' => "a\nb"], 'invalid_password'],
    [['password' => 'heslo_databaze'], 'invalid_password'],
    [['timezone' => 'Mars/Olymp'], 'invalid_timezone'],
    [['timezone' => '+02:00'], 'invalid_timezone'],
    [['timezone' => 'PST'], 'invalid_timezone'],
] as [$in_bad, $in_code]) {
    [, $in_got] = bk_install_validate($in_bad + ['host' => 'db.example.com', 'database' => 'd', 'user' => 'u', 'password' => 'p']);
    check('instalátor odmítne ' . json_encode($in_bad), $in_got, $in_code);
}
// Chromium reports ICU's legacy names. The installer takes exactly what
// date_default_timezone_set() in config.php takes on this PHP - and whether
// that includes the legacy names depends on the PHP, not on us: a bundled
// time zone database has them, a PHP on the system's tzdata only with
// tzdata-legacy installed (Debian and Ubuntu moved the old names there, and the
// CI runner lost them on 21 November 2026 and this check went red).
$in_tz_before = date_default_timezone_get();
foreach (['Asia/Calcutta', 'Europe/Kiev', 'Europe/Kyiv'] as $in_tz) {
    $in_php_takes = @date_default_timezone_set($in_tz);
    [$in_cfg, $in_err] = bk_install_validate(['timezone' => $in_tz, 'host' => 'db.example.com', 'database' => 'd', 'user' => 'u', 'password' => 'p']);
    check('instalátor bere pásmo z Chrome, právě když ho bere PHP: ' . $in_tz, [$in_err, $in_cfg['timezone'] ?? null],
        $in_php_takes ? [null, $in_tz] : ['invalid_timezone', null]);
}
date_default_timezone_set($in_tz_before);
// The canonical name of today is there on every PHP.
check('instalátor přijme Europe/Kyiv vždy', bk_install_validate(['timezone' => 'Europe/Kyiv', 'host' => 'db.example.com', 'database' => 'd', 'user' => 'u', 'password' => 'p'])[1], null);

check('krok: bez configu = config', bk_install_step(false, false, null), 'config');
check('krok: vzorový config, co se nepřipojí = config', bk_install_step(true, true, null), 'config');
check('krok: skutečný config, co se nepřipojí = config_unreachable (výpadek, ne instalace)', bk_install_step(true, false, null), 'config_unreachable');
check('krok: prázdná databáze = schema', bk_install_step(true, false, ['tables' => 0, 'schema' => 'missing', 'users' => 0]), 'schema');
check('krok: schéma bez účtu = account', bk_install_step(true, false, ['tables' => 29, 'schema' => 'ready', 'users' => 0]), 'account');
check('krok: účet existuje = installed (zámek)', bk_install_step(true, false, ['tables' => 29, 'schema' => 'ready', 'users' => 1]), 'installed');
check('krok: počet účtů nejde přečíst = zamčeno', bk_install_step(true, false, ['tables' => null, 'schema' => null, 'users' => null]), 'installed');
check('krok: účty i bez schématu = zamčeno', bk_install_step(true, false, ['tables' => 3, 'schema' => 'missing', 'users' => 2]), 'installed');
// A directory the CI deploy uploads to had a working config.php: one that is
// gone or back to the sample there is a broken deploy, not a first run.
check('krok: složka z CI bez configu = config_unreachable', bk_install_step(false, false, null, true), 'config_unreachable');
check('krok: složka z CI se vzorovým configem = config_unreachable', bk_install_step(true, true, null, true), 'config_unreachable');
check('krok: složka z CI se skutečným configem, co se nepřipojí = config_unreachable', bk_install_step(true, false, null, true), 'config_unreachable');
check('krok: složka z CI s připojenou databází se řídí databází',
    [bk_install_step(true, false, ['tables' => 0, 'schema' => 'missing', 'users' => 0], true),
        bk_install_step(true, false, ['tables' => 29, 'schema' => 'ready', 'users' => 1], true)], ['schema', 'installed']);
// That lock keys off FTP-Deploy-Action's sync state next to installer.php. A
// state-name, a server-dir one level up or another uploader moves or drops the
// file, and the installer there opens again without a sound.
$in_wf = (string)@file_get_contents(__DIR__ . '/../../../.github/workflows/deploy-status.yml');
$in_step = preg_match('~uses: SamKirkland/FTP-Deploy-Action@.*?(?=\n      - |\z)~s', $in_wf, $in_m) ? $in_m[0] : '';
check('krok: CI nahrává apps/status přes FTP-Deploy-Action do public_html/status/, bez state-name',
    [(bool)preg_match('~^\s*local-dir: \./apps/status/$~m', $in_step), (bool)preg_match('~^\s*server-dir: public_html/status/$~m', $in_step),
        (bool)preg_match('~^\s*state-name\s*:~m', $in_wf)], [true, true, false]);
// An upload that broke off leaves new files among old ones. The pages are
// asked then too, only not when nothing was uploaded.
check('krok: stránky se po nahrání zkusí, i když nahrávání skončilo v půlce',
    [preg_match('~\n        id: upload\n        uses: SamKirkland/FTP-Deploy-Action@~', $in_wf),
        preg_match("~\n        if: \\$\{\{ !cancelled\(\) && steps\.upload\.outcome != 'skipped' \}\}\n        run: \|\n(?:          .*\n)*?          php apps/status/tests/run_page_smoke\.php\n~", $in_wf)], [1, 1]);

check('chyba připojení 1045 = access_denied', bk_install_connect_error(new PDOException("SQLSTATE[HY000] [1045] Access denied for user 'u'@'h' (using password: YES)")), ['error' => 'access_denied', 'driverCode' => 1045]);
check('chyba připojení 1049 = unknown_database', bk_install_connect_error(new PDOException('SQLSTATE[HY000] [1049] Unknown database')), ['error' => 'unknown_database', 'driverCode' => 1049]);
check('neznámá chyba = connect_failed', bk_install_connect_error(new PDOException('SQLSTATE[42000]: syntax')), ['error' => 'connect_failed', 'driverCode' => null]);

check('cron: běžná cesta zůstane čitelná', bk_install_cron('/usr/bin/php', '/home/u/public_html/status/'), [
    'schedule' => '* * * * *',
    'command' => '/usr/bin/php -q /home/u/public_html/status/cron.php >/dev/null 2>&1',
    'crontabLine' => '* * * * * /usr/bin/php -q /home/u/public_html/status/cron.php >/dev/null 2>&1',
    'script' => '/home/u/public_html/status/cron.php',
]);
check("cron: mezera a apostrof v cestě se ošetří", bk_install_cron('php', "/home/u/my site's/status")['command'], "php -q '/home/u/my site'\\''s/status/cron.php' >/dev/null 2>&1");
check('cron přes adresu: vedle skriptu, který odpovídá, i s klíčem',
    [bk_install_cron_url_path('/status/api.php', 'abc123'), bk_install_cron_url_path('/monitoring/status/api.php', 'abc123'), bk_install_cron_url_path('/api.php', 'abc123')],
    ['/status/cron.php?key=abc123', '/monitoring/status/cron.php?key=abc123', '/cron.php?key=abc123']);
check('cron přes adresu: ručně zadaný klíč se zakóduje, bez klíče zůstane jen adresa',
    [bk_install_cron_url_path('/status/api.php', 'a&b #1'), bk_install_cron_url_path('/status/api.php', '')],
    ['/status/cron.php?key=a%26b%20%231', '/status/cron.php']);

// The rendered config.php: every value var_export()ed, so no input becomes code.
$in_sample = (string)file_get_contents(__DIR__ . '/../config.sample.php');
$in_evil = "x'); echo 'PWNED'; //\\";
$in_text = bk_install_render_config($in_sample, ['host' => 'db.example.com', 'port' => 3307, 'database' => 'u_bk', 'user' => 'u_bk', 'password' => $in_evil, 'timezone' => 'UTC'], '2026-09-23');
check_true('config: hlavička instalátoru a heslo jako řetězec', is_string($in_text) && str_starts_with($in_text, "<?php\n// Written by the installer")
    && str_contains($in_text, "define('DB_PASS', " . var_export($in_evil, true) . ");") && str_contains($in_text, "define('DB_PORT', 3307);"));
$in_tmp = sys_get_temp_dir() . '/bk_install_cfg_' . bin2hex(random_bytes(4));
file_put_contents($in_tmp . '.php', (string)$in_text);
file_put_contents($in_tmp . '_run.php', "<?php require " . var_export($in_tmp . '.php', true) . "; echo json_encode([DB_HOST, DB_PORT, DB_PASS, TIMEZONE]);");
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($in_tmp . '_run.php') . ' 2>&1', $in_out, $in_rc);
check('config: po načtení drží přesně zadané hodnoty a nic nespustí', [$in_rc, implode("\n", $in_out)], [0, json_encode(['db.example.com', 3307, $in_evil, 'UTC'])]);
@unlink($in_tmp . '.php');
@unlink($in_tmp . '_run.php');
check('config: šablona bez DB_PASS = žádný poloviční soubor', bk_install_render_config(str_replace("define('DB_PASS'", "// define('DB_PASS'", $in_sample), $in_cfg ?? [], 'x'), null);
file_put_contents($in_tmp . '.php', $in_sample);
check_true('config: vzorový soubor se pozná podle zástupného hesla', bk_install_file_is_placeholder($in_tmp . '.php'));
file_put_contents($in_tmp . '.php', (string)$in_text);
check_false('config: skutečný ne', bk_install_file_is_placeholder($in_tmp . '.php'));
@unlink($in_tmp . '.php');

check('SQL: zdvojený apostrof v řetězci a poslední příkaz bez středníku',
    bk_install_split_sql("INSERT INTO t VALUES ('it''s; ok');\nSELECT 2"), ["INSERT INTO t VALUES ('it''s; ok')", 'SELECT 2']);
check('SQL: neukončený komentář spolkne zbytek, nic z něj se nespustí', bk_install_split_sql("SELECT 1; /* never closed; DROP TABLE x;"), ['SELECT 1']);
$in_plain = ['host' => 'db.example.com', 'port' => 3306, 'database' => 'd', 'user' => 'u', 'password' => 'p', 'timezone' => ''];
$in_no_tz = bk_install_render_config($in_sample, $in_plain, 'x');
check_true('config: bez pásma zůstane TIMEZONE ze vzoru', is_string($in_no_tz) && str_contains($in_no_tz, "define('TIMEZONE', 'Europe/Prague');"));
// R239: a template with CRLF line ends failed with "config.sample.php chybí".
$in_crlf = bk_install_render_config(str_replace("\n", "\r\n", $in_sample), $in_plain, 'x');
check_true('config: šablona s CRLF se vyplní, konce řádků zůstanou',
    is_string($in_crlf) && str_contains($in_crlf, "define('DB_HOST', 'db.example.com');\r\n") && !str_contains($in_crlf, "heslo_databaze"));
check('config: define dvakrát nebo šablona bez <?php = žádný soubor', [
    bk_install_render_config($in_sample . "\ndefine('DB_HOST', 'other');\n", $in_plain, 'x'),
    bk_install_render_config(substr($in_sample, strlen("<?php\n")), $in_plain, 'x'),
], [null, null]);

// Input edges: what is trimmed, what is not, and each field's limits.
[$in_cfg, $in_err] = bk_install_validate(['host' => ' db.example.com ', 'port' => 3307, 'database' => ' user_bk$-1 ',
    'user' => ' u_bk ', 'password' => ' p w ', 'timezone' => ' Europe/Prague ']);
check('instalátor ořízne mezery u všeho kromě hesla, port bere i jako číslo z JSON', [$in_err, $in_cfg], [null,
    ['host' => 'db.example.com', 'port' => 3307, 'database' => 'user_bk$-1', 'user' => 'u_bk', 'password' => ' p w ', 'timezone' => 'Europe/Prague']]);
[$in_cfg, $in_err] = bk_install_validate(['host' => 'db.example.com', 'database' => 'd', 'user' => 'u']);
check('chybějící heslo a pásmo jsou prázdné, ne chyba', [$in_err, $in_cfg['password'] ?? null, $in_cfg['timezone'] ?? null], [null, '', '']);
foreach ([
    [['host' => ['db.example.com']], 'invalid_host'],
    [['port' => '0'], 'invalid_port'],
    [['port' => '3306x'], 'invalid_port'],
    [['database' => ''], 'invalid_database'],
    [['database' => str_repeat('d', 65)], 'invalid_database'],
    [['database' => ['d']], 'invalid_database'],
    [['user' => str_repeat('u', 81)], 'invalid_user'],
    [['user' => "u\x7F"], 'invalid_user'],
    [['user' => ['u']], 'invalid_user'],
    [['password' => str_repeat('p', 257)], 'invalid_password'],
    [['password' => 'database_password'], 'invalid_password'],
    [['password' => ['p']], 'invalid_password'],
    [['timezone' => ['UTC']], 'invalid_timezone'],
    [['port' => '65535', 'database' => str_repeat('d', 64), 'user' => str_repeat('u', 80), 'password' => str_repeat('p', 256)], null],
] as [$in_bad, $in_code]) {
    [, $in_got] = bk_install_validate($in_bad + ['host' => 'db.example.com', 'database' => 'd', 'user' => 'u', 'password' => 'p']);
    check('instalátor na hraně ' . substr((string)json_encode($in_bad), 0, 60) . ' = ' . var_export($in_code, true), $in_got, $in_code);
}

// The response JSON is safe in any HTML context: the config text echoes input.
check('JSON instalátoru: <, >, &, apostrof a uvozovky jako \\u, diakritika a lomítka beze změny',
    bk_install_json(['t' => "<b>&'\"č/"]), '{"t":"\u003Cb\u003E\u0026\u0027\u0022č/"}');

// Every error code has its own sentence, in both languages.
$in_src = (string)file_get_contents(__DIR__ . '/../installer.php');
preg_match_all("/^\\s*'([a-z_]+)' => '(install_(?:err_[a-z_]+|config_unwritable))',$/m", $in_src, $in_map);
$in_messages = array_map('bk_install_message', $in_map[1]);
check_true('chybové kódy instalátoru se našly', count($in_map[1]) > 10 && in_array('installer_locked', $in_map[1], true));
check('každý chybový kód má vlastní přeloženou větu', [count(array_unique($in_messages)),
    array_values(array_filter($in_messages, fn ($m) => $m === '' || str_starts_with($m, 'install_')))], [count($in_map[1]), []]);
check('neznámý kód = obecná chyba instalátoru', bk_install_message('no_such_code'), bk_install_message('internal'));
$in_cs = require __DIR__ . '/../lang/cs.php';
$in_en = require __DIR__ . '/../lang/en.php';
check('klíče instalátoru jsou v češtině i v angličtině', [array_values(array_diff($in_map[2], array_keys($in_cs))),
    array_values(array_diff($in_map[2], array_keys($in_en)))], [[], []]);
// A text that English lacks came in Czech and nobody was told.
check('server má každou větu v obou jazycích', [array_keys(array_diff_key($in_cs, $in_en)), array_keys(array_diff_key($in_en, $in_cs))], [[], []]);
// House style: two sentences, or a comma with a conjunction.
check('věty serveru jsou v obou jazycích bez středníků', array_values(preg_grep('/;/', [...array_values($in_cs), ...array_values($in_en)])), []);
$in_unit = '\s?(?:%|GHz|MHz|[kKMGT]B|[kMG]bit|ms|°C|dBm?|V|W)(?![A-Za-z])/u';
$in_metrics = array_column(bk_metric_column_map(), 'label');
check('desetinné místo píší česky čárkou a anglicky tečkou', [count($in_metrics) > 80,
    array_values(preg_grep('/\d\.\d+' . $in_unit, [...array_values($in_cs), ...$in_metrics])),
    array_values(preg_grep('/\d,\d{1,2}' . $in_unit, [...array_values($in_en), ...array_values(bk_metric_labels_en())])),
], [true, [], []]);

// CSRF: the session's token, sent as the header or the form field.
$in_saved = [$_SESSION ?? null, $_POST, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null];
$_SESSION = [];
$_POST = [];
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
check_false('CSRF: bez tokenu v session i v požadavku neprojde', bk_install_csrf_ok());
$in_token = bk_install_csrf_token();
check('CSRF: token je 64 hex znaků, uložený v session a stálý', [preg_match('/^[0-9a-f]{64}$/', $in_token), $_SESSION['csrf_token'] ?? null, bk_install_csrf_token()], [1, $in_token, $in_token]);
check_false('CSRF: požadavek bez tokenu neprojde', bk_install_csrf_ok());
$_SERVER['HTTP_X_CSRF_TOKEN'] = $in_token;
check_true('CSRF: token v hlavičce projde', bk_install_csrf_ok());
$_SERVER['HTTP_X_CSRF_TOKEN'] = str_repeat('0', 64);
check_false('CSRF: cizí token v hlavičce neprojde', bk_install_csrf_ok());
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
$_POST = ['csrf_token' => $in_token];
check_true('CSRF: token z formuláře projde', bk_install_csrf_ok());
$_SESSION = [];
check_false('CSRF: token bez session neprojde', bk_install_csrf_ok());
// Without a JSON body (the CLI has none) the input is the form.
$_POST = ['host' => 'db.example.com', 'port' => '3307'];
check('vstup bez JSON těla = pole formuláře', bk_install_input(), ['host' => 'db.example.com', 'port' => '3307']);

// A connection test against a closed port fails fast and names no password.
bk_test_load_functions(__DIR__ . '/../db.php', ['bk_db_dsn', 'bk_db_already_applied']);
$in_pw = 'Pw-' . bin2hex(random_bytes(6));
$in_conn = ['error' => 'connected'];
$in_conn_msg = '';
try {
    bk_install_connect(['host' => '127.0.0.1', 'port' => 1, 'database' => 'd', 'user' => 'u', 'password' => $in_pw]);
} catch (PDOException $e) {
    $in_conn = bk_install_connect_error($e);
    $in_conn_msg = $e->getMessage();
}
check('připojení na zavřený port = host_unreachable (bez pdo_mysql connect_failed)', $in_conn['error'],
    extension_loaded('pdo_mysql') ? 'host_unreachable' : 'connect_failed');
check_false('a text chyby PDO heslo neobsahuje', str_contains($in_conn_msg, $in_pw));

if (!class_exists('BkInstallFakePdo')) {
    /** A PDOException as PDO raises it for MySQL: SQLSTATE as the code, the MySQL number in errorInfo[1]. */
    final class BkInstallFakePdoError extends PDOException {
        public function __construct(string $state, int $number) {
            parent::__construct("SQLSTATE[{$state}]: [{$number}] simulated");
            $this->code = $state;
            $this->errorInfo = [$state, $number, 'simulated'];
        }
    }

    /**
     * In-memory SQLite that answers chosen statements the way MySQL would:
     * $fail maps an SQL fragment to [SQLSTATE, MySQL error number] to throw,
     * $answer maps a fragment to the one value its query returns instead.
     */
    final class BkInstallFakePdo extends PDO {
        /** @var array<string, array{0: string, 1: int}> */
        public array $fail = [];
        /** @var array<string, string> */
        public array $answer = [];

        public function __construct() {
            parent::__construct('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }

        private function simulate(string $sql): string {
            foreach ($this->fail as $fragment => [$state, $number]) {
                if (str_contains($sql, $fragment)) {
                    throw new BkInstallFakePdoError($state, $number);
                }
            }
            foreach ($this->answer as $fragment => $value) {
                if (str_contains($sql, $fragment)) {
                    return 'SELECT ' . $this->quote($value);
                }
            }
            return $sql;
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
            return parent::query($this->simulate($query), $fetchMode, ...$fetchModeArgs);
        }

        public function exec(string $statement): int|false {
            return parent::exec($this->simulate($statement));
        }
    }
}

// What the database holds decides the step; anything unreadable locks.
$in_fresh = new BkInstallFakePdo();
$in_fresh->answer = ['information_schema.tables' => '0'];
$in_fresh->fail = ['FROM settings' => ['42S02', 1146], 'FROM users' => ['42S02', 1146]];
$in_seen = bk_install_inspect($in_fresh);
check('databáze: prázdná = schéma chybí, 0 účtů, krok schema', [$in_seen, bk_install_step(true, false, $in_seen)],
    [['tables' => 0, 'schema' => 'missing', 'users' => 0], 'schema']);
$in_live = new BkInstallFakePdo();
$in_live->answer = ['information_schema.tables' => '2'];
$in_live->exec('CREATE TABLE settings (key_name TEXT PRIMARY KEY, key_value TEXT)');
$in_live->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, password_hash TEXT)');
$in_seen = bk_install_inspect($in_live);
check('databáze: tabulky bez schema_version = partial, krok schema', [$in_seen, bk_install_step(true, false, $in_seen)],
    [['tables' => 2, 'schema' => 'partial', 'users' => 0], 'schema']);
$in_live->exec("INSERT INTO settings VALUES ('schema_version', '')");
check('databáze: prázdná schema_version je pořád partial', bk_install_inspect($in_live)['schema'], 'partial');
$in_live->exec("UPDATE settings SET key_value = '42' WHERE key_name = 'schema_version'");
$in_seen = bk_install_inspect($in_live);
check('databáze: schema_version zapsaná = ready, krok account', [$in_seen, bk_install_step(true, false, $in_seen)],
    [['tables' => 2, 'schema' => 'ready', 'users' => 0], 'account']);
$in_live->exec("INSERT INTO users (id, role, password_hash) VALUES (1, 'admin', 'jeho heslo'), (2, 'viewer', 'jeho heslo')");
$in_seen = bk_install_inspect($in_live);
check('databáze: dva účty = installed', [$in_seen['users'], bk_install_step(true, false, $in_seen)], [2, 'installed']);
// MySQL's "SELECT command denied" (1142) is not a missing table. The fake
// has no information_schema, so the table count (only a hint) is null too.
$in_denied = new BkInstallFakePdo();
$in_denied->fail = ['FROM settings' => ['42000', 1142], 'FROM users' => ['42000', 1142]];
$in_seen = bk_install_inspect($in_denied);
check('databáze: SELECT zakázán (ne chybějící tabulka) = nic nevíme a instalátor se zamkne', [$in_seen, bk_install_step(true, false, $in_seen)],
    [['tables' => null, 'schema' => null, 'users' => null], 'installed']);

// A table without our columns is another application's. One that is missing is ours to make.
check('databáze: cizí je tabulka bez našich sloupců, ne ta, která chybí nebo se nedá číst', array_map(function (array $fail): ?string {
    $db = new BkInstallFakePdo();
    $db->fail = $fail;
    return bk_install_foreign_table($db);
}, [
    ['FROM users' => ['42S02', 1146], 'FROM settings' => ['42S02', 1146], 'FROM monitors' => ['42S22', 1054]],
    ['FROM users' => ['42S22', 1054]], ['FROM settings' => ['42S22', 1054]],
    ['FROM users' => ['42S02', 1146], 'FROM settings' => ['42S02', 1146], 'FROM monitors' => ['42S02', 1146]], ['FROM users' => ['42000', 1142]],
]), ['monitors', 'users', 'settings', null, null]);

// An administrator is whoever the users table says, not the session.
$_SESSION = ['admin_logged_in' => true, 'admin_id' => 1, 'admin_password_mark' => bk_password_mark('jeho heslo')];
check_false('admin: bez databáze ne', bk_install_is_admin(null));
check_false('admin: databáze bez tabulky users ne',
    bk_install_is_admin(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION])));
check_true('admin: účet s rolí admin ano', bk_install_is_admin($in_live));
$_SESSION['admin_id'] = 2;
check_false('admin: session sesazeného admina ne', bk_install_is_admin($in_live));
$_SESSION = ['admin_logged_in' => true, 'admin_id' => 1, 'admin_password_mark' => bk_password_mark('starší heslo')];
check_false('admin: session přihlášená starším heslem ne', bk_install_is_admin($in_live));
unset($_SESSION['admin_password_mark']);
check_false('admin: ani session, o které se neví, jakým heslem', bk_install_is_admin($in_live));
$_SESSION = ['admin_id' => 1, 'admin_password_mark' => bk_password_mark('jeho heslo')];
check_false('admin: bez přihlášení ne', bk_install_is_admin($in_live));
if ($in_saved[0] === null) {
    unset($_SESSION);
} else {
    $_SESSION = $in_saved[0];
}
$_POST = $in_saved[1];
if ($in_saved[2] !== null) {
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $in_saved[2];
}

// schema.sql import: "already exists" is what a re-run produces and is
// skipped; any other error stops at its statement and goes to the log only.
$in_imp = new BkInstallFakePdo();
$in_imp->fail = ['dup_1050' => ['42S01', 1050], 'dup_1060' => ['42S21', 1060], 'dup_1061' => ['42000', 1061],
    'dup_1062' => ['23000', 1062], 'dup_1826' => ['HY000', 1826], 'gone_1146' => ['42S02', 1146]];
$in_res = bk_install_import_schema($in_imp, "CREATE TABLE a (x INT);\nSELECT 'dup_1050';\nSELECT 'dup_1060';\nSELECT 'dup_1061';\n"
    . "SELECT 'dup_1062';\nSELECT 'dup_1826';\nINSERT INTO a VALUES (7);");
check('import: chyby "už existuje" přeskočí a doběhne', [$in_res, (int)$in_imp->query('SELECT COUNT(*) FROM a')->fetchColumn()],
    [['ok' => true, 'executed' => 7, 'total' => 7], 1]);
$in_log = (string)tempnam(sys_get_temp_dir(), 'bk_inst_log');
$in_log_prev = ini_set('error_log', $in_log);
$in_res = bk_install_import_schema($in_imp, "CREATE TABLE b (x INT);\nSELECT 'gone_1146';\nINSERT INTO b VALUES (1);");
ini_set('error_log', (string)$in_log_prev);
check('import: jiná chyba zastaví import na čísle příkazu', [$in_res, (int)$in_imp->query('SELECT COUNT(*) FROM b')->fetchColumn()],
    [['ok' => false, 'executed' => 1, 'total' => 3, 'statement' => 2, 'driverCode' => 1146], 0]);
check_true('a text chyby MySQL jde jen do logu serveru', str_contains((string)file_get_contents($in_log), '[installer] schema.sql statement 2 failed'));
@unlink($in_log);

// The migrations (migrations.php) count the same errors as done, except a
// duplicate row: 1062 there is a UNIQUE index the data breaks. Any other
// error is logged with its step and reported, and the steps after it still
// run; db.php stores schema_version only when nothing is reported.
bk_test_load_functions(__DIR__ . '/../migrations.php', ['bk_schema_migrations', 'bk_schema_migrate',
    'bk_data_fixes', 'bk_data_fixes_apply', 'bk_cf_relabel_location_history']);
$mg_pdo = new BkInstallFakePdo();
$mg_pdo->fail = $in_imp->fail;
$mg_rows = fn (): int => (int)$mg_pdo->query('SELECT COUNT(*) FROM m')->fetchColumn();
$mg_log = (string)tempnam(sys_get_temp_dir(), 'bk_migr_log');
$mg_log_prev = ini_set('error_log', $mg_log);
$mg_done = bk_schema_migrate($mg_pdo, [
    'CREATE TABLE m (x INT)', "SELECT 'dup_1050'", "SELECT 'dup_1060'", "SELECT 'dup_1061'", "SELECT 'dup_1826'",
    'zápis' => static function (PDO $pdo): void { $pdo->exec('INSERT INTO m VALUES (1)'); },
    'hotový krok PHP' => static function (PDO $pdo): void { $pdo->exec("SELECT 'dup_1061'"); },
]);
$mg_done_rows = $mg_rows();
$mg_failed = bk_schema_migrate($mg_pdo, [
    "SELECT 'gone_1146'",
    'INSERT INTO m VALUES (2)',
    'krok PHP' => static function (PDO $pdo): void { $pdo->exec("SELECT 'gone_1146'"); },
    'INSERT INTO m VALUES (3)',
]);
// What MySQL answers a unique index over two equal rows.
$mg_pdo->fail['CREATE UNIQUE INDEX u'] = ['23000', 1062];
$mg_dup_row = bk_schema_migrate($mg_pdo, ['CREATE UNIQUE INDEX u ON m (x)']);
ini_set('error_log', (string)$mg_log_prev);
$mg_logged = (string)file_get_contents($mg_log);
@unlink($mg_log);
check('migrace: "už existuje" (1050/1060/1061/1826) je hotové, kroky SQL i PHP proběhnou a nic se nenahlásí',
    [$mg_done, $mg_done_rows], [[], 1]);
check('migrace: duplicitní řádek (1062) hotový není, unikátní index nad porušenými daty chybí doopravdy', [
    $mg_dup_row, str_contains($mg_logged, '[db] migration 1 of 1 failed (CREATE UNIQUE INDEX u ON m (x)): SQLSTATE[23000]'),
], [[1], true]);
check('migrace: skutečná chyba se nahlásí číslem kroku a kroky za ní přesto proběhnou', [$mg_failed, $mg_rows()], [[1, 3], 3]);
check_true('migrace: chyba jde do logu s krokem, jeho příkazem nebo jménem a textem MySQL',
    str_contains($mg_logged, "[db] migration 1 of 4 failed (SELECT 'gone_1146'): SQLSTATE[42S02]")
    && str_contains($mg_logged, '[db] migration 3 of 4 failed (krok PHP): SQLSTATE[42S02]'));
check_false('migrace: hotové kroky v logu nejsou', str_contains($mg_logged, 'dup_'));
$mg_thrown = null;
try {
    bk_schema_migrate($mg_pdo, ['chyba kódu' => static function (PDO $pdo): void { throw new RuntimeException('bug'); }]);
} catch (RuntimeException $e) {
    $mg_thrown = $e->getMessage();
}
check('migrace: jinou výjimku než PDOException runner nespolkne', $mg_thrown, 'bug');
$mg_steps = bk_schema_migrations();
$mg_sql = array_values(array_filter($mg_steps, 'is_string'));
check('seznam migrací: krok je příkaz SQL, nebo funkce se jménem do logu',
    count(array_filter($mg_steps, fn ($step, $key) => is_string($step) || ($step instanceof Closure && is_string($key)), ARRAY_FILTER_USE_BOTH)),
    count($mg_steps));
check('seznam migrací: žádný příkaz se neopakuje (dvojí MODIFY status je pryč)', count(array_unique($mg_sql)), count($mg_sql));

check('poslední krok migrací spouští jednorázové opravy dat', array_key_last($mg_steps), 'one-time data fixes');

// A deploy uploads db.php and migrations.php one after the other, and db.php
// requires migrations.php before it compares the versions. db.php up to r022
// declared the Cloudflare relabel itself: under that name in migrations.php,
// every request due to migrate between the two uploads died on the
// redeclaration. Here that db.php's declaration, then the new list.
$mg_mixed = sys_get_temp_dir() . '/bk_mixed_upload_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($mg_mixed, "<?php\nfunction bk_cf_fix_location_history(PDO \$pdo): int { return 0; }\nrequire_once "
    . var_export(realpath(__DIR__ . '/../migrations.php'), true) . ";\necho 'ok';\n");
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($mg_mixed) . ' 2>&1', $mg_mixed_out, $mg_mixed_rc);
@unlink($mg_mixed);
check('migrations.php se načte i vedle db.php r022: žádná funkce dvakrát', [$mg_mixed_rc, $mg_mixed_out], [0, ['ok']]);

// One-time data fixes (M28): the last step runs each fix the database has not
// had and keeps its id, so a fix that ran never runs again on a later bump. A
// failed one is logged with its id and left out of the record, the fixes
// after it still run, and its error fails the step.
$df_list = bk_data_fixes();
check('seznam oprav dat: každá má textové id a je funkcí, převod cpanel je v něm', [
    count(array_filter(array_keys($df_list), 'is_string')), count(array_filter($df_list, fn ($f) => $f instanceof Closure)),
    isset($df_list['cpanel-monitors-to-web']),
], [count($df_list), count($df_list), true]);
$df_pdo = new BkInstallFakePdo();
$df_pdo->exec('CREATE TABLE r (id TEXT)');
$df_fix = fn (string $id): Closure => static function (PDO $pdo) use ($id): void { $pdo->exec("INSERT INTO r VALUES ('{$id}')"); };
$df_log = (string)tempnam(sys_get_temp_dir(), 'bk_fix_log');
$df_log_prev = ini_set('error_log', $df_log);
$df_first = bk_data_fixes_apply($df_pdo, ['a' => $df_fix('a'), 'b' => $df_fix('b')], []);
$df_again = bk_data_fixes_apply($df_pdo, ['a' => $df_fix('a'), 'b' => $df_fix('b'), 'c' => $df_fix('c')], $df_first['applied']);
$df_pdo->fail["INSERT INTO r VALUES ('e')"] = ['42S22', 1054];
$df_failed = bk_data_fixes_apply($df_pdo, ['d' => $df_fix('d'), 'e' => $df_fix('e'), 'f' => $df_fix('f')], ['a', 'b', 'c']);
ini_set('error_log', (string)$df_log_prev);
$df_logged = (string)file_get_contents($df_log);
@unlink($df_log);
check('opravy dat: každá proběhne jednou a záznam drží jejich id v pořadí',
    [$df_first, $df_again], [['applied' => ['a', 'b'], 'error' => null], ['applied' => ['a', 'b', 'c'], 'error' => null]]);
check('opravy dat: chybná se nezapíše, ty za ní přesto proběhnou a chyba se vrátí', [
    $df_failed['applied'], $df_failed['error'] instanceof PDOException, $df_pdo->query('SELECT id FROM r')->fetchAll(PDO::FETCH_COLUMN),
], [['a', 'b', 'c', 'd', 'f'], true, ['a', 'b', 'c', 'd', 'f']]);
check_true('a do logu jde s id a textem databáze', str_contains($df_logged, '[db] data fix e failed: SQLSTATE[42S22]'));

// The type cpanel is retired (D7): a cpanel monitor becomes a web check of
// its host, the address it had goes to cpanel_stats_url; other types stay.
$df_cp = new BkInstallFakePdo();
$df_cp->exec('CREATE TABLE monitors (id INTEGER PRIMARY KEY, type TEXT, target TEXT, cpanel_stats_url TEXT)');
$df_cp->exec("INSERT INTO monitors VALUES (1, 'cpanel', 'https://hosting.example.test/cpanel_stats.php?key=k1', NULL),
    (2, 'web', 'https://web.example.test', NULL), (3, 'cpanel', 'http://plain.example.test:2082/s.php', 'https://old.example.test/s.php')");
$df_list['cpanel-monitors-to-web']($df_cp);
check('oprava cpanel: web hostitele s adresou exportéru v cpanel_stats_url, jiný typ beze změny',
    $df_cp->query('SELECT id, type, target, cpanel_stats_url FROM monitors ORDER BY id')->fetchAll(PDO::FETCH_NUM), [
        [1, 'web', 'https://hosting.example.test', 'https://hosting.example.test/cpanel_stats.php?key=k1'],
        [2, 'web', 'https://web.example.test', null],
        [3, 'web', 'http://plain.example.test', 'http://plain.example.test:2082/s.php'],
    ]);

// Nothing serialises the list: a request running it at the same time can
// give a monitor its asset between this run's SELECT and its UPDATE (here a
// trigger on this run's INSERT). The monitor keeps that asset and the one
// made here is deleted, so no asset is left without a monitor.
$df_as = new BkInstallFakePdo();
$df_as->exec('CREATE TABLE assets (id INTEGER PRIMARY KEY, name TEXT)');
$df_as->exec('CREATE TABLE monitors (id INTEGER PRIMARY KEY, name TEXT, asset_id INTEGER)');
$df_as->exec("INSERT INTO monitors VALUES (1, 'web', NULL), (2, 'db', NULL)");
$df_as->exec("INSERT INTO assets VALUES (900, 'web (other request)')");
$df_as->exec('CREATE TRIGGER other_request AFTER INSERT ON assets BEGIN
    UPDATE monitors SET asset_id = 900 WHERE id = 1 AND asset_id IS NULL; END');
$df_list['one-asset-per-monitor']($df_as);
check('oprava assetů: monitor si nechá asset souběžného běhu, nový se smaže, žádný nezůstane bez monitoru', [
    $df_as->query('SELECT m.id, a.name FROM monitors m JOIN assets a ON a.id = m.asset_id ORDER BY m.id')->fetchAll(PDO::FETCH_NUM),
    (int)$df_as->query('SELECT COUNT(*) FROM assets WHERE id NOT IN (SELECT asset_id FROM monitors WHERE asset_id IS NOT NULL)')->fetchColumn(),
], [[[1, 'web (other request)'], [2, 'db']], 0]);

// The number of the LTE cell leaves the last report of a router, everything
// else in it stays.
$df_lte = new BkInstallFakePdo();
$df_lte->exec('CREATE TABLE monitors (id INTEGER PRIMARY KEY, last_details TEXT)');
$df_lte->prepare('INSERT INTO monitors VALUES (1, ?), (2, ?), (3, ?), (4, NULL)')
    ->execute(['{"lte_pci":123,"lte_cell_id":"1234567","ssid":"Kůň","load1":0.1}', '{"lte_pci":7}', '{"lte_cell_id":']);
$df_list['lte-cell-id-forgotten']($df_lte);
check('oprava LTE: číslo buňky zmizí a zbytek hlášení zůstane, jak byl', $df_lte->query('SELECT last_details FROM monitors ORDER BY id')->fetchAll(PDO::FETCH_COLUMN),
    ['{"lte_pci":123,"ssid":"Kůň","load1":0.1}', '{"lte_pci":7}', '{"lte_cell_id":', null]);

// Whoever switched every channel of a monitor off must not start hearing
// about it from a chat linked later. Everybody else will.
$df_tg = new BkInstallFakePdo();
$df_tg->exec('CREATE TABLE user_subscriptions (monitor_id INTEGER, email_notifications INTEGER, sms_notifications INTEGER, whatsapp_notifications INTEGER, telegram_notifications INTEGER)');
$df_tg->exec('INSERT INTO user_subscriptions VALUES (1, 0, 0, 0, NULL), (2, 1, 0, 0, NULL), (3, NULL, 0, 0, NULL), (4, 0, 0, 0, 1)');
$df_list['telegram-quiet-where-all-is-off']($df_tg);
check('oprava odběrů: kde je vypnuté všechno, mlčí i Telegram, jinde o něm nic neříkají',
    $df_tg->query('SELECT telegram_notifications FROM user_subscriptions ORDER BY monitor_id')->fetchAll(PDO::FETCH_COLUMN), [0, null, null, 1]);

// The Cloudflare relabel only rewrites data. Like the named foreign key, its
// error is logged and fails nothing: counted as a failed step, a checked_from
// that is not utf8mb4 (1253 on the COLLATE) kept the version behind for good,
// although every schema step was done. It counts as run.
$mg_cf = new BkInstallFakePdo();
$mg_cf->fail = ['COLLATE utf8mb4_bin' => ['42000', 1253]];
$mg_log = (string)tempnam(sys_get_temp_dir(), 'bk_migr_log');
$mg_log_prev = ini_set('error_log', $mg_log);
$mg_cf_run = bk_data_fixes_apply($mg_cf, ['cloudflare-location-history' => $df_list['cloudflare-location-history']], []);
ini_set('error_log', (string)$mg_log_prev);
$mg_logged = (string)file_get_contents($mg_log);
@unlink($mg_log);
check('oprava dat: chyba přepisu míst Cloudflare jde do logu a nic neshodí', [
    $mg_cf_run, str_contains($mg_logged, '[db] data fix: the Cloudflare location history was not rewritten: SQLSTATE[42000]'),
], [['applied' => ['cloudflare-location-history'], 'error' => null], true]);

// A failed run is kept with its version and time (schema_migrations_failed),
// and for 10 minutes no request runs the list again. A record for another
// version, or one that does not read, holds nothing back.
bk_test_load_functions(__DIR__ . '/../db.php', ['bk_schema_failure', 'bk_schema_migrations_due']);
$mg_record = (string)json_encode(['version' => 'v2', 'at' => 1000, 'retry' => 1600, 'steps' => [3, 7]]);
$mg_failure = bk_schema_failure($mg_record, 'v2');
check('migrace: neúspěšný běh se přečte s časem, dalším pokusem a kroky', $mg_failure, ['at' => 1000, 'retry' => 1600, 'steps' => [3, 7]]);
check('migrace: do dalšího pokusu seznam neběží, od něj ano', [
    bk_schema_migrations_due($mg_failure, 1000), bk_schema_migrations_due($mg_failure, 1599), bk_schema_migrations_due($mg_failure, 1600),
], [false, false, true]);
check_true('migrace: hodiny vrácené před selhání nečekají', bk_schema_migrations_due($mg_failure, 999));
check('migrace: záznam pro jinou verzi, nečitelný, s časem jako text nebo žádný nic nedrží', [
    bk_schema_failure($mg_record, 'v3'), bk_schema_failure('{', 'v2'), bk_schema_failure(null, 'v2'),
    bk_schema_failure((string)json_encode(['version' => 'v2', 'at' => '1000', 'retry' => 1600]), 'v2'),
    bk_schema_migrations_due(null, 1000),
], [null, null, null, null, true]);

check('cron: pod CLI je PHP binárka ta, která běží', bk_install_php_cli(), ['path' => PHP_BINARY, 'found' => true]);
$in_req = bk_install_requirements(dirname(__DIR__));
check('požadavky: verze PHP testů vyhoví, formulář dostane čtyři rozšíření jako ano/ne',
    [$in_req['php'], $in_req['phpOk'], array_keys($in_req['extensions']), array_filter($in_req['extensions'], 'is_bool') === $in_req['extensions']],
    [PHP_VERSION, true, ['pdo_mysql', 'curl', 'mbstring', 'openssl'], true]);
// FTP programs leave out what they do not show, and everything works without it.
$in_hidden = [];
foreach (['', 'uploads/'] as $in_sub) {
    foreach (glob(__DIR__ . '/../' . $in_sub . '.?*') ?: [] as $in_file) {
        if (is_file($in_file) && !in_array(basename($in_file), ['.gitignore', '.DS_Store', '.ftp-deploy-sync-state.json'], true)) {
            $in_hidden[] = $in_sub . basename($in_file);
        }
    }
}
check('skryté soubory: hlídá se každý, který v balíčku je', BK_INSTALL_HIDDEN_FILES, $in_hidden);
check('požadavky: v úplné složce žádný nechybí', $in_req['missingFiles'], []);

// Putting config.php in place: one rename, never over a real config.
$in_dir = sys_get_temp_dir() . '/bk_install_dir_' . bin2hex(random_bytes(4));
mkdir($in_dir, 0755);
$in_path = $in_dir . '/config.php';
check('požadavky: prázdné složce chybí skryté soubory všechny', bk_install_requirements($in_dir)['missingFiles'], BK_INSTALL_HIDDEN_FILES);
check_true('zápis: do zapisovatelné složky jde', bk_install_can_write($in_dir));
$in_new = "<?php // new\n";
$in_res = bk_install_write_config($in_dir, $in_new);
clearstatcache();
check('zápis: nový config.php, práva 0640, žádný .tmp', [$in_res, (string)@file_get_contents($in_path), fileperms($in_path) & 0777, glob($in_dir . '/*.tmp')],
    ['written', $in_new, 0640, []]);
check('zápis: skutečný config.php zůstane, jak je', [bk_install_write_config($in_dir, 'x'), (string)file_get_contents($in_path)], ['exists', $in_new]);
file_put_contents($in_path, $in_sample);
clearstatcache();
check('zápis: vzorový config.php se nahradí', [bk_install_write_config($in_dir, (string)$in_text), (string)file_get_contents($in_path) === $in_text], ['written', true]);
if (!(function_exists('posix_geteuid') && posix_geteuid() === 0)) {
    // Read-only directory (the host's choice): a writable placeholder is
    // overwritten in place, otherwise the app gets the text for copying.
    file_put_contents($in_path, $in_sample);
    chmod($in_dir, 0555);
    clearstatcache();
    check('zápis: složka jen pro čtení, vzorový config.php zapisovatelný = přepíše se na místě',
        [bk_install_can_write($in_dir), bk_install_write_config($in_dir, (string)$in_text), (string)file_get_contents($in_path) === $in_text, glob($in_dir . '/*.tmp')],
        [true, 'written', true, []]);
    chmod($in_dir, 0755);
    unlink($in_path);
    chmod($in_dir, 0555);
    clearstatcache();
    check('zápis: složka jen pro čtení bez config.php = unwritable', [bk_install_can_write($in_dir), bk_install_write_config($in_dir, 'x'), file_exists($in_path)],
        [false, 'unwritable', false]);
    chmod($in_dir, 0755);
    file_put_contents($in_path, $in_sample);
    chmod($in_path, 0444);
    chmod($in_dir, 0555);
    clearstatcache();
    check('zápis: ani složka, ani vzorový config.php = unwritable, soubor beze změny',
        [bk_install_can_write($in_dir), bk_install_write_config($in_dir, 'x'), (string)file_get_contents($in_path) === $in_sample], [false, 'unwritable', true]);
    chmod($in_dir, 0755);
    chmod($in_path, 0644);
} else {
    echo "  (přeskočeno: pod rootem nejde složku zamknout proti zápisu)\n";
}
@unlink($in_path);
@rmdir($in_dir);

// --- UX wave 2 on main (w2m), server: health score, tips, flags ---------------
// N-1: the health score counts only what was measured; an unmeasured part
// drops out and the rest renormalises, too little data is null ("—").
// CR-9b: the tips join the findings feed without repeating a reason.
// Public page flags: the country comes from the label, never a guess.
foreach (['BK_HEALTH_FORMULA_VERSION', 'BK_HEALTH_MIN_COMPONENTS', 'BK_HEALTH_AVAILABILITY_DAYS', 'BK_HEALTH_ALERT_COST'] as $hs_name) {
    if (!defined($hs_name) && preg_match('/\nconst ' . $hs_name . ' = [^;]+;/', (string)file_get_contents(__DIR__ . '/../functions.php'), $hs_c)) {
        eval(trim($hs_c[0]));
    }
}
foreach (['BK_HEALTH_COMPONENTS', 'BK_HEALTH_ROUTER_LATCHES', 'BK_HEALTH_MACHINE_LISTS'] as $hs_name) {
    if (!defined($hs_name) && preg_match('/\nconst ' . $hs_name . ' = \[\n.*?\n\];/s', (string)file_get_contents(__DIR__ . '/../functions.php'), $hs_c)) {
        eval(trim($hs_c[0]));
    }
}
{
    $hs_full = ['availability' => 100.0, 'latency_ms' => 20.0, 'latency_kind' => 'wan',
        'alerts' => [], 'age_secs' => 30, 'cadence_secs' => 60,
        'cpu_pct' => 10.0, 'cpu_limit' => 90.0, 'ram_pct' => 20.0, 'ram_limit' => 95.0,
        'disk_pct' => 30.0, 'disk_limit' => 90.0, 'smart_failed' => false,
        'cpu_temp_c' => 50.0, 'disk_temp_c' => 40.0, 'disk_temp_limit' => 70.0];
    $hs = bk_health_score($hs_full);
    check('zdraví: vše změřené a v pořádku = 100, dobré, váha 100, 7 složek, žádná srážka',
        [$hs['score'], $hs['grade'], $hs['measuredWeight'], $hs['measuredComponents'], $hs['formulaVersion'], $hs['deductions']], [100, 'good', 100, 7, 1, []]);
    $hs_pts = fn (array $in, string $key) => array_column(bk_health_score($in)['components'], 'points', 'key')[$key] ?? 'chybí';

    // --- curves and their bounds --------------------------------------------
    check('zdraví: 99,9 % dostupnosti = 98 bodů, 95 % = 0, pod 95 % dál 0, nad 100 % jen 100',
        [$hs_pts(['availability' => 99.9] + $hs_full, 'availability'), $hs_pts(['availability' => 95.0] + $hs_full, 'availability'),
         $hs_pts(['availability' => 40.0] + $hs_full, 'availability'), $hs_pts(['availability' => 100.4] + $hs_full, 'availability')], [98, 0, 0, 100]);
    check('zdraví: WAN 30 ms plný počet, 300 ms nula, 165 ms polovina, 2 s dál nula',
        [$hs_pts(['latency_ms' => 30.0] + $hs_full, 'latency'), $hs_pts(['latency_ms' => 300.0] + $hs_full, 'latency'),
         $hs_pts(['latency_ms' => 165.0] + $hs_full, 'latency'), $hs_pts(['latency_ms' => 2000.0] + $hs_full, 'latency')], [100, 0, 50, 0]);
    check('zdraví: kontrola z hostingu má vlastní křivku (300 ms plný počet, 3 s nula)',
        [$hs_pts(['latency_ms' => 300.0, 'latency_kind' => 'check'] + $hs_full, 'latency'), $hs_pts(['latency_ms' => 3000.0, 'latency_kind' => 'check'] + $hs_full, 'latency')], [100, 0]);
    check('zdraví: záporná odezva není měření',
        array_column(bk_health_score(['latency_ms' => -5.0] + $hs_full)['components'], null, 'key')['latency']['points'], null);
    check('zdraví: CPU do 65 °C plný počet (práh tipu), 90 °C nula, 77,5 °C polovina',
        [$hs_pts(['cpu_temp_c' => 65.0] + $hs_full, 'temperature'), $hs_pts(['cpu_temp_c' => 90.0] + $hs_full, 'temperature'), $hs_pts(['cpu_temp_c' => 77.5] + $hs_full, 'temperature')], [100, 0, 50]);
    check('zdraví: disk podle limitu své třídy (SSD 67 z 70 °C = 30, NVMe 67 z 80 = 100, rotační 55 z 60 = 50)',
        [$hs_pts(['disk_temp_c' => 67.0] + $hs_full, 'temperature'), $hs_pts(['disk_temp_c' => 67.0, 'disk_temp_limit' => 80.0] + $hs_full, 'temperature'),
         $hs_pts(['disk_temp_c' => 55.0, 'disk_temp_limit' => 60.0] + $hs_full, 'temperature')], [30, 100, 50]);
    check('zdraví: CPU 20 bodů pod limitem plný počet, na limitu nula, RAM 85 z 95 polovina',
        [$hs_pts(['cpu_pct' => 70.0] + $hs_full, 'cpu_ram'), $hs_pts(['cpu_pct' => 90.0] + $hs_full, 'cpu_ram'), $hs_pts(['ram_pct' => 85.0] + $hs_full, 'cpu_ram')], [100, 0, 50]);
    check('zdraví: disk se selhaným SMART = 0 i s volným místem', $hs_pts(['smart_failed' => true] + $hs_full, 'disk'), 0);
    $hs_warn = ['kind' => 'status_warning', 'severity' => 'warning', 'params' => []];
    $hs_crit = ['kind' => 'status_down', 'severity' => 'critical', 'params' => []];
    check('zdraví: kritické upozornění 50 bodů, s třemi varováními nula (ne záporně), info nic nestojí',
        [$hs_pts(['alerts' => [$hs_crit]] + $hs_full, 'alerts'), $hs_pts(['alerts' => [$hs_crit, $hs_warn, $hs_warn, $hs_warn]] + $hs_full, 'alerts'),
         $hs_pts(['alerts' => [['kind' => 'agent_update', 'severity' => 'info', 'params' => []]]] + $hs_full, 'alerts')], [50, 0, 100]);
    check('zdraví: čerstvost 3 intervaly plná, 10 intervalů polovina, dál nula',
        [$hs_pts(['age_secs' => 180] + $hs_full, 'freshness'), $hs_pts(['age_secs' => 181] + $hs_full, 'freshness'), $hs_pts(['age_secs' => 600] + $hs_full, 'freshness'), $hs_pts(['age_secs' => 601] + $hs_full, 'freshness')],
        [100, 50, 50, 0]);
    check('zdraví: skóre zůstává v 0-100 i při nejhorším', bk_health_score(['availability' => 0.0, 'latency_ms' => 9000.0, 'alerts' => [$hs_crit, $hs_crit, $hs_crit],
        'age_secs' => 99999, 'cadence_secs' => 60, 'cpu_pct' => 100.0, 'smart_failed' => true, 'cpu_temp_c' => 120.0])['score'], 0);

    // --- named deductions ------------------------------------------------------
    // CPU 71 °C: (90 - 71) / 25 = 76 points; 24 lost x 10/100 = 2.4 of the score.
    $hs = bk_health_score(['cpu_temp_c' => 71.0] + $hs_full);
    check('zdraví: srážka se jmenuje (teplota CPU 71 °C nad 65 °C = -2,4)', [$hs['score'], $hs['deductions']],
        [98, [['component' => 'temperature', 'kind' => 'cpu_temp_high', 'params' => [], 'points' => 2.4, 'value' => 71.0, 'limit' => 65.0, 'unit' => '°C']]]);
    // CPU 80 % (50 b.) beats RAM 80 % (75 b.): only CPU is named, 50 x 15/100.
    $hs = bk_health_score(['cpu_pct' => 80.0, 'ram_pct' => 80.0] + $hs_full);
    check('zdraví: u horšího ze dvou čtení se jmenuje jen to, které rozhodlo',
        array_map(fn ($d) => [$d['kind'], $d['points'], $d['limit']], $hs['deductions']), [['cpu_high', 7.5, 70.0]]);
    $hs = bk_health_score(['smart_failed' => true] + $hs_full);
    check('zdraví: selhaný SMART je srážka celé složky disku', array_map(fn ($d) => [$d['kind'], $d['points']], $hs['deductions']), [['smart_failed', 10.0]]);
    // Three criticals = 150 of a 100-point component: each keeps a third.
    $hs = bk_health_score(['alerts' => [$hs_crit, ['kind' => 'wan_lost', 'severity' => 'critical', 'params' => []], ['kind' => 'ssl_expired', 'severity' => 'critical', 'params' => []]]] + $hs_full);
    check('zdraví: tři kritická upozornění si rozdělí jen váhu složky (3 x 5,0 = 15)',
        [array_column($hs['deductions'], 'points'), array_sum(array_column($hs['deductions'], 'points'))], [[5.0, 5.0, 5.0], 15.0]);
    // availability 99 % (-6), WAN 165 ms (-5), one warning (-3), CPU 80 % (-7.5),
    // CPU 71 °C (-2.4): 100 - 23.9 = 76.1.
    $hs_mix = ['availability' => 99.0, 'latency_ms' => 165.0, 'alerts' => [$hs_warn], 'cpu_pct' => 80.0, 'cpu_temp_c' => 71.0] + $hs_full;
    $hs = bk_health_score($hs_mix);
    check('zdraví: srážky od největší, s vlastními čísly',
        array_map(fn ($d) => [$d['kind'], $d['points']], $hs['deductions']),
        [['cpu_high', 7.5], ['availability_low', 6.0], ['latency_high', 5.0], ['status_warning', 3.0], ['cpu_temp_high', 2.4]]);
    check('zdraví: jmenované srážky dávají dohromady 100 minus skóre před zaokrouhlením (76,1)',
        [$hs['score'], round(array_sum(array_column($hs['deductions'], 'points')), 1)], [76, 23.9]);
    check('zdraví: a srážky složek taky', round(array_sum(array_map(fn ($c) => (float)($c['deduction'] ?? 0), $hs['components'])), 1), 23.9);
    // 99.99 %: 99.8 points, 0.2 lost x 30/100 = 0.06 - below what the ring shows.
    check('zdraví: srážka pod 0,1 bodu se vynechá', [bk_health_score(['availability' => 99.99] + $hs_full)['score'], bk_health_score(['availability' => 99.99] + $hs_full)['deductions']], [100, []]);
    check('zdraví: srážka dostupnosti nese okno 7 dní', array_values(array_filter($hs['deductions'], fn ($d) => $d['kind'] === 'availability_low'))[0]['params'] ?? null, [7]);

    // --- renormalisation, missing data, minimum -------------------------------
    // A website: no hardware. 99 % (80 b.), 300 ms (100), no alert, fresh:
    // (80·30 + 100·10 + 100·15 + 100·10) / 65 = 90,8 -> 91.
    $hs_web = ['availability' => 99.0, 'latency_ms' => 300.0, 'latency_kind' => 'check',
        'alerts' => [], 'age_secs' => 60, 'cadence_secs' => 300];
    $hs = bk_health_score($hs_web);
    check('zdraví: web bez hardwaru se přepočte jen ze změřeného', [$hs['score'], $hs['measuredWeight'], $hs['measuredComponents']], [91, 65, 4]);
    check('zdraví: přepočtená srážka dostupnosti (20 · 30 / 65 = 9,2)', array_map(fn ($d) => [$d['kind'], $d['points']], $hs['deductions']), [['availability_low', 9.2]]);
    $hs_hw = array_filter($hs['components'], fn ($c) => in_array($c['key'], ['cpu_ram', 'disk', 'temperature'], true));
    check('zdraví: neměřená část má body i srážku null, ne 100 a 0',
        [array_values(array_unique(array_column($hs_hw, 'points'))), array_values(array_unique(array_column($hs_hw, 'deduction')))], [[null], [null]]);
    check('zdraví: bez dostupnosti žádné skóre, i když zbytek měří', bk_health_score(['availability' => null] + $hs_full)['score'], null);
    check('zdraví: dostupnost a jedna další složka je málo dat (null, bez srážek)',
        [bk_health_score(['availability' => 90.0, 'age_secs' => 10, 'cadence_secs' => 60])['score'], bk_health_score(['availability' => 90.0, 'age_secs' => 10, 'cadence_secs' => 60])['deductions']], [null, []]);
    check('zdraví: dostupnost a dvě další složky už stačí',
        bk_health_score(['availability' => 100.0, 'age_secs' => 10, 'cadence_secs' => 60, 'alerts' => []])['score'], 100);
    check('zdraví: nic neměřeno = null, ne 100', [bk_health_score([])['score'], bk_health_score([])['grade'], bk_health_score([])['measuredComponents']], [null, null, 0]);
    $hs_pub = bk_health_score(['public' => true] + $hs_full);
    check('zdraví veřejně: bez teplot, disků a CPU/RAM', array_column($hs_pub['components'], 'key'), ['availability', 'latency', 'alerts', 'freshness']);
    $hs_pub = bk_health_score(['public' => true, 'disk_temp_c' => 69.0, 'cpu_pct' => 89.0] + $hs_full);
    check('zdraví veřejně: horký disk ani plné CPU skóre nesníží ani nejmenují', [$hs_pub['score'], $hs_pub['deductions']], [100, []]);
    check('zdraví: stupně na hranicích (90 dobré, 89 a 70 slušné, 69 špatné, bez skóre nic)',
        [bk_health_grade(90), bk_health_grade(89), bk_health_grade(70), bk_health_grade(69), bk_health_grade(null)], ['good', 'fair', 'fair', 'poor', null]);

    // --- inputs from a stored monitor -----------------------------------------
    $hs_now = 1_800_000_000;
    $hs_lim = ['cpu' => 90, 'ram' => 95, 'hdd' => 90];
    $hs_router = ['id' => 5, 'type' => 'openwrt', 'status' => 'up', 'target' => 'router', 'last_checked' => date('Y-m-d H:i:s', $hs_now - 30)];
    $hs_det = ['agent_last_seen' => $hs_now - 20, 'cpu' => 12, 'ram' => 40, 'hdd' => 50, 'temperature' => 55,
        'storage_disks' => [['smart' => ['state' => 'ok', 'passed' => true, 'temperature_c' => 41]], ['smart' => ['state' => 'ok', 'passed' => true, 'temperature_c' => 67]],
            ['transport' => 'nvme', 'smart' => ['state' => 'ok', 'passed' => true, 'temperature_c' => 75]]]];
    $hs_in = bk_health_inputs($hs_router, $hs_det, 99.95, ['avg' => 14.0, 'n' => 50], $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: router měří WAN, rozhoduje disk nejblíž limitu své třídy (SSD 67/70, ne NVMe 75/80), čerstvost z agenta',
        [$hs_in['latency_kind'], $hs_in['latency_ms'], $hs_in['disk_temp_c'], $hs_in['disk_temp_limit'], $hs_in['smart_failed'], $hs_in['age_secs'], $hs_in['cadence_secs'], $hs_in['alerts']],
        ['wan', 14.0, 67.0, 70.0, false, 20, 60, []]);
    // CORR-2: a VPS agent reports every five minutes (the install cron), a
    // router every minute; 4 min 10 s after its report a VPS is on time.
    $hs_late = ['last_checked' => date('Y-m-d H:i:s', $hs_now - 250)];
    $hs_vps = bk_health_inputs(['type' => 'vps'] + $hs_late + $hs_router, ['agent_last_seen' => $hs_now - 250] + $hs_det, 100.0, null, $hs_lim, 14, $hs_now, false);
    $hs_rtr = bk_health_inputs($hs_late + $hs_router, ['agent_last_seen' => $hs_now - 250] + $hs_det, 100.0, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: agent VPS hlásí po 5 min, router po minutě (250 s je u VPS včas, u routeru ne)',
        [$hs_vps['cadence_secs'], in_array('stale', array_column(bk_health_score($hs_vps)['deductions'], 'kind'), true),
         $hs_rtr['cadence_secs'], in_array('stale', array_column(bk_health_score($hs_rtr)['deductions'], 'kind'), true)],
        [300, false, 60, true]);
    $hs_in = bk_health_inputs($hs_router, ['storage_disks' => [['rotational' => true, 'smart' => ['passed' => true, 'temperature_c' => 58]], ['smart' => ['passed' => true, 'temperature_c' => 67]]]] + $hs_det, 99.95, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: rotační disk 58 °C (limit 60) je blíž limitu než SSD 67 (limit 70)', [$hs_in['disk_temp_c'], $hs_in['disk_temp_limit']], [58.0, 60.0]);
    // A sleeping disk has its last reading in every report. Its verdict holds, its temperature does not.
    $hs_sleeper = fn (int $ago): array => bk_health_inputs($hs_router, ['storage_disks' => [
        ['rotational' => true, 'smart' => ['passed' => false, 'temperature_c' => 61, 'checked_at' => $hs_now - $ago]],
        ['smart' => ['passed' => true, 'temperature_c' => 41, 'checked_at' => $hs_now - 60]]]] + $hs_det, 99.95, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: teplota disku platí den od čtení, selhaný SMART pořád',
        array_map(fn (int $ago): array => [$hs_sleeper($ago)['disk_temp_c'], $hs_sleeper($ago)['smart_failed']], [86400, 86401]), [[61.0, true], [41.0, true]]);
    // By an attribute too: such a disk still says PASSED, and it counted as a good one.
    $hs_quiet = fn (array $smart): ?bool => bk_health_inputs($hs_router, ['storage_disks' => [['smart' => $smart]]] + $hs_det, 99.95, null, $hs_lim, 14, $hs_now, false)['smart_failed'];
    check('zdraví: disk selhávající podle atributu je vadný, i když přestal odpovídat',
        array_map(fn (string $s): ?bool => $hs_quiet(['state' => $s, 'passed' => true, 'exit_bits' => 0x10]), ['failing', 'stuck', 'error', 'standby']), [true, true, true, true]);
    check('zdraví: dobrý disk zůstává dobrý', $hs_quiet(['state' => 'ok', 'passed' => true, 'exit_bits' => 0]), false);
    $hs_in = bk_health_inputs(['type' => 'web', 'status' => 'unknown', 'last_checked' => null] + $hs_router, [], null, ['avg' => 80.0, 'n' => 1], $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: monitor, který se nikdy neozval, nemá upozornění, čerstvost ani odezvu z jednoho čtení',
        [$hs_in['alerts'], $hs_in['age_secs'], $hs_in['latency_ms'], $hs_in['latency_kind']], [null, null, null, 'check']);
    check('zdraví: takový monitor nemá skóre, ne 100', bk_health_score($hs_in)['score'], null);
    $hs_in = bk_health_inputs(['type' => 'web', 'status' => 'up', 'target' => 'https://example.org', 'last_checked' => date('Y-m-d H:i:s', $hs_now - 7200)] + $hs_router, [], 100.0, null, $hs_lim, 14, $hs_now, false);
    // availability 100, alerts 100, freshness 0: (3000 + 1500) / 55 = 81.8.
    check('zdraví: web s poslední kontrolou před dvěma hodinami nedostane 100 (čerstvost 0)',
        [bk_health_score($hs_in)['score'], array_map(fn ($d) => [$d['kind'], $d['points']], bk_health_score($hs_in)['deductions'])], [82, [['stale', 18.2]]]);
    // The last check that reached it counted nine days, and it has been down for six.
    $hs_in = bk_health_inputs(['status' => 'down'] + $hs_router, ['ssl_days_remaining' => 9, 'ssl_valid_to' => date('c', $hs_now + 3 * 86400 + 60)] + $hs_det, 99.0, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: výpadek je kritický, certifikát za 3 dny varování (se dny)',
        array_map(fn ($a) => [$a['kind'], $a['severity'], $a['params']], $hs_in['alerts']), [['status_down', 'critical', []], ['ssl_expiring', 'warning', [3]]]);
    $hs_in = bk_health_inputs($hs_router, $hs_det, 99.0, null, $hs_lim, 14, $hs_now, false, 2);
    check('zdraví/vstupy: otevřený incident běžícího monitoru je jedno varování (i dva incidenty)',
        array_map(fn ($a) => [$a['kind'], $a['severity']], $hs_in['alerts']), [['incident_open', 'warning']]);
    $hs_in = bk_health_inputs(['status' => 'down'] + $hs_router, $hs_det, 99.0, null, $hs_lim, 14, $hs_now, false, 1);
    check('zdraví/vstupy: incident padlého monitoru se nepočítá dvakrát', array_column($hs_in['alerts'], 'kind'), ['status_down']);
    $hs_latched = ['wan_alert_sent' => true, 'conntrack_full_sent' => true, 'dns_resolver_alert_sent' => false] + $hs_det;
    $hs_in = bk_health_inputs($hs_router, $hs_latched, 99.0, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: západky routeru (WAN bez internetu kritická, plná tabulka spojení varování)',
        array_map(fn ($a) => [$a['kind'], $a['severity']], $hs_in['alerts']), [['wan_lost', 'critical'], ['conntrack_full', 'warning']]);
    $hs_in = bk_health_inputs($hs_router, $hs_latched, 99.0, null, $hs_lim, 14, $hs_now, true);
    check('zdraví/vstupy: veřejně žádné vnitřnosti routeru', $hs_in['alerts'], []);
    // What a server's report was told for: one problem for each list, with the names.
    $hs_told = ['since' => $hs_now - 900, 'told' => true];
    $hs_server = ['services_failed' => ['nginx' => $hs_told, 'redis' => ['told' => false] + $hs_told],
        'fs_readonly' => ['/data' => $hs_told],
        'units_failed' => ['old.service' => ['told' => null, 'gone' => null] + $hs_told, 'backup.service' => ['gone' => null] + $hs_told,
            'new.service' => ['told' => false, 'gone' => null] + $hs_told, 'over.service' => ['gone' => $hs_now - 60] + $hs_told]] + $hs_det;
    $hs_vps_up = ['type' => 'vps'] + $hs_router;
    $hs_in = bk_health_inputs($hs_vps_up, $hs_server, 100.0, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: spadlé služby a disk jen pro čtení, ale jen to, co se řeklo a trvá',
        array_map(fn ($a) => [$a['kind'], $a['severity'], $a['params']], $hs_in['alerts']),
        [['service_failed', 'critical', ['nginx']], ['fs_readonly', 'critical', ['/data']], ['unit_failed', 'warning', ['backup.service']]]);
    // 120 of a 100-point component that weighs 15 of the 90 measured: 16.7 points in the ratio 50 : 50 : 20.
    check('zdraví: takový server přijde o celou složku a srážky mají jména', array_map(fn ($d) => [$d['kind'], $d['params'], $d['points']],
        array_values(array_filter(bk_health_score($hs_in)['deductions'], fn ($d) => $d['component'] === 'alerts'))),
        [['service_failed', ['nginx'], 6.9], ['fs_readonly', ['/data'], 6.9], ['unit_failed', ['backup.service'], 2.8]]);
    check('zdraví/vstupy: veřejně žádná jména služeb ani disků', bk_health_inputs($hs_vps_up, $hs_server, 100.0, null, $hs_lim, 14, $hs_now, true)['alerts'], []);
    check('zdraví/vstupy: ani ze starého hlášení (VPS hlásí po 5 min, 10 intervalů = 3000 s)',
        bk_health_inputs(['last_checked' => null] + $hs_vps_up, ['agent_last_seen' => $hs_now - 3001] + $hs_server, 100.0, null, $hs_lim, 14, $hs_now, false)['alerts'], []);
    // 10 cadences of 60 s: 600 s is still current, 601 s is a stale snapshot.
    $hs_in = bk_health_inputs($hs_router, ['agent_last_seen' => $hs_now - 600] + $hs_latched, 99.0, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: hlášení staré 10 intervalů ještě platí', [$hs_in['cpu_pct'], $hs_in['cpu_temp_c'], count($hs_in['alerts'])], [12.0, 55.0, 2]);
    $hs_in = bk_health_inputs(['last_checked' => date('Y-m-d H:i:s', $hs_now - 601)] + $hs_router, ['agent_last_seen' => $hs_now - 601] + $hs_latched, 99.0, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: starší hlášení nemá hardware ani západky (je to minulost), čerstvost ano',
        [$hs_in['cpu_pct'], $hs_in['ram_pct'], $hs_in['disk_pct'], $hs_in['cpu_temp_c'], $hs_in['disk_temp_c'], $hs_in['smart_failed'], $hs_in['alerts'], $hs_in['age_secs']],
        [null, null, null, null, null, null, [], 601]);
    // A TeamSpeak server the hosting checks every minute, with an agent on its machine: the load is as old as the agent's report.
    $hs_voice = ['type' => 'teamspeak', 'target' => 'ts.example.org', 'last_checked' => date('Y-m-d H:i:s', $hs_now - 60)] + $hs_router;
    $hs_pick = fn (array $in): array => [$in['cpu_pct'], $in['disk_pct'], $in['cpu_temp_c'], array_column($in['alerts'], 'kind'), $in['age_secs']];
    check('zdraví/vstupy: TeamSpeak s agentem, který hlásí, má jeho hodnoty',
        $hs_pick(bk_health_inputs($hs_voice, ['agent_last_seen' => $hs_now - 90] + $hs_server, 99.0, null, $hs_lim, 14, $hs_now, false)),
        [12.0, 50.0, 55.0, ['service_failed', 'fs_readonly', 'unit_failed'], 60]);
    check('zdraví/vstupy: po třech dnech mlčení agenta už ne, čerstvost má z kontroly hostingu',
        $hs_pick(bk_health_inputs($hs_voice, ['agent_last_seen' => $hs_now - 3 * 86400] + $hs_server, 99.0, null, $hs_lim, 14, $hs_now, false)), [null, null, null, [], 60]);
    $hs_in = bk_health_inputs($hs_router, ['cpu' => 80, 'hdd' => 80] + $hs_det, 99.0, null, ['cpu' => null, 'ram' => null, 'hdd' => null], 14, $hs_now, false);
    check('zdraví: nenastavený limit není 0 %, platí výchozí (CPU 80 z 90 = 50, disk 80 z 90 = 50)',
        [$hs_in['cpu_limit'], $hs_pts($hs_in, 'cpu_ram'), $hs_pts($hs_in, 'disk')], [null, 50, 50]);
    check('zdraví: nulový limit taky ne (CPU i disk)', [$hs_pts(['cpu_pct' => 80.0, 'cpu_limit' => 0.0] + $hs_full, 'cpu_ram'), $hs_pts(['disk_pct' => 80.0, 'disk_limit' => 0.0] + $hs_full, 'disk')], [50, 50]);
    $hs_in = bk_health_inputs($hs_router, ['storage_disks' => [['smart' => ['state' => 'failing', 'passed' => false]]]] + $hs_det, 99.0, null, $hs_lim, 14, $hs_now, false);
    check('zdraví/vstupy: selhávající disk se pozná', $hs_in['smart_failed'], true);
    $hs_smart = fn (?array $told): ?bool => bk_health_inputs($hs_vps_up, ['storage_disks' => null, 'smart_told' => $told] + $hs_det, 99.0, null, $hs_lim, 14, $hs_now, false)['smart_failed'];
    check('zdraví/vstupy: i u serveru, který ho jen jmenuje, a bez něj se nic netvrdí', [$hs_smart(['/dev/sda']), $hs_smart(null)], [true, null]);
    // An NVMe disk that is only too hot costs the points of the temperature, not those of the disk.
    $hs_hot = function (array $monitor, array $details, bool $public = false) use ($hs_det, $hs_lim, $hs_now): array {
        $in = bk_health_inputs($monitor, $details + $hs_det, 99.95, null, $hs_lim, 14, $hs_now, $public);
        $score = bk_health_score($in);
        return [$in['smart_failed'], $in['disk_says_hot'], array_column($score['components'], 'points', 'key')['temperature'] ?? null,
            array_values(array_diff(array_column($score['deductions'], 'kind'), ['availability_low']))];
    };
    $hs_nvme = fn (int $warning, int $temp, int $ago = 60): array => ['storage_disks' => [['transport' => 'nvme', 'smart' => ['state' => $warning === 0 ? 'ok' : 'failing',
        'passed' => $warning === 0, 'exit_bits' => $warning === 0 ? 0 : 8, 'critical_warning' => $warning, 'temperature_c' => $temp, 'checked_at' => $hs_now - $ago]]]];
    check('zdraví: disk, který sám hlásí teplotu mimo své meze, stojí body teploty', [$hs_hot($hs_router, $hs_nvme(2, 60)), $hs_hot($hs_router, $hs_nvme(0, 60)),
        $hs_hot($hs_router, $hs_nvme(2, 81)), $hs_hot($hs_router, $hs_nvme(2, 60, 86401)), $hs_hot($hs_router, $hs_nvme(3, 60))],
        [[null, true, 0, ['disk_says_hot']], [false, false, 100, []], [null, true, 0, ['disk_temp_high']], [null, false, 100, []], [true, true, 0, ['smart_failed', 'disk_says_hot']]]);
    check('zdraví: u serveru to je disk, o kterém se už řeklo, a veřejně nic', [$hs_hot($hs_vps_up, ['storage_disks' => null, 'smart_hot' => ['/dev/nvme0n1']]),
        $hs_hot($hs_vps_up, ['storage_disks' => null, 'smart_hot' => null]), $hs_hot($hs_vps_up, ['storage_disks' => null, 'smart_hot' => ['/dev/nvme0n1']], true)[3]],
        [[null, true, 0, ['disk_says_hot']], [null, false, 100, []], []]);

    // --- words -----------------------------------------------------------------
    $hs_lang = $GLOBALS['BK_LANG'] ?? null;
    $GLOBALS['BK_LANG'] = 'cs';
    check('zdraví/slova: česky desetinná čárka, dostupnost se nezaokrouhlí nahoru na 100',
        [bk_health_value_text(99.996, '%', 'availability_low'), bk_health_value_text(1234.4, 'ms', 'latency_high'), bk_health_value_text(720, 's', 'stale'), bk_health_value_text(71.4, '°C', 'cpu_temp_high')],
        ['99,99 %', '1 234 ms', '12 min', '71 °C']);
    check('zdraví/slova: spadlé služby a disky jménem, nejvýš tři', array_map('bk_health_deduction_label', [
        ['kind' => 'service_failed', 'params' => ['nginx']], ['kind' => 'unit_failed', 'params' => ['a', 'b', 'c', 'd', 'e']], ['kind' => 'fs_readonly', 'params' => ['/', '/data']]]),
        ['Služba serveru spadla: nginx', 'Služba systemd selhala: a, b, c (+2)', 'Oddíl jen pro čtení: /, /data']);
    check('zdraví/slova: certifikát nevyprší „za 0 dní"', array_map(fn (int $days): string => bk_health_deduction_label(['kind' => 'ssl_expiring', 'params' => [$days]]), [5, 0]),
        [sprintf(t('health_d_ssl_expiring'), 5), 'Certifikát brzy vyprší']);
    $GLOBALS['BK_LANG'] = 'en';
    check('zdraví/slova: anglicky desetinná tečka', [bk_health_value_text(99.25, '%', 'availability_low'), bk_health_value_text(1234.4, 'ms', 'latency_high')], ['99.25 %', '1,234 ms']);
    check('zdraví/slova: žádná srážka nemá místo slov svůj klíč', array_filter(
        array_merge(array_column(BK_HEALTH_ROUTER_LATCHES, 0), array_column(BK_HEALTH_MACHINE_LISTS, 0)),
        fn (string $kind): bool => str_contains(bk_health_deduction_label(['kind' => $kind, 'params' => ['x']]), $kind)), []);
    if ($hs_lang === null) {
        unset($GLOBALS['BK_LANG']);
    } else {
        $GLOBALS['BK_LANG'] = $hs_lang;
    }

    // --- the network -------------------------------------------------------------
    check('síť bez skóre: null, ne průměr ničeho', [bk_health_network([])['score'], bk_health_network([1 => bk_health_score([])])['assetsScored']], [null, 0]);
    $hs_net = bk_health_network([1 => bk_health_score($hs_full), 2 => bk_health_score($hs_web), 3 => bk_health_score([])]);
    check('síť: průměr skóre (100 a 91), každé zařízení jednou', [$hs_net['score'], $hs_net['assetsScored'], $hs_net['assetsTotal'], $hs_net['grade']], [96, 2, 3, 'good']);
    $hs_nc = array_column($hs_net['components'], null, 'key');
    check('síť: složka jen ze zařízení, která ji měří', [$hs_nc['availability']['points'], $hs_nc['availability']['assets'], $hs_nc['temperature']['points'], $hs_nc['temperature']['assets']], [90, 2, 100, 1]);
    check('síť: méně než polovina změřených zařízení = null (1 ze 3)',
        bk_health_network([1 => bk_health_score($hs_full), 2 => bk_health_score([]), 3 => bk_health_score([])])['score'], null);
    check('síť: polovina stačí (1 ze 2)', bk_health_network([1 => bk_health_score($hs_full), 2 => bk_health_score([])])['score'], 100);
    $hs_paused = bk_health_score([]) + ['paused' => true];
    $hs_net = bk_health_network([1 => bk_health_score($hs_full), 2 => bk_health_score([]), 3 => $hs_paused, 4 => $hs_paused]);
    check('síť: pozastavená zařízení do sítě nepatří (1 ze 2, ne ze 4)', [$hs_net['score'], $hs_net['assetsTotal']], [100, 2]);
    $hs_net = bk_health_network([7 => bk_health_score(['cpu_temp_c' => 71.0] + $hs_full), 8 => bk_health_score($hs_web)], [7 => 'Router', 8 => 'Web']);
    check('síť: jmenované srážky zařízení vydělené počtem změřených, od největší',
        array_map(fn ($d) => [$d['monitorId'], $d['monitorName'], $d['kind'], $d['points']], $hs_net['deductions']),
        [[8, 'Web', 'availability_low', 4.6], [7, 'Router', 'cpu_temp_high', 1.2]]);
    $hs_many = [];
    foreach (range(1, 4) as $hs_i) {
        $hs_many[$hs_i] = bk_health_score($hs_mix);
    }
    check('síť: nejvýš pět srážek', count(bk_health_network($hs_many)['deductions']), 5);
    check('síť bez skóre nejmenuje srážky', bk_health_network([1 => bk_health_score(['cpu_temp_c' => 71.0] + $hs_full), 2 => bk_health_score([]), 3 => bk_health_score([])])['deductions'], []);

    // CR-9b: tips as findings.
    $tf_tips = [
        ['severity' => 'critical', 'text' => 'CPU vysoko', 'kind' => 'knowledge_tip_cpu_high'],
        ['severity' => 'warn', 'text' => 'RAM se plní', 'kind' => 'knowledge_tip_ram_high'],
        ['severity' => 'critical', 'text' => 'Certifikát brzy vyprší', 'kind' => 'knowledge_tip_ssl_expiring'],
        ['severity' => 'critical', 'text' => 'Chybí proces nginx', 'kind' => 'knowledge_tip_process_missing'],
        ['severity' => 'critical', 'text' => 'Chybí proces mysqld', 'kind' => 'knowledge_tip_process_missing'],
        ['severity' => 'info', 'text' => 'Starý tip bez klíče'],
    ];
    $tf_reasons = [['kind' => 'metric_high', 'severity' => 'warning', 'params' => ['CPU', 92, 90]], ['kind' => 'ssl_expiring', 'severity' => 'warning', 'params' => [3]]];
    $tf = bk_tip_findings($tf_tips, $tf_reasons);
    check('tipy: CPU a certifikát vedle stejného důvodu zmizí, RAM pod limitem zůstane',
        array_column($tf, 'kind'), ['knowledge_tip_ram_high', 'knowledge_tip_process_missing', 'knowledge_tip_process_missing-' . substr(md5('Chybí proces mysqld'), 0, 8)]);
    check('tipy: warn je varování, critical kritický', array_column($tf, 'severity'), ['warning', 'critical', 'critical']);
    check('tipy: bez důvodu zůstanou všechny s klíčem', count(bk_tip_findings($tf_tips, [])), 5);
    $tf_down = [['severity' => 'critical', 'text' => 'TeamSpeak neodpovídá', 'kind' => 'knowledge_tip_ts3_availability'],
        ['severity' => 'critical', 'text' => 'Proces neběží', 'kind' => 'knowledge_tip_ts3_process']];
    check('tipy: výpadek TeamSpeaku se neřekne dvakrát, jeho příčina zůstane',
        array_column(bk_tip_findings($tf_down, [['kind' => 'status_down', 'severity' => 'critical', 'params' => []]]), 'kind'), ['knowledge_tip_ts3_process']);

    // Flags from location labels.
    check('vlajka: země z regionálních písmen', bk_location_country('🇩🇪 Frankfurt, DE (AS13335 Cloudflare)'), 'DE');
    check('vlajka: země z ", CC" bez emoji', bk_location_country('Praha, CZ (Example ISP)'), 'CZ');
    check('vlajka: stará cloudflarová Mumbai, US je Indie', bk_location_country('🇺🇸 Mumbai, US (AS13335 Cloudflare)'), 'IN');
    check('vlajka: glóbus, Main Server, Agent a nic = žádná země',
        [bk_location_country(BK_CF_EDGE_UNKNOWN), bk_location_country('Main Server'), bk_location_country('Agent'), bk_location_country(null), bk_location_country('')], [null, null, null, null, null]);
}

// =======================================================================
// config.php that prints something (27 Sep 2026)
//
// A hand edit left "Ah" before <?php: every JSON answer began with it and
// /app could not read any of them. db.php now holds such output back and
// describes it; these are the descriptions, from real PHP includes.
// =======================================================================
bk_test_load_functions(__DIR__ . '/../db.php', ['bk_config_output_issue', 'bk_config_output_excerpt']);
$co_include = function (string $source): string {
    $file = tempnam(sys_get_temp_dir(), 'bk_cfg_out');
    file_put_contents($file, $source);
    ob_start();
    try {
        include $file;
    } finally {
        $printed = (string)ob_get_clean();
        unlink($file);
    }
    return $printed;
};
$co_case = function (string $source) use ($co_include): ?array {
    $printed = $co_include($source);
    return $printed === '' ? null : bk_config_output_issue($printed, $source);
};
check('config.php: "Ah" před <?php = 2 bajty před značkou',
    $co_case("Ah<?php\n\$bk_co_1 = 1;\n"), ['bytes' => 2, 'where' => ['before_open_tag'], 'excerpt' => 'Ah']);
check('config.php: BOM = 3 bajty před značkou, v úryvku vidět',
    $co_case("\xEF\xBB\xBF<?php\n\$bk_co_2 = 1;\n"), ['bytes' => 3, 'where' => ['before_open_tag'], 'excerpt' => '\\xEF\\xBB\\xBF']);
// PHP swallows the one newline right after the closing tag, LF or CRLF: the
// classic ending prints nothing and must not raise a false alarm. (No closing
// tag in a line comment here: it would end PHP mode.)
check('config.php: klasické ?> a jeden konec řádku nevypíše nic', $co_case("<?php\n\$bk_co_3 = 1;\n?>\n"), null);
check('config.php: ?> a CRLF taky nic', $co_case("<?php\r\n\$bk_co_4 = 1;\r\n?>\r\n"), null);
check('config.php: prázdný řádek navíc za ?> = 1 bajt za značkou',
    $co_case("<?php\n\$bk_co_5 = 1;\n?>\n\n"), ['bytes' => 1, 'where' => ['after_close_tag'], 'excerpt' => '\\n']);
check('config.php: obojí najednou',
    $co_case("Ah<?php\n?>\n \n")['where'] ?? null, ['before_open_tag', 'after_close_tag']);
check('config.php: echo uvnitř souboru = z kódu',
    $co_case("<?php echo 'debug';\n")['where'] ?? null, ['inside']);
$co_secret = $co_case("define('DB_PASS', 'hunter2x');<?php\n");
check_false('úryvek je nanejvýš 16 bajtů a heslo v něm není', str_contains((string)($co_secret['excerpt'] ?? 'hunter2x'), 'hunter2x'));
check('úryvek: 16 bajtů a výpustka', bk_config_output_excerpt(str_repeat('a b ', 10)), 'a b a b a b a b …');
check('úryvek: token s číslicí se zamaskuje, obyčejné slovo ne', bk_config_output_excerpt('Ahoj k3y9Zq'), 'Ahoj •••');
// What a hand edit can leave before <?php: a password from the clipboard. Its
// symbols must not split it into short harmless-looking runs, and a token
// that crosses byte 16 must not show its first bytes.
check('úryvek: heslo se symboly celé zamaskované, nic z něj', array_map('bk_config_output_excerpt', [
    'xK#9pL!mQ2&vR7', 'Tr0ub4dor&3!xyz', "DB_PASS','Heslo", 'xKpLmQrT', "\xEF\xBB\xBFHeslo",
]), ['•••', '•••', '•••', '•••', '•••']);
check('úryvek: token přes 16. bajt bez začátku', array_map('bk_config_output_excerpt', [
    'Ahoj sk_live_ABCDEF', 'Ahoj Ahoj sk_live_ABCDEFGHIJ', 'Ahoj abcdefghijklmnop', 'xxxxxxxxxx 9f3kQzP8Lm2',
    'password: abcdefgh1234', 'Ah <?php x SECRETPASSWORD',
]), ['Ahoj •••', 'Ahoj Ahoj •••', 'Ahoj •••', 'xxxxxxxxxx •••', '••• •••', 'Ah <?php x •••']);
// The limit of it: a lone word of 6 to 11 small letters reads like any other
// word, so a password that is one stays visible.
check('úryvek: krátká a obyčejná slova zůstanou čitelná', array_map('bk_config_output_excerpt', [
    'Ah', 'Warning', "Ahoj\n", 'pw=hunter hunter',
]), ['Ah', 'Warning', 'Ahoj\\n', '••• hunter']);

// --- The tile catalogue: a failed count is no count (R237) ---------------------
// It became 0 and the editor marked a measured metric "nesbírá data"; the
// failure now reaches the action's catch, which answers 500.
$dl_src = (string)file_get_contents(__DIR__ . '/../api.php');
$dl_from = strpos($dl_src, "if (\$action === 'dashboard_layout')");
$dl_body = $dl_from === false ? '' : substr($dl_src, $dl_from, (int)strpos($dl_src, "\nif (\$action === ", $dl_from + 10) - $dl_from);
check_true('katalog dlaždic: selhaný počet vzorků není nula', $dl_body !== ''
    && str_contains($dl_body, 'SELECT COUNT(*) FROM vps_metrics') && !preg_match('/catch \(Throwable \$e\) \{\s*\$count = 0;/', $dl_body));

// --- upload_logo keeps the old logo until the new one is in place (R238) -------
bk_test_load_functions(__DIR__ . '/../api.php', ['bk_logo_replace']);
$lg_dir = sys_get_temp_dir() . '/bk_r238_' . getmypid();
@mkdir($lg_dir);
file_put_contents($lg_dir . '/custom-logo.png', 'staré');
file_put_contents($lg_dir . '/nahrany.tmp', 'nové');
try {
    bk_logo_replace($lg_dir, $lg_dir . '/nahrany.tmp', 'jpg', fn (string $from, string $to): bool => false);
    check_true('nepodařený přesun nového loga musí selhat', false);
} catch (RuntimeException $e) {
    check('nepodařený přesun nechá staré logo na místě', array_map('basename', glob($lg_dir . '/custom-logo.*') ?: []), ['custom-logo.png']);
}
$lg_dest = bk_logo_replace($lg_dir, $lg_dir . '/nahrany.tmp', 'jpg', fn (string $from, string $to): bool => rename($from, $to));
check('podařené nahrání: jen nové logo a v něm nový obsah',
    [array_map('basename', glob($lg_dir . '/custom-logo.*') ?: []), basename($lg_dest), (string)file_get_contents($lg_dest)],
    [['custom-logo.jpg'], 'custom-logo.jpg', 'nové']);
array_map('unlink', glob($lg_dir . '/*') ?: []);
@rmdir($lg_dir);

// --- cPanel: both transport paths hand over the CPU (R206) ---------------------
check('cPanel bez cURL i s ním předá CPU z exportéru',
    [bk_cpanel_up_result(['status' => 'ok', 'cpu' => ['percent' => 12.5]], 80)['cpu'], bk_cpanel_up_result(['status' => 'ok'], 80)['cpu']],
    [['percent' => 12.5], null]);
// cPanel says 0 % of what has no limit, and an exporter on somebody's hosting is not updated with us.
check('cPanel: co nemá limit, nemá ani procento', array_map(fn (array $part): mixed => bk_cpanel_up_result(['status' => 'ok', 'disk' => $part], 80)['disk']['percent'], [
    ['limit' => -1, 'percent' => 0.0], ['limit' => 0, 'percent' => 0.0], ['limit' => 10, 'percent' => 50.0], ['limit' => 10, 'percent' => 0.0], ['percent' => 12.5],
]), [null, null, 50.0, 0.0, 12.5]);
$cp_src = (string)file_get_contents(__DIR__ . '/../functions.php');
$cp_fn = substr($cp_src, (int)strpos($cp_src, 'function check_cpanel('), 6000);
check('obě cesty check_cpanel skládají odpověď stejně', substr_count($cp_fn, 'return bk_cpanel_up_result($data, $duration);'), 2);

// --- The address a sign-in provider returns to ----------------------------------
// It knows the registered one only. Behind a proxy that ends TLS ours said http.
$ou_server = $_SERVER;
check('OAuth: návratová adresa je https i za proxy, která ukončí TLS', array_map(function (array $server): string {
    $_SERVER = $server + ['HTTP_HOST' => 'bk.example.test', 'SCRIPT_NAME' => '/status/api.php'];
    return bk_oauth_redirect_uri();
}, [['HTTPS' => 'on'], ['HTTPS' => '1'], ['HTTP_X_FORWARDED_PROTO' => 'https'], [], ['HTTPS' => 'off'], ['HTTP_X_FORWARDED_PROTO' => 'http']]),
    [...array_fill(0, 3, 'https://bk.example.test/status/admin.php'), ...array_fill(0, 3, 'http://bk.example.test/status/admin.php')]);
$_SERVER = $ou_server;

// --- The last second of a day, also of one on which the clock changes ----------
$de_zone = date_default_timezone_get();
date_default_timezone_set('Europe/Prague');
check('den končí vteřinu před dalším, i když má 23 nebo 25 hodin', array_map(
    fn (string $day): array => [date('Y-m-d H:i:s', bk_day_end($day)), (bk_day_end($day) + 1 - strtotime($day)) / 3600], ['2026-03-29', '2026-10-25', '2026-12-31']),
    [['2026-03-29 23:59:59', 23], ['2026-10-25 23:59:59', 25], ['2026-12-31 23:59:59', 24]]);
date_default_timezone_set($de_zone);

// --- What XML has no way to write ------------------------------------------------
bk_test_load_functions(__DIR__ . '/../rss.php', ['bk_xml']);
check('RSS: řídicí znak a rozbité UTF-8 text nesmažou a kanál nerozbijí', bk_xml("a\x1Bb\xC3 <&>"), "a\u{FFFD}b\u{FFFD} &lt;&amp;&gt;");

// --- What a settings form sends in place of a stored secret ---------------------
check('tečky: beze změny, prázdné a nové pole projde, připsané a cizí tečky ne', bk_settings_dotted_secrets(
    ['stejne' => '••••••1234', 'mezery' => '••••••1234 ', 'prazdne' => '', 'nove' => 'uplne-nove', 'pripsane' => ' ••••••1234x', 'cizi' => '••••••9999', 'nikdy' => '••••••1234', 'pole' => ['••••••x']],
    ['stejne' => 'heslo-1234', 'mezery' => 'heslo-1234', 'prazdne' => 'heslo-1234', 'nove' => 'heslo-1234', 'pripsane' => 'heslo-1234', 'cizi' => 'heslo-1234', 'nikdy' => '', 'pole' => 'heslo-1234', 'neposlane' => 'heslo-1234']
), ['pripsane', 'cizi', 'nikdy']);
check('tečky krátké hodnoty a žádné', [bk_secret_mask('abc'), bk_secret_mask('')], ['••••••abc', '']);

// --- A 2FA code typed with a space is the same code (R226) ---------------------
// The secret of RFC 6238's own examples, so no code of these steps repeats.
$tt_secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
check('kódy se počítají podle RFC 6238', [
    bk_totp_calculate($tt_secret, intdiv(59, 30)),
    bk_totp_calculate($tt_secret, intdiv(1111111109, 30)),
    bk_totp_calculate($tt_secret, intdiv(20000000000, 30)),
], ['287082', '081804', '353130']);
$tt_now = intdiv(time(), 30);
$tt_code = bk_totp_calculate($tt_secret, $tt_now);
check('kód 2FA s mezerou uprostřed i na krajích patří ke svému kroku', [
    bk_totp_code_step($tt_secret, substr($tt_code, 0, 3) . ' ' . substr($tt_code, 3)),
    bk_totp_code_step($tt_secret, ' ' . $tt_code . ' '),
], [$tt_now, $tt_now]);
check('kód o pět kroků starší, prázdný kód ani účet bez tajemství k žádnému kroku nepatří', [
    bk_totp_code_step($tt_secret, bk_totp_calculate($tt_secret, $tt_now - 5)),
    bk_totp_code_step($tt_secret, ''),
    bk_totp_code_step(null, bk_totp_calculate('', $tt_now)),
], [null, null, null]);

// --- Every audited action has a label in /app (R302) --------------------------
// About 25 of them showed their raw code ("router_rec_mute") in the log.
$au_actions = [];
foreach (glob(__DIR__ . '/../*.php') as $au_file) {
    preg_match_all('/bk_audit_log\(\s*\$pdo\s*,\s*(?:\$[a-z_]+\s*\?\s*)?\x27([a-z_0-9]+)\x27(?:\s*:\s*\x27([a-z_0-9]+)\x27)?/',
        (string)file_get_contents($au_file), $au_m, PREG_SET_ORDER);
    foreach ($au_m as $au_one) {
        $au_actions[$au_one[1]] = true;
        if (!empty($au_one[2])) {
            $au_actions[$au_one[2]] = true;
        }
    }
}
$au_spa = (string)file_get_contents(__DIR__ . '/../../monitor/src/components/user-audit-log.tsx');
$au_missing = array_values(array_filter(array_keys($au_actions), fn (string $a): bool => !str_contains($au_spa, "    {$a}: t('")));
sort($au_missing);
check_true('auditní akce se v testu najdou', count($au_actions) > 40);
check('každá auditní akce má v aplikaci popisek', $au_missing, []);

// --- The htmode a router recommendation names (R204) ---------------------------
check('režim jen se šířkou, kterou generace má: HT80 neexistuje', [
    bk_rec_htmode(4, 40), bk_rec_htmode(4, 80), bk_rec_htmode(5, 80), bk_rec_htmode(6, 160), bk_rec_htmode(7, 320), bk_rec_htmode(null, 80),
], ['HT40', null, 'VHT80', 'HE160', 'EHT320', null]);

// --- cron.php over HTTP while no key is set ------------------------------------
// Everyone who knows the address may start a run then, so one that comes sooner
// than a scheduler would is turned away. Counted from the start of the last run.
preg_match('/^const BK_CRON_OPEN_GAP = \d+;$/m', (string)file_get_contents(__DIR__ . '/../cron_check.php'), $co_gap);
eval($co_gap[0] ?? '');
bk_test_load_functions(__DIR__ . '/../cron_check.php', ['bk_cron_open_wait']);
$co_now = mktime(12, 0, 0, 7, 1, 2026);
$co_ago = fn (int $seconds): string => date('Y-m-d H:i:s', $co_now - $seconds);
check('cron bez klíče: hned po minulém běhu se čeká', bk_cron_open_wait($co_ago(5), '1000', $co_now), BK_CRON_OPEN_GAP - 6);
check('cron bez klíče: plánovač po minutě projde, i když běh trval 50 s', [
    bk_cron_open_wait($co_ago(10), '50000', $co_now), bk_cron_open_wait($co_ago(59), '1000', $co_now),
], [0, 0]);
check('cron bez klíče: první běh, neznámá délka ani posunuté hodiny ho nezastaví', [
    bk_cron_open_wait('', '', $co_now), bk_cron_open_wait('nesmysl', '', $co_now),
    bk_cron_open_wait($co_ago(50), '', $co_now), bk_cron_open_wait($co_ago(-3600), '1000', $co_now),
], [0, 0, 0, 0]);

// --- api.php: which pages may read its answers -----------------------------------
bk_test_load_functions(__DIR__ . '/../api.php', ['bk_cors_origins']);
check('CORS: web na https nepustí ani vlastní stránku po http',
    bk_cors_origins('https', 'Status.example.cz'), ['https://Status.example.cz', 'https://status.example.cz']);
check('CORS: web na http pustí svou stránku s portem i bez něj',
    bk_cors_origins('http', 'localhost:8080'), ['http://localhost:8080', 'https://localhost', 'http://localhost']);

// --- health.php: the error log check (R281) ------------------------------------
bk_test_load_functions(__DIR__ . '/../health.php', ['bk_error_log_writable']);
$el_dir = sys_get_temp_dir() . '/bk_r281_' . getmypid();
@mkdir($el_dir);
check('error log: bez souboru (log serveru) i syslog jsou v pořádku', [bk_error_log_writable(''), bk_error_log_writable('syslog')], [true, true]);
check_true('ještě nevytvořený soubor v zapisovatelném adresáři je v pořádku', bk_error_log_writable($el_dir . '/php_errors.log'));
check_false('soubor v adresáři, který neexistuje, ne', bk_error_log_writable($el_dir . '/neni/php_errors.log'));
@rmdir($el_dir);

// --- Digest averages without the agents that measure nothing (R51) ------------
check('průměr CPU vynechá agenta, který CPU neměří (60 a nic je 60, ne 30)',
    bk_digest_avg([['cpu_usage' => 60], ['cpu_usage' => null], ['cpu_usage' => '20.0']], 'cpu_usage'), 40.0);
check('nikdo neměří: průměr není', bk_digest_avg([['cpu_usage' => null], []], 'cpu_usage'), null);
$dp_lang = $GLOBALS['BK_LANG'] ?? null;
$dp_said = [];
foreach (['cs', 'en'] as $GLOBALS['BK_LANG']) {
    $dp_said[] = [bk_digest_pct(42.5), bk_digest_pct('7'), bk_digest_pct(100.0), bk_digest_pct(99.9, 3), bk_digest_pct(null)];
}
if ($dp_lang === null) {
    unset($GLOBALS['BK_LANG']);
} else {
    $GLOBALS['BK_LANG'] = $dp_lang;
}
check('procenta v souhrnu: česky s čárkou, anglicky s tečkou, nic jako pomlčka', $dp_said,
    [['42,5 %', '7 %', '100 %', '99,900 %', '—'], ['42.5 %', '7 %', '100 %', '99.900 %', '—']]);
check('a co není číslo, je pomlčka, ne naměřená nula', [bk_plain_num(null), bk_plain_num('n/a'), bk_plain_num('0')], ['—', '—', '0']);

// --- Digest trend without a comparison (R17) -----------------------------------
check('trend bez srovnání není „beze změny“', strip_tags(bk_trend_glyph(null)), '—');
check('trend beze změny zůstává =', strip_tags(bk_trend_glyph('flat')), '=');

// --- Router week across the change of the clock (R154) --------------------------
$rw_tz = date_default_timezone_get();
date_default_timezone_set('Europe/Prague');
check('týden po jarní změně času má i neděli', bk_router_rec_window('2026-03-30')['days'],
    ['2026-03-23', '2026-03-24', '2026-03-25', '2026-03-26', '2026-03-27', '2026-03-28', '2026-03-29']);
check('a předchozí týden navazuje', bk_router_rec_window('2026-03-30')['prev_days'][6], '2026-03-22');
date_default_timezone_set($rw_tz);

// --- A watched process with a long name (R164) ---------------------------------
check_true('dlouhé jméno najde svých 15 znaků z comm', bk_process_running('systemd-resolved', ['sshd', 'systemd-resolve']));
check_true('krátké jméno se hledá celé', bk_process_running('sshd', ['sshd']) && !bk_process_running('ssh', ['sshd']));
check_false('dlouhé jméno nenajde jiný začátek', bk_process_running('systemd-resolved', ['systemd-network']));
check_false('chybějící proces chybí', bk_process_running('nginx', ['sshd', 'cron']));

// --- HTTP check stages as differences of curl's timers (R178) ------------------
check('fáze HTTPS: každá jen svůj kus', bk_http_stage_ms(0.020, 0.050, 0.120, 0.300, 0.325), ['tcp' => 30, 'tls' => 70, 'http' => 180, 'body' => 25]);
// What curl knew of a check that ended at each place, as measured on this machine and on a redirect.
check('kontrola webu: každá skončí na jediném místě', array_map(fn (array $curl): array => array_filter(bk_web_stages(...$curl), is_bool(...)), [
    'stránka' => [true, 0, true, 200, 0.02, 0.05], 'jméno našel jen curl' => [false, 0, true, 200, 0.02, 0.05], 'web zadaný adresou' => [null, 0, true, 200, 0.00002, 0.0002],
    'neznámé jméno' => [false, 6, false, 0, 0.0, 0.0], 'jméno se nestihlo najít' => [false, 28, false, 0, 0.0, 0.0], 'zavřený port' => [true, 7, false, 0, 0.0005, 0.0],
    'spojení se nestihlo' => [true, 28, false, 0, 0.02, 0.0], 'mlčící server' => [true, 28, false, 0, 0.02, 0.05], 'prázdná odpověď' => [true, 52, false, 0, 0.02, 0.05],
    'stránka utržená v půli' => [true, 18, false, 200, 0.02, 0.05], 'chybová stránka' => [true, 0, true, 503, 0.02, 0.05], 'nepovedené šifrování' => [true, 35, false, 0, 0.02, 0.05],
    'přesměrování na zavřený port' => [true, 7, false, 301, 0.02, 0.05], 'přesměrování na neznámé jméno' => [null, 6, false, 301, 0.02, 0.05], 'přesměrování dokola' => [true, 47, false, 302, 0.02, 0.05],
]), [
    'stránka' => ['dns' => true, 'tcp' => true, 'http' => true], 'jméno našel jen curl' => ['dns' => true, 'tcp' => true, 'http' => true], 'web zadaný adresou' => ['tcp' => true, 'http' => true],
    'neznámé jméno' => ['dns' => false], 'jméno se nestihlo najít' => ['dns' => false], 'zavřený port' => ['dns' => true, 'tcp' => false],
    'spojení se nestihlo' => ['dns' => true, 'tcp' => false], 'mlčící server' => ['dns' => true, 'tcp' => true, 'http' => false], 'prázdná odpověď' => ['dns' => true, 'tcp' => true, 'http' => false],
    'stránka utržená v půli' => ['dns' => true, 'tcp' => true, 'http' => false], 'chybová stránka' => ['dns' => true, 'tcp' => true, 'http' => false], 'nepovedené šifrování' => ['dns' => true, 'tcp' => true, 'tls' => false],
    'přesměrování na zavřený port' => ['dns' => true, 'tcp' => false], 'přesměrování na neznámé jméno' => ['dns' => false], 'přesměrování dokola' => ['dns' => true, 'tcp' => true, 'http' => false],
]);
check('fáze HTTP bez TLS: odpověď od spojení', bk_http_stage_ms(0.010, 0.040, 0.0, 0.140, 0.150), ['tcp' => 30, 'tls' => 0, 'http' => 100, 'body' => 10]);
$hs = bk_http_stage_ms(0.020, 0.050, 0.120, 0.300, 0.325);
check('součet fází po vyhledání jména je celková doba', array_sum($hs) + 20, 325);

// --- A TeamSpeak check's host figures only from a fresh agent report (R18) -----
$th_now = 1790000000;
$th_det = ['cpu' => 41.5, 'ram' => 63, 'hdd' => '70', 'ts3_process' => ['cpu' => 3.2, 'ram_mb' => 120]];
check('čerstvé hlášení agenta dá čísla stroje i procesu', bk_ts3_host_metrics($th_det + ['agent_last_seen' => $th_now - 60], $th_now), [41.5, 63.0, 70.0, 3.2, 120.0]);
check('hlášení staré hodinu nic nedá', bk_ts3_host_metrics($th_det + ['agent_last_seen' => $th_now - 3600], $th_now), [null, null, null, null, null]);
check('bez agenta nic', bk_ts3_host_metrics(['cpu' => 41.5], $th_now), [null, null, null, null, null]);
check('čísla půjčená od agenta stroje platí podle jeho hlášení (R48)', bk_ts3_host_metrics($th_det + ['borrowed_agent_last_seen' => $th_now - 60], $th_now), [41.5, 63.0, 70.0, 3.2, 120.0]);

// --- The fork count is a count, not a rate (R249) -------------------------------
check('počet nových procesů nemá jednotku za sekundu', [bk_metric_column_map()['fork_rate']['unit'] ?? 'chybí', !empty(bk_metric_column_map()['fork_rate']['counter'])], ['', false]);

// --- Escalation message (R248) --------------------------------------------------
$esc_outage = bk_escalation_text(['title' => 'Výpadek: Web', 'monitor_id' => 4, 'monitor_name' => 'Web'], 15, 1800);
$esc_manual = bk_escalation_text(['title' => 'Plánované práce', 'monitor_id' => null, 'monitor_name' => null], 15, 1800);
check_true('eskalace výpadku mluví o výpadku a službě', str_contains($esc_outage, 'nepřevzal výpadek') && str_contains($esc_outage, '**Služba:** Web'));
check_true('ohlášený incident se nevydává za výpadek ani za odeslané upozornění',
    !str_contains($esc_manual, 'výpadek') && !str_contains($esc_manual, 'upozornění odešlo') && str_contains($esc_manual, 'ohlášen ručně'));

// --- What the geolocation API answered (bk_location_from_geo) ------------------
foreach ([[false, 'bez odpovědi'], ['', 'prázdná odpověď'], ['nope', 'nečitelná odpověď'], ['{"status":"fail","message":"quota"}', 'odmítnutí'], ['{"status":"success","city":"Prague"}', 'bez země']] as [$geo_in, $geo_why]) {
    check("lokalita: {$geo_why} nic nevymyslí", bk_location_from_geo($geo_in), null);
}
check('lokalita: skutečná odpověď se složí', bk_location_from_geo('{"status":"success","city":"Frankfurt","countryCode":"DE","org":"Example Hosting GmbH Extra"}'), get_country_emoji('DE') . ' Frankfurt, DE (Example Hosting GmbH)');

// --- Discord's status breakdown counts every member the widget lists (R301) ----
// It was counted in the app from the 15 members kept for the list, next to the
// total online count.
$dc_members = array_merge(array_fill(0, 12, ['status' => 'online']), array_fill(0, 6, ['status' => 'idle']),
    [['status' => 'dnd'], ['status' => 'Online'], []]);
check('rozpad stavů ze všech členů widgetu', bk_discord_status_counts($dc_members), ['online' => 14, 'idle' => 6, 'dnd' => 1]);
// R119: the accent colour reaches a stylesheet of /app through a public
// endpoint - a colour or nothing.
check('akcent: #abc se rozepíše, velká písmena zmenší', [bk_accent_color('#ABC'), bk_accent_color(' #A30D18 ')], ['#aabbcc', '#a30d18']);
check('akcent: co není barva, je null', array_map('bk_accent_color', ['', 'red', '#12345', '#a30d18; }', 'url(x)', '#gggggg']),
    [null, null, null, null, null, null]);
// R60: a server that did not answer read "0 online" - nobody measured is null.
check('Discord neodpověděl: počet online neznámý, ne 0', bk_discord_widget_result(0, false, null)['presence_count'], null);
check('widget vrátil chybu: taky neznámý', bk_discord_widget_result(200, '{"code":50004,"message":"Widget Disabled"}', 120)['presence_count'], null);
check('widget bez presence_count: taky', bk_discord_widget_result(200, '{"name":"BK","members":[]}', 120)['presence_count'], null);
check('změřený počet zůstane, i nula', [bk_discord_widget_result(200, '{"presence_count":7}', 120)['presence_count'],
    bk_discord_widget_result(200, '{"presence_count":0}', 120)['presence_count']], [7, 0]);
// One sentence stood for every failure: "neodpovídá nebo server neexistuje",
// with advice about the widget, also when Discord itself was down.
$dc_said = array_map(function (array $answer): array {
    $said = bk_discord_widget_result($answer[0], $answer[1], 90);
    return [$said['status'], $said['error'], $said['error'] === null ? null : bk_public_reason($said['error'], 'discord'), $said['response_time']];
}, [
    'mlčí' => [0, false], 'spadl' => [502, '<html>Bad Gateway</html>'], 'nezná ho' => [404, '{"message":"Unknown Guild","code":10004}'],
    'widget je vypnutý' => [403, '{"message":"Widget Disabled","code":50004}'], 'i s kódem 200' => [200, '{"message":"Widget Disabled","code":50004}'],
    'nepustil nás' => [403, '<html>Access denied</html>'], 'už se neptejte' => [429, '{"message":"You are being rate limited.","retry_after":12.5}'], 'nesmysl' => [200, 'Ahoj'], 'prázdno' => [200, '{}'],
    'v pořádku' => [200, '{"name":"BK","presence_count":7}'],
]);
$dc_off = 'Discord API o serveru nic neřekne, má vypnutý widget. Zapíná se v nastavení serveru na Discordu, v části Widget.';
check('Discord: každá odpověď má svůj důvod a na veřejnou stránku jde jen ten, který jí něco říká', $dc_said, [
    'mlčí' => ['down', 'Discord API neodpovídá.', 'Discord API neodpovídá', null],
    'spadl' => ['down', 'Discord API vrátilo chybu (kód 502).', 'Discord API vrátilo chybu (kód 502)', null],
    'nezná ho' => ['down', 'Discord API takový server nezná. Zkontrolujte jeho ID.', null, null],
    'widget je vypnutý' => ['down', $dc_off, null, null], 'i s kódem 200' => ['down', $dc_off, null, null],
    'nepustil nás' => ['down', 'Discord API vrátilo chybu (kód 403).', 'Discord API vrátilo chybu (kód 403)', null],
    'už se neptejte' => ['unknown', 'Discord API teď z adresy monitoringu další dotazy nebere (kód 429).', null, null],
    'nesmysl' => ['down', 'Discord API odpovědělo něčím, co se nedá přečíst.', null, null], 'prázdno' => ['down', 'Discord API odpovědělo něčím, co se nedá přečíst.', null, null],
    'v pořádku' => ['up', null, null, 90],
]);
check('důvod uložený do verze 0.1.5 se veřejně řekne dál', bk_public_reason(
    'Discord API neodpovídá nebo server neexistuje (kód 503). Ujistěte se, že máte v nastavení Discord serveru zapnutý Widget.', 'discord'), 'Discord API neodpovídá nebo server neexistuje');

// --- The certificate is read where the request ended (R200) --------------------
// curl follows redirects and reports the last URL's scheme, but the certificate
// was read on the first URL's host: http://a.cz -> https://www.a.cz read a.cz:443.
check('certifikát cíle přesměrování', bk_tls_origins('http://example.cz/', [], 'https://www.example.cz/'), ['https://www.example.cz:443']);
check('i s jeho portem', bk_tls_origins('https://example.cz/', [], 'https://example.cz:8443/x'), ['https://example.cz:443', 'https://example.cz:8443']);
check('bez přesměrování původní adresa', bk_tls_origins('https://example.cz:4443/', [], ''), ['https://example.cz:4443']);
check('každý server cesty jednou, cíl poslední', bk_tls_origins('http://example.cz/',
    ['', 'https://Example.cz/', 'https://www.example.cz/', '/cs/'], 'https://www.example.cz/cs/'), ['https://example.cz:443', 'https://www.example.cz:443']);
check('i když se cesta vrátí na server, kde začala',
    bk_tls_origins('https://example.cz/', ['https://login.example.cz/', 'https://example.cz/ok'], 'https://example.cz/ok'),
    ['https://login.example.cz:443', 'https://example.cz:443']);
check('stránka jen na http žádný certifikát nemá', bk_tls_origins('example.cz', ['//cdn.example.cz/'], 'http://example.cz/'), []);

// --- What is wrong with a certificate (bk_cert_state) --------------------------
// It was never verified, so one issued for another name read "Platný". The codes
// and texts are curl's 8.23 and 8.14 with OpenSSL, measured on 26 Dec 2026.
check('certifikát, který prošel', bk_cert_state(0, 0, ''), 'ok');
check('jiné jméno pozná text, u starého curlu kód', [
    bk_cert_state(60, 1, "SSL: no alternative certificate subject name matches target hostname 'localhost'"),
    bk_cert_state(60, 0, "SSL: certificate subject name 'a' does not match target host name 'b'"), bk_cert_state(51, 0, '')], ['name', 'name', 'name']);
check('ostatní vady podle kódu OpenSSL',
    array_map(fn (int $code): ?string => bk_cert_state(60, $code, 'SSL certificate problem'), [10, 9, 18, 19, 20, 21, 66]),
    ['expired', 'not_yet', 'self_signed', 'unknown_ca', 'issuer', 'issuer', 'other']);
check('bez spojení a bez seznamu autorit se neví', [bk_cert_state(28, 0, 'timed out'), bk_cert_state(77, 1, 'error adding trust anchors')], [null, null]);
// OpenSSL says "expired" of any certificate of the chain, and with an old list
// of authorities it is one of theirs.
$co_day = fn (string $day): string => date('c', strtotime($day));
check('vypršelý je jen ten, kterému došly vlastní dny', [
    bk_cert_own_state('expired', ['valid_to' => $co_day('-1 day')]), bk_cert_own_state('expired', ['valid_to' => $co_day('+60 days')])], ['expired', 'issuer']);
check('a ještě neplatný jen ten, kterému nezačaly', [
    bk_cert_own_state('not_yet', ['valid_from' => $co_day('+1 day')]), bk_cert_own_state('not_yet', ['valid_from' => $co_day('-1 day')])], ['not_yet', 'issuer']);
check('ostatních stavů se dny netýkají a bez certifikátu platí, co řekl curl', [
    bk_cert_own_state('name', ['valid_to' => $co_day('-1 day')]), bk_cert_own_state('ok', ['valid_to' => $co_day('+1 day')]),
    bk_cert_own_state('expired', null), bk_cert_own_state(null, null)], ['name', 'ok', 'expired', null]);

// --- The days it has left while nobody can ask it --------------------------------
check('dny certifikátu běží, i když web neodpovídá', array_map(fn (array $d): ?int => bk_cert_days($d, 1_800_000_000), [
    ['ssl_days_remaining' => 30, 'ssl_valid_to' => date('c', 1_800_000_000 + 4 * 86400 - 1)], ['ssl_days_remaining' => 2, 'ssl_valid_to' => date('c', 1_800_000_000 - 1)],
    ['ssl_days_remaining' => 7], ['ssl_days_remaining' => 7, 'ssl_valid_to' => 'nikdy'], ['ssl_days_remaining' => null, 'ssl_valid_to' => null], [],
]), [3, -1, 7, 7, null, null]);

// --- When to tell about it (bk_cert_notice) ------------------------------------
$cn_day = 86400;
$cn_run = function (array $states, array $details = [], int $step = 60): array {
    $told = [];
    foreach ($states as $i => $state) {
        $tls = $state === 'http' ? null : ['state' => $state, 'host' => in_array($state, BK_CERT_PROBLEMS, true) ? 'www.example.cz' : null];
        $n = bk_cert_notice($tls, $details, 1_000_000 + $i * $step);
        $details = array_merge($details, $n['details']);
        if ($n['tell']) {
            $told[] = $i;
        }
    }
    return [$told, $details];
};
check('jedna špatná kontrola nestačí, druhá v řadě ano, a jen jednou', $cn_run(['ok', 'name', 'name', 'name', 'name'])[0], [2]);
check('certifikát měněný právě při kontrole se neřekne', $cn_run(['ok', 'name', 'ok', 'expired', 'ok'])[0], []);
[$cn_told, $cn_state] = $cn_run(['ok', 'name', 'name']);
check('ví se, kde vada je a odkdy', [$cn_state['cert_state'], $cn_state['cert_host'], $cn_state['cert_since']], ['name', 'www.example.cz', 1_000_060]);
check('kontrola, která nic nezjistila, nechá, co se ví', $cn_run([null], $cn_state), [[], $cn_state]);
check('opravený certifikát vadu smaže', array_diff_key($cn_run(['ok'], $cn_state)[1], ['cert_told' => 1]),
    ['cert_state' => 'ok', 'cert_host' => null, 'cert_since' => null]);
check('kolísání mezi dvěma servery neposílá zprávu pořád dokola',
    $cn_run(['name', 'name', 'ok', 'name', 'name', 'ok', 'name', 'name'])[0], [1]);
check('a po dni se vrácená vada řekne znovu', $cn_run(['name', 'name', 'ok', 'name', 'name'], [], $cn_day)[0], [1, 4]);
check('vada, která trvá, se po dalších dnech neopakuje', $cn_run(['name', 'name', 'name', 'name'], [], 2 * $cn_day)[0], [1]);
check('jiná vada ve stejný den počká', $cn_run(['name', 'name', 'expired', 'expired'], [], 600)[0], [1]);
// What depends on the list of authorities here is not mailed: with an old one
// every website would have it at once.
[$cn_told, $cn_ours] = $cn_run(['unknown_ca', 'issuer', 'other', 'issuer'], [], $cn_day);
check('vada, která může být na straně monitoringu, se neposílá, ale ví se o ní', [$cn_told, $cn_ours['cert_state'], $cn_ours['cert_since']], [[], 'issuer', 1_000_000]);
check('posílá se jen to, co je vidět na certifikátu samém', BK_CERT_PROBLEMS_SENT, ['name', 'expired', 'not_yet', 'self_signed']);
check('vypnuté ověřování a stránka bez TLS vadu smažou',
    [$cn_run(['off'], $cn_state)[1]['cert_state'], $cn_run(['http'], $cn_state)[1]['cert_state']], ['off', null]);

// The finding, next to those of the expiry.
$cr_kinds = fn (array $m): array => array_map(fn (array $r): array => [$r['kind'], $r['params']], bk_attention_reasons(['status' => 'up'] + $m));
$cr_bad = ['cert_state' => 'name', 'cert_host' => 'www.example.cz', 'cert_since' => 5];
check('nález o certifikátu na jiné jméno', $cr_kinds(['ssl_days' => 60, 'cert' => $cr_bad]), [['ssl_invalid', ['name', 'www.example.cz']]]);
check('a k tomu brzký konec', $cr_kinds(['ssl_days' => 3, 'cert' => $cr_bad]), [['ssl_expiring', [3]], ['ssl_invalid', ['name', 'www.example.cz']]]);
check('vypršelý certifikát je jeden nález', $cr_kinds(['ssl_days' => -2, 'cert' => ['cert_state' => 'expired'] + $cr_bad]), [['ssl_expired', []]]);
check('certifikát v pořádku, neověřovaný a neznámý nález nemá',
    [$cr_kinds(['cert' => ['cert_state' => 'ok']]), $cr_kinds(['cert' => ['cert_state' => 'off']]), $cr_kinds(['cert' => []])], [[], [], []]);
foreach (BK_CERT_PROBLEMS as $cr_state) {
    $cr_text = bk_attention_reason_text(['kind' => 'ssl_invalid', 'params' => [$cr_state, 'www.example.cz']]);
    check_true("věta o vadě {$cr_state} jmenuje server a nic v ní nechybí",
        str_contains((string)$cr_text['detail'], 'www.example.cz') && !str_contains((string)$cr_text['detail'], 'cert_'));
}

// --- The visitor's address behind a proxy of your own (R135) -------------------
// trusted_proxies promised nginx and HAProxy, but only Cloudflare's header was
// read: behind nginx every sign-in and lockout saw the proxy's address.
$ci_server = $_SERVER;
$ci_settings = $GLOBALS['system_settings'] ?? [];
$GLOBALS['system_settings']['trusted_proxies'] = '10.0.0.0/8';
$ci_ip = function (string $remote, ?string $xff, ?string $cf = null): ?string {
    $_SERVER['REMOTE_ADDR'] = $remote;
    unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CF_CONNECTING_IP']);
    if ($xff !== null) {
        $_SERVER['HTTP_X_FORWARDED_FOR'] = $xff;
    }
    if ($cf !== null) {
        $_SERVER['HTTP_CF_CONNECTING_IP'] = $cf;
    }
    return bk_client_ip();
};
check('za vlastní proxy je návštěvník v X-Forwarded-For', $ci_ip('10.0.0.5', '203.0.113.9'), '203.0.113.9');
check('adresa, kterou si návštěvník napsal sám vlevo, se nebere', $ci_ip('10.0.0.5', '6.6.6.6, 203.0.113.9'), '203.0.113.9');
check('přes dvě důvěryhodné proxy', $ci_ip('10.0.0.5', '203.0.113.9, 10.0.0.7'), '203.0.113.9');
check('od nedůvěryhodné adresy se hlavičce nevěří', $ci_ip('198.51.100.1', '6.6.6.6'), '198.51.100.1');
check('bez hlavičky adresa proxy', $ci_ip('10.0.0.5', null), '10.0.0.5');
check('nesmysl v hlavičce = adresa proxy', $ci_ip('10.0.0.5', 'nesmysl'), '10.0.0.5');
check('Cloudflare dál podle své hlavičky', $ci_ip('173.245.48.1', '6.6.6.6', '203.0.113.9'), '203.0.113.9');
// nginx passes a header it does not set through: Cloudflare's, sent by the
// visitor to a proxy of your own, would name any address it liked.
check('hlavičce Cloudflaru se věří jen od Cloudflaru', $ci_ip('10.0.0.5', '203.0.113.9', '6.6.6.6'), '203.0.113.9');
check('Cloudflare před vlastní proxy: návštěvník z X-Forwarded-For', $ci_ip('10.0.0.5', '203.0.113.9, 173.245.48.1', '203.0.113.9'), '203.0.113.9');
$_SERVER = $ci_server;
$GLOBALS['system_settings'] = $ci_settings;

// --- A newer release of the monitoring (update_notice.php) ---------------------
// GitHub is the test's: what it answers, by address, as [code, where it leads,
// errno]. An address that is not there gives no answer.
require_once __DIR__ . '/../update_notice.php';
$up_repo = 'https://github.com/BKPepe/monitoring';
$up_latest = "{$up_repo}/releases/latest/download/" . BK_RELEASE_ZIP;
$up_file = fn (string $tag, string $repo = 'https://github.com/BKPepe/monitoring'): string => "{$repo}/releases/download/{$tag}/" . BK_RELEASE_ZIP;
$up_store = 'https://release-assets.githubusercontent.com/x';
$up_asked = [];
$up_newest = function (array $answers) use (&$up_asked): array {
    $up_asked = [];
    return bk_release_newest(function (string $address) use ($answers, &$up_asked): array {
        $up_asked[] = $address;
        [$code, $to, $errno] = ($answers[$address] ?? [0, '', 28]) + [1 => '', 2 => 0];
        return ['code' => $code, 'to' => $to, 'errno' => $errno];
    });
};
$up_v = $up_file('v0.1.8-alpha');
check('nejnovější vydání se přečte z adresy, na kterou GitHub přesměruje', [$up_newest([$up_latest => [302, $up_v], $up_v => [302, $up_store]]), $up_asked],
    [['v0.1.8-alpha', null], [$up_latest, $up_v]]);
$up_moved = 'https://github.com/Nova/jmeno';
foreach ([
    'verze bez přípony' => [[$up_latest => [302, $up_file('v1.0.0')], $up_file('v1.0.0') => [302, $up_store]], ['v1.0.0', null]],
    'verze s číslem za příponou' => [[$up_latest => [302, $up_file('v0.2.0-beta.10')], $up_file('v0.2.0-beta.10') => [200]], ['v0.2.0-beta.10', null]],
    'přejmenovaný repozitář' => [[$up_latest => [301, "{$up_moved}/releases/latest/download/" . BK_RELEASE_ZIP],
        "{$up_moved}/releases/latest/download/" . BK_RELEASE_ZIP => [302, $up_file('v0.1.8-alpha', $up_moved)], $up_file('v0.1.8-alpha', $up_moved) => [302, $up_store]], ['v0.1.8-alpha', null]],
    'vydání, u kterého balíček není' => [[$up_latest => [302, $up_v], $up_v => [404]], [null, 'no_package']],
    'moc dotazů z jedné adresy' => [[$up_latest => [429]], [null, 'refused']],
    'moc dotazů až u souboru' => [[$up_latest => [302, $up_v], $up_v => [403]], [null, 'refused']],
    'bez spojení' => [[], [null, 'no_answer']],
    'spojení, které spadlo po hlavičce' => [[$up_latest => [302, $up_v, 56], $up_v => [302, $up_store]], [null, 'no_answer']],
    'chyba GitHubu' => [[$up_latest => [502]], [null, 'no_answer']],
    'chyba GitHubu u souboru' => [[$up_latest => [302, $up_v], $up_v => [502]], [null, 'no_answer']],
    'repozitář bez vydání' => [[$up_latest => [404]], [null, 'no_answer']],
    'stránka místo přesměrování' => [[$up_latest => [200]], [null, 'no_answer']],
    'značka, která není verze' => [[$up_latest => [302, $up_file('nightly')], $up_file('nightly') => [302, $up_store]], [null, 'no_answer']],
    'značka s něčím navíc' => [[$up_latest => [302, $up_file("v1.0.0'x")], $up_file("v1.0.0'x") => [302, $up_store]], [null, 'no_answer']],
] as $up_what => [$up_answers, $up_expected]) {
    check("vydání: {$up_what}", $up_newest($up_answers), $up_expected);
}
check('na cizí adresu se neptá', [$up_newest([$up_latest => [302, "https://example.com/releases/download/v9.0.0/" . BK_RELEASE_ZIP]]), $up_asked], [[null, 'no_answer'], [$up_latest]]);
check('přesměrování dokola skončí', [$up_newest([$up_latest => [302, $up_latest]]), count($up_asked)], [[null, 'no_answer'], 4]);
foreach ([['v0.1.7-alpha', 'v0.1.8-alpha', true], ['v0.1.9-alpha', 'v0.1.10-alpha', true], ['v0.1.10-alpha', 'v0.1.9-alpha', false], ['v0.1.8-alpha', 'v0.1.8-alpha', false],
    ['v0.1.8-alpha', 'v0.1.8', true], ['v0.1.8', 'v0.1.8-alpha', false], ['v0.1.8-alpha', 'v0.1.8-beta', true], ['v0.9.0', 'v1.0.0', true], [null, 'v0.1.8-alpha', false], ['v0.1.8-alpha', null, false]] as [$up_has, $up_out, $up_is]) {
    check('běží ' . ($up_has ?? 'kopie bez značky') . ', vyšlo ' . ($up_out ?? 'nic'), bk_release_newer($up_has, $up_out), $up_is ? $up_out : null);
}
// An installed copy understands only these tags, so the release must not go out under another one.
$up_yml = (string)@file_get_contents($aa_wf . 'release.yml');
check('vydání má jen značku, které nainstalovaná kopie rozumí', str_contains($up_yml, 'if ! [[ "$TAG" =~ ^' . BK_RELEASE_TAG . '$ ]]; then'), true);
$up_app = json_decode((string)@file_get_contents(__DIR__ . '/../../monitor/package.json'), true);
check('a příští vydání takovou mít bude', preg_match('~^' . BK_RELEASE_TAG . '$~D', 'v' . ($up_app['version'] ?? '')), 1);
check('balíček se jmenuje tak, jak se po něm kopie ptá', str_contains($up_yml, 'zip -qr -X "$OUT/' . BK_RELEASE_ZIP . '"'), true);
check('značku vydání zná jen kopie ze ZIPu, ta z nasazení se neptá',
    [str_contains($up_yml, "define('APP_RELEASE', '\${TAG}');"), str_contains((string)@file_get_contents($aa_wf . 'deploy-status.yml'), 'APP_RELEASE')], [true, false]);
// Which copy is which, by its version.php, each in a PHP of its own.
$up_dir = sys_get_temp_dir() . '/bk_release_' . getmypid();
mkdir($up_dir);
copy(__DIR__ . '/../update_notice.php', "{$up_dir}/update_notice.php");
file_put_contents("{$up_dir}/start.php", '<?php require __DIR__ . "/update_notice.php"; echo json_encode(bk_release_running());');
$up_runs = function (?string $version) use ($up_dir): string {
    @unlink("{$up_dir}/version.php");
    if ($version !== null) {
        file_put_contents("{$up_dir}/version.php", "<?php\ndefine('APP_VERSION_LABEL', 'x');\n{$version}");
    }
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("{$up_dir}/start.php"));
};
check('kopie ze ZIPu, z nasazení a ze zdrojového kódu', [$up_runs("define('APP_RELEASE', 'v0.1.7-alpha');"), $up_runs(''), $up_runs(null)], ['"v0.1.7-alpha"', 'null', 'null']);
array_map('unlink', glob("{$up_dir}/*.php") ?: []);
rmdir($up_dir);

// --- A service under its server (monitor_server.php) ---------------------------
// The two shapes there are: a server (1) with a TeamSpeak (2) checked from
// outside and a process (3) its agent looks after, and a TeamSpeak that the
// agent reports into itself, with one process beside it.
require_once __DIR__ . '/../monitor_server.php';
require_once __DIR__ . '/../service_restart.php';
$ms_settings = $GLOBALS['system_settings'] ?? null;
$GLOBALS['system_settings'] = [];
$ms_now = time();
/** Minutes ago: the last change, the agent's last report and the last check. */
$ms_row = fn (int $id, string $type, string $status, int $changed = 9999, ?int $agent = null, float $checked = 0, array $more = [], array $details = []): array => $more + [
    'id' => $id, 'name' => "{$type}{$id}", 'type' => $type, 'status' => $status,
    'last_checked' => date('Y-m-d H:i:s', $ms_now - (int)($checked * 60)), 'last_status_change' => date('Y-m-d H:i:s', $ms_now - $changed * 60),
    'last_heartbeat' => null, 'maintenance' => 0, 'maintenance_start' => null, 'maintenance_end' => null,
    'last_details' => json_encode($details + ($agent !== null ? ['agent_last_seen' => $ms_now - $agent * 60] : [])),
];
/** [server, state, since, heard, what is said about the monitors by id]: "+" = down with its server. */
$ms_says = function (array $rows, ?int $offline = 3000) use ($ms_now): ?array {
    $view = bk_server_view($rows, $offline, $ms_now);
    $ago = fn (?int $at): ?int => $at === null ? null : (int)round(($ms_now - $at) / 60);
    return $view === null ? null : [$view['id'], $view['state'], $ago($view['since']), $ago($view['heardAt']),
        array_map(fn (array $m): string => ($m['on'] ? '' : '- ') . ($m['down'] ? '+' : '') . $m['advice'], $view['monitors'])];
};
$ms_ts = fn (string $status, int $changed = 9999): array => $ms_row(2, 'teamspeak', $status, $changed);
$ms_svc = fn (string $status, int $changed, float $checked): array => $ms_row(3, 'agent_service', $status, $changed, null, $checked);
$ms_ts3 = ['ts3_process' => ['pid' => 812, 'cpu' => 1.5, 'ram_mb' => 90]];
foreach ([
    'všechno běží' => [[$ms_row(1, 'vps', 'up', 9999, 1), $ms_ts('up'), $ms_svc('up', 9999, 1)],
        [1, 'up', null, 1, [1 => '- ', 2 => '', 3 => '']]],
    'TeamSpeak spadl sám a agent se od té doby ozval' => [[$ms_row(1, 'vps', 'up', 9999, 1), $ms_ts('down', 5), $ms_svc('up', 9999, 1)],
        [1, 'up', null, 1, [1 => '- ', 2 => 'runs', 3 => '']]],
    'spadl před minutou a agent se od té doby ještě neozval' => [[$ms_row(1, 'vps', 'up', 9999, 4), $ms_ts('down', 1), $ms_svc('up', 9999, 4)],
        [1, 'up', null, 4, [1 => '- ', 2 => 'unheard', 3 => '']]],
    'nikdo se neozývá 25 minut, server ještě výpadek nemá' => [[$ms_row(1, 'vps', 'up', 9999, 25), $ms_ts('down', 24), $ms_svc('up', 9999, 25)],
        [1, 'quiet', null, 25, [1 => '- ', 2 => 'unheard', 3 => '']]],
    'server má výpadek' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_ts('down', 58), $ms_svc('unknown', 10, 60)],
        [1, 'down', 10, 60, [1 => '- silent', 2 => 'out', 3 => '+out']]],
    'agent zmlkl, ale TeamSpeak zvenku odpovídá: stroj běží' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_ts('up'), $ms_svc('unknown', 10, 60)],
        [1, 'agent_silent', null, 0, [1 => '- agent', 2 => '', 3 => '']]],
    'agent zmlkl před čtvrthodinou, server ještě výpadek nemá' => [[$ms_row(1, 'vps', 'up', 9999, 15), $ms_ts('up')],
        [1, 'agent_silent', null, 0, [1 => '- ', 2 => '']]],
    // A website behind a CDN answers also while its server is down.
    'agent zmlkl, web odpovídá a TeamSpeak ne' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_ts('down', 5), $ms_row(4, 'web', 'up'), $ms_svc('down', 70, 60)],
        [1, 'agent_silent', null, 0, [1 => '- agent', 2 => 'agent', 4 => '', 3 => 'agent']]],
    'spadl po posledním slově agenta a web odpovídá' => [[$ms_row(1, 'vps', 'up', 9999, 4), $ms_ts('down', 1), $ms_row(4, 'web', 'up'), $ms_row(5, 'web', 'down', 1)],
        [1, 'up', null, 4, [1 => '- ', 2 => 'likely', 4 => '', 5 => '']]],
    'serveru chybí hlídaný proces, ale běží' => [[$ms_row(1, 'vps', 'down', 9, 1), $ms_ts('down', 8), $ms_svc('up', 9999, 1)],
        [1, 'up', null, 1, [1 => '- process', 2 => 'runs', 3 => '']]],
    'proces chyběl dva dny, výpadek serveru je až od posledního ozvání' => [[$ms_row(1, 'vps', 'down', 2880, 60), $ms_svc('unknown', 10, 60)],
        [1, 'down', 60, 60, [1 => '- silent', 3 => '+out']]],
    'server v údržbě' => [[$ms_row(1, 'vps', 'maintenance', 60, 60), $ms_ts('down', 58), $ms_svc('unknown', 10, 60)],
        [1, 'maintenance', null, 60, [1 => '- ', 2 => '', 3 => '']]],
    'server pozastavený' => [[$ms_row(1, 'vps', 'paused', 60, 60), $ms_ts('down', 58)], [1, 'paused', null, 60, [1 => '- ', 2 => '']]],
    'server, který se ještě neohlásil' => [[$ms_row(1, 'vps', 'unknown', 60), $ms_ts('down', 58)], [1, 'new', null, null, [1 => '- ', 2 => '']]],
    'server právě vrácený z archivu ještě výpadek nemá' => [[$ms_row(1, 'vps', 'down', 5, 9000, 0, [], ['restored_at' => $ms_now - 300]), $ms_svc('unknown', 5, 9000)],
        [1, 'quiet', null, 9000, [1 => '- silent', 3 => '']]],
    // The router's agent sends the results a moment after its report.
    'o službě mluví agent sám, i když výsledek přišel až po hlášení' => [[$ms_row(1, 'openwrt', 'up', 9999, 2), $ms_svc('down', 1, 1)],
        [1, 'up', null, 2, [1 => '- ', 3 => 'runs']]],
    'služba spadla, když server ještě běžel, a pak zmlkl i ten' => [[$ms_row(1, 'vps', 'up', 9999, 25), $ms_svc('down', 90, 25)],
        [1, 'quiet', null, 25, [1 => '- ', 3 => '']]],
    'co bylo dole už před serverem, má výpadek svůj' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_svc('down', 90, 60)],
        [1, 'down', 10, 60, [1 => '- silent', 3 => 'out']]],
    'proces, který agent ještě nezkontroloval' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_row(3, 'agent_service', 'unknown', 90, null, 0, ['last_checked' => null])],
        [1, 'down', 10, 60, [1 => '- silent', 3 => '']]],
    'proces v údržbě a pozastavený' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_row(3, 'agent_service', 'unknown', 90, null, 60, ['maintenance' => 1]),
        $ms_row(4, 'agent_service', 'paused', 90, null, 60)], [1, 'down', 10, 60, [1 => '- silent', 3 => '', 4 => '']]],
    'web a úloha řeknou víc samy' => [[$ms_row(1, 'vps', 'up', 9999, 1), $ms_row(4, 'web', 'down', 5), $ms_row(5, 'heartbeat', 'down', 5)],
        [1, 'up', null, 1, [1 => '- ', 4 => '', 5 => '']]],
    'ale když je dole server, patří to i k nim' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_row(4, 'web', 'down', 5), $ms_row(5, 'heartbeat', 'down', 5), $ms_row(6, 'port', 'down', 5)],
        [1, 'down', 10, 60, [1 => '- silent', 4 => 'out', 5 => 'out', 6 => 'out']]],
    'úloha, která se hlásí jednou denně, zůstane podle svého času' => [[$ms_row(1, 'vps', 'down', 10, 60),
        $ms_row(5, 'heartbeat', 'up', 9999, null, 0, ['last_heartbeat' => date('Y-m-d H:i:s', $ms_now - 5 * 3600)])], [1, 'down', 10, 60, [1 => '- silent', 5 => '']]],
    'discord a druhý stroj na serveru neběží' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_row(4, 'discord', 'down', 5), $ms_row(5, 'vps', 'down', 10, 90)],
        [1, 'down', 10, 60, [1 => '- silent', 4 => '- ', 5 => '- ']]],
    'agent se přestěhoval z TeamSpeaku na server' => [[$ms_row(2, 'teamspeak', 'up', 9999, 14400), $ms_row(7, 'vps', 'up', 9999, 2)],
        [7, 'up', null, 2, [2 => '', 7 => '- ']]],
    'a naopak ze serveru na TeamSpeak' => [[$ms_row(2, 'teamspeak', 'up', 9999, 2), $ms_row(7, 'vps', 'down', 9000, 14400)],
        [2, 'up', null, 2, [2 => '- ', 7 => '- ']]],
    'hlásí oba, TeamSpeak později' => [[$ms_row(2, 'teamspeak', 'up', 9999, 0), $ms_row(7, 'vps', 'up', 9999, 4)], [7, 'up', null, 0, [2 => '', 7 => '- ']]],
    'agent je u TeamSpeaku: všechno běží' => [[$ms_row(1, 'teamspeak', 'up', 9999, 2), $ms_svc('up', 9999, 2)], [1, 'up', null, 2, [1 => '- ', 3 => '']]],
    'agent je u TeamSpeaku a ten spadl sám' => [[$ms_row(1, 'teamspeak', 'down', 5, 2), $ms_svc('up', 9999, 2)], [1, 'up', null, 2, [1 => '- runs', 3 => '']]],
    'agent je u TeamSpeaku, oba mlčí a něco jiného odpovídá' => [[$ms_row(1, 'teamspeak', 'down', 12, 14), $ms_row(4, 'port', 'up')], [1, 'agent_silent', null, 0, [1 => '- agent', 4 => '']]],
    'agent je u TeamSpeaku a server má výpadek' => [[$ms_row(1, 'teamspeak', 'down', 12, 14), $ms_svc('up', 9999, 14)], [1, 'down', 12, 14, [1 => '- out', 3 => '+out']]],
    'agent je u TeamSpeaku a neběží jen druhá služba' => [[$ms_row(1, 'teamspeak', 'up', 9999, 2), $ms_svc('down', 30, 2)], [1, 'up', null, 2, [1 => '- ', 3 => 'runs']]],
    'zařízení bez agenta' => [[$ms_row(1, 'teamspeak', 'up'), $ms_row(2, 'port', 'down', 5)], null],
    'proces sám, server je v archivu' => [[$ms_svc('unknown', 10, 60)], null],
    'agent s klíčem hlídaného procesu z něj server nedělá' => [[$ms_row(3, 'agent_service', 'up', 9999, 1)], null],
    // The machine's own name for an address: every check from the hosting fails there, whatever the service does.
    'na adresu služby se hosting nikdy nedostane' => [[$ms_row(1, 'vps', 'up', 9999, 1, 0, [], $ms_ts3), $ms_row(2, 'teamspeak', 'down', 5, null, 0, ['target' => 'donald']),
        $ms_row(4, 'web', 'down', 5, null, 0, ['target' => 'http://192.168.1.5/']), $ms_row(3, 'agent_service', 'down', 5, null, 1, ['target' => 'ts3server'])],
        [1, 'up', null, 1, [1 => '- ', 2 => 'reach', 4 => 'reach', 3 => 'runs']]],
    'a nic se nezmění, když se server od té doby ještě neozval' => [[$ms_row(1, 'vps', 'up', 9999, 4), $ms_row(2, 'teamspeak', 'down', 1, null, 0, ['target' => 'donald'])],
        [1, 'up', null, 4, [1 => '- ', 2 => 'reach']]],
    'dole je celý server, na adrese už nesejde' => [[$ms_row(1, 'vps', 'down', 10, 60), $ms_row(2, 'teamspeak', 'down', 58, null, 0, ['target' => 'donald'])],
        [1, 'down', 10, 60, [1 => '- silent', 2 => 'out']]],
    'agent TeamSpeak na serveru vidí, jen zvenku neodpovídá' => [[$ms_row(1, 'vps', 'up', 9999, 1, 0, [], $ms_ts3), $ms_ts('down', 5), $ms_row(6, 'port', 'down', 5)],
        [1, 'up', null, 1, [1 => '- ', 2 => 'closed', 6 => 'runs']]],
    'to hlášení je z doby před výpadkem, nic neříká' => [[$ms_row(1, 'vps', 'up', 9999, 4, 0, [], $ms_ts3), $ms_ts('down', 1), $ms_row(4, 'web', 'up')],
        [1, 'up', null, 4, [1 => '- ', 2 => 'likely', 4 => '']]],
    'agent je u TeamSpeaku, vidí ho a zvenku neodpovídá' => [[$ms_row(1, 'teamspeak', 'down', 5, 2, 0, [], $ms_ts3), $ms_svc('up', 9999, 2)], [1, 'up', null, 2, [1 => '- closed', 3 => '']]],
    'agent hlásí, že TeamSpeak neběží' => [[$ms_row(1, 'vps', 'up', 9999, 1, 0, [], ['ts3_process' => null]), $ms_ts('down', 5)], [1, 'up', null, 1, [1 => '- ', 2 => 'runs']]],
] as $ms_what => [$ms_rows, $ms_expected]) {
    check("služba a její server: {$ms_what}", $ms_says($ms_rows), $ms_expected);
}
// Switched off, a silence is no outage: the monitor is down for its process only.
check('vypnutá detekce: mlčení serveru, kterému předtím chyběl proces, není výpadek',
    $ms_says([$ms_row(1, 'vps', 'down', 300, 180), $ms_svc('up', 9999, 180)], null), [1, 'quiet', null, 180, [1 => '- silent', 3 => '']]);
check('vypnutá detekce: server bez procesu, který hlásí, běží', $ms_says([$ms_row(1, 'vps', 'down', 300, 1), $ms_svc('up', 9999, 1)], null),
    [1, 'up', null, 1, [1 => '- process', 3 => '']]);
check('limit 5 minut: server má výpadek hned, ne až po jedenácti minutách', $ms_says([$ms_row(1, 'vps', 'down', 1, 6), $ms_svc('unknown', 1, 6)], 300),
    [1, 'down', 1, 6, [1 => '- silent', 3 => '+out']]);
$GLOBALS['system_settings'] = ['collection_rhythm' => json_encode(['standstills' => [[$ms_now - 3900, $ms_now - 300]]])];
check('po hodině, kdy stál monitoring sám, server výpadek nemá', $ms_says([$ms_row(1, 'teamspeak', 'down', 3, 70), $ms_svc('up', 9999, 70)]),
    [1, 'up', null, 70, [1 => '- unheard', 3 => '']]);
$GLOBALS['system_settings'] = [];
// The page names one server and the button restarts at the same one.
$ms_offer = ['restart_services' => [['name' => 'teamspeak', 'state' => 'failed']]];
foreach ([
    'server s TeamSpeakem' => [$ms_row(1, 'vps', 'up', 9999, 1, 0, [], $ms_offer), $ms_ts('down', 5), $ms_svc('up', 9999, 1)],
    'TeamSpeak s agentem' => [$ms_row(1, 'teamspeak', 'down', 5, 2, 0, [], $ms_offer), $ms_svc('up', 9999, 2)],
] as $ms_what => $ms_rows) {
    check("{$ms_what}: server na stránce je ten, u kterého se restartuje", bk_server_monitor($ms_rows)['id'] ?? null, bk_restart_agent($ms_rows)['id'] ?? 'nikdo');
}
$ms_lang = [$GLOBALS['BK_LANG'] ?? null, $GLOBALS['BK_STRINGS'] ?? null, $GLOBALS['BK_STRINGS_CS_FALLBACK'] ?? null];
$ms_text = fn (string $lang, mixed ...$args): string => bk_with_email_lang($lang, fn (): string => bk_server_advice_text(...$args));
$ms_gone = new class extends PDO {
    public function __construct() {}
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        throw new PDOException('MySQL server has gone away');
    }
};
$ms_log = ini_set('error_log', '/dev/null');
check('rada, která se nedá zjistit, zprávu nezastaví', [bk_server_advice($ms_gone, [1]), bk_server_advice($ms_gone, [])], [[], []]);
ini_set('error_log', (string)$ms_log);
check('rada se jménem serveru, routeru a beze jména', [$ms_text('cs', 'out', 'vps', 'web01', 'port'), $ms_text('cs', 'runs', 'openwrt', 'Turris', 'agent_service'), $ms_text('cs', 'runs', 'teamspeak', null, 'teamspeak')],
    ['Server web01 má výpadek, a s ním i tahle služba. Nejdřív je potřeba zprovoznit server.',
        'Router Turris běží, ale tahle služba ne. Je potřeba ji restartovat přímo na routeru.',
        'Server běží, ale tahle služba neodpovídá. Je potřeba se na ni podívat přímo na serveru, většinou pomůže restart.']);
check('a totéž anglicky', [$ms_text('en', 'out', 'openwrt', 'Turris', 'port'), $ms_text('en', 'process', 'vps', null, 'vps')],
    ['Router Turris is down, and this service with it. Get the router running first.',
        'Server is running, only a watched process is missing. It has to be started directly on the server.']);
check('mlčí agent: serveru samotnému rada o agentovi, službě na něm o ní', [$ms_text('cs', 'agent', 'vps', null, 'vps'), $ms_text('cs', 'agent', 'openwrt', 'Turris', 'port'), $ms_text('cs', 'likely', 'teamspeak', null, 'teamspeak')],
    ['Server nejspíš běží, něco na něm pořád odpovídá. Přestal z něj hlásit agent, je potřeba ho zkontrolovat přímo na serveru.',
        'Router Turris nejspíš běží, něco na něm pořád odpovídá. Na tuhle službu je potřeba se podívat přímo na routeru.',
        'Server nejspíš běží, něco na něm pořád odpovídá. Na tuhle službu je potřeba se podívat přímo na serveru.']);
check('špatná adresa a zavřená cesta zvenku: rada není restart', [$ms_text('cs', 'reach', 'vps', 'Donald', 'teamspeak'), $ms_text('cs', 'closed', 'vps', 'Donald', 'teamspeak'), $ms_text('en', 'closed', 'openwrt', null, 'teamspeak')],
    ['Hosting se na adresu téhle služby nedostane, takže neví, jestli běží. Restart nepomůže, zadejte veřejnou adresu, nebo ať ji hlídá agent na serveru.',
        'Server Donald běží a agent na něm tuhle službu vidí, jen neodpovídá zvenku. Nejdřív je potřeba zkontrolovat její port a firewall na serveru, restart až potom.',
        "Router is running and its agent sees this service there, it only isn't answering from outside. Check its port and the firewall on the router first, restart it only then."]);
foreach (['out', 'reach', 'runs', 'closed', 'likely', 'process', 'agent', 'silent', 'unheard'] as $ms_kind) {
    $ms_both = array_map(fn (string $ms_l): string => $ms_text($ms_l, $ms_kind, 'vps', 'web01', 'agent_service'), ['cs', 'en']);
    // A text that English lacks comes in Czech, so they have to differ.
    check("rada {$ms_kind} má v obou jazycích svá slova", [count(array_unique($ms_both)), preg_grep('/^(Server|Router|Hosting|The hosting) (?!.*server_advice).{20,}\.$/Du', $ms_both)], [2, $ms_both]);
}
[$GLOBALS['BK_LANG'], $GLOBALS['BK_STRINGS'], $GLOBALS['BK_STRINGS_CS_FALLBACK']] = $ms_lang;
$ms_tips = array_map(fn (string $kind): array => ['icon' => '', 'severity' => 'warn', 'text' => $kind, 'kind' => "knowledge_tip_{$kind}"],
    ['ts3_availability', 'ts3_process', 'ts3_version', 'web_tcp_fail', 'web_dns_fail', 'ssl_expiring', 'agent_old', 'cpu_high']);
$ms_left = fn (?string $advice): array => array_column(bk_tips_beside_advice($ms_tips, $advice), 'text');
check('vedle rady nezůstane tip, který říká totéž', [count($ms_left(null)), $ms_left('runs'), $ms_left('unheard') === $ms_left('runs'), $ms_left('out'), $ms_left('reach')],
    [8, ['ts3_process', 'ts3_version', 'web_tcp_fail', 'web_dns_fail', 'ssl_expiring', 'agent_old', 'cpu_high'], true, ['ts3_version', 'web_dns_fail', 'ssl_expiring', 'cpu_high'],
        ['ts3_process', 'ts3_version', 'web_dns_fail', 'ssl_expiring', 'agent_old', 'cpu_high']]);
$GLOBALS['system_settings'] = $ms_settings;

// --- Telegram: the chat of an account (telegram.php) ------------------------
// Should anything here call it after all, it ends at a closed port of this machine.
define('BK_TELEGRAM_API', 'https://127.0.0.1:1');
require_once __DIR__ . '/../telegram.php';
require_once __DIR__ . '/../alerts.php';
$tg_code = str_repeat('0a', 16);
$tg_update = fn (array $message = [], array $chat = []): array => ['update_id' => 5, 'message' => $message + ['message_id' => 1, 'date' => 1_800_000_000,
    'chat' => $chat + ['id' => 777000111, 'type' => 'private', 'first_name' => 'Jana', 'last_name' => 'Nováková', 'username' => 'jana_n'], 'text' => "/start {$tg_code}"]];
check('Start s kódem: kód, chat, kdo a kdy', bk_telegram_start_of($tg_update()),
    ['code' => $tg_code, 'chat' => 777000111, 'name' => 'Jana Nováková (@jana_n)', 'at' => 1_800_000_000]);
$tg_name = fn (array $chat): ?string => bk_telegram_start_of(['message' => ['text' => "/start {$tg_code}", 'chat' => $chat + ['id' => 1, 'type' => 'private']]])['name'] ?? null;
check('jméno: jen křestní, jen přezdívka, žádné, dlouhé', [$tg_name(['first_name' => 'Jana']), $tg_name(['username' => 'jana_n']), $tg_name(['first_name' => ['x']]),
    mb_strlen((string)$tg_name(['first_name' => str_repeat('ů', 300)]), 'UTF-8')], ['Jana', '@jana_n', '', 100]);
check('co stisk Start s kódem není', array_keys(array_filter([
    'nic' => null, 'text' => 'x', 'prázdno' => [], 'zpráva není pole' => ['message' => 'x'], 'zpráva bez chatu' => ['message' => ['text' => "/start {$tg_code}"]],
    'skupina' => $tg_update([], ['type' => 'group']), 'velká skupina' => $tg_update([], ['type' => 'supergroup', 'id' => -1001]),
    'upravená zpráva' => ['edited_message' => $tg_update()['message']], 'příspěvek kanálu' => ['channel_post' => $tg_update()['message']],
    'číslo chatu jako text' => $tg_update([], ['id' => '777000111']), 'obrázek bez textu' => $tg_update(['text' => null]), 'Start bez kódu' => $tg_update(['text' => '/start']),
    'jiná zpráva' => $tg_update(['text' => 'Ahoj']), 'kód velkými písmeny' => $tg_update(['text' => '/start ' . strtoupper($tg_code)]),
    'delší kód' => $tg_update(['text' => "/start {$tg_code}a"]), 'řádek navíc' => $tg_update(['text' => "/start {$tg_code}\n"]), 'slovo navíc' => $tg_update(['text' => "/start {$tg_code} a"]),
], fn (mixed $update): bool => bk_telegram_start_of($update) !== null)), []);
check('proč bot nejde použít', array_map('bk_telegram_problem', [401, 404, 409, 0, 502]), ['token', 'token', 'taken', 'no_answer', 'no_answer']);
$tg_settings = $GLOBALS['system_settings'] ?? [];
$GLOBALS['system_settings'] = ['telegram_chat_id' => '-1001'];
check('kam účtu psát: propojeno, vypnuto, nepropojeno, a i když je to společný chat', array_map('bk_telegram_chat', [
    ['telegram_chat_id' => 777, 'telegram_notifications' => 1], ['telegram_chat_id' => 777, 'telegram_notifications' => 0],
    ['telegram_chat_id' => null, 'telegram_notifications' => 1], ['telegram_chat_id' => -1001, 'telegram_notifications' => 1]]), ['777', '', '', '-1001']);

// The words, in the language of the reader.
$GLOBALS['system_settings'] = ['site_url' => 'https://status.example.test/status'];
$tg_lang = [$GLOBALS['BK_LANG'] ?? null, $GLOBALS['BK_STRINGS'] ?? null, $GLOBALS['BK_STRINGS_CS_FALLBACK'] ?? null];
$tg_alert = fn (int $id, string $name, string $status, string $reason, string $time = '04.03.2027 05:06:07'): array
    => ['monitor' => ['id' => $id, 'name' => $name], 'status' => $status, 'reason' => $reason, 'time' => $time];
$tg_text = fn (string $lang, mixed ...$args): string => bk_with_email_lang($lang, fn (): string => bk_alert_own_text(...$args));
check('výpadek: předmět e-mailu, důvod, čas a odkaz na monitor', [$tg_text('cs', 'down', [$tg_alert(7, 'web_api <test>', 'down', 'HTTP 503')]),
    $tg_text('en', 'down', [$tg_alert(7, 'web_api <test>', 'down', 'HTTP 503')])], [
    "🔴 DOWN (Výpadek): web_api <test>\nHTTP 503\n04.03.2027 05:06:07\nhttps://status.example.test/app/infrastructure/7",
    "🔴 DOWN (Outage): web_api <test>\nHTTP 503\n04.03.2027 05:06:07\nhttps://status.example.test/app/infrastructure/7"]);
check('návrat bez důvodu', $tg_text('cs', 'up', [$tg_alert(7, 'E-shop', 'up', '')]),
    "🟢 ONLINE (Zpět v provozu): E-shop\n04.03.2027 05:06:07\nhttps://status.example.test/app/infrastructure/7");
// What to do on the server stands on a line of its own, and nothing of it when nobody knows.
$tg_runs = ['kind' => 'runs', 'type' => 'agent_service', 'serverId' => 1, 'serverType' => 'vps', 'server' => 'web01'];
$tg_broker = $tg_alert(9, 'Broker', 'down', 'Služba neběží.') + ['advice' => $tg_runs];
check('výpadek služby: co s tím na serveru, a bez jména, kdo o serveru neví', [$tg_text('cs', 'down', [$tg_broker]), $tg_text('en', 'down', [['advice' => ['server' => null] + $tg_runs, 'reason' => ''] + $tg_broker])], [
    "🔴 DOWN (Výpadek): Broker\nSlužba neběží.\nServer web01 běží, ale tahle služba ne. Je potřeba ji restartovat přímo na serveru.\n04.03.2027 05:06:07\nhttps://status.example.test/app/infrastructure/9",
    "🔴 DOWN (Outage): Broker\nServer is running, but this service isn't. It has to be restarted directly on the server.\n04.03.2027 05:06:07\nhttps://status.example.test/app/infrastructure/9"]);
check('dva výpadky: rada stojí pod svou službou', $tg_text('cs', 'down', [$tg_broker, $tg_alert(8, 'Hlas', 'down', 'Timeout')]),
    "🔴 DOWN (Výpadek): Broker, Hlas\n• Broker: Služba neběží.\nServer web01 běží, ale tahle služba ne. Je potřeba ji restartovat přímo na serveru.\n• Hlas: Timeout\n04.03.2027 05:06:07\nhttps://status.example.test/app/");
$tg_two = [$tg_alert(7, 'E-shop', 'up', ''), $tg_alert(8, 'Router', 'up', 'Server opět komunikuje.', '04.03.2027 05:06:17')];
check('víc monitorů: řádek za každý, co dál nejde a odkaz na přehled', $tg_text('cs', 'up', $tg_two, [9 => 'Herní server']),
    "🟢 ONLINE (Zpět v provozu): E-shop, Router\n• E-shop\n• Router: Server opět komunikuje.\nDál nejde: Herní server\n04.03.2027 05:06:07\nhttps://status.example.test/app/");
check('co zadržely tiché hodiny: u každého jeho čas a stav, dole od kdy do kdy', $tg_text('en', 'quiet_hours', [
    $tg_alert(7, 'E-shop', 'latency_degraded', 'Odezva 2 s', '04.03.2027 22:58:30'), $tg_alert(7, 'E-shop', 'latency_recovered', '', '05.03.2027 05:30:20')]),
    "🌙 DURING QUIET HOURS: E-shop\n🐢 22:58 E-shop: SLOW RESPONSE. Odezva 2 s\n🟢 05:30 E-shop: RESPONSE BACK TO NORMAL\n04.03.2027 22:58 – 05.03.2027 05:30\nhttps://status.example.test/app/infrastructure/7");
$GLOBALS['system_settings'] = [];
check('bez adresy webu není odkaz', $tg_text('cs', 'up', [$tg_alert(7, 'E-shop', 'up', '')]), "🟢 ONLINE (Zpět v provozu): E-shop\n04.03.2027 05:06:07");
$tg_long = $tg_text('cs', 'down', array_map(fn (int $n): array => $tg_alert($n, "Server {$n} " . str_repeat('ž', 40), 'down', str_repeat('Chyba & <x> ', 50)), range(1, 60)));
preg_match('/^… a ještě (\d+)$/m', $tg_long, $tg_more);
check('šedesát monitorů s dlouhým důvodem: vejde se a řekne, kolik jich chybí', [mb_strlen($tg_long, 'UTF-8') < 3500, preg_match_all('/^• /m', $tg_long) + (int)($tg_more[1] ?? 0)], [true, 60]);

$tg_report = ['outages' => [['name' => 'db_main', 'status' => 'down', 'duration_secs' => 7200, 'reason' => 'HTTP 502'], ['name' => 'Web', 'status' => 'down', 'duration_secs' => null]],
    'silent' => [], 'incidents' => [['title' => 'Únik', 'age_secs' => 3 * 86400]], 'problem_count' => 3];
$tg_remind = fn (string $lang, array $report): string => bk_with_email_lang($lang, fn (): string => bk_daily_reminder_own_text($report));
check('denní připomínka: oddíly jako v e-mailu, prázdný se vynechá', $tg_remind('cs', $tg_report), "🔔 Denní připomínka: pořád je něco rozbité"
    . "\n\nVýpadky a varování:\n• db_main – DOWN, trvá 2 h. HTTP 502\n• Web – DOWN, délka není známá\n\nNepřevzaté incidenty:\n• Únik – nikdo ho nepřevzal 3 d");
$tg_known = $tg_report['outages'][0] + ['advice' => $tg_runs];
check('denní připomínka: co s tím stojí celé pod výpadkem, i když se jeho důvod nevejde', $tg_remind('cs', ['outages' => [['reason' => str_repeat('x', 300)] + $tg_known], 'incidents' => []] + $tg_report),
    "🔔 Denní připomínka: pořád je něco rozbité\n\nVýpadky a varování:\n" . mb_strimwidth('• db_main – DOWN, trvá 2 h. ' . str_repeat('x', 300), 0, 202, '…', 'UTF-8')
    . "\nServer web01 běží, ale tahle služba ne. Je potřeba ji restartovat přímo na serveru.");
$tg_many = $tg_remind('en', ['outages' => array_fill(0, 9, $tg_report['outages'][0]), 'incidents' => []] + $tg_report);
check('devět výpadků: šest řádků a počet zbylých', [preg_match_all('/^• /m', $tg_many), str_ends_with($tg_many, "\n… and 3 more")], [6, true]);
[$GLOBALS['BK_LANG'], $GLOBALS['BK_STRINGS'], $GLOBALS['BK_STRINGS_CS_FALLBACK']] = $tg_lang;
$GLOBALS['system_settings'] = $tg_settings;

$failed = bk_test_report('čisté funkce');
exit($failed > 0 ? 1 : 0);
