<?php
/**
 * When the registration of a website's domain ends. It takes the site and its
 * mail down with it, and no check sees that coming.
 *
 * One row of `domains` is one registered name, however many websites are on
 * it. Its registry says the day, asked once a day over RDAP or WHOIS, and where
 * it does not, an administrator types it in. The administrators get a message
 * ahead of it, and the findings and the infrastructure report list it.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

/** Endings without a registry: local networks, tests and examples. */
const BK_DOMAIN_LOCAL = ['arpa', 'corp', 'example', 'home', 'internal', 'intranet', 'invalid', 'lan', 'local', 'localhost', 'onion', 'test'];

/**
 * Services that give out names under their own. A site there has no
 * registration that could end, and the end of the service's own name is not
 * its business. First the hosts of websites and apps, then what names a home
 * connection or a tunnel.
 */
const BK_DOMAIN_SHARED = [
    'amazonaws.com', 'azurestaticapps.net', 'azurewebsites.net', 'blogspot.com', 'carrd.co', 'cloudfront.net', 'codeberg.page',
    'estranky.cz', 'eu.org', 'firebaseapp.com', 'fly.dev', 'github.io', 'gitlab.io', 'herokuapp.com', 'myshopify.com', 'myshoptet.com',
    'netlify.app', 'notion.site', 'onrender.com', 'pages.dev', 'r2.dev', 'railway.app', 'readthedocs.io', 'replit.app', 'streamlit.app',
    'surge.sh', 'vercel.app', 'web.app', 'webflow.io', 'webnode.com', 'webnode.cz', 'webnode.page', 'weebly.com', 'wixsite.com',
    'wordpress.com', 'workers.dev', 'wz.cz',
    'asuscomm.com', 'ddns.net', 'dedyn.io', 'duckdns.org', 'dyndns.org', 'dynu.net', 'dynv6.net', 'freeddns.org', 'hopto.org', 'mooo.com',
    'myds.me', 'myfritz.net', 'myftp.org', 'myqnapcloud.com', 'ngrok-free.app', 'ngrok.app', 'ngrok.io', 'nip.io', 'no-ip.org',
    'servegame.com', 'sslip.io', 'synology.me', 'sytes.net', 'tplinkdns.com', 'trycloudflare.com', 'ts.net', 'zapto.org',
];

/** What national registries put before their ending: example.co.uk, example.com.pl. */
const BK_DOMAIN_SECOND = ['ac', 'co', 'com', 'edu', 'go', 'gob', 'gov', 'gv', 'ltd', 'me', 'mil', 'ne', 'net', 'nom', 'or', 'org', 'plc', 'sch'];

/** IANA's list of the endings whose registry answers over RDAP, and where (RFC 9224). */
const BK_DOMAIN_REGISTRIES = 'https://data.iana.org/rdap/dns.json';

/**
 * Endings that are not on that list and whose registry says the day over WHOIS.
 * Each of them was asked in December 2026 (tests/fixtures/whois_answers.php).
 */
const BK_DOMAIN_WHOIS = [
    'cn' => 'whois.cnnic.cn', 'co' => 'whois.registry.co', 'dk' => 'whois.punktum.dk', 'ee' => 'whois.tld.ee', 'hr' => 'whois.dns.hr',
    'ie' => 'whois.weare.ie', 'io' => 'whois.nic.io', 'it' => 'whois.nic.it', 'kz' => 'whois.nic.kz', 'lt' => 'whois.domreg.lt',
    'md' => 'whois.nic.md', 'me' => 'whois.nic.me', 'mx' => 'whois.mx', 'ru' => 'whois.tcinet.ru', 'se' => 'whois.iis.se',
    'sh' => 'whois.nic.sh', 'sk' => 'whois.sk-nic.sk', 'us' => 'whois.nic.us', 'vc' => 'whois.identitydigital.services',
];

/**
 * Endings whose registry does not publish the day and extends every
 * registration by a year unless it was cancelled before its end. A day typed in
 * for them moves by a year when it has passed and the domain is still in DNS.
 */
const BK_DOMAIN_YEARLY = ['eu'];

