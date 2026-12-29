<?php
/**
 * Telegram's Bot API over TLS, for the tests of the accounts' own chats in
 * run_api_tests.php.
 *
 * Usage:  php fixtures/telegram_api.php CERT_AND_KEY.pem LOG STATE
 * It listens on a free loopback port, prints that port on stdout and serves
 * connections one after another until the test terminates it (or nobody
 * connects for 120 s). Every request is appended to LOG before it is answered,
 * one line of JSON with the token, the method and its parameters.
 *
 * STATE is a JSON file that the test writes, with `updates`, what people wrote
 * to the bot, and `answers`, a status and a body by method. A method without
 * an answer there goes well: the bot is bk_test_bot, has no webhook and takes
 * every message. getUpdates gives the updates from `offset` on, at most 100,
 * and forgets those before it, as Telegram does.
 *
 * No functions on purpose: find_dead_code.php does not read this directory.
 */
if (PHP_SAPI !== 'cli' || $argc !== 4) {
    exit(1);
}

$listen = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $argv[1]]]));
if (!$listen) {
    fwrite(STDERR, "telegram_api: $errstr ($errno)\n");
    exit(1);
}
$name = (string)stream_socket_get_name($listen, false);
fwrite(STDOUT, substr($name, strrpos($name, ':') + 1) . "\n");

while ($conn = @stream_socket_accept($listen, 120)) {
    stream_set_timeout($conn, 10);
    if (@stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($conn);
        continue;
    }
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($conn)) !== false) {
        $head .= $line;
    }
    if (preg_match('~^POST /bot([^/ ]+)/(\w+) ~', $head, $m) !== 1) {
        @fwrite($conn, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($conn);
        continue;
    }
    [, $token, $method] = $m;
    $length = preg_match('/^Content-Length:\s*(\d+)/mi', $head, $m) ? (int)$m[1] : 0;
    $body = '';
    while (strlen($body) < $length && ($chunk = fread($conn, $length - strlen($body))) !== false && $chunk !== '') {
        $body .= $chunk;
    }
    $params = (array)json_decode($body, true);
    file_put_contents($argv[2], json_encode([$token, $method, $params]) . "\n", FILE_APPEND);

    $state = (array)json_decode((string)file_get_contents($argv[3]), true);
    $result = match ($method) {
        'getMe' => ['id' => 1, 'is_bot' => true, 'username' => 'bk_test_bot'],
        'getWebhookInfo' => ['url' => '', 'pending_update_count' => 0],
        'getUpdates' => array_slice(array_values(array_filter((array)($state['updates'] ?? []),
            static fn (array $update): bool => $update['update_id'] >= ($params['offset'] ?? 0))), 0, 100),
        default => ['message_id' => 1],
    };
    [$code, $answer] = $state['answers'][$method] ?? [200, ['ok' => true, 'result' => $result]];
    if ($method === 'getUpdates' && $code === 200 && isset($params['offset'])) {
        $state['updates'] = array_values(array_filter((array)($state['updates'] ?? []),
            static fn (array $update): bool => $update['update_id'] >= $params['offset']));
        file_put_contents($argv[3], json_encode($state));
    }
    $answer = (string)json_encode($answer);
    @fwrite($conn, "HTTP/1.1 {$code} Answer\r\nContent-Type: application/json\r\nContent-Length: " . strlen($answer)
        . "\r\nConnection: close\r\n\r\n{$answer}");
    fclose($conn);
}
