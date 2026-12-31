<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

/**
 * @internal
 */
final class Quote
{
    public const int LONGEST = 255;

    public static function text(string $text, int $longest = self::LONGEST): string
    {
        return strlen($text) > $longest ? self::bytes(substr($text, 0, $longest)) . '…' : self::bytes($text);
    }

    private static function bytes(string $bytes): string
    {
        return (string) preg_replace_callback('/[^\x20-\x5b\x5d-\x7e]/', static fn(array $byte): string => sprintf('\x%02x', ord($byte[0])), $bytes);
    }
}