/**
 * The registered name of a website's address: "example.cz" of
 * "https://www.example.cz/shop". Null for an IP address, a name of a local
 * network and one that belongs to a service (BK_DOMAIN_SHARED).
 */
function bk_domain_name(string $target): ?string {
    // Not parse_url(): with a UTF-8 locale it can put "_" into a name with accents.
    preg_match('~^(?:[a-z][a-z0-9+.-]*://)?(?:[^/?#@]*@)?([^/?#:]*)~i', trim($target), $found);
    $host = $found[1] ?? '';
    if (preg_match('/[^\x00-\x7F]/', $host) === 1) {
        $host = function_exists('idn_to_ascii') ? (string)idn_to_ascii($host) : '';
    }
    $host = rtrim(strtolower($host), '.');
    if (preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*[a-z0-9]$/', $host) !== 1) {
        return null;
    }
    $labels = explode('.', $host);
    $ending = $labels[count($labels) - 1];
    if (in_array($ending, BK_DOMAIN_LOCAL, true)
        || array_filter(BK_DOMAIN_SHARED, fn (string $shared): bool => str_ends_with('.' . $host, '.' . $shared)) !== []) {
        return null;
    }
    $national = strlen($ending) === 2 && in_array($labels[count($labels) - 2], BK_DOMAIN_SECOND, true);
    return implode('.', array_slice($labels, $national ? -3 : -2));
}

/** "cz" of "example.cz". */
function bk_domain_ending(string $name): string {
    return substr((string)strrchr($name, '.'), 1);
}

/** How many days ahead of the end the first message goes out, 0 = nobody watches the domains. */
function bk_domain_alert_days(): int {
    return max(0, (int)get_setting('domain_alert_days', '30'));
}

/**
 * The domains of the websites that are not archived, by name. Those deleted or
 * gone are first, then by the end, those nobody knows the day of are last.
 *
 * `state`: off when nobody watches it, unknown without the day, ok, ending
 * within the limit, or what is known once it has ended:
 *
 *  - ended: only that it has come. It was typed in, or the registry has not
 *    answered since.
 *  - expired: the registry has confirmed it since.
 *  - renewing: the registry has extended it on its own, which the company it
 *    was bought from can still take back.
 *  - deleted: the registry is deleting it, or has no such name any more.
 *  - gone: it has left DNS and none of its websites runs. Its registry does not
 *    say more, so it may be only suspended.
 *
 * `registry` is what came of the last question, see bk_domains_ask(). `yearly`
 * is BK_DOMAIN_YEARLY.
 *
 * @return array<string, array{name: string, monitors: list<array{id: int, name: string, type: string, status: string}>, state: string,
 *         endsOn: ?string, days: ?int, watched: bool, yearly: bool, registry: ?string, askedAt: ?int, answeredAt: ?int, seenAt: ?int, told: ?int, triedAt: ?int}>
 */
