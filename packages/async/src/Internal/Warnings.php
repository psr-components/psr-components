<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use Closure;

/** @internal */
final class Warnings
{
    public static function last(string $function): string
    {
        $message = error_get_last()['message'] ?? '';
        error_clear_last();

        return str_starts_with($message, $function . '():') ? $message : '';
    }

    public static function exhausted(string $message): bool
    {
        return preg_match('/open files|file descriptors|buffer space|memory/', $message) === 1;
    }

    /** @return array{mixed, list<string>} */
    public static function collect(Closure $call): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        });

        try {
            return [$call(), $warnings];
        } finally {
            restore_error_handler();
        }
    }
}
