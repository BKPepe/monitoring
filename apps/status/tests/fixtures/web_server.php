<?php
/**
 * A small website for the tests of check_http() in run_api_tests.php.
 *
 * Usage:  php fixtures/web_server.php [CERT_AND_KEY.pem]
 * It listens on a free loopback port, over TLS when it is given a certificate,
 * prints that port on stdout and serves connections one after another until the
 * test terminates it (or nobody connects for 60 s). A client that only looks at
 * the certificate, or refuses it, asks for nothing and the next one is served.
 *
 * /page      a page that says "Blood Kings"
 * /endless   a page that never ends, sent as fast as the client reads it
 * /late      "Blood Kings" after 3 MB of other text
 * /to?ADDRESS  a redirect to that address
 *
 * No functions on purpose: find_dead_code.php does not read this directory.
 */
$tls = isset($argv[1]);
$listen = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
    stream_context_create($tls ? ['ssl' => ['local_cert' => $argv[1]]] : []));
if (!$listen) {
    fwrite(STDERR, "web_server: $errstr ($errno)\n");
    exit(1);
}
$name = (string)stream_socket_get_name($listen, false);
fwrite(STDOUT, substr($name, strrpos($name, ':') + 1) . "\n");

while ($conn = @stream_socket_accept($listen, 60)) {
    stream_set_timeout($conn, 10);
    if ($tls && @stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        fclose($conn);
        continue;
    }
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($conn)) !== false) {
        $head .= $line;
    }
    if (preg_match('~^GET (/[a-z]*)(?:\?(\S+))? ~', $head, $m) === 1) {
        if ($m[1] === '/to') {
            fwrite($conn, "HTTP/1.1 302 Found\r\nLocation: {$m[2]}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        } else {
            fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/html\r\nConnection: close\r\n\r\n");
            $filler = str_repeat('x', 65536);
            if ($m[1] === '/endless') {
                while (@fwrite($conn, $filler)) {
                }
            } else {
                for ($i = 0; $m[1] === '/late' && $i < 48; $i++) {
                    fwrite($conn, $filler);
                }
                fwrite($conn, '<h1>Blood Kings</h1>');
            }
        }
    }
    fclose($conn);
}