function bk_domains(PDO $pdo, int $now): array {
    $limit = bk_domain_alert_days();
    $rows = array_column($pdo->query('SELECT * FROM domains')->fetchAll(PDO::FETCH_ASSOC), null, 'name');
    $sites = $pdo->query("SELECT id, name, type, status, target FROM monitors WHERE type = 'web' AND archived_at IS NULL ORDER BY id");
    $domains = [];
    foreach ($sites->fetchAll(PDO::FETCH_ASSOC) as $site) {
        $name = bk_domain_name((string)$site['target']);
        if ($name === null) {
            continue;
        }
        if (!isset($domains[$name])) {
            $row = $rows[$name] ?? [];
            $ends_on = $row['ends_on'] ?? null;
            $watched = (int)($row['watched'] ?? 1) === 1;
            $registry = $row['registry'] ?? null;
            $at = fn (string $column): ?int => isset($row[$column]) ? (int)strtotime($row[$column]) : null;
            $answered_at = $at('answered_at');
            // Between two midnights, rounded: a day in March has 23 hours.
            $days = $ends_on === null ? null
                : (int)round(((int)strtotime($ends_on) - (int)strtotime(date('Y-m-d', $now))) / 86400);
            $domains[$name] = ['name' => $name, 'monitors' => [], 'state' => match (true) {
                !$watched || $limit === 0 => 'off',
                $registry === 'deleted', $registry === 'gone' => $registry,
                $days === null => 'unknown',
                $days >= 0 => $days <= $limit ? 'ending' : 'ok',
                $registry === 'renewing' => 'renewing',
                $answered_at === null => 'ended',
                $registry === 'not_found' => 'deleted',
                default => date('Y-m-d', $answered_at) > $ends_on ? 'expired' : 'ended',
            }, 'endsOn' => $ends_on, 'days' => $days, 'watched' => $watched, 'yearly' => in_array(bk_domain_ending($name), BK_DOMAIN_YEARLY, true),
                'registry' => $registry, 'askedAt' => $at('asked_at'), 'answeredAt' => $answered_at, 'seenAt' => $at('seen_at'),
                'told' => isset($row['told']) ? (int)$row['told'] : null, 'triedAt' => $at('tried_at')];
        }
        $domains[$name]['monitors'][] = ['id' => (int)$site['id'], 'name' => (string)$site['name'], 'type' => (string)$site['type'], 'status' => (string)$site['status']];
    }
    $rank = fn (array $domain): array => [!in_array($domain['state'], ['deleted', 'gone'], true), $domain['days'] ?? PHP_INT_MAX, $domain['name']];
    uasort($domains, fn (array $a, array $b): int => $rank($a) <=> $rank($b));
    return $domains;
}

/**
 * One question: a GET of a public list or of a registry (RDAP), one over WHOIS
 * (whois://server/example.sk) or to DNS (dns://example.eu). All three answer in
 * the same way, with the codes of HTTP.
 *
 * @return array{code: int, body: string, errno: int}
 */
function bk_domain_fetch(string $address): array {
    [$scheme, $rest] = explode('://', $address, 2);
    return match ($scheme) {
        'whois' => bk_domain_whois(...explode('/', $rest, 2)),
        'dns' => bk_domain_dns($rest),
        default => bk_domain_get($address),
    };
}

/**
 * One question over WHOIS (RFC 3912): the name goes out and a text comes back.
 * The server may carry a port, 43 is the usual one. $seconds are for the
 * connection, and then again for the text.
 *
 * @return array{code: int, body: string, errno: int}
 */
function bk_domain_whois(string $server, string $name, int $seconds = 5): array {
    [$host, $port] = explode(':', "{$server}:43");
    // Over IPv4: an address that does not answer over IPv6 would take the whole time.
    $socket = @fsockopen(gethostbyname($host), (int)$port, $errno, $error, $seconds);
    if ($socket === false) {
        return ['code' => 0, 'body' => '', 'errno' => -1];
    }
    stream_set_timeout($socket, $seconds);
    fwrite($socket, "{$name}\r\n");
    // An answer has a few kB and comes at once. Cron waits for it, so one that only trickles is cut off.
    $said = '';
    $until = microtime(true) + $seconds;
    do {
        $part = (string)fread($socket, 8192);
        $said .= $part;
    } while ($part !== '' && strlen($said) < 65536 && microtime(true) < $until);
    // One without its end may lack the day.
    $whole = stream_get_meta_data($socket)['eof'];
    fclose($socket);
    return $whole ? bk_domain_whois_read($said) : ['code' => 0, 'body' => '', 'errno' => -1];
}

/**
 * A WHOIS text as an answer over RDAP, as far as bk_domain_verdict() reads it.
 * Every registry words the lines its own way. Pure.
 *
 * @return array{code: int, body: string, errno: int}
 */
