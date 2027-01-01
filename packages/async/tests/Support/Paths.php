<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Net\Udp;
use RuntimeException;

final class Paths
{
    public const string UNKNOWN = 'the system reported an error on the socket, and which one is not known on the first receive of a socket or without ext-sockets';

    /** @return array<string, array{Closure(Closure): mixed, string, Closure(Udp): Udp}> */
    public static function all(): array
    {
        $paths = [];

        if (extension_loaded('sockets')) {
            $paths['with ext-sockets, after two receives'] = [self::hiding([]), 'Connection refused', self::receivedTwice(...)];
            $paths['with ext-sockets, at its first receive'] = [self::hiding([]), self::UNKNOWN, self::unread(...)];
        }

        $paths['without ext-sockets'] = [self::hiding(['sockets']), self::UNKNOWN, self::unread(...)];

        return $paths;
    }

    /** @return array<string, array{Closure(Closure): mixed, string, Closure(Udp): Udp}> */
    public static function inferred(): array
    {
        return array_filter(self::all(), static fn(array $path): bool => $path[1] === self::UNKNOWN);
    }

    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function both(): array
    {
        $paths = [];

        if (extension_loaded('sockets')) {
            $paths['with ext-sockets'] = [self::hiding([])];
        }

        $paths['without ext-sockets'] = [self::hiding(['sockets'])];

        return $paths;
    }

    public static function receivedTwice(Udp $udp): Udp
    {
        if ($udp->receive(timeout: 0) !== null || $udp->receive(timeout: 0) !== null) {
            throw new RuntimeException('The socket held a datagram before the two receives that import it; make them before anything is sent to it.');
        }

        return $udp;
    }

    public static function unread(Udp $udp): Udp
    {
        return $udp;
    }

    /**
     * @param list<string> $names
     *
     * @return Closure(Closure): mixed
     */
    private static function hiding(array $names): Closure
    {
        return static function (Closure $body) use ($names): mixed {
            $hidden = Extensions::$hidden;
            Extensions::$hidden = $names;

            try {
                return $body();
            } finally {
                Extensions::$hidden = $hidden;
            }
        };
    }
}
