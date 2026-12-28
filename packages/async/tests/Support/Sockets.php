<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Task;

final class Sockets
{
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
