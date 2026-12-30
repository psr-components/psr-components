<?php

declare(strict_types=1);

for ($try = 0; ; ++$try) {
    $udp = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);

    if ($udp === false) {
        fwrite(STDERR, "The echo server cannot bind a UDP port: {$message}\n");

        exit(1);
    }

    $port = (int) substr((string) strrchr((string) stream_socket_get_name($udp, false), ':'), 1);
    $tcp = @stream_socket_server("tcp://127.0.0.1:{$port}", $code, $message);

    if ($tcp !== false) {
        break;
    }

    fclose($udp);

    if ($try === 20) {
        fwrite(STDERR, "The echo server found no port free for both UDP and TCP: {$message}\n");

        exit(1);
    }
}

echo $port, "\n";
$connections = [];

for (;;) {
    $read = [$udp, $tcp, ...$connections];
    $write = $except = null;

    if ((int) stream_select($read, $write, $except, 15) === 0) {
        exit(0);
    }

    foreach ($read as $stream) {
        if ($stream === $udp) {
            $datagram = stream_socket_recvfrom($udp, 65_535, 0, $peer);

            if ($datagram !== false) {
                stream_socket_sendto($udp, $datagram, 0, (string) $peer);
            }
        } elseif ($stream === $tcp) {
            $accepted = @stream_socket_accept($tcp, 0);

            if ($accepted !== false) {
                $connections[(int) $accepted] = $accepted;
            }
        } else {
            $bytes = @fread($stream, 65_535);

            if ($bytes === '' || $bytes === false) {
                unset($connections[(int) $stream]);
                fclose($stream);

                continue;
            }

            fwrite($stream, $bytes);
        }
    }
}
