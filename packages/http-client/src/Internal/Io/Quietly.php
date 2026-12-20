<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;

/**
 * @internal
 */
final class Quietly
{
    /**
     * @template T
     * @param Closure(): T $call
     * @return array{T, ?string}
     */
    public static function run(Closure $call): array
    {
        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error ??= $message;

            return true;
        });

        try {
            return [$call(), $error];
        } finally {
            restore_error_handler();
        }
    }
}
