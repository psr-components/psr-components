<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Internal;

use PsrComponents\Http\Message\Exceptions\InvalidHeader;

final class Headers
{
    private const string TOKEN = "!#$%&'*+-.^_`|~0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz";

    private const string FORBIDDEN = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F\x7F";

    /**
     * @param array<array-key, mixed> $headers
     * @return array{array<string, list<string>>, array<string, string>}
     */
    public static function parse(array $headers, string $host = ''): array
    {
        $lists = [];
        $names = [];

        foreach (array_keys($headers) as $key) {
            $name = (string) $key;
            $lower = strtolower($name);
            $names[$lower] ??= $name;
            $lists[$lower] = array_merge($lists[$lower] ?? [], self::values($name, $headers[$key]));
        }

        $values = array_combine(array_values($names), array_values($lists));

        return $host === '' || isset($names['host']) ? [$values, $names] : self::withHost($values, $names, $host);
    }

    /**
     * @param array<string, list<string>> $values
     * @param array<string, string> $names
     * @return array{array<string, list<string>>, array<string, string>}
     */
    public static function withHost(array $values, array $names, string $host): array
    {
        unset($values[$names['host'] ?? '']);

        return [['Host' => [self::value('Host', $host)]] + $values, ['host' => 'Host'] + $names];
    }

    public static function isToken(string $value): bool
    {
        return $value !== '' && strspn($value, self::TOKEN) === strlen($value);
    }

    /** @return non-empty-list<string> */
    public static function values(string $name, mixed $value): array
    {
        if ($name === '' || strspn($name, self::TOKEN) !== strlen($name)) {
            throw new InvalidHeader($name);
        }

        if (is_string($value)) {
            $value = trim($value, " \t");

            if (strcspn($value, self::FORBIDDEN) !== strlen($value)) {
                throw new InvalidHeader($name, $value);
            }

            return [$value];
        }

        if (!is_array($value)) {
            return [self::value($name, $value)];
        }

        if ($value === []) {
            throw new InvalidHeader($name, type: 'an empty array');
        }

        return array_map(static fn(mixed $item): string => self::value($name, $item), array_values($value));
    }

    private static function value(string $name, mixed $value): string
    {
        if (!is_string($value)) {
            if (!is_int($value) && !is_float($value)) {
                throw new InvalidHeader($name, type: get_debug_type($value));
            }

            $value = (string) $value;
        }

        $value = trim($value, " \t");

        if (strcspn($value, self::FORBIDDEN) !== strlen($value)) {
            throw new InvalidHeader($name, $value);
        }

        return $value;
    }
}