function bk_domain_whois_read(string $text): array {
    $line = static fn (string $label, string $value): string => preg_match("/^[ \t]*(?:{$label})[ .\t]*:[ \t]*{$value}/mi", $text, $found) === 1 ? $found[1] : '';
    $day = $line('valid until|paid-till|(?:[a-z]+[ \t]+)*expir\w*(?:[ \t]+\w+)?', '(\S+)');
    if ($day === '' && preg_match('/not[ _]found|no (?:data|entries) found|nothing found|no matching record|status:[ \t]*available/i', $text) === 1) {
        return ['code' => 404, 'body' => '', 'errno' => 0];
    }
    // "autoRenewPeriod" is "auto renew period" in RDAP (RFC 8056).
    preg_match_all('/^[ \t]*(?:domain[ \t]+)?status[ .]*:(.*)$/mi', $text, $states);
    preg_match_all('/[a-z]+/i', implode(' ', $states[1]), $words);
    return ['code' => 200, 'body' => (string)json_encode([
        'ldhName' => $line('(?:domain[ \t]*)?(?:name)?', '(\S+)[ \t]*\r?$'),
        'status' => (array)preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $words[0]),
        'events' => [['eventAction' => 'expiration', 'eventDate' => $day]],
    ]), 'errno' => 0];
}

/**
 * Whether the registry has a domain, by DNS: 200 when it has name servers there
 * and 404 when it has none, though the ending has.
 *
 * @return array{code: int, body: string, errno: int}
 */
function bk_domain_dns(string $name): array {
    // The dot at the end: the name as it is, not one of the server's own network.
    $servers = static fn (string $zone): array|false => @dns_get_record("{$zone}.", DNS_NS);
    $has = $servers($name);
    $code = $has === false ? 0 : ($has !== [] ? 200 : ($servers(bk_domain_ending($name)) ? 404 : 0));
    return ['code' => $code, 'body' => '', 'errno' => 0];
}

/**
 * One GET. The certificate is verified and no redirect is followed.
 *
 * @return array{code: int, body: string, errno: int}
 */
function bk_domain_get(string $url): array {
    $ch = curl_init($url);
    if ($ch === false) {
        return ['code' => 0, 'body' => '', 'errno' => -1];
    }
    $body = '';
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => ['Accept: application/rdap+json, application/json'],
        CURLOPT_USERAGENT => 'status-monitor/1.0',
        // The list has 70 kB, an answer about a domain a few.
        CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body): int {
            $body .= $chunk;
            return strlen($body) > 1048576 ? 0 : strlen($chunk);
        },
    ]);
    curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => $body, 'errno' => curl_errno($ch)];
}

/**
 * Where the registry of an ending answers, by IANA's list or else over WHOIS.
 * Null when neither has an address for it, false when the list cannot be read.
 *
 * The endings that were needed are kept for thirty days, and longer when the
 * list does not answer then.
 *
 * @param callable(string): array{code: int, body: string, errno: int} $fetch
 */
function bk_domain_registry(PDO $pdo, string $ending, int $now, callable $fetch): string|false|null {
    $kept = json_decode((string)get_setting('domain_registries', ''), true);
    ['at' => $at, 'services' => $known] = is_array($kept) ? $kept : ['at' => 0, 'services' => []];
    if (!array_key_exists($ending, $known) || $now - $at >= 30 * 86400) {
        $answer = $fetch(BK_DOMAIN_REGISTRIES);
        $list = $answer['errno'] === 0 && $answer['code'] === 200 ? json_decode($answer['body'], true) : null;
        $texts = fn (mixed $list): array => array_filter((array)$list, 'is_string');
        if (is_array($list) && !empty($list['services']) && is_array($list['services'])) {
            $known = array_fill_keys([...array_keys($known), $ending], null);
            // One service is two lists, the endings and the addresses it has for them.
            foreach ($list['services'] as $service) {
                $address = current(preg_grep('~^https://~', $texts($service[1] ?? [])) ?: []) ?: null;
                foreach (array_intersect($texts($service[0] ?? []), array_keys($known)) as $served) {
                    $known[$served] = $address;
                }
            }
            bk_setting_set($pdo, 'domain_registries', (string)json_encode(['at' => $now, 'services' => $known]));
        }
    }
    if (!array_key_exists($ending, $known)) {
        return false;
    }
    return $known[$ending] ?? (isset(BK_DOMAIN_WHOIS[$ending]) ? 'whois://' . BK_DOMAIN_WHOIS[$ending] : null);
}

