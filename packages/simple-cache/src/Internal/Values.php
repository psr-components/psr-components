<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Internal;

use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
use ReflectionReference;
use Throwable;

/**
 * @internal
 */
final class Values
{
    public static function check(string $key, mixed $value): void
    {
        if (self::plain($key, $value)) {
            return;
        }

        try {
            serialize($value);
        } catch (Throwable $error) {
            throw new ValueNotSerializable($key, preg_match("/Serialization of '([^']+)'/", $error->getMessage(), $match) === 1 ? $match[1] : get_debug_type($value), $error);
        }
    }

    private static function plain(string $key, mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }

        if (is_resource($value) || get_debug_type($value) === 'resource (closed)') {
            throw new ValueNotSerializable($key, get_debug_type($value));
        }

        if (!is_array($value)) {
            return false;
        }

        $plain = true;

        foreach ($value as $index => $item) {
            $plain = !ReflectionReference::fromArrayElement($value, $index) instanceof ReflectionReference && self::plain($key, $item) && $plain;
        }

        return $plain;
    }
}
