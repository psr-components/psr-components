<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Internal;

use PsrComponents\SimpleCache\Exceptions\InvalidKey;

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
     * @param iterable<mixed> $keys
     * @return list<string>
     */
    public static function unique(iterable $keys): array
    {
        $list = [];
        $seen = [];

        foreach ($keys as $key) {
            if (!is_string($key)) {
                self::each($list);

                throw self::type($key);
            }

            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $list[] = $key;
            }
        }

        if (isset($seen['']) || strpbrk(implode('', $list), self::RESERVED) !== false) {
            self::each($list);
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

    /**
     * @param list<string> $keys
     * @throws InvalidKey
     */
    private static function each(array $keys): void
    {
        foreach ($keys as $key) {
            self::key($key);
        }
    }

    private static function type(mixed $key): InvalidKey
    {
        return new InvalidKey(is_scalar($key) || $key === null ? var_export($key, true) : get_debug_type($key), sprintf('has type %s, not string', get_debug_type($key)));
    }
}
