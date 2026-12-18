<?php

declare(strict_types=1);

$connections = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$log = $argv[2];
$certificate = $argv[3] ?? '';
$key = $argv[4] ?? '';
$context = stream_context_create($certificate === '' ? [] : ['ssl' => [
    'local_cert' => $argv[5],
    'local_pk' => $argv[6],
    'SNI_server_certs' => ['localhost' => ['local_cert' => $certificate, 'local_pk' => $key]],
    'verify_peer' => false,
]]);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, $errstr);
    exit(1);
}

$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);
stream_set_blocking($server, false);

$clients = [];
$accepted = 0;
$started = microtime(true);

function requestLength(string $buffer, int $headEnd): ?int
{
    $head = substr($buffer, 0, $headEnd);
    $start = $headEnd + 4;

    if (preg_match('/^content-length:[ \t]*(\d+)/mi', $head, $match) === 1) {
        $total = $start + (int) $match[1];

        return strlen($buffer) >= $total ? $total : null;
    }

    if (preg_match('/^transfer-encoding:[ \t]*chunked/mi', $head) !== 1) {
        return $start;
    }

    $position = $start;

    while (true) {
        $lineEnd = strpos($buffer, "\r\n", $position);

        if ($lineEnd === false) {
            return null;
        }

        $size = (int) hexdec(explode(';', substr($buffer, $position, $lineEnd - $position))[0]);

        if ($size === 0) {
            return strlen($buffer) >= $lineEnd + 4 ? $lineEnd + 4 : null;
        }

        $position = $lineEnd + 2 + $size + 2;

        if (strlen($buffer) < $position) {
            return null;
        }
    }
}

function schedule(array &$client, array $reply): void
{
    $bytes = base64_decode($reply['bytes'], true);
    $step = $reply['bytesPerWrite'] > 0 ? $reply['bytesPerWrite'] : max(1, strlen($bytes));
    $at = microtime(true) + ($reply['delay'] ?? 0) / 1_000_000;

    foreach (str_split($bytes, $step) as $piece) {
        $client['out'][] = [$piece, $at];
        $at += $reply['microsBetween'] / 1_000_000;
    }

    if ($reply['close']) {
        $client['closeAfterWrite'] = true;
    }
}

function serve(array &$client, string $log): void
{
    while (!$client['closed'] && !$client['silent']) {
        $headEnd = strpos($client['buffer'], "\r\n\r\n");

        if ($headEnd === false) {
            return;
        }

        $reply = $client['script'][0] ?? null;

        if ($reply === null) {
            fclose($client['socket']);
            $client['closed'] = true;

            return;
        }

        if ($reply['kind'] === 'afterHead') {
            file_put_contents($log, json_encode(['connection' => $client['id'], 'request' => base64_encode(substr($client['buffer'], 0, $headEnd + 4))]) . "\n", FILE_APPEND);
            $client['buffer'] = '';
            array_shift($client['script']);
            schedule($client, $reply);
            $client['closeAfterWrite'] = true;

            return;
        }

        if ($reply['continue'] && !$client['continued']) {
            $client['out'][] = ["HTTP/1.1 100 Continue\r\n\r\n", microtime(true)];
            $client['continued'] = true;
        }

        $length = requestLength($client['buffer'], $headEnd);

        if ($length === null) {
            return;
        }

        file_put_contents($log, json_encode(['connection' => $client['id'], 'request' => base64_encode(substr($client['buffer'], 0, $length))]) . "\n", FILE_APPEND);
        $client['buffer'] = substr($client['buffer'], $length);
        $client['continued'] = false;
        array_shift($client['script']);

        match ($reply['kind']) {
            'silent' => $client['silent'] = true,
            'closeAfterReading' => $client['closeAfterWrite'] = true,
            default => schedule($client, $reply),
        };
    }
}

while (microtime(true) - $started < 60) {
    $read = [$server];
    $write = [];

    foreach ($clients as $client) {
        if (!$client['closed']) {
            $read[] = $client['socket'];

            if ($client['out'] !== []) {
                $write[] = $client['socket'];
            }
        }
    }

    $except = null;

    if (@stream_select($read, $write, $except, 0, 5_000) === false) {
        continue;
    }

    if (in_array($server, $read, true)) {
        $socket = @stream_socket_accept($server, 0);

        if ($socket !== false) {
            $script = $connections[$accepted] ?? [];
            $handshake = ($script[0]['kind'] ?? '') !== 'noHandshake';

            if ($certificate !== '' && $handshake) {
                stream_set_blocking($socket, true);
                $handshake = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
            }

            stream_set_blocking($socket, false);
            $clients[] = [
                'socket' => $socket,
                'id' => $accepted,
                'script' => $script,
                'buffer' => '',
                'out' => [],
                'closed' => $certificate !== '' && !$handshake && ($script[0]['kind'] ?? '') !== 'noHandshake',
                'closeAfterWrite' => false,
                'silent' => ($script[0]['kind'] ?? '') === 'noHandshake',
                'continued' => false,
            ];
            ++$accepted;
        }
    }

    foreach ($clients as &$client) {
        if ($client['closed']) {
            continue;
        }

        if (in_array($client['socket'], $read, true)) {
            $data = fread($client['socket'], 1_048_576);

            if (($data === '' || $data === false) && feof($client['socket'])) {
                fclose($client['socket']);
                $client['closed'] = true;

                continue;
            }

            $client['buffer'] .= (string) $data;
            serve($client, $log);
        }

        while (!$client['closed'] && $client['out'] !== [] && $client['out'][0][1] <= microtime(true)) {
            $written = @fwrite($client['socket'], $client['out'][0][0]);

            if ($written === false) {
                fclose($client['socket']);
                $client['closed'] = true;

                break;
            }

            if ($written < strlen($client['out'][0][0])) {
                $client['out'][0][0] = substr($client['out'][0][0], $written);

                break;
            }

            array_shift($client['out']);
        }

        if (!$client['closed'] && $client['out'] === [] && $client['closeAfterWrite']) {
            fclose($client['socket']);
            $client['closed'] = true;
        }
    }

    unset($client);
}
