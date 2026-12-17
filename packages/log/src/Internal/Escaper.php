<?php

declare(strict_types=1);

namespace PsrComponents\Log\Internal;

/**
 * @internal
 */
final class Escaper
{
    public static function line(string $text): string
    {
        return self::unicode(preg_replace_callback(
            '/[\x00-\x1f\x7f]/',
            static fn(array $match): string => match ($match[0]) {
                "\n" => '\n',
                "\r" => '\r',
                "\t" => '\t',
                default => sprintf('\x%02x', ord($match[0])),
            },
            $text,
        ) ?? $text);
    }

    public static function unicode(string $text): string
    {
        return preg_replace_callback(
            '/\xc2[\x80-\x9f]|\xe2\x80[\xa8-\xae]|\xe2\x81[\xa6-\xa9]/',
            static fn(array $match): string => sprintf('\u%04x', strlen($match[0]) === 2
                ? ord($match[0][1])
                : 0x2000 | ((ord($match[0][1]) & 0x3f) << 6) | (ord($match[0][2]) & 0x3f)),
            $text,
        ) ?? $text;
    }
}
