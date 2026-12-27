<?php
/**
 * The link from a device to the control panel of the hosting it runs on
 * (SolusVM 1, its client API): is the server switched on, as its provider
 * sees it, and switching it on when it is not.
 *
 * Silence says little about a rented server. The agent and the services are
 * just as quiet when only the network is down, and behind a shared address
 * the provider's own machine goes on answering ping. The panel knows.
 *
 * A file of its own so functions.php does not grow. It is loaded by cron.php
 * and by the actions of api.php that need it.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

/** An agent this quiet is not just between two reports (bk_agent_backup_says_up counts the same way). */
const BK_HOSTING_SILENT_SECS = 660;
/** The panel has to say "off" for five minutes, less the ten seconds a cron minute may be short of. */
const BK_HOSTING_OFF_SECS = 290;
/** And nothing may be heard for longer than the five minutes between two reports of the slowest agent. */
const BK_HOSTING_QUIET_SECS = 360;
/** A panel that says "off" about a device heard within two minutes speaks of another server. */
const BK_HOSTING_HEARD_SECS = 120;
/** What a server gets to come up before it is switched on again, and how many times a day cron tries, or the users. */
const BK_HOSTING_RETRY_SECS = 900;
const BK_HOSTING_TRIES = 3;

/**
 * The panel's address as it is stored and called: the origin of whatever the
 * owner copied from the browser. Only https, because the key travels in every
 * question, and http:// is refused rather than upgraded: the two may be
 * different servers. Null when it is not such an address. Pure.
 */
function bk_panel_origin(string $input): ?string {
    $input = trim($input);
    if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $input) !== 1) {
        $input = 'https://' . $input;
    }
    $parts = parse_url($input);
    if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    $host = strtolower($parts['host'] ?? '');
    $is_ipv6 = preg_match('/^\[(.+)\]$/', $host, $m) === 1
        && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    if (!$is_ipv6 && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
        return null;
    }
    $port = $parts['port'] ?? 443;
    $origin = 'https://' . $host . ($port !== 443 ? ':' . $port : '');
    return $port > 0 && strlen($origin) <= 255 ? $origin : null;
}

/**
 * Sends the panel a question (status) or a command (boot). The same key can
 * also restart the server and switch it off. Nothing here ever does: the two
 * actions below are the whole list, and any other one ends here.
 *
 * For that key the certificate is verified and no redirect is followed. It
 * goes to the panel or nowhere.
 *
 * @return array{code: int, body: string, errno: int, error: string}
 */
