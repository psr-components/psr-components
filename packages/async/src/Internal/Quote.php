<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Quote
{
    public const int NAMES = 8;

    public const int LONGEST = 32;

    public static function bytes(string $bytes): string
    {
        return (string) preg_replace_callback('/[^\x20-\x5b\x5d-\x7e]/', static fn(array $byte): string => sprintf('\x%02x', ord($byte[0])), $bytes);
    }

    /** @param list<string> $names */
    public static function names(array $names): string
    {
        $shown = array_map(static fn(string $name): string => strlen($name) > self::LONGEST ? self::bytes(substr($name, 0, self::LONGEST)) . '…' : self::bytes($name), array_slice($names, 0, self::NAMES));
        $more = count($names) - count($shown);

        return implode(', ', $shown) . ($more > 0 ? sprintf(' and %d more', $more) : '');
    }
}
