<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\InvalidTag;

/**
 * @internal
 */
final class Keys
{
    private const string RESERVED = '{}()/\\@:';

    public static function key(string $key): string
    {
        $problem = self::problem($key);

        return $problem === null ? $key : throw new InvalidKey($key, $problem);
    }

    public static function tag(string $tag): string
    {
        $problem = self::problem($tag);

        return $problem === null ? $tag : throw new InvalidTag($tag, $problem);
    }

    public static function namespace(string $namespace): string
    {
        return $namespace === '' ? '' : self::key($namespace);
    }

    private static function problem(string $value): ?string
    {
        if ($value === '') {
            return 'is empty';
        }

        $at = strpbrk($value, self::RESERVED);

        return $at === false ? null : sprintf('contains the reserved character "%s"', $at[0]);
    }
}
