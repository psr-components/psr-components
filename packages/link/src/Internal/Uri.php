<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

/**
 * @internal
 */
final class Uri
{
    public const string UNSAFE = '/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]|%(?![0-9A-Fa-f]{2})/';

    public static function encode(string $reference): string
    {
        if (preg_match(self::UNSAFE, $reference) !== 1) {
            return $reference;
        }

        return (string) preg_replace_callback(self::UNSAFE, static fn(array $match): string => rawurlencode($match[0]), $reference);
    }
}
