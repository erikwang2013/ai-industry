<?php

declare(strict_types=1);

// Minimal clamd zINSTREAM test double used by AttachmentScannerTest.
$port = (int) ($argv[1] ?? 0);

if ($port <= 0) {
    fwrite(STDERR, "usage: fake-clamd-server.php <port>\n");
    exit(2);
}

$server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);

if (! is_resource($server)) {
    fwrite(STDERR, "bind failed: {$errstr}\n");
    exit(1);
}

fwrite(STDOUT, "ready\n");
fflush(STDOUT);

for ($i = 0; $i < 2; $i++) {
    $conn = @stream_socket_accept($server, 5);

    if (! is_resource($conn)) {
        exit(1);
    }

    stream_set_timeout($conn, 3);

    while (! feof($conn)) {
        $char = fread($conn, 1);

        if ($char === false || $char === '' || $char === "\0") {
            break;
        }
    }

    $data = '';

    while (true) {
        $lengthBytes = fread($conn, 4);

        if (! is_string($lengthBytes) || strlen($lengthBytes) < 4) {
            break;
        }

        $unpacked = unpack('Nlen', $lengthBytes);
        $length = is_array($unpacked) ? (int) ($unpacked['len'] ?? 0) : 0;

        if ($length === 0 || $length > 10485760) {
            break;
        }

        $chunk = '';

        while (strlen($chunk) < $length) {
            $part = fread($conn, $length - strlen($chunk));

            if ($part === false || $part === '') {
                break 2;
            }

            $chunk .= $part;
        }

        $data .= $chunk;
    }

    fwrite($conn, str_contains($data, 'EICAR') ? "stream: EICAR FOUND\n" : "stream: OK\n");
    fclose($conn);
}

fclose($server);
