<?php

/*
 * Minimal fake clamd for tests: listens on 127.0.0.1 (random port), prints
 * the port, serves one INSTREAM connection and answers like clamd. Content
 * containing FAKE-MALWARE-MARKER is reported as infected.
 */
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1)."\n";
fflush(STDOUT);

$client = stream_socket_accept($server, 20);
$command = fread($client, 10);

if ($command !== "zINSTREAM\0") {
    fwrite($client, "UNKNOWN COMMAND\0");
    exit(0);
}

$data = '';

while (true) {
    $header = '';
    while (strlen($header) < 4) {
        $header .= fread($client, 4 - strlen($header));
    }
    $length = unpack('N', $header)[1];
    if ($length === 0) {
        break;
    }
    $chunk = '';
    while (strlen($chunk) < $length) {
        $chunk .= fread($client, $length - strlen($chunk));
    }
    $data .= $chunk;
}

fwrite($client, str_contains($data, 'FAKE-MALWARE-MARKER') ? "stream: Fake.Test.Signature FOUND\0" : "stream: OK\0");
fclose($client);
