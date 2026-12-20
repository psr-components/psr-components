<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;

/**
 * @internal
 */
final class Quietly
{
    private static ?string $error = null;

    /** @var (Closure(int, string): bool)|null */
    private static ?Closure $handler = null;

    /**
     * @template T
     * @param Closure(): T $call
     * @return array{T, ?string}
     */
    public static function run(Closure $call): array
    {
        $outer = self::$error;
        self::$error = null;
        set_error_handler(self::$handler ??= static function (int $level, string $message): bool {
            self::$error ??= $message;

            return true;
        });

        try {
            return [$call(), self::$error];
        } finally {
            restore_error_handler();
            self::$error = $outer;
        }
    }
}
