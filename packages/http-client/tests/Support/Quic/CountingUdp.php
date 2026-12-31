<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use RuntimeException;

final readonly class CountingUdp
{
    private const int ATTEMPTS = 20;

    private const int MAX_DATAGRAM = 65_535;

    /** @param non-empty-list<resource> $sockets */
    private function __construct(private array $sockets, public int $port) {}

    public static function start(): self
    {
        $six = self::ipv6();

        for ($attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt) {
            $four = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException(\sprintf('No UDP socket could be bound on 127.0.0.1: %s', $message));
            $name = (string) stream_socket_get_name($four, false);
            $port = (int) substr($name, (int) strrpos($name, ':') + 1);

            if (!$six) {
                return new self([$four], $port);
            }

            $loopback = @stream_socket_server('udp://[::1]:' . $port, $code, $message, STREAM_SERVER_BIND);

            if ($loopback !== false) {
                return new self([$four, $loopback], $port);
            }

            fclose($four);
        }

        throw new RuntimeException('No UDP port free on both 127.0.0.1 and ::1 was found in 20 attempts.');
    }

    public function received(): int
    {
        $count = 0;

        foreach ($this->sockets as $socket) {
            stream_set_blocking($socket, false);

            while (\is_string(@stream_socket_recvfrom($socket, self::MAX_DATAGRAM))) {
                ++$count;
            }
        }

        return $count;
    }

    private static function ipv6(): bool
    {
        $probe = @stream_socket_server('udp://[::1]:0', $code, $message, STREAM_SERVER_BIND);

        if ($probe === false) {
            return false;
        }

        fclose($probe);

        return true;
    }
}