/**
 * What a registry's answer about a domain means. Pure.
 *
 *  - ok: the day its registration ends.
 *  - renewing: the registry has extended it by a year on its own and the
 *    company it was bought from can still take that back, so the day is the
 *    one before the extension.
 *  - deleted: it is being deleted. Only the company can still save it.
 *  - not_found: the registry has no such name.
 *  - no_date: it did not say the day.
 *  - no_answer: anything else, a question for later.
 *
 * bk_domains_ask() adds two: no_service, there is nobody to ask, and gone, the
 * domain has left DNS and none of its websites runs. When the registry has no
 * such name either, it is deleted.
 *
 * @param array{code: int, body: string, errno: int} $answer
 * @return array{0: string, 1: ?string} the outcome and the day
 */
function bk_domain_verdict(string $name, array $answer): array {
    if ($answer['errno'] === 0 && $answer['code'] === 404) {
        return ['not_found', null];
    }
    $said = $answer['errno'] === 0 && $answer['code'] === 200 ? json_decode($answer['body'], true) : null;
    $about = is_array($said) && is_string($said['ldhName'] ?? null) ? rtrim(strtolower($said['ldhName']), '.') : null;
    if ($about !== $name) {
        return ['no_answer', null];
    }
    // The words of RFC 8056. A domain being deleted often comes without the day.
    $status = array_map('strtolower', array_filter((array)($said['status'] ?? []), 'is_string'));
    if (in_array('redemption period', $status, true)
        || (in_array('pending delete', $status, true) && !in_array('pending restore', $status, true))) {
        return ['deleted', null];
    }
    foreach ((array)($said['events'] ?? []) as $event) {
        $date = is_array($event) && ($event['eventAction'] ?? null) === 'expiration' ? $event['eventDate'] ?? null : null;
        if (is_string($date) && preg_match('/^2\d{3}-\d{2}-\d{2}/', $date) === 1 && ($at = strtotime($date)) !== false) {
            return in_array('auto renew period', $status, true) ? ['renewing', date('Y-m-d', (int)strtotime('-1 year', $at))] : ['ok', date('Y-m-d', $at)];
        }
    }
    return ['no_date', null];
}

/** Whether the registry was asked about a domain on the day of $now. */
function bk_domain_asked_today(array $domain, int $now): bool {
    return $domain['askedAt'] !== null && date('Y-m-d', $domain['askedAt']) === date('Y-m-d', $now);
}

/**
 * Asks the registry about one domain, the one it was asked about longest ago.
 * Each has its turn once a day, and after an hour again when there was no
 * answer. Nobody is asked about a domain that is not watched.
 *
 * The day the registry says replaces the one that is stored, whoever that was
 * from. $fetch replaces the network in tests.
 *
 * @param ?callable(string): array{code: int, body: string, errno: int} $fetch
 * @return ?string the domain, null when none was due
 */
