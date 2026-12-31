<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Internal\Extensions;

final class Paths
{
    public const string UNKNOWN = 'the system reported an error on the socket, and which one is not known without ext-sockets';

    /** @return array<string, array{Closure(Closure): mixed, string}> */
    public static function both(): array
    {
        $paths = [];

        if (extension_loaded('sockets')) {
            $paths['with ext-sockets'] = [self::hiding([]), 'Connection refused'];
        }

        $paths['without ext-sockets'] = [self::hiding(['sockets']), self::UNKNOWN];

        return $paths;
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
