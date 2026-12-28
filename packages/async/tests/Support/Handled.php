<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;

final class Handled
{
    /** @return array{mixed, list<string>} */
    public static function warnings(Closure $call): array
    {
        $seen = [];
        set_error_handler(static function (int $level, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });

        try {
            return [$call(), $seen];
        } finally {
            restore_error_handler();
        }
    }
}
