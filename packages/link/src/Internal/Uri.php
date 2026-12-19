<?php

declare(strict_types=1);

namespace PsrComponents\Link\Internal;

/**
 * @internal
 */
final class Uri
{
    public static function encode(string $reference): string
    {
        if (preg_match('/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]|%(?![0-9A-Fa-f]{2})/', $reference) !== 1) {
            return $reference;
        }

        return (string) preg_replace_callback(
            '/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]|%(?![0-9A-Fa-f]{2})/',
            static fn(array $match): string => rawurlencode($match[0]),
            $reference,
        );
    }
}
