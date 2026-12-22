<?php

declare(strict_types=1);

$config = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$connections = $config['connections'];
$alpn = $config['alpn'];
$log = $argv[2];
$certificate = $argv[3] ?? '';
$key = $argv[4] ?? '';
$context = stream_context_create($certificate === '' ? [] : ['ssl' => $alpn === '' ? [
    'local_cert' => $argv[5],
    'local_pk' => $argv[6],
    'SNI_server_certs' => ['localhost' => ['local_cert' => $certificate, 'local_pk' => $key]],
    'verify_peer' => false,
] : [
    'local_cert' => $certificate,
    'local_pk' => $key,
    'verify_peer' => false,
    'alpn_protocols' => $alpn,
]]);
$server = stream_socket_server('tcp://127.0.0.1:' . $config['port'], $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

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

    if ($client['h2']) {
        usort($client['out'], static fn(array $a, array $b): int => $a[1] <=> $b[1]);
    }
}

function serveH2(array &$client, string $log): void
{
    if (!$client['prefaced']) {
        if (strlen($client['buffer']) < 24) {
            return;
        }

        if (substr($client['buffer'], 0, 24) !== "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n") {
            fclose($client['socket']);
            $client['closed'] = true;

            return;
        }

        $client['buffer'] = substr($client['buffer'], 24);
        $client['prefaced'] = true;
        $first = array_shift($client['script']);

        if ($first !== null) {
            schedule($client, $first);
        }
    }

    while (strlen($client['buffer']) >= 9) {
        $length = (ord($client['buffer'][0]) << 16) | (ord($client['buffer'][1]) << 8) | ord($client['buffer'][2]);

        if (strlen($client['buffer']) < 9 + $length) {
            break;
        }

        $frame = substr($client['buffer'], 0, 9 + $length);
        $client['buffer'] = substr($client['buffer'], 9 + $length);
        file_put_contents($log, json_encode(['connection' => $client['id'], 'frame' => base64_encode($frame)]) . "\n", FILE_APPEND);
        $type = ord($frame[3]);
        $flags = ord($frame[4]);

        if ($type === 0) {
            $client['dataBytes'] += $length;

            if (($flags & 1) !== 0) {
                ++$client['requestsDone'];
            }
        } elseif ($type === 1 && ($flags & 1) !== 0) {
            if (($flags & 4) !== 0) {
                ++$client['requestsDone'];
            } else {
                $client['pendingEnd'] = true;
            }
        } elseif ($type === 9 && ($flags & 4) !== 0 && $client['pendingEnd']) {
            ++$client['requestsDone'];
            $client['pendingEnd'] = false;
        }
    }

    while ($client['script'] !== []) {
        $next = $client['script'][0];
        $ready = $next['afterData'] >= 0 ? $client['dataBytes'] >= $next['afterData'] : $client['requestsDone'] > $client['answered'];

        if (!$ready) {
            break;
        }

        array_shift($client['script']);

        if ($next['afterData'] < 0) {
            ++$client['answered'];
        }

        schedule($client, $next);
    }
}

function serve(array &$client, string $log): void
{
    if ($client['h2']) {
        serveH2($client, $log);

        return;
    }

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

            if (($script[0]['kind'] ?? '') === 'handshakeAfter') {
                usleep($script[0]['delay']);
                array_shift($script);
            }
            $handshake = ($script[0]['kind'] ?? '') !== 'noHandshake';

            if ($certificate !== '' && $handshake) {
                stream_set_blocking($socket, true);
                $handshake = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
            }

            stream_set_blocking($socket, false);
            file_put_contents($log, json_encode(['connection' => $accepted, 'accepted' => true]) . "\n", FILE_APPEND);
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
                'h2' => ($script[0]['kind'] ?? '') === 'h2',
                'prefaced' => false,
                'dataBytes' => 0,
                'requestsDone' => 0,
                'answered' => 0,
                'pendingEnd' => false,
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
                file_put_contents($log, json_encode(['connection' => $client['id'], 'ended' => true]) . "\n", FILE_APPEND);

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
