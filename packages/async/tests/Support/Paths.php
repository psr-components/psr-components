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
        return [
            'without ext-sockets' => [static function (Closure $body): mixed {
                $hidden = Extensions::$hidden;
                Extensions::$hidden = ['sockets'];

                try {
                    return $body();
                } finally {
                    Extensions::$hidden = $hidden;
                }
            }, self::UNKNOWN],
        ];
    }
}
