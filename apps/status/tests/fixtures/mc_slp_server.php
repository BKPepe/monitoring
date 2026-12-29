<?php
/**
 * A fake Minecraft server for the check_minecraft() tests in
 * run_pipeline_tests.php: it answers a Server List Ping with the framing the
 * real one uses (length, packet id 0, length-prefixed JSON).
 *
 * Usage:  php fixtures/mc_slp_server.php full|hidden|garbage|drip|huge|second|pieces|address [ADDRESS]
 * It listens on a free loopback port, prints that port on stdout and serves
 * connections one after another until the test terminates it (or nobody
 * connects for 30 s).
 *
 * full answers with counts, hidden with no "players" at all (what a proxy that
 * hides them may send), garbage with text that is not JSON. drip promises 2 MB
 * and sends a byte now and then, huge promises a text of 2 GB. second leaves
 * its first client without an answer, pieces sends its greeting in parts, as
 * Spigot and Paper may. address greets with the address the client asked for.
 */
$mode = $argv[1] ?? 'full';
$bodies = [
    'full' => json_encode(['version' => ['name' => 'Paper 1.0'], 'players' => ['online' => 3, 'max' => 32, 'sample' => [['name' => 'Anna']]], 'description' => 'Test']),
    'hidden' => json_encode(['version' => ['name' => 'Paper 1.0'], 'description' => 'Test']),
    'garbage' => 'this is not json',
    'pieces' => json_encode(['version' => ['name' => 'Paper 1.0'], 'description' => ['text' => '', 'extra' => [
        ['text' => '§aVítejte '], ['text' => 'na ', 'color' => 'gold', 'extra' => ['serveru']], '!']]]),
];
$bodies['second'] = $bodies['full'];
$asked = 0;
$varint = function (int $value): string {
    $out = '';
    do {
        $byte = $value & 0x7F;
        $value >>= 7;
        $out .= chr($value > 0 ? $byte | 0x80 : $byte);
    } while ($value > 0);
    return $out;
};
$server = stream_socket_server('tcp://' . ($argv[2] ?? '127.0.0.1') . ':0');
if ($server === false) {
    exit(1);
}
echo (int)substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1), "\n";
while ($client = @stream_socket_accept($server, 30)) {
    stream_set_timeout($client, 2);
    $said = fread($client, 512);
    if ($mode === 'drip' || $mode === 'huge') {
        fwrite($client, $varint(2097151) . $varint(0) . $varint($mode === 'drip' ? 2097000 : 2 ** 31) . '{');
        while ($mode === 'drip' && @fwrite($client, ' ')) {
            usleep(100000);
        }
        // Left open: the client has to go by itself.
        $open[] = $client;
        continue;
    }
    if ($mode === 'second' && $asked++ === 0) {
        $open[] = $client;
        continue;
    }
    // The handshake: its length, the packet 0, the protocol, the length of the address and the address.
    $body = $mode === 'address' ? json_encode(['description' => substr($said, 4, ord($said[3]))]) : $bodies[$mode];
    $payload = $varint(0) . $varint(strlen($body)) . $body;
    fwrite($client, $varint(strlen($payload)) . $payload);
    fclose($client);
}
