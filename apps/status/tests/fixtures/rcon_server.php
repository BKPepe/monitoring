<?php
/**
 * A fake RCON server for the check_minecraft_rcon() tests in
 * run_pipeline_tests.php, with the packets the real one uses (length, id,
 * type, text, two zero bytes). Its password is "tajne".
 *
 * Usage:  php fixtures/rcon_server.php paper|spigot|vanilla|silent
 * It listens on a free loopback port, prints that port on stdout and serves
 * connections one after another until the test terminates it (or nobody
 * connects for 30 s).
 *
 * paper colours its numbers, spigot puts an asterisk before a value over 20,
 * vanilla does not know the command, silent never says a word.
 */
$mode = $argv[1] ?? 'paper';
$answers = [
    'paper' => "§6TPS from last 1m, 5m, 15m: §a19.98§r, §a20.0§r, §e18.5",
    'spigot' => "§6TPS from last 1m, 5m, 15m: §a*20.0, §a*20.0, §a*20.0",
    'vanilla' => 'Unknown or incomplete command, see below for error',
];
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
echo (int)substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1), "\n";
while ($client = @stream_socket_accept($server, 30)) {
    stream_set_timeout($client, 3);
    while ($mode !== 'silent' && strlen($length = (string)fread($client, 4)) === 4) {
        $packet = unpack('Vid/Vtype/a*text', (string)fread($client, unpack('V', $length)[1]));
        $login = $packet['type'] === 3;
        $id = $login && rtrim($packet['text'], "\0") !== 'tajne' ? 0xFFFFFFFF : $packet['id'];
        $text = $login ? '' : $answers[$mode];
        fwrite($client, pack('VVV', strlen($text) + 10, $id, $login ? 2 : 0) . $text . "\0\0");
    }
    $open[] = $client;
}
