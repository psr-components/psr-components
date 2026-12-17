<?php

declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

if ($server === false) {
    fwrite(STDERR, "Cannot listen: {$errorMessage}" . PHP_EOL);
    exit(1);
}

$name = stream_socket_get_name($server, false);
echo $name === false ? '0' : substr((string) strrchr($name, ':'), 1), PHP_EOL;
fflush(STDOUT);

$bodies = ['/small' => str_repeat('a', 1024), '/large' => str_repeat('b', 1024 * 1024), '/upload' => 'ok'];
$clients = [];
$buffers = [];

while (true) {
    $read = [$server, ...$clients];
    $write = null;
    $except = null;

    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server);

            if ($client !== false) {
                $clients[(int) $client] = $client;
                $buffers[(int) $client] = '';
            }

            continue;
        }

        $id = (int) $socket;
        $data = fread($socket, 262144);

        if ($data === false || $data === '') {
            fclose($socket);
            unset($clients[$id], $buffers[$id]);

            continue;
        }

        $buffers[$id] .= $data;

        while (($end = strpos($buffers[$id], "\r\n\r\n")) !== false) {
            $head = substr($buffers[$id], 0, $end);
            $length = preg_match('/\r\ncontent-length:\s*(\d+)/i', $head, $match) === 1 ? (int) $match[1] : 0;

            if (strlen($buffers[$id]) < $end + 4 + $length) {
                if (preg_match('/\r\nexpect:\s*100-continue/i', $head) === 1 && strlen($buffers[$id]) === $end + 4) {
                    fwrite($socket, "HTTP/1.1 100 Continue\r\n\r\n");
                }

                break;
            }

            $buffers[$id] = substr($buffers[$id], $end + 4 + $length);
            $path = (string) parse_url(explode(' ', $head)[1] ?? '/', PHP_URL_PATH);
            $body = $bodies[$path] ?? '';
            $response = 'HTTP/1.1 ' . (isset($bodies[$path]) ? '200 OK' : '404 Not Found') . "\r\nContent-Type: application/octet-stream\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
            stream_set_blocking($socket, true);
            fwrite($socket, $response);
            stream_set_blocking($socket, false);
        }
    }
}
