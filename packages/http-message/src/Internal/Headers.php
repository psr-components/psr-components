<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Internal;

use PsrComponents\Http\Message\Exceptions\InvalidHeader;

/**
 * @internal
 */
final class Headers
{
    private const string TOKEN = "/^[!#$%&'*+\-.^_`|~0-9A-Za-z]+$/D";

    private const string VALUE = '/^[\x09\x20-\x7E\x80-\xFF]*$/D';

    /**
     * @param array<array-key, mixed> $headers
     * @return array{array<string, list<string>>, array<string, string>}
     */
    public static function parse(array $headers, string $host = ''): array
    {
        /** @var array<string, list<string>> $values */
        $values = [];
        $names = [];
        $seeded = $host !== '';

        if ($seeded) {
            $values['Host'] = [self::value('Host', $host)];
            $names['host'] = 'Host';
        }

        foreach ($headers as $key => $value) {
            $name = (string) $key;

            if (is_string($value) && preg_match(self::TOKEN, $name) === 1) {
                $value = trim($value, " \t");

                if (preg_match(self::VALUE, $value) !== 1) {
                    throw new InvalidHeader($name, $value);
                }

                $list = [$value];
            } else {
                $list = self::values($name, $value);
            }

            $lower = strtolower($name);

            if ($seeded && $lower === 'host') {
                $seeded = false;
                unset($values['Host'], $names['host']);
            }

            if (isset($names[$lower])) {
                $original = $names[$lower];
                $values[$original] = [...$values[$original], ...$list];

                continue;
            }

            $names[$lower] = $name;
            $values[$name] = $list;
        }

        return [$values, $names];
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

    public static function host(string $host): string
    {
        return self::value('Host', $host);
    }

    public static function isToken(string $value): bool
    {
        return preg_match(self::TOKEN, $value) === 1;
    }

    /** @return non-empty-list<string> */
    public static function values(string $name, mixed $value): array
    {
        if (preg_match(self::TOKEN, $name) !== 1) {
            throw new InvalidHeader($name);
        }

        if (is_string($value)) {
            $value = trim($value, " \t");

            if (preg_match(self::VALUE, $value) !== 1) {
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

        if (preg_match(self::VALUE, $value) !== 1) {
            throw new InvalidHeader($name, $value);
        }

        return $value;
    }
}
