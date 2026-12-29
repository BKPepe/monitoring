<?php
/**
 * Telegram: the calls to its Bot API and the chat of each account.
 *
 * The administrator saves the token of one bot. Everybody then links their own
 * chat in the profile: the app opens the bot with a code that works once, and
 * the person presses Start. The shared chat of the settings is something else,
 * a group say.
 *
 * What people write to the bot is read with getUpdates, and only while a code
 * waits to be used. A webhook would need an address that Telegram can reach. A
 * hosting that turns robots away has none, and neither has a server at home.
 */

// Included only. Requested directly it has nothing to show.
if (count(get_included_files()) === 1) {
    http_response_code(404);
    exit;
}

/** How long a code for linking a chat works, in seconds. */
const BK_TELEGRAM_LINK_SECS = 900;

/**
 * The one network call to Telegram. A function of its own so the tests can
 * replace it and never reach the real service.
 *
 * The address holds the token of the bot and must not get into any log. `sent`
 * says whether the whole call left this machine.
 *
 * @param array<string, mixed> $params
 * @return array{code: int, body: string, errno: int, error: string, sent: bool}
 */
function bk_telegram_request(string $url, array $params): array {
    $ch = curl_init($url);
    if ($ch === false) {
        return ['code' => 0, 'body' => '', 'errno' => -1, 'error' => 'curl_init failed', 'sent' => false];
    }
    $json = (string)json_encode((object)$params, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body = curl_exec($ch);
    // The _T constant needs libcurl 7.55+, which a PHP 8.2 build against an older one lacks.
    $uploaded = curl_getinfo($ch, defined('CURLINFO_SIZE_UPLOAD_T') ? CURLINFO_SIZE_UPLOAD_T : CURLINFO_SIZE_UPLOAD);
    return [
        'code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'body' => is_string($body) ? $body : '',
        'errno' => curl_errno($ch),
        'error' => curl_error($ch),
        'sent' => (int)$uploaded >= strlen($json),
    ];
}

/**
 * Calls one method of the Bot API and says how it ended.
 *
 * `delivery` is `sent` when Telegram did what it was asked, `failed` when it
 * refused or never got the whole call and `unknown` when the call left and no
 * answer came. `reason` is Telegram's own sentence, such as "Forbidden: bot was
 * blocked by the user". A message that it took has not been read yet.
 *
 * @param array<string, mixed> $params
 * @return array{delivery: string, code: int, reason: ?string, result: mixed}
 */
function bk_telegram_call(string $token, string $method, array $params = []): array {
    if ($token === '') {
        return ['delivery' => 'failed', 'code' => 0, 'reason' => 'No Telegram bot is set.', 'result' => null];
    }
    // Telegram lets anybody run this API on a server of their own, and config.php may name it.
    $api = defined('BK_TELEGRAM_API') ? (string)constant('BK_TELEGRAM_API') : 'https://api.telegram.org';
    $answer = bk_telegram_request("{$api}/bot{$token}/{$method}", $params);
    $json = json_decode($answer['body'], true);
    $json = is_array($json) ? $json : [];
    if ($answer['errno'] === 0 && ($json['ok'] ?? null) === true) {
        return ['delivery' => 'sent', 'code' => $answer['code'], 'reason' => null, 'result' => $json['result'] ?? null];
    }
    $reason = $answer['error'];
    if ($answer['errno'] === 0) {
        $said = $json['description'] ?? null;
        $reason = is_string($said) && $said !== '' ? $said : "HTTP {$answer['code']}, not an answer of Telegram";
        // A group that grew into a supergroup has a new id, and only this answer tells it.
        $moved = $json['parameters']['migrate_to_chat_id'] ?? null;
        $reason .= is_int($moved) ? ", its new id is {$moved}" : '';
    }
    return [
        'delivery' => $answer['errno'] !== 0 && $answer['sent'] ? 'unknown' : 'failed',
        'code' => $answer['code'],
        'reason' => str_replace($token, '•••', $reason),
        'result' => null,
    ];
}

/**
 * Sends plain text to the chat of one person. Its first line is bold, as a
 * subject: a locked phone shows little more. Nothing in the text is markup, so
 * no name of a monitor can make Telegram refuse the message.
 *
 * @return array{delivery: string, code: int, reason: ?string, result: mixed}
 */
function bk_telegram_tell(string $token, string $chat, string $text): array {
    // Telegram takes 4096 characters.
    [$subject, $rest] = explode("\n", mb_strimwidth($text, 0, 3900, '…', 'UTF-8'), 2) + [1 => ''];
    $plain = fn (string $part): string => htmlspecialchars($part, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    return bk_telegram_call($token, 'sendMessage', [
        'chat_id' => $chat,
        'text' => '<b>' . $plain($subject) . '</b>' . ($rest === '' ? '' : "\n" . $plain($rest)),
        'parse_mode' => 'HTML',
        // The address of a page that is down would come with a picture of it.
        'link_preview_options' => ['is_disabled' => true],
    ]);
}

/**
 * The chat an account wants its messages in, '' for none: nothing is linked or
 * the switch is off. The shared chat of the settings may be the same one. Then
 * the account's message goes there, in the language of its reader, and the
 * shared one adds only what the account does not hear.
 *
 * @param array<string, mixed> $account a row of users
 */
function bk_telegram_chat(array $account): string {
    return (int)($account['telegram_notifications'] ?? 0) === 1 ? (string)($account['telegram_chat_id'] ?? '') : '';
}

/**
 * Why the bot cannot be used, by the code Telegram answered with: it knows no
 * such bot (`token`), somebody else reads the bot's messages (`taken`), or
 * anything else (`no_answer`).
 */
function bk_telegram_problem(int $code): string {
    return match ($code) {
        401, 404 => 'token',
        409 => 'taken',
        default => 'no_answer',
    };
}

/**
 * Starts linking a chat with an account and gives the address that opens the
 * bot, or the reason why it would be no use: `no_bot` and those of
 * bk_telegram_problem().
 *
 * All that can go wrong with the bot is found out now, while the person looks
 * at the page. After Start nothing would happen and nobody would know why.
 *
 * @return array{url: ?string, problem: ?string}
 */
function bk_telegram_link_start(PDO $pdo, int $user_id, int $now): array {
    $token = (string)get_setting('telegram_bot_token', '');
    if ($token === '') {
        return ['url' => null, 'problem' => 'no_bot'];
    }
    $bot = bk_telegram_call($token, 'getMe');
    $name = (string)($bot['result']['username'] ?? '');
    $hook = $name === '' ? $bot : bk_telegram_call($token, 'getWebhookInfo');
    if ($name === '' || $hook['delivery'] !== 'sent') {
        return ['url' => null, 'problem' => bk_telegram_problem($hook['code'])];
    }
    // The webhook belongs to whoever has set it, so it stays.
    if (($hook['result']['url'] ?? '') !== '') {
        return ['url' => null, 'problem' => 'taken'];
    }
    $code = bin2hex(random_bytes(16));
    $pdo->prepare('UPDATE users SET telegram_link_hash = ?, telegram_link_expires = ? WHERE id = ?')
        ->execute([hash('sha256', $code), date('Y-m-d H:i:s', $now + BK_TELEGRAM_LINK_SECS), $user_id]);
    return ['url' => 'https://t.me/' . rawurlencode($name) . '?start=' . $code, 'problem' => null];
}

/**
 * What pressing Start sent: the code, the chat it came from, who is on the
 * other side and when. Null for everything else people write to a bot, and for
 * a group: the chat of an account belongs to one person.
 *
 * @return ?array{code: string, chat: int, name: string, at: int}
 */
function bk_telegram_start_of(mixed $update): ?array {
    $message = is_array($update) ? ($update['message'] ?? null) : null;
    $chat = is_array($message) ? ($message['chat'] ?? null) : null;
    if (!is_array($chat) || ($chat['type'] ?? null) !== 'private' || !is_int($chat['id'] ?? null) || !is_string($message['text'] ?? null)
        || preg_match('/^\/start ([0-9a-f]{32})$/D', $message['text'], $start) !== 1) {
        return null;
    }
    $said = fn (string $key): string => is_string($chat[$key] ?? null) ? $chat[$key] : '';
    $name = trim($said('first_name') . ' ' . $said('last_name'));
    $user = $said('username') === '' ? '' : '@' . $said('username');
    return [
        'code' => $start[1],
        'chat' => $chat['id'],
        'name' => mb_strimwidth($name !== '' && $user !== '' ? "{$name} ({$user})" : $name . $user, 0, 100, '…', 'UTF-8'),
        'at' => (int)($message['date'] ?? 0),
    ];
}

/**
 * Reads what people wrote to the bot and links the chat of everybody whose
 * code came. Cron does it every minute and an open profile every few seconds,
 * but only while some code may still be used: nobody else is asked about.
 *
 * One reader at a time, because each would take messages away from the other.
 *
 * @return ?string what bk_telegram_problem() says of a refusal, else null
 */
function bk_telegram_collect(PDO $pdo, int $now): ?string {
    $token = (string)get_setting('telegram_bot_token', '');
    // Start may have been pressed in the last second of a code.
    $waits = $pdo->prepare('SELECT 1 FROM users WHERE telegram_link_expires > ? LIMIT 1');
    $waits->execute([date('Y-m-d H:i:s', $now - 120)]);
    if ($token === '' || $waits->fetchColumn() === false) {
        return null;
    }
    $lock = "LEFT(CONCAT('bk_telegram:', DATABASE()), 64)";
    if ((string)$pdo->query("SELECT GET_LOCK({$lock}, 0)")->fetchColumn() !== '1') {
        return null;
    }
    try {
        // Asking for what comes after a message tells Telegram that it has been
        // read, so that comes only after its chat is stored.
        for ($asked = 0, $next = 0; $asked < 5; $asked++) {
            $answer = bk_telegram_call($token, 'getUpdates', ['allowed_updates' => ['message']] + ($next === 0 ? [] : ['offset' => $next]));
            if ($answer['delivery'] !== 'sent') {
                return bk_telegram_problem($answer['code']);
            }
            $updates = is_array($answer['result']) ? $answer['result'] : [];
            if ($updates === []) {
                break;
            }
            foreach ($updates as $update) {
                $start = bk_telegram_start_of($update);
                if ($start !== null) {
                    bk_telegram_link($pdo, $token, $start, $now);
                }
                $next = max($next, (int)($update['update_id'] ?? 0) + 1);
            }
        }
        return null;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK({$lock})")->fetchColumn();
    }
}

/**
 * Links the chat a code came from with the account that code was made for, and
 * says so there. The code is gone then. One that is wrong, used or too old does
 * nothing.
 *
 * @param array{code: string, chat: int, name: string, at: int} $start
 */
function bk_telegram_link(PDO $pdo, string $token, array $start, int $now): void {
    // By the time it was pressed, not by the time it was read. A server whose
    // clock is behind Telegram's goes by its own.
    $stmt = $pdo->prepare('SELECT id, username, email_lang, telegram_chat_id FROM users WHERE telegram_link_hash = ? AND telegram_link_expires >= ?');
    $stmt->execute([hash('sha256', $start['code']), date('Y-m-d H:i:s', min($start['at'], $now))]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user === false) {
        return;
    }
    $pdo->prepare('UPDATE users SET telegram_chat_id = ?, telegram_name = ?, telegram_linked_at = ?, telegram_link_hash = NULL, telegram_link_expires = NULL WHERE id = ?')
        ->execute([$start['chat'], $start['name'], date('Y-m-d H:i:s', $now), $user['id']]);
    // Cron reads it, or the open profile of anybody, so the visitor's address says nothing here.
    bk_audit_log($pdo, 'telegram_linked', $start['name'], 'user', (int)$user['id'], (int)$user['id'], $user['username'], false);
    if ((string)$user['telegram_chat_id'] !== '' && (int)$user['telegram_chat_id'] !== $start['chat']) {
        bk_telegram_tell_own($token, $user, 'telegram_unlinked');
    }
    bk_telegram_tell_own($token, ['telegram_chat_id' => $start['chat']] + $user, 'telegram_linked');
}

/**
 * Forgets the chat of an account and says goodbye in it. If somebody else did
 * it, its owner finds out there.
 */
function bk_telegram_unlink(PDO $pdo, int $user_id): void {
    $stmt = $pdo->prepare('SELECT id, username, email_lang, telegram_chat_id FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare('UPDATE users SET telegram_chat_id = NULL, telegram_name = NULL, telegram_linked_at = NULL, telegram_link_hash = NULL, telegram_link_expires = NULL WHERE id = ?')
        ->execute([$user_id]);
    if ($user !== false && $user['telegram_chat_id'] !== null) {
        bk_audit_log($pdo, 'telegram_unlinked', '', 'user', $user_id);
        bk_telegram_tell_own((string)get_setting('telegram_bot_token', ''), $user, 'telegram_unlinked');
    }
}

/**
 * One of the messages about the chat itself (telegram_linked,
 * telegram_unlinked, telegram_test), in the language of the account.
 *
 * @param array<string, mixed> $user its username, email_lang and telegram_chat_id
 * @return array{delivery: string, code: int, reason: ?string, result: mixed}
 */
function bk_telegram_tell_own(string $token, array $user, string $what): array {
    $text = bk_with_email_lang(bk_recipient_lang($user), fn (): string => sprintf(t($what), $user['username']) . "\n"
        . sprintf(t("{$what}_about"), get_setting('site_title', 'Blood Kings Monitoring')));
    return bk_telegram_tell($token, (string)$user['telegram_chat_id'], $text);
}

/**
 * What the profile shows of Telegram: whether there is a bot, who the account's
 * chat is with and since when, its switch, until when a code waits for Start,
 * whether the shared chat of the settings is the same one, and how the last
 * message to it ended.
 *
 * @return array{bot: bool, name: ?string, linkedAt: ?string, notifications: bool, waitsUntil: ?string, shared: bool,
 *     last: ?array{result: string, at: string, reason: ?string}}
 */
function bk_telegram_out(PDO $pdo, int $user_id, int $now): array {
    $stmt = $pdo->prepare('SELECT telegram_chat_id, telegram_name, telegram_linked_at, telegram_notifications, telegram_link_expires FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $chat = $user['telegram_chat_id'] ?? null;
    $last = false;
    if ($chat !== null) {
        $stmt = $pdo->prepare('SELECT ' . bk_notification_delivery_sql('') . " AS result, created_at, error_message FROM notification_log
            WHERE channel = 'telegram' AND recipient = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([(string)$chat]);
        $last = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $time = fn (?string $at): ?string => $at === null ? null : date('c', (int)strtotime($at));
    $waits = $user['telegram_link_expires'] ?? null;
    return [
        'bot' => (string)get_setting('telegram_bot_token', '') !== '',
        'name' => $chat === null ? null : (string)$user['telegram_name'],
        'linkedAt' => $chat === null ? null : $time($user['telegram_linked_at']),
        'notifications' => (int)($user['telegram_notifications'] ?? 1) === 1,
        'waitsUntil' => $waits !== null && strtotime((string)$waits) > $now ? $time((string)$waits) : null,
        'shared' => $chat !== null && (string)$chat === (string)get_setting('telegram_chat_id', ''),
        'last' => $last === false ? null : ['result' => (string)$last['result'], 'at' => (string)$time((string)$last['created_at']), 'reason' => $last['error_message']],
    ];
}
