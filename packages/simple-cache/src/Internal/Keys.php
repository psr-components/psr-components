<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Internal;

use PsrComponents\SimpleCache\Exceptions\InvalidKey;

/**
 * @internal
 */
final class Keys
{
    private const string RESERVED = '{}()/\\@:';

    public static function key(string $key): string
    {
        if ($key !== '' && strpbrk($key, self::RESERVED) === false) {
            return $key;
        }

        throw new InvalidKey($key, $key === '' ? 'is empty' : sprintf('contains the reserved character "%s"', substr((string) strpbrk($key, self::RESERVED), 0, 1)));
    }
}
