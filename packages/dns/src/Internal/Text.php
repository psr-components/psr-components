<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

/** @internal */
final class Text
{
    private const string BYTES = "\0..\37\177..\377";

    public static function shown(string $text): string
    {
        if (preg_match('/[^\x20-\x7e]/', $text) !== 1) {
            return $text;
        }

        if (preg_match('//u', $text) !== 1) {
            return addcslashes($text, self::BYTES);
        }

        return (string) preg_replace_callback('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', static fn(array $character): string => addcslashes($character[0], self::BYTES), $text);
    }
}
