<?php
/**
 * A SolusVM 1 panel's client API over TLS, for the hosting link tests in
 * run_api_tests.php. The tests of the domains read the paths under /rdap.
 *
 * Usage:  php fixtures/solusvm_panel.php CERT_AND_KEY.pem LOG
 * It listens on a free loopback port, prints that port on stdout and serves
 * connections one after another until the test terminates it (or nobody
 * connects for 120 s). Every request that got through the handshake is
 * appended to LOG as one line of JSON, before it is answered, so the test can
 * say what reached the panel and what never did. A client that refuses the
 * certificate ends its handshake here: nothing is logged and the next
 * connection is served.
 *
 * What it answers is chosen by the key it was sent. A redirect is a 307, the
 * kind that makes a client repeat the POST with its body: a client that
 * follows it is told "online" and logged twice.
 *
 * No functions on purpose: find_dead_code.php does not read this directory.
 */
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(1);
}

$listen = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create(['ssl' => ['local_cert' => $argv[1]]]));
if (!$listen) {
    fwrite(STDERR, "solusvm_panel: $errstr ($errno)\n");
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
    if (preg_match('~^(\S+) (\S+) ~', $head, $m) !== 1) {
        fclose($conn);
        continue;
    }
    [, $method, $target] = $m;
    $length = preg_match('/^Content-Length:\s*(\d+)/mi', $head, $m) ? (int)$m[1] : 0;
    $body = '';
    while (strlen($body) < $length && ($chunk = fread($conn, $length - strlen($body))) !== false && $chunk !== '') {
        $body .= $chunk;
    }
    parse_str($body, $form);
    file_put_contents($argv[2], json_encode(['method' => $method, 'target' => $target, 'form' => $form]) . "\n", FILE_APPEND);

    $key = $form['key'] ?? '';
    $hash = $form['hash'] ?? '';
    $code = '200 OK';
    $extra = '';
    $answer = match (true) {
        $target === '/moved' => '<status>success</status><statusmsg>online</statusmsg>',
        $target === '/rdap/moved', $target === '/rdap/short' => '{"said":"' . trim((string)preg_replace('/^(?!Accept:).*$/mi', '', $head)) . '"}',
        $target === '/rdap/long' => str_repeat('x', 1048577),
        ($form['action'] ?? '') === 'boot' => $key === 'K-locked' ? "<status>failed</status><statusmsg>VPS of {$key} is locked</statusmsg>"
            : '<status>success</status><statusmsg>booted</statusmsg>',
        $key === 'K-online' => '<status>success</status><statusmsg>online</statusmsg>',
        // Still off after it took the command: a server needs its time.
        $key === 'K-offline', $key === 'K-locked' => "<status>success</status>\n<statusmsg>offline</statusmsg>\n",
        // Documented for the administrator API only.
        $key === 'K-disabled' => '<status>success</status><statusmsg>disabled</statusmsg>',
        // More than the documentation names.
        $key === 'K-more' => '<status>success</status><statusmsg>online</statusmsg><vmstat>online</vmstat>'
            . '<hostname>vps.example.org</hostname><ipaddress>192.0.2.10</ipaddress>',
        $key === 'K-refused' => "<status>error</status><statusmsg>Invalid key {$key} or hash {$hash}</statusmsg>",
        $key === 'K-page' => '<!DOCTYPE html><html><head><title>Client Area</title></head><body><h1>Sign in</h1></body></html>',
        $key === 'K-endless' => '<html><body>' . str_repeat('<p>padding</p>', 20000)
            . '<status>success</status><statusmsg>online</statusmsg></body></html>',
        $key === 'K-500', $key === 'K-307' => '<status>success</status><statusmsg>online</statusmsg>',
        default => '',
    };
    if ($key === 'K-500') {
        $code = '500 Internal Server Error';
    } elseif (($key === 'K-307' && $target !== '/moved') || $target === '/rdap/moved') {
        $code = '307 Temporary Redirect';
        $extra = "Location: /moved\r\n";
    }
    @fwrite($conn, "HTTP/1.1 {$code}\r\nContent-Type: text/html\r\nContent-Length: " . strlen($answer)
        . "\r\n{$extra}Connection: close\r\n\r\n{$answer}");
    fclose($conn);
}
