<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Override;

/**
 * @internal
 */
final class SelectPoller implements Poller
{
    #[Override]
    public function wait(array $read, array $write, ?float $seconds): array
    {
        $except = null;
        $microseconds = $seconds === null ? null : (int) ceil($seconds * 1e6);
        [$ready] = Quietly::run(static function () use (&$read, &$write, &$except, $microseconds): int|false {
            return stream_select($read, $write, $except, $microseconds === null ? null : intdiv($microseconds, 1_000_000), $microseconds === null ? null : $microseconds % 1_000_000);
        });

        return $ready === false ? [[], []] : [self::listed($read), self::listed($write)];
    }

    /**
     * @param array<array-key, resource> $sockets
     * @return list<resource>
     */
    private static function listed(array $sockets): array
    {
        $listed = [];

        foreach ($sockets as $socket) {
            $listed[] = $socket;
        }

        return $listed;
    }
}
