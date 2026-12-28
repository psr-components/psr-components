<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Testing\Loopback;

final class Carriers
{
    /** @return array<string, array{Closure(Closure): mixed, Closure(): array{Connection, Connection}}> */
    public static function all(): array
    {
        return self::only(...array_keys(self::carriers()));
    }

    /** @return array<string, array{Closure(Closure): mixed, Closure(): array{Connection, Connection}}> */
    public static function only(string ...$carriers): array
    {
        $pairs = self::carriers();
        $cases = [];

        foreach ($carriers as $carrier) {
            foreach (Backends::runners() as $backend => [$run]) {
                $cases[$carrier . ' on ' . $backend] = [$run, $pairs[$carrier]];
            }
        }

        return $cases;
    }

    /** @return array<string, Closure(): array{Connection, Connection}> */
    private static function carriers(): array
    {
        return [
            'pair' => Sockets::pair(...),
            'loopback' => static fn(): array => Loopback::pair(),
        ];
    }
}