function bk_domains_ask(PDO $pdo, int $now, ?callable $fetch = null): ?string {
    $due = array_filter(bk_domains($pdo, $now), fn (array $domain): bool => $domain['state'] !== 'off'
        && (!bk_domain_asked_today($domain, $now) || ($domain['registry'] === 'no_answer' && $now - $domain['askedAt'] >= 3600)));
    uasort($due, fn (array $a, array $b): int => $a['askedAt'] <=> $b['askedAt']);
    $name = array_key_first($due);
    if ($name === null) {
        return null;
    }
    $time = date('Y-m-d H:i:s', $now);
    // Written down first: a question that ends the run must not come back every minute.
    $pdo->prepare('INSERT INTO domains (name, asked_at) VALUES (?, ?) ON DUPLICATE KEY UPDATE asked_at = VALUES(asked_at)')->execute([$name, $time]);
    $fetch ??= 'bk_domain_fetch';
    $service = bk_domain_registry($pdo, bk_domain_ending($name), $now, $fetch);
    [$outcome, $ends_on] = match (true) {
        $service === null => ['no_service', null],
        $service === false => ['no_answer', null],
        default => bk_domain_verdict($name, $fetch(rtrim($service, '/') . (str_starts_with($service, 'whois:') ? '/' : '/domain/') . rawurlencode($name))),
    };
    // Where the registry does not say the day or does not know the name, DNS shows whether it has the domain. It is asked every
    // day: a domain can be cancelled at any time, and also hours after its end, when the day typed in has already moved.
    ['days' => $days, 'monitors' => $sites, 'registry' => $before] = $domain = $due[$name];
    $has = in_array($outcome, ['no_service', 'no_date', 'not_found'], true) ? $fetch("dns://{$name}")['code'] : null;
    $seen = $has === 200 || in_array($outcome, ['ok', 'renewing', 'deleted'], true);
    // One that was never seen is a typing error in the address of the website.
    if ($has === 404 && $domain['seenAt'] !== null && array_intersect(['up', 'warning'], array_column($sites, 'status')) === []) {
        $outcome = $outcome === 'not_found' ? 'deleted' : 'gone';
    } elseif ($has === 200 && $outcome === 'not_found') {
        // That was not the registry then. Its address may have moved.
        $outcome = 'no_answer';
    } elseif ($has === 200 && $days !== null && $days < 0 && $domain['yearly']) {
        // Still nobody's word but the administrator's. More than a year when nobody has watched it meanwhile.
        $next = $domain['endsOn'];
        do {
            $next = date('Y-m-d', (int)strtotime("{$next} +1 year"));
        } while ($next < date('Y-m-d', $now));
        bk_domain_store($pdo, $name, $next, null);
    } elseif (($has === 0 || $outcome === 'no_answer') && in_array($before, ['renewing', 'deleted', 'gone'], true)) {
        // Silence takes nothing back. The administrators would hear about it again after the next answer.
        $outcome = $before;
    } elseif ($has === 0 && $outcome !== 'not_found' && $days !== null && $days < 0 && $domain['yearly']) {
        // Whether it was extended is only in DNS, so one lost answer means another question in an hour.
        $outcome = 'no_answer';
    }
    $pdo->prepare('UPDATE domains SET registry = ?, seen_at = IF(?, ?, seen_at) WHERE name = ?')->execute([$outcome, (int)$seen, $time, $name]);
    // A later day next to a registration the registry extended on its own is the administrator's word that it is paid.
    if ($ends_on !== null && ($outcome !== 'renewing' || $ends_on >= (string)$domain['endsOn'])) {
        bk_domain_store($pdo, $name, $ends_on, $time);
    }
    return $name;
}

/**
 * Stores the day a registration ends. Another one than before is told from the
 * start.
 *
 * @param ?string $answered_at when the registry said it, null when an administrator did
 */
