<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

/**
 * @internal
 */
final class Quote
{
    public const int LONGEST = 255;

    public const int SHOWN = 8;

    public const int ITEM = 128;

    public static function text(string $text, int $longest = self::LONGEST): string
    {
        return strlen($text) > $longest ? self::bytes(substr($text, 0, $longest)) . '…' : self::bytes($text);
    }

    /** @param list<string> $items */
    public static function list(array $items, string $separator = ', '): string
    {
        $shown = array_map(static fn(string $item): string => self::text($item, self::ITEM), array_slice($items, 0, self::SHOWN));
        $more = count($items) - count($shown);

        return implode($separator, $shown) . ($more > 0 ? sprintf(' and %d more', $more) : '');
    }

    private static function bytes(string $bytes): string
    {
        return (string) preg_replace_callback('/[^\x20-\x5b\x5d-\x7e]/', static fn(array $byte): string => sprintf('\x%02x', ord($byte[0])), $bytes);
    }
}
