<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Task;
use ReflectionProperty;
use RuntimeException;

final class Sockets
{
    private const int SETTLES = 10;

    /** @return array{Connection, Connection} */
    public static function pair(): array
    {
        [$a, $b] = Pairs::sockets();

        return [self::adopt($a), self::adopt($b)];
    }

    /** @param resource $stream */
    public static function adopt(mixed $stream, ?StreamOperations $via = null): Connection
    {
        return new Connection(($via ?? new StreamOperations())->adopt($stream));
    }

    /** @param resource $stream */
    public static function datagram(mixed $stream): Udp
    {
        $via = new StreamOperations();

        return new Udp($via->adopt($stream), $via);
    }

    /** @return resource|closed-resource */
    public static function stream(Udp $udp): mixed
    {
        $socket = new ReflectionProperty($udp, 'socket')->getValue($udp);
        $stream = $socket instanceof Socket ? $socket->stream : null;

        return \is_resource($stream) || get_debug_type($stream) === 'resource (closed)' ? $stream : throw new RuntimeException('The UDP socket holds no stream.');
    }

    public static function imported(Udp $udp): bool
    {
        $socket = new ReflectionProperty($udp, 'socket')->getValue($udp);

        return $socket instanceof Socket ? $socket->imported instanceof \Socket : throw new RuntimeException('The UDP socket holds no internal socket.');
    }

    /** @param resource $stream */
    public static function arrived(mixed $stream, string $bytes): bool
    {
        stream_set_blocking($stream, false);
        $until = hrtime(true) + 1_000_000_000;

        while (stream_socket_recvfrom($stream, strlen($bytes), STREAM_PEEK) !== $bytes) {
            if (hrtime(true) >= $until) {
                return false;
            }

            $read = [$stream];
            $write = null;
            $except = null;
            stream_select($read, $write, $except, 0, 10_000);
        }

        return true;
    }

    /** @return array{string, string} */
    public static function fill(Connection $connection, float $settle = 0.0): array
    {
        $chunk = str_repeat('f', 65_536);
        $pending = $chunk;
        $filled = '';
        $waits = 0;

        for (;;) {
            $gained = false;

            while (($taken = $connection->writeSome($pending, timeout: 0)) > 0) {
                $filled .= substr($pending, 0, $taken);
                $pending = $taken < strlen($pending) ? substr($pending, $taken) : $chunk;
                $gained = true;
            }

            if ($settle <= 0.0 || ($waits > 0 && !$gained)) {
                return [$filled, substr($pending, 0, 16_384)];
            }

            if (++$waits > self::SETTLES) {
                throw new RuntimeException(sprintf('The connection still gained room after %d waits of %s s each, so the test cannot hold its buffer full on this system.', self::SETTLES, $settle));
            }

            Task::sleep($settle);
        }
    }

    public static function receive(Connection $connection, int $length): string
    {
        $received = '';

        while (strlen($received) < $length && ($bytes = $connection->read(timeout: 5)) !== null && $bytes !== '') {
            $received .= $bytes;
        }

        return $received;
    }

    public static function lose(Closure $write): ?ConnectionLost
    {
        $until = hrtime(true) + 1_000_000_000;

        do {
            try {
                $write();
            } catch (ConnectionLost $lost) {
                return $lost;
            }

            Task::sleep(0.001);
        } while (hrtime(true) < $until);

        return null;
    }
}