function bk_domain_store(PDO $pdo, string $name, ?string $ends_on, ?string $answered_at): void {
    // MySQL assigns from the left, so ends_on comes last.
    $pdo->prepare('UPDATE domains SET told = IF(ends_on <=> ?, told, NULL), tried_at = IF(ends_on <=> ?, tried_at, NULL),
            answered_at = ?, ends_on = ? WHERE name = ?')
        ->execute([$ends_on, $ends_on, $answered_at, $ends_on, $name]);
}

/**
 * The step a domain has reached on its way to the end, as days: the limit, two
 * weeks, a week, a day, and -1 once it is over. Null before the first.
 */
function bk_domain_step(int $days, int $limit): ?int {
    foreach ([-1, 1, 7, 14] as $step) {
        if ($days <= $step && $step < $limit) {
            return $step;
        }
    }
    return $days <= $limit ? $limit : null;
}

/**
 * What the texts about a domain print: its name, the day and the days left.
 * The last one says where a new day comes from: 1 from its registry, 2 from
 * BK_DOMAIN_YEARLY and 0 from an administrator.
 *
 * @param array{name: string, endsOn: ?string, days: ?int, registry: ?string, yearly: bool} $domain
 * @return array{0: string, 1: string, 2: int, 3: int}
 */
function bk_domain_params(array $domain): array {
    return [$domain['name'], $domain['endsOn'] === null ? '' : date('j. n. Y', (int)strtotime($domain['endsOn'])),
        (int)$domain['days'], $domain['registry'] === 'ok' ? 1 : ($domain['yearly'] ? 2 : 0)];
}

/**
 * A sentence about one domain and what to do about it, in the language set
 * when it is called.
 *
 * @param array{0: string, 1: string, 2: int, 3: int} $params bk_domain_params()
 * @return array{0: string, 1: string}
 */
function bk_domain_words(string $state, array $params): array {
    $said = vsprintf(t("domain_{$state}"), $params);
    return [$state === 'unknown' ? $said : sprintf(t('domain_sentence'), $params[0], $said), in_array($state, ['ending', 'ended'], true)
        ? t('domain_renew_hint') . ' ' . t(match ($params[3]) {
            1 => 'domain_new_day_found',
            2 => 'domain_new_day_moves',
            default => 'domain_new_day_typed',
        })
        : t("domain_{$state}_hint")];
}

/**
 * The message about domains that end, as subject, HTML and short text. One
 * domain is said in the subject. More of them are sentences below it, those
 * with the same advice together.
 *
 * @param non-empty-list<array{name: string, state: string, endsOn: ?string, days: ?int, registry: ?string, yearly: bool}> $domains
 * @return array{0: string, 1: string, 2: string}
 */
function bk_domain_message(array $domains): array {
    $advice = [];
    foreach ($domains as $domain) {
        [$sentence, $hint] = bk_domain_words($domain['state'], bk_domain_params($domain));
        $advice[$hint][] = $sentence;
    }
    $lines = [];
    foreach ($advice as $hint => $sentences) {
        $lines = [...$lines, ...(count($domains) === 1 ? [] : array_map(fn (string $said): string => $said . '.', $sentences)), $hint];
    }
    $subject = '🌐 ' . (count($domains) === 1 ? $sentence : sprintf(t('domain_many'), bk_alert_names(array_column($domains, 'name'), 60)));
    $html = render_email_wrapper($subject, '', '#f39c12',
        implode('', array_map(fn (string $line): string => '<p style="font-size:14px;">' . htmlspecialchars($line) . '</p>', $lines)));
    return [$subject, $html, implode("\n", [$subject, ...$lines])];
}

/**
 * Cron's turn with the domains: one message to the administrators about those
 * that reached the next step (bk_domain_step). It waits for the hour of the
 * daily reminder, for the end of the quiet hours, and until the registry has
 * been asked about each of them that day (bk_domains_ask). A domain extended
 * every year waits a day longer when nobody has answered since its end.
 *
 * A message no channel took is tried again in an hour. $notify replaces the
 * channels in tests.
 *
 * @param ?callable(string, callable, int): array{attempted: int, sent: int, unknown: int, failed: int} $notify
 * @return list<string> the domains the administrators were told about
 */
function bk_domains_run(PDO $pdo, int $now, ?callable $notify = null): array {
    if (!bk_daily_notice_due('', $now)) {
        return [];
    }
    $domains = bk_domains($pdo, $now);
    if (array_filter($domains, fn (array $domain): bool => $domain['state'] !== 'off' && !bk_domain_asked_today($domain, $now)) !== []) {
        return [];
    }
    $due = [];
    foreach ($domains as $name => $domain) {
        if ($domain['yearly'] && $domain['days'] === -1 && $domain['registry'] === 'no_answer') {
            // It ended yesterday and is extended as a rule. A day of questions first, one an hour.
            continue;
        }
        $step = match ($domain['state']) {
            'off', 'unknown', 'ok' => null,
            'deleted', 'gone' => -2,
            default => bk_domain_step((int)$domain['days'], bk_domain_alert_days()),
        };
        if (($step === null && ($domain['told'] !== null || $domain['triedAt'] !== null)) || ($domain['told'] === -2 && $step !== -2)) {
            // Renewed, back in the registry, or nobody watches it any more: what comes next is told from the start.
            $pdo->prepare('UPDATE domains SET told = NULL, tried_at = NULL WHERE name = ?')->execute([$name]);
            $domain['told'] = $domain['triedAt'] = null;
        }
        if ($step !== null && ($domain['told'] === null || $step < $domain['told'])
            && ($domain['triedAt'] === null || $now - $domain['triedAt'] >= 3600)) {
            $due[$name] = $domain + ['step' => $step];
        }
    }
    if ($due === []) {
        return [];
    }
    foreach ($due as $name => $domain) {
        // Written down before it is told: a message that ends the run must not come back every minute.
        $pdo->prepare('UPDATE domains SET tried_at = ? WHERE name = ?')->execute([date('Y-m-d H:i:s', $now), $name]);
        if ($domain['triedAt'] === null) {
            $said = bk_with_email_lang('cs', fn (): string => bk_domain_words($domain['state'], bk_domain_params($domain))[0] . '.');
            foreach ($domain['monitors'] as $site) {
                log_monitor_event($pdo, $site['id'], $site['name'], $site['type'], 'domain_warning', $said);
            }
        }
    }
    $notify ??= fn (string $status, callable $render, int $priority): array => bk_send_admin_notice($pdo, $status, $render, $priority);
    $sent = $notify('domain_ending', fn (): array => bk_domain_message(array_values($due)), 0);
    if ($sent['sent'] + $sent['unknown'] === 0) {
        return [];
    }
    foreach ($due as $name => $domain) {
        $pdo->prepare('UPDATE domains SET told = ?, tried_at = NULL WHERE name = ?')->execute([$domain['step'], $name]);
    }
    return array_keys($due);
}

/**
 * What the findings say about the domains, by name (bk_attention_reason_text).
 * That nobody knows the day is only information, and not before the registry
 * has been asked.
 *
 * @param array<string, array{name: string, state: string, endsOn: ?string, days: ?int, registry: ?string, yearly: bool}> $domains bk_domains()
 * @return array<string, list<array{kind: string, severity: string, params: list<string|int>}>>
 */
function bk_domain_reasons(array $domains): array {
    $told = array_filter($domains, fn (array $domain): bool => !in_array($domain['state'], ['off', 'ok'], true)
        && ($domain['state'] !== 'unknown' || $domain['registry'] !== null));
    return array_map(fn (array $domain): array => [['kind' => 'domain_' . $domain['state'], 'severity' => match ($domain['state']) {
        'unknown', 'renewing' => 'info',
        'expired', 'deleted', 'gone' => 'critical',
        default => 'warning',
    }, 'params' => bk_domain_params($domain)]], $told);
}

/**
 * Stores what an administrator says about a domain of a website: the day its
 * registration ends, '' when it is not known and null to leave it as it is,
 * and whether anybody is to be warned.
 *
 * @return ?string what is wrong: unknown_domain, not_a_date, past or too_far
 */
function bk_domain_save(PDO $pdo, string $name, ?string $ends_on, bool $watched, int $now): ?string {
    $domain = bk_domains($pdo, $now)[$name] ?? null;
    if ($domain === null) {
        return 'unknown_domain';
    }
    // The day already stored may be over, and the switch next to it has to work all the same.
    $changed = $ends_on !== null && $ends_on !== (string)$domain['endsOn'];
    if ($changed && $ends_on !== '') {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $ends_on);
        if ($day === false || $day->format('Y-m-d') !== $ends_on) {
            return 'not_a_date';
        }
        if ($ends_on < date('Y-m-d', $now)) {
            return 'past';
        }
        if ($ends_on > date('Y-m-d', (int)strtotime('+11 years', $now))) {
            return 'too_far';
        }
    }
    $pdo->prepare('INSERT INTO domains (name, watched) VALUES (?, ?) ON DUPLICATE KEY UPDATE watched = VALUES(watched)')->execute([$name, (int)$watched]);
    if ($changed) {
        bk_domain_store($pdo, $name, $ends_on === '' ? null : $ends_on, null);
        // That it has left DNS was about the registration before. DNS is asked again the next day, it may not know the new one yet.
        $pdo->prepare("UPDATE domains SET registry = 'no_service' WHERE name = ? AND registry = 'gone'")->execute([$name]);
    }
    return null;
}
