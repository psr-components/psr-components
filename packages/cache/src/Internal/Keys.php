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
    public const string RESERVED = '{}()/\\@:';

    public static function key(string $key): string
    {
        if ($key !== '' && strpbrk($key, self::RESERVED) === false) {
            return $key;
        }

        throw self::invalid($key);
    }

    /**
     * @param list<string> $keys
     * @throws InvalidKey
     */
    public static function each(array $keys): void
    {
        foreach ($keys as $key) {
            self::key($key);
        }
    }

    public static function invalid(string $key): InvalidKey
    {
        return new InvalidKey($key, self::problem($key));
    }

    public static function tag(string $tag): string
    {
        if ($tag !== '' && strpbrk($tag, self::RESERVED) === false) {
            return $tag;
        }

        throw new InvalidTag($tag, self::problem($tag));
    }

    public static function namespace(string $namespace): string
    {
        return $namespace === '' ? '' : self::key($namespace);
    }

    public static function type(mixed $key): InvalidKey
    {
        return new InvalidKey(is_scalar($key) || $key === null ? var_export($key, true) : get_debug_type($key), sprintf('has type %s, not string', get_debug_type($key)));
    }

    private static function problem(string $value): string
    {
        return $value === '' ? 'is empty' : sprintf('contains the reserved character "%s"', substr((string) strpbrk($value, self::RESERVED), 0, 1));
    }
}