function bk_solusvm_request(string $origin, string $key, string $hash, string $action): array {
    // Seconds for the whole exchange. A server takes longer to start than to look at.
    $timeout = ['status' => 15, 'boot' => 30][$action] ?? throw new InvalidArgumentException("not sent to a panel: {$action}");
    $ch = curl_init($origin . '/api/client/command.php');
    if ($ch === false) {
        return ['code' => 0, 'body' => '', 'errno' => -1, 'error' => 'curl_init failed'];
    }
    // An answer is a few short tags. Whatever is longer than this is somebody's
    // web page, and reading the rest of it would tell nothing more.
    $limit = 65536;
    $body = '';
    curl_setopt_array($ch, [
        CURLOPT_POSTFIELDS => http_build_query(['key' => $key, 'hash' => $hash, 'action' => $action]),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => function ($ch, string $chunk) use (&$body, $limit): int {
            $body .= $chunk;
            return strlen($body) > $limit ? 0 : strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $cut = strlen($body) > $limit;
    return [
        'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'body' => $body,
        'errno' => $cut ? 0 : curl_errno($ch),
        'error' => $cut ? '' : curl_error($ch),
    ];
}

/**
 * What the panel's answer means. Pure.
 *
 * SolusVM documents two tags: status, success or error, and statusmsg, which
 * is online or offline here and the reason when there is an error. The same
 * question of its administrator API also knows disabled, a server the
 * provider has blocked. The wording of its errors is documented nowhere, so
 * they are shown as the panel wrote them. Every other answer leaves the state
 * unknown: a wrong address usually returns a web page, and that must never
 * read as "switched off".
 *
 * To a command it answers success or failed, and success means that it took
 * the command. Whether the server came up is for its monitors to say.
 *
 * @param array{code: int, body: string, errno: int, error: string} $answer
 * @param list<string> $secrets cut out of the text, which is stored and shown
 * @return array{state: ?string, error: ?string, detail: ?string} state is online,
 *         offline or disabled, booted for a command that was taken, error is unreachable,
 *         certificate, http, not_solusvm, refused or unexpected
 */
function bk_solusvm_verdict(array $answer, array $secrets = [], string $action = 'status'): array {
    $fail = function (string $error, string $detail) use ($secrets): array {
        $text = html_entity_decode(strip_tags(mb_scrub($detail, 'UTF-8')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string)preg_replace('/\s+/u', ' ', str_ireplace(array_filter($secrets), '•••', $text)));
        return ['state' => null, 'error' => $error, 'detail' => $text !== '' ? mb_strimwidth($text, 0, 200, '…', 'UTF-8') : null];
    };
    if ($answer['errno'] !== 0) {
        // 51 was its own number for a name that does not match, now both are 60.
        return $fail(in_array($answer['errno'], [51, 60], true) ? 'certificate' : 'unreachable', $answer['error']);
    }
    if ($answer['code'] !== 200) {
        return $fail('http', 'HTTP ' . $answer['code']);
    }
    preg_match_all('~<(\w+)>([^<]*)</\1>~', $answer['body'], $m);
    $tags = array_combine(array_map('strtolower', $m[1]), array_map('trim', $m[2]));
    $status = strtolower($tags['status'] ?? '');
    $message = $tags['statusmsg'] ?? '';
    if ($status === '') {
        return $fail('not_solusvm', '');
    }
    if ($status !== 'success') {
        return $fail('refused', $message);
    }
    if ($action === 'boot') {
        return ['state' => 'booted', 'error' => null, 'detail' => null];
    }
    $state = strtolower($message);
    return in_array($state, ['online', 'offline', 'disabled'], true)
        ? ['state' => $state, 'error' => null, 'detail' => null]
        // With no message at all, the names of the tags say what kind of panel it is.
        : $fail('unexpected', $message !== '' ? $message : implode(', ', array_keys($tags)));
}

/**
 * A device's link, or null. The row holds the key and the hash, so it stays
 * on the server: the app gets bk_hosting_link_out().
 *
 * @return array<string, string|int|null>|null
 */
function bk_hosting_link(PDO $pdo, int $asset_id): ?array {
    $stmt = $pdo->prepare("SELECT asset_id, panel_origin, api_key, api_hash, state, error, detail, checked_at,
                                  offline_since, auto_start, told
                           FROM hosting_links WHERE asset_id = ?");
    $stmt->execute([$asset_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * A device's start commands of the last $secs seconds, the newest first. `by`
 * is cron, admin or user, who is somebody an administrator has allowed to
 * send them (bk_hosting_user_may). `user` is null when that account is gone,
 * `result` while the panel is still thinking.
 *
 * @return list<array{id: int, by: string, userId: ?int, user: ?string, at: int, result: ?string, detail: ?string, back: ?int}>
 */
function bk_hosting_starts(PDO $pdo, int $asset_id, int $now, int $secs = 86400): array {
    $stmt = $pdo->prepare("SELECT s.id, s.automatic, s.user_id, u.username, s.requested_at, s.result, s.detail, s.back_at
                           FROM hosting_starts s LEFT JOIN users u ON u.id = s.user_id
                           WHERE s.asset_id = ? AND s.requested_at > ? ORDER BY s.id DESC");
    $stmt->execute([$asset_id, date('Y-m-d H:i:s', $now - $secs)]);
    return array_map(static function (array $row) use ($now): array {
        $at = (int)strtotime((string)$row['requested_at']);
        return [
            'id' => (int)$row['id'],
            'by' => $row['automatic'] ? 'cron' : ($row['user_id'] === null ? 'admin' : 'user'),
            'userId' => $row['user_id'] === null ? null : (int)$row['user_id'],
            'user' => $row['username'],
            'at' => $at,
            // Still nothing after a minute: the run ended before the panel answered.
            'result' => $row['result'] ?? ($now - $at >= 60 ? 'unreachable' : null),
            'detail' => $row['detail'],
            'back' => $row['back_at'] !== null ? (int)strtotime((string)$row['back_at']) : null,
        ];
    }, $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * The commands the app lists, the last three. One the panel is still thinking
 * about is not among them yet, it would look like one that failed.
 *
 * @template T of array{result: ?string}
 * @param list<T> $starts bk_hosting_starts()
 * @return list<T>
 */
function bk_hosting_starts_shown(array $starts): array {
    return array_slice(array_values(array_filter($starts, static fn (array $s): bool => $s['result'] !== null)), 0, BK_HOSTING_TRIES);
}

/**
 * The link as an administrator gets it: where the panel is, what it last
 * said, whether cron may switch the server on and who else, and how the last
 * commands went.
 *
 * @param array<string, string|int|null>|null $link
 * @param list<array{by: string, user: ?string, at: int, result: ?string, detail: ?string, back: ?int}> $starts bk_hosting_starts()
 * @param list<array{id: int, name: string, mayStart: bool}> $people bk_hosting_people()
 * @return array{panel: string, state: ?string, error: ?string, detail: ?string, checkedAt: ?string, autoStart: bool,
 *               people: list<array{id: int, name: string, mayStart: bool}>,
 *               starts: list<array{at: string, by: string, user: ?string, error: ?string, detail: ?string, backAt: ?string}>}|null
 */
function bk_hosting_link_out(?array $link, array $starts = [], array $people = []): ?array {
    return $link === null ? null : [
        'panel' => (string)$link['panel_origin'],
        'state' => $link['state'],
        'error' => $link['error'],
        'detail' => $link['detail'],
        'checkedAt' => bk_iso_time($link['checked_at']),
        'autoStart' => (bool)$link['auto_start'],
        'people' => $people,
        'starts' => array_map(static fn (array $s): array => [
            'at' => date('c', $s['at']),
            'by' => $s['by'],
            'user' => $s['user'],
            'error' => $s['result'] === 'accepted' ? null : $s['result'],
            'detail' => $s['detail'],
            'backAt' => $s['back'] !== null ? date('c', $s['back']) : null,
        ], bk_hosting_starts_shown($starts)),
    ];
}

/**
 * Stores a device's link and forgets what the previous one had learned. The
 * switch of the automatic start stays as it was: a new key must not turn the
 * repair off without a word.
 *
 * A key or hash left empty keeps the stored one, like the other passwords,
 * but only for the same panel: at a new address the stored key would hand the
 * server over to whoever runs it.
 *
 * @return list<string> the fields that are wrong (panel, key, hash), empty when it is stored
 */
function bk_hosting_link_save(PDO $pdo, int $asset_id, string $panel, string $key, string $hash): array {
    $origin = bk_panel_origin($panel);
    if ($origin === null) {
        return ['panel'];
    }
    // Copied from the panel's page, often with a space or a line end.
    [$key, $hash] = [trim($key), trim($hash)];
    $old = bk_hosting_link($pdo, $asset_id);
    if ($old !== null && $old['panel_origin'] === $origin) {
        $key = $key !== '' ? $key : (string)$old['api_key'];
        $hash = $hash !== '' ? $hash : (string)$old['api_hash'];
        if ($key === $old['api_key'] && $hash === $old['api_hash']) {
            return [];
        }
    }
    $wrong = array_keys(array_filter(['key' => $key, 'hash' => $hash],
        fn (string $value): bool => preg_match('/^[\x21-\x7e]{1,255}$/D', $value) !== 1));
    if ($wrong === []) {
        $pdo->prepare("REPLACE INTO hosting_links (asset_id, panel_origin, api_key, api_hash, auto_start) VALUES (?, ?, ?, ?, ?)")
            ->execute([$asset_id, $origin, $key, $hash, (int)($old['auto_start'] ?? 0)]);
    }
    return $wrong;
}

/**
 * The users who see the device, because one of its live monitors is assigned
 * to them. An administrator can allow them to switch it on. Administrators
 * are not among them, they may do it anyway.
 *
 * @return list<array{id: int, name: string, mayStart: bool}>
 */
function bk_hosting_people(PDO $pdo, int $asset_id): array {
    $stmt = $pdo->prepare("SELECT DISTINCT u.id, u.username, s.user_id AS allowed
                           FROM monitors m
                           JOIN monitor_users mu ON mu.monitor_id = m.id
                           JOIN users u ON u.id = mu.user_id AND u.role <> 'admin'
                           LEFT JOIN hosting_starters s ON s.asset_id = m.asset_id AND s.user_id = u.id
                           WHERE m.asset_id = ? AND m.archived_at IS NULL ORDER BY u.username");
    $stmt->execute([$asset_id]);
    return array_map(static fn (array $row): array => ['id' => (int)$row['id'], 'name' => (string)$row['username'],
        'mayStart' => $row['allowed'] !== null], $stmt->fetchAll(PDO::FETCH_ASSOC));
}

/** May this user switch the device on? Read again for every question and every command. */
function bk_hosting_user_may(PDO $pdo, int $asset_id, int $user_id): bool {
    return array_column(bk_hosting_people($pdo, $asset_id), 'mayStart', 'id')[$user_id] ?? false;
}

/**
 * What belongs after every write that takes a view away, changes a role or
 * deletes an account. The permission of whoever is no longer in
 * bk_hosting_people() ends: one that only slept would come back with the
 * view, and nobody would have given it. The commands of a deleted account
 * stay, without saying whose they were.
 */
function bk_hosting_tidy_users(PDO $pdo): void {
    try {
        $pdo->exec("DELETE FROM hosting_starters WHERE NOT EXISTS (
            SELECT 1 FROM monitors m
            JOIN monitor_users mu ON mu.monitor_id = m.id
            JOIN users u ON u.id = mu.user_id AND u.role <> 'admin'
            WHERE m.asset_id = hosting_starters.asset_id AND m.archived_at IS NULL AND u.id = hosting_starters.user_id)");
        $pdo->exec("UPDATE hosting_starts SET user_id = 0 WHERE user_id > 0 AND user_id NOT IN (SELECT id FROM users)");
    } catch (PDOException $e) {
        // Without the tables (a migration that has not run) there is nothing to tidy, and the write itself must go through.
        if ((string)$e->getCode() !== '42S02') {
            throw $e;
        }
    }
}

/**
 * Asks the panel whether the device's server is on, and stores what it said.
 * A question that brought no state stores none: the last known one would look
 * like today's. The answer belongs to the link it was asked with, so nothing
 * is stored when the link has changed in the meantime.
 *
 * offline_since is the first of the "off" answers in a row. An unanswered
 * question does not end the row and does not count, and a quarter of an hour
 * without any question starts a new one.
 *
 * $request asks (bk_solusvm_request), a parameter so the suites can run this
 * without a panel.
 *
 * @param array<string, string|int|null> $link bk_hosting_link()
 * @param ?callable(string, string, string, string): array{code: int, body: string, errno: int, error: string} $request
 * @return array{state: ?string, error: ?string, detail: ?string}
 */
function bk_hosting_ask(PDO $pdo, array $link, ?callable $request = null, ?int $now = null): array {
    $now ??= time();
    [$origin, $key, $hash] = [(string)$link['panel_origin'], (string)$link['api_key'], (string)$link['api_hash']];
    $verdict = bk_solusvm_verdict(($request ?? 'bk_solusvm_request')($origin, $key, $hash, 'status'), [$key, $hash]);
    $since = $link['checked_at'] !== null && strtotime((string)$link['checked_at']) >= $now - 900 ? $link['offline_since'] : null;
    if ($verdict['state'] === 'offline') {
        $since ??= date('Y-m-d H:i:s', $now);
    } elseif ($verdict['state'] !== null) {
        $since = null;
    }
    $pdo->prepare("UPDATE hosting_links SET state = ?, error = ?, detail = ?, checked_at = ?, offline_since = ?
                   WHERE asset_id = ? AND panel_origin = ? AND api_key = ? AND api_hash = ?")
        ->execute([$verdict['state'], $verdict['error'], $verdict['detail'], date('Y-m-d H:i:s', $now), $since,
            $link['asset_id'], $origin, $key, $hash]);
    return $verdict;
}

/**
 * What the monitors of a device say about the machine itself. Pure.
 *
 * troubled: one of them is down, no agent has reported for longer than the
 * slowest one ever takes, or a check fails and only the agent's last report
 * still keeps its monitor up (bk_agent_backup_says_up). troubleAt is the newest
 * of the first two, the third has no time of its own. One agent that reports is
 * enough: another may have been taken off, or moved to the next monitor.
 *
 * aliveAt: when the machine was last heard. An agent's report, a check it
 * answered, a job's signal. The agent's word for a failed check is none.
 *
 * An agent could not be heard while the monitoring itself stood still, so its
 * trouble is as old as the time since then in which it could (bk_listened_secs).
 *
 * @param list<array<string, mixed>> $monitors rows of `monitors`, the archived ones left out
 * @return array{maintenance: bool, troubled: bool, troubleAt: ?int, aliveAt: ?int, aliveBy: ?string}
 */
function bk_hosting_device_state(array $monitors, int $now): array {
    $out = ['maintenance' => false, 'troubled' => false, 'troubleAt' => null, 'aliveAt' => null, 'aliveBy' => null];
    $reported = 0;
    foreach ($monitors as $monitor) {
        $type = strtolower((string)$monitor['type']);
        if (in_array($type, ['discord', 'node', 'probe'], true)) {
            continue; // A guild or a place that measures says nothing about the machine.
        }
        $details = bk_monitor_details($monitor);
        $agent_at = bk_agent_alive_at($details);
        $reported = max($reported, bk_agent_silent_since($details));
        $passes = in_array($monitor['status'], ['up', 'warning'], true);
        $vouched = $passes && ($details['api_fallback'] ?? false) === true;
        // Down without the time of it is down for long.
        $trouble = $monitor['status'] === 'down' ? (strtotime((string)$monitor['last_status_change']) ?: 1) : 0;
        $heard = max($agent_at, match (true) {
            !$passes, $vouched, $type === 'vps', $type === 'openwrt' => 0,
            $type === 'heartbeat' => (int)strtotime((string)$monitor['last_heartbeat']),
            default => (int)strtotime((string)$monitor['last_checked']),
        });
        $out['maintenance'] = $out['maintenance'] || is_in_maintenance($monitor);
        $out['troubled'] = $out['troubled'] || $trouble > 0 || $vouched;
        if ($trouble > (int)$out['troubleAt']) {
            $out['troubleAt'] = $trouble;
        }
        if ($heard > (int)$out['aliveAt']) {
            $out['aliveAt'] = $heard;
            $out['aliveBy'] = (string)$monitor['name'];
        }
    }
    $silent = $reported > 0 ? bk_listened_secs($reported, $now) - BK_HOSTING_SILENT_SECS : 0;
    if ($silent > 0) {
        $out['troubled'] = true;
        $out['troubleAt'] = max((int)$out['troubleAt'], $now - $silent);
    }
    return $out;
}

/**
 * A linked device with its monitors and what they say (bk_hosting_device_state).
 * Null when nobody watches it any more: a device whose monitors are all
 * archived is not asked about and never switched on.
 *
 * @return array{name: string, monitors: list<array<string, mixed>>, maintenance: bool, troubled: bool,
 *               troubleAt: ?int, aliveAt: ?int, aliveBy: ?string}|null
 */
function bk_hosting_device(PDO $pdo, int $asset_id, int $now): ?array {
    $stmt = $pdo->prepare("SELECT m.id, m.name, m.type, m.status, m.last_checked, m.last_status_change, m.last_heartbeat,
                                  m.last_details, m.maintenance, m.maintenance_start, m.maintenance_end, a.name AS device
                           FROM monitors m JOIN assets a ON a.id = m.asset_id
                           WHERE m.asset_id = ? AND m.archived_at IS NULL ORDER BY m.id");
    $stmt->execute([$asset_id]);
    $monitors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return $monitors === [] ? null
        : ['name' => (string)$monitors[0]['device'], 'monitors' => $monitors] + bk_hosting_device_state($monitors, $now);
}

/**
 * All that cron's two rules below decide by, with times as numbers.
 *
 * @param array<string, string|int|null> $link bk_hosting_link()
 * @param array{maintenance: bool, troubled: bool, troubleAt: ?int, aliveAt: ?int} $device bk_hosting_device()
 * @param list<array{by: string, at: int}> $starts bk_hosting_starts()
 * @param bool $again the question before the last one was left unanswered too
 * @return array{state: ?string, error: ?string, again: bool, askedAt: ?int, offlineSince: ?int, told: list<string>,
 *               starts: list<array{by: string, at: int}>, maintenance: bool, troubled: bool, troubleAt: ?int, aliveAt: ?int}
 */
function bk_hosting_situation(array $link, array $device, array $starts, bool $again = false): array {
    $at = static fn (mixed $time): ?int => $time === null ? null : (int)strtotime((string)$time);
    return [
        'state' => $link['state'],
        'error' => $link['error'],
        'again' => $again,
        'askedAt' => $at($link['checked_at']),
        'offlineSince' => $at($link['offline_since']),
        'told' => array_values(array_filter(explode(',', (string)$link['told']))),
        'starts' => $starts,
        'maintenance' => $device['maintenance'],
        'troubled' => $device['troubled'],
        'troubleAt' => $device['troubleAt'],
        'aliveAt' => $device['aliveAt'],
    ];
}

/**
 * Is it time to ask the panel about a device again? Pure.
 *
 * In trouble it is asked at once, also when only the agent keeps a monitor up
 * and the trouble has no time yet. Then on every run for as long as it says
 * "off", because that decides about the start. "On" is asked again every
 * five minutes in the first hour: the check fails while the server is only
 * going down, or its host is. The other answers are not asked for so often. A
 * device that is fine is asked about once a day: that the key stopped working
 * must not come out in an outage. The end of an outage asks once more, or its
 * last "off" would stay as the truth. An "off" from a maintenance or from
 * somebody's click is asked again soon after the device is heard.
 *
 * @param array<string, mixed> $s bk_hosting_situation()
 */
function bk_hosting_ask_due(array $s, int $now): bool {
    if ($s['askedAt'] === null) {
        return true;
    }
    $age = $now - $s['askedAt'];
    if (!$s['troubled'] || $s['maintenance']) {
        return (!$s['troubled'] && $s['told'] !== []) || $age >= match (true) {
            $s['state'] === 'online' => 86400,
            $s['state'] === 'offline' && $s['aliveAt'] > $s['askedAt'] => 290,
            default => 1790,
        };
    }
    if (!in_array('asked', $s['told'], true) || ($s['troubleAt'] !== null && $s['askedAt'] < $s['troubleAt'])) {
        return true;
    }
    return $age >= match (true) {
        in_array('gave_up', $s['told'], true) => 1790,
        // Told that something still answers: that may last for days.
        $s['state'] === 'offline' => in_array('still_answers', $s['told'], true) ? 290 : 0,
        $s['error'] !== null, $s['state'] === 'online' && $now - (int)$s['troubleAt'] < 3600 => 290,
        default => 1790,
    };
}

/**
 * May one more start command go out now? Pure. An administrator is only kept
 * from sending the same one twice. Cron and the users leave the server its
 * time to come up after anybody's command, and both give up after a few tries
 * a day: a server that keeps going off needs somebody to look at it.
 *
 * @param list<array{by: string, at: int}> $starts bk_hosting_starts()
 * @param string $by cron, admin or user, the users of a device count together
 * @return array{string, ?int} start, wait or gave_up, and when the last two end
 */
function bk_hosting_may_start(array $starts, string $by, int $now): array {
    $until = max([0, ...array_column($starts, 'at')]) + ($by === 'admin' ? 60 : BK_HOSTING_RETRY_SECS);
    if ($now < $until) {
        return ['wait', $until];
    }
    $tries = array_values(array_filter($starts, static fn (array $s): bool => $s['by'] === $by && $now - $s['at'] < 86400));
    return $by !== 'admin' && count($tries) >= BK_HOSTING_TRIES ? ['gave_up', $tries[BK_HOSTING_TRIES - 1]['at'] + 86400] : ['start', null];
}

/**
 * What a user's command would come to now, before the panel is asked. Pure.
 * The one rule both for the button and for the command itself.
 *
 * fine: the monitoring misses nothing on the device. answers: something on it
 * was heard so lately that its agent may only be between two reports. Then it is
 * not off, only one of its services is.
 *
 * @param array{maintenance: bool, troubled: bool, aliveAt: ?int} $device bk_hosting_device()
 * @param list<array{by: string, at: int}> $starts bk_hosting_starts()
 * @return array{string, ?int} maintenance, fine, answers, wait, gave_up or start, and when wait and gave_up end
 */
function bk_hosting_user_next(array $device, array $starts, int $now): array {
    return match (true) {
        $device['maintenance'] => ['maintenance', null],
        !$device['troubled'] => ['fine', null],
        $now - (int)$device['aliveAt'] < BK_HOSTING_QUIET_SECS => ['answers', null],
        default => bk_hosting_may_start($starts, 'user', $now),
    };
}

/**
 * What the panel's last answer means for a device whose automatic start is on. Pure.
 *
 * start: for five minutes the panel has said "off" and nothing was heard.
 * still_answers: it says "off" all that time and something on the device
 * answers. The key belongs to another server, or the provider's own machine
 * answers for this one. Nothing is started then, and that has to be told.
 * no_answer and online matter only when the machine is silent: one that
 * reports has no need of the panel. One lost answer is no trouble of the
 * panel, the next question comes in five minutes.
 *
 * @param array<string, mixed> $s bk_hosting_situation(), after the question
 * @return string start, wait, or a situation to tell once: gave_up, disabled, no_answer, still_answers, online
 */
function bk_hosting_next(array $s, int $now): string {
    if (!$s['troubled'] || $s['maintenance']) {
        return 'wait';
    }
    $quiet = $now - (int)$s['aliveAt'];
    // How long both last: the trouble, as far as it has a time, and the silence.
    $lasts = min($quiet, $s['troubleAt'] !== null ? $now - $s['troubleAt'] : 0);
    if ($s['error'] !== null) {
        return $s['again'] && $lasts >= 900 && !in_array('gave_up', $s['told'], true) ? 'no_answer' : 'wait';
    }
    if ($s['state'] === 'disabled') {
        return 'disabled';
    }
    if ($s['state'] === 'online') {
        // Just switched on, its services are still coming up.
        $just_started = bk_hosting_may_start($s['starts'], 'cron', $now)[0] === 'wait';
        return $lasts >= BK_HOSTING_QUIET_SECS && !$just_started ? 'online' : 'wait';
    }
    if ($s['state'] !== 'offline' || $s['offlineSince'] === null || $now - $s['offlineSince'] < BK_HOSTING_OFF_SECS) {
        return 'wait';
    }
    if ($quiet < BK_HOSTING_QUIET_SECS) {
        return $quiet < BK_HOSTING_HEARD_SECS ? 'still_answers' : 'wait';
    }
    return in_array('gave_up', $s['told'], true) ? 'wait' : bk_hosting_may_start($s['starts'], 'cron', $now)[0];
}

/**
 * Switches the device's server on. Used by cron and by a click alike.
 *
 * The attempt is written down before the command goes out, under the lock of
 * the device's link: of two that come at the same moment the second one finds
 * the first and sends nothing. Under the same lock a user's permission is
 * read once more. The panel is called after the lock is gone.
 *
 * @param array<string, string|int|null> $link bk_hosting_link()
 * @param array{name: string, monitors: list<array<string, mixed>>} $device bk_hosting_device()
 * @param string $by cron, admin or user
 * @param ?int $user_id the account when it is a user
 * @param ?callable(string, string, string, string): array{code: int, body: string, errno: int, error: string} $request
 * @return string accepted or the panel's error (bk_solusvm_verdict), wait, gave_up or forbidden when nothing was sent
 */
function bk_hosting_start(PDO $pdo, array $link, array $device, string $by, ?int $user_id = null, ?callable $request = null, ?int $now = null): string {
    $now ??= time();
    $asset_id = (int)$link['asset_id'];
    [$origin, $key, $hash] = [(string)$link['panel_origin'], (string)$link['api_key'], (string)$link['api_hash']];
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("SELECT asset_id FROM hosting_links
                               WHERE asset_id = ? AND panel_origin = ? AND api_key = ? AND api_hash = ? FOR UPDATE");
        $lock->execute([$asset_id, $origin, $key, $hash]);
        $may = match (true) {
            $lock->fetchColumn() === false => 'wait',
            $by === 'user' && !bk_hosting_user_may($pdo, $asset_id, (int)$user_id) => 'forbidden',
            default => bk_hosting_may_start(bk_hosting_starts($pdo, $asset_id, $now), $by, $now)[0],
        };
        if ($may === 'start') {
            $pdo->prepare("INSERT INTO hosting_starts (asset_id, automatic, user_id, requested_at) VALUES (?, ?, ?, ?)")
                ->execute([$asset_id, (int)($by === 'cron'), $by === 'user' ? $user_id : null, date('Y-m-d H:i:s', $now)]);
        }
        $start_id = (int)$pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    if ($may !== 'start') {
        return $may;
    }

    $verdict = bk_solusvm_verdict(($request ?? 'bk_solusvm_request')($origin, $key, $hash, 'boot'), [$key, $hash], 'boot');
    $result = $verdict['error'] ?? 'accepted';
    $pdo->prepare("UPDATE hosting_starts SET result = ?, detail = ? WHERE id = ?")->execute([$result, $verdict['detail'], $start_id]);
    bk_audit_log($pdo, $by === 'cron' ? 'hosting_auto_started' : 'hosting_started', $device['name'] . ': ' . $result, 'asset', $asset_id);
    return $result;
}

/**
 * A user's click on the button. The panel is asked first, as with an
 * administrator's click, and only a server it says is off gets the command.
 *
 * Everything is looked at twice, because the panel may think for a quarter of
 * a minute. Meanwhile the server reports, somebody switches maintenance on or
 * takes the permission back. An answer that rules the command out is good for
 * a minute, so clicking asks the panel no more often than that.
 *
 * @param ?callable(string, string, string, string): array{code: int, body: string, errno: int, error: string} $request
 * @param ?callable(string, callable, int): mixed $notify status, render (bk_send_admin_notice), Pushover priority
 * @return ?string why nothing was done: forbidden or what bk_hosting_user_next() says. Null when the
 *         panel has answered, the link then holds what it said
 */
function bk_hosting_user_start(PDO $pdo, int $asset_id, int $user_id, ?callable $request = null, ?callable $notify = null, ?int $now = null): ?string {
    $now ??= time();
    $look = static function () use ($pdo, $asset_id, $user_id, $now): array {
        $link = bk_hosting_user_may($pdo, $asset_id, $user_id) ? bk_hosting_link($pdo, $asset_id) : null;
        $device = bk_hosting_device($pdo, $asset_id, $now);
        return $link === null || $device === null ? ['forbidden', [], []]
            : [bk_hosting_user_next($device, bk_hosting_starts($pdo, $asset_id, $now), $now)[0], $link, $device];
    };
    [$next, $link, $device] = $look();
    if ($next === 'start' && ($link['state'] === 'offline' || $now - (int)strtotime((string)$link['checked_at']) >= 60)) {
        bk_hosting_ask($pdo, $link, $request, $now);
        [$next, $link, $device] = $look();
    }
    if ($next !== 'start') {
        return $next;
    }
    if ($link['state'] !== 'offline') {
        return null;
    }
    $result = bk_hosting_start($pdo, $link, $device, 'user', $user_id, $request, $now);
    if (in_array($result, ['wait', 'gave_up', 'forbidden'], true)) {
        return $result;
    }
    $stmt = $pdo->prepare("SELECT username FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    bk_hosting_tell($pdo, $result === 'accepted' ? 'user' : 'user_failed', $device,
        ['error' => $result === 'accepted' ? null : $result, 'account' => (string)$stmt->fetchColumn()],
        $notify ?? static fn (string $status, callable $render, int $priority): array => bk_send_admin_notice($pdo, $status, $render, $priority));
    return null;
}

/**
 * The same for a user who may switch the server on. It is less than what an
 * administrator gets (bk_hosting_link_out): not where the panel is, not why
 * it is of no use, and not who else sent a command. What the panel said
 * before the server was last heard, or before it took the last command, says
 * nothing about now and stays out.
 *
 * @param array<string, string|int|null> $link bk_hosting_link()
 * @param array{maintenance: bool, troubled: bool, aliveAt: ?int} $device bk_hosting_device()
 * @param list<array{by: string, userId: ?int, at: int, result: ?string, back: ?int}> $starts bk_hosting_starts()
 * @return array{state: ?string, error: ?string, checkedAt: ?string, next: string, nextAt: ?string,
 *               starts: list<array{at: string, by: string, error: ?string, backAt: ?string}>}
 */
function bk_hosting_power_out(array $link, array $device, array $starts, int $user_id, int $now): array {
    $asked = (int)strtotime((string)$link['checked_at']);
    $taken = array_column(array_filter($starts, static fn (array $s): bool => $s['result'] === 'accepted'), 'at');
    $current = $asked >= (int)$device['aliveAt'] && $asked > max([0, ...$taken]);
    [$next, $until] = bk_hosting_user_next($device, $starts, $now);
    return [
        'state' => $current ? $link['state'] : null,
        'error' => $current && $link['error'] !== null ? 'unavailable' : null,
        'checkedAt' => $current ? bk_iso_time($link['checked_at']) : null,
        'next' => $next,
        'nextAt' => $until !== null ? date('c', $until) : null,
        'starts' => array_map(static fn (array $s): array => [
            'at' => date('c', $s['at']),
            'by' => $s['userId'] === $user_id ? 'you' : $s['by'],
            'error' => $s['result'] === 'accepted' ? null : 'unavailable',
            'backAt' => $s['back'] !== null ? date('c', $s['back']) : null,
        ], bk_hosting_starts_shown($starts)),
    ];
}

/**
 * Why the panel is of no use, in the words of a message. What it really said
 * stays in /app: messages also go to shared channels.
 */
function bk_hosting_error_text(string $error): string {
    return t(match ($error) {
        'refused' => 'hostpanel_err_refused',
        'unreachable' => 'hostpanel_err_unreachable',
        'certificate' => 'hostpanel_err_certificate',
        default => 'hostpanel_err_other',
    });
}

/**
 * A situation in words, in the language set when it is called: the subject of
 * its message, or the body, which is also the event in the device's history.
 *
 * @param array{name: string, aliveBy?: ?string} $device bk_hosting_device()
 * @param array{try?: int, error?: ?string, minutes?: int} $with
 */
function bk_hosting_text(string $what, string $part, array $device, array $with): string {
    return vsprintf(t("hostpanel_{$what}_{$part}"), [
        $device['name'],
        $with['try'] ?? 0,
        BK_HOSTING_TRIES,
        isset($with['error']) ? bk_hosting_error_text($with['error']) : '',
        $device['aliveBy'] ?? '',
        $with['minutes'] ?? 0,
    ]);
}

/**
 * Writes a situation into the history of every watched monitor of the device
 * (each has its own page) and tells the administrators, unless $notify is null.
 *
 * Whose account sent the command is only in the e-mail. The history is read
 * by everybody who sees one of the monitors, the other messages go to shared
 * channels, and the log of messages keeps the subject for months.
 *
 * @param array{name: string, monitors: list<array<string, mixed>>, aliveBy?: ?string} $device bk_hosting_device()
 * @param array{try?: int, error?: ?string, minutes?: int, account?: string} $with
 * @param ?callable(string, callable, int): mixed $notify
 */
function bk_hosting_tell(PDO $pdo, string $what, array $device, array $with, ?callable $notify): void {
    [$event, $priority, $color] = match ($what) {
        'start' => ['server_start', 0, '#f39c12'],
        'back' => ['server_back', 0, '#1ec773'],
        'online' => ['server_online', 0, '#f39c12'],
        'manual', 'user' => ['server_start', 0, '#f39c12'],
        'still_answers' => ['server_start_failed', 0, '#f39c12'],
        default => ['server_start_failed', 1, '#ef233c'],
    };
    bk_tell_repair($pdo, $device['monitors'], $event, $device['name'],
        static fn (string $part): string => bk_hosting_text($what, $part, $device, $with),
        "hosting_{$what}", $color, $priority, $notify,
        isset($with['account']) ? static fn (): string => sprintf(t('hostpanel_account'), $with['account']) : null);
}

/**
 * Cron's turn with the linked devices. It notices a server that came back
 * after a start command and, where the owner switched that on, asks the panel
 * about a device in trouble and switches the server on (bk_hosting_ask_due,
 * bk_hosting_next). Every attempt is in the history. A message about the same
 * thing goes out once until the device is fine again.
 *
 * $request and $notify replace the panel and the channels in the suites.
 *
 * @param ?callable(string, string, string, string): array{code: int, body: string, errno: int, error: string} $request
 * @param ?callable(string, callable, int): mixed $notify status, render (bk_send_admin_notice), Pushover priority
 * @return list<string> what happened, for cron's output
 */
function bk_hosting_run(PDO $pdo, int $now, ?callable $request = null, ?callable $notify = null): array {
    $notify ??= fn (string $status, callable $render, int $priority): array => bk_send_admin_notice($pdo, $status, $render, $priority);
    $began = microtime(true);
    $said = [];
    foreach ($pdo->query("SELECT asset_id FROM hosting_links ORDER BY checked_at")->fetchAll(PDO::FETCH_COLUMN) as $asset_id) {
        // A silent panel takes a quarter of a minute. The other devices then
        // wait for the next run, which begins with the one asked longest ago.
        if (microtime(true) - $began > 40) {
            break;
        }
        try {
            $what = bk_hosting_run_device($pdo, (int)$asset_id, $now, $request, $notify);
            if ($what !== null) {
                $said[] = $what;
            }
        } catch (Throwable $e) {
            error_log("[hosting] device {$asset_id}: " . $e->getMessage());
            $said[] = "zařízení #{$asset_id} se nepodařilo zkontrolovat";
        }
    }
    return $said;
}

/** One device's turn in bk_hosting_run(), null when nothing happened. */
function bk_hosting_run_device(PDO $pdo, int $asset_id, int $now, ?callable $request, callable $notify): ?string {
    $link = bk_hosting_link($pdo, $asset_id);
    $device = bk_hosting_device($pdo, $asset_id, $now);
    if ($link === null || $device === null) {
        return null;
    }
    $starts = bk_hosting_starts($pdo, $asset_id, $now);

    // Heard for the first time after the last command, and so after those sent
    // before it. An hour later it was somebody else who switched it on.
    $last = $starts[0] ?? null;
    if ($last !== null && $last['back'] === null && $now - $last['at'] < 3600 && $device['aliveAt'] > $last['at']) {
        $pdo->prepare("UPDATE hosting_starts SET back_at = ? WHERE asset_id = ? AND back_at IS NULL AND requested_at > ?")
            ->execute([date('Y-m-d H:i:s', $device['aliveAt']), $asset_id, date('Y-m-d H:i:s', $now - 3600)]);
        // A monitor that was down has just announced its own recovery, and an administrator who clicked is watching.
        $announced = array_filter($device['monitors'], fn (array $m): bool => $m['status'] === 'up'
            && strtotime((string)$m['last_status_change']) >= $last['at']) !== [];
        bk_hosting_tell($pdo, 'back', $device, ['minutes' => max(1, (int)round(($device['aliveAt'] - $last['at']) / 60))],
            $last['by'] !== 'admin' && !$announced ? $notify : null);
        return "{$device['name']} se po zapnutí ozval";
    }

    if (!$link['auto_start'] || !bk_hosting_ask_due(bk_hosting_situation($link, $device, $starts), $now)) {
        return null;
    }
    $unanswered = $link['error'] !== null;
    $says = bk_hosting_ask($pdo, $link, $request, $now)['state'];
    // told is about one outage. "asked" says there was a question in it, so
    // that a device without an outage has an answer that knows of none. For a
    // server that is on again it is over too, whatever else on it stays broken.
    // One that goes off again before anybody has heard it is still the same.
    $told = array_diff(explode(',', (string)$link['told']), ['', 'asked']);
    if ($says === 'online') {
        $stays = $last !== null && (int)$device['aliveAt'] <= $last['at'] ? ['start', 'start_failed'] : [];
        $told = array_intersect($told, ['online', 'no_answer', ...$stays]);
    }
    // These two are told of a silent machine. Once it is heard, the next silence is another outage.
    if ($now - (int)$device['aliveAt'] < BK_HOSTING_QUIET_SECS) {
        $told = array_diff($told, ['online', 'no_answer']);
    }
    $told = $device['troubled'] ? implode(',', ['asked', ...$told]) : '';
    if ($told !== $link['told']) {
        $pdo->prepare("UPDATE hosting_links SET told = ? WHERE asset_id = ?")->execute([$told, $asset_id]);
    }
    // Both again: the panel may have thought for long, and meanwhile the
    // server reported or somebody removed the link.
    $link = bk_hosting_link($pdo, $asset_id);
    $device = bk_hosting_device($pdo, $asset_id, $now);
    if ($link === null || $device === null) {
        return null;
    }
    $situation = bk_hosting_situation($link, $device, $starts, $unanswered);
    $next = bk_hosting_next($situation, $now);
    $what = $next;
    $with = ['error' => $link['error']];
    if ($next === 'start') {
        $result = bk_hosting_start($pdo, $link, $device, 'cron', null, $request, $now);
        if ($result === 'wait' || $result === 'gave_up') {
            return null; // Somebody was faster.
        }
        $what = $result === 'accepted' ? 'start' : 'start_failed';
        $with = ['try' => 1 + count(array_filter($starts, fn (array $s): bool => $s['by'] === 'cron')),
            'error' => $result === 'accepted' ? null : $result];
    }
    $first = !in_array($what, $situation['told'], true);
    if ($next === 'wait' || ($next !== 'start' && !$first)) {
        return null;
    }
    if ($first) {
        // Written down before it is told: a message that ends the run must not come back every minute.
        $pdo->prepare("UPDATE hosting_links SET told = ? WHERE asset_id = ?")->execute([implode(',', [...$situation['told'], $what]), $asset_id]);
    }
    // One more attempt is no news, that the last one has failed is (gave_up).
    bk_hosting_tell($pdo, $what, $device, $with, $first && $what !== 'online' ? $notify : null);
    return $next === 'start' ? "{$device['name']} je vypnutý, příkaz k zapnutí: {$result}" : "{$device['name']}: {$next}";
}

/**
 * What is wrong with the links the automatic start relies on, as reasons for
 * the findings (bk_attention_reason_text) by the id of their device. Since when
 * is not known, only when the panel was asked last. One "off" says nothing
 * about the key, the server may have been off just then.
 *
 * @return array<int, list<array{kind: string, severity: string, params: list<string>}>>
 */
function bk_hosting_reasons(PDO $pdo, int $now): array {
    $out = [];
    foreach ($pdo->query("SELECT asset_id FROM hosting_links WHERE auto_start = 1")->fetchAll(PDO::FETCH_COLUMN) as $asset_id) {
        $link = bk_hosting_link($pdo, (int)$asset_id);
        $device = bk_hosting_device($pdo, (int)$asset_id, $now);
        if ($link === null || $device === null || $link['checked_at'] === null || $link['state'] === 'online') {
            continue;
        }
        $said_at = (int)strtotime((string)$link['checked_at']);
        if ($link['error'] === null && ($device['troubled'] || $link['told'] !== '' || $device['aliveAt'] <= $said_at
            || ($link['state'] === 'offline' && $said_at <= (int)strtotime((string)$link['offline_since'])))) {
            continue; // Off or blocked in an outage that lasts, or has just begun or ended.
        }
        // Otherwise the panel speaks about another server than the one that answers here.
        $out[(int)$asset_id] = [['kind' => $link['error'] !== null ? 'hosting_link_broken' : 'hosting_link_mismatch', 'severity' => 'warning',
            'params' => $link['error'] !== null ? [(string)$link['error']] : []]];
    }
    return $out;
}
