<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use PsrComponents\Cache\Exceptions\ValueNotSerializable;
use ReflectionReference;
use Throwable;

/**
 * @internal
 * @psalm-import-type Entry from Store
 */
final class Codec
{
    /**
     * @return array{mixed, bool}
     * @throws ValueNotSerializable
     */
    public static function pack(string $key, mixed $value): array
    {
        if (self::plain($key, $value)) {
            return [$value, false];
        }

        try {
            return [serialize($value), true];
        } catch (Throwable $error) {
            throw new ValueNotSerializable($key, self::culprit($error) ?? get_debug_type($value), $error);
        }
    }

    /**
     * @param Entry $entry
     * @return array{bool, mixed}
     */
    public static function unpack(array $entry): array
    {
        $payload = $entry[0];

        if (!($entry[1] ?? false)) {
            return [true, $payload];
        }

        if (!is_string($payload)) {
            return [false, null];
        }

        if ($payload === 'b:0;') {
            return [true, false];
        }

        set_error_handler(static fn(): bool => true);

        try {
            $value = unserialize($payload);
        } catch (Throwable) {
            return [false, null];
        } finally {
            restore_error_handler();
        }

        return $value === false ? [false, null] : [true, $value];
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

    private static function culprit(Throwable $error): ?string
    {
        return preg_match("/Serialization of '([^']+)'/", $error->getMessage(), $match) === 1 ? $match[1] : null;
    }
}
