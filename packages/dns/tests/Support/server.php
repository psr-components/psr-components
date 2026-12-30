<?php

declare(strict_types=1);

for ($try = 0; ; ++$try) {
    $udp = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);

    if ($udp === false) {
        fwrite(STDERR, "The name server cannot bind a UDP port: {$message}\n");

        exit(1);
    }

    $port = (int) substr((string) strrchr((string) stream_socket_get_name($udp, false), ':'), 1);
    $tcp = @stream_socket_server("tcp://127.0.0.1:{$port}", $code, $message);

    if ($tcp !== false) {
        break;
    }

    fclose($udp);

    if ($try === 20) {
        fwrite(STDERR, "The name server found no port free for both UDP and TCP: {$message}\n");

        exit(1);
    }
}

echo $port, "\n";
$accepted = 0;

$answer = static function (string $query, bool $datagram) use (&$accepted): ?string {
    $length = strlen($query);

    if ($length < 12 || (ord($query[2]) & 0x80) !== 0) {
        return null;
    }

    $labels = [];
    $offset = 12;

    while ($offset < $length && ($size = ord($query[$offset])) !== 0) {
        if ($size > 63 || $offset + 1 + $size > $length) {
            return null;
        }

        $labels[] = strtolower(substr($query, $offset + 1, $size));
        $offset += 1 + $size;
    }

    if ($offset + 5 > $length) {
        return null;
    }

    $name = implode('.', $labels);
    $type = (ord($query[$offset + 1]) << 8) | ord($query[$offset + 2]);
    $truncated = $datagram && ($labels[0] ?? '') === 'tc';
    $data = match (true) {
        $truncated => null,
        $type === 1 => "\xc0\x00\x02" . chr(1 + crc32($name) % 250),
        $type === 16 && $name === 'connections.server.test' => chr(strlen((string) $accepted)) . $accepted,
        default => null,
    };

    $flags = 0x8080 | (ord($query[2]) & 0x79) << 8 | ($truncated ? 0x0200 : 0);
    $reply = substr($query, 0, 2) . pack('nnnnn', $flags, 1, $data === null ? 0 : 1, 0, 0) . substr($query, 12, $offset + 5 - 12);

    return $data === null ? $reply : $reply . "\xc0\x0c" . pack('nnNn', $type, 1, 60, strlen($data)) . $data;
};

$connections = [];
$buffers = [];

for (;;) {
    $read = [$udp, $tcp, ...$connections];
    $write = $except = null;

    if ((int) stream_select($read, $write, $except, 15) === 0) {
        exit(0);
    }

    foreach ($read as $stream) {
        if ($stream === $udp) {
            $datagram = stream_socket_recvfrom($udp, 65_535, 0, $peer);
            $reply = is_string($datagram) ? $answer($datagram, true) : null;

            if ($reply !== null && is_string($peer)) {
                stream_socket_sendto($udp, $reply, 0, $peer);
            }
        } elseif ($stream === $tcp) {
            $connection = @stream_socket_accept($tcp, 0);

            if ($connection !== false) {
                ++$accepted;
                $connections[(int) $connection] = $connection;
                $buffers[(int) $connection] = '';
            }
        } else {
            $line = (int) $stream;
            $bytes = @fread($stream, 65_535);

            if ($bytes === '' || $bytes === false) {
                unset($connections[$line], $buffers[$line]);
                fclose($stream);

                continue;
            }

            $buffer = $buffers[$line] . $bytes;

            while (strlen($buffer) >= 2 && strlen($buffer) >= 2 + ($size = (ord($buffer[0]) << 8) | ord($buffer[1]))) {
                $reply = $answer(substr($buffer, 2, $size), false);
                $buffer = substr($buffer, 2 + $size);

                if ($reply !== null) {
                    fwrite($stream, pack('n', strlen($reply)) . $reply);
                }
            }

            $buffers[$line] = $buffer;
        }
    }
}
