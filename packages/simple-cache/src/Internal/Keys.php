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

    /**
     * @param iterable<mixed> $keys
     * @return list<string>
     */
    public static function list(iterable $keys): array
    {
        $list = [];

        foreach ($keys as $key) {
            $list[] = self::key(is_string($key) ? $key : throw self::type($key));
        }

        return $list;
    }

    /**
     * @param iterable<mixed, mixed> $values
     * @return list<array{string, mixed}>
     */
    public static function entries(iterable $values): array
    {
        $entries = [];

        foreach ($values as $key => $value) {
            $entries[] = [self::key(match (true) {
                is_string($key) => $key,
                is_int($key) => (string) $key,
                default => throw self::type($key),
            }), $value];
        }

        return $entries;
    }

    private static function type(mixed $key): InvalidKey
    {
        return new InvalidKey(is_scalar($key) || $key === null ? var_export($key, true) : get_debug_type($key), sprintf('has type %s, not string', get_debug_type($key)), null, 'Pass each key as a string, such as "user.42".');
    }
}
