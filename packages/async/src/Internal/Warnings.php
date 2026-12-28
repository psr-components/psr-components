<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Warnings
{
    public static function last(string $function): string
    {
        $message = error_get_last()['message'] ?? '';

        return str_starts_with($message, $function . '():') ? $message : '';
    }
}
