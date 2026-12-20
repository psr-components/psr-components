<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use PsrComponents\Cache\Exceptions\ValueNotSerializable;
use ReflectionReference;
use Throwable;

/**
 * @internal
 */
final class Codec
{
    /**
     * @throws ValueNotSerializable
     */
    public static function plain(string $key, mixed $value): bool
    {
        if (is_array($value)) {
            $plain = true;

            foreach ($value as $index => $item) {
                if (ReflectionReference::fromArrayElement($value, $index) instanceof ReflectionReference) {
                    $plain = false;

                    continue;
                }

                if (!is_scalar($item) && $item !== null && !self::plain($key, $item)) {
                    $plain = false;
                }
            }

            return $plain;
        }

        if (is_scalar($value) || $value === null) {
            return true;
        }

        if (is_object($value)) {
            return false;
        }

        throw new ValueNotSerializable($key, get_debug_type($value));
    }

    /**
     * @throws ValueNotSerializable
     */
    public static function freeze(string $key, mixed $value): string
    {
        try {
            return serialize($value);
        } catch (Throwable $error) {
            throw new ValueNotSerializable($key, self::culprit($error) ?? get_debug_type($value), $error);
        }
    }

    /**
     * @param-out bool $ok
     */
    public static function thaw(mixed $payload, ?bool &$ok): mixed
    {
        $ok = false;

        if (!is_string($payload)) {
            return null;
        }

        if ($payload === 'b:0;') {
            $ok = true;

            return false;
        }

        set_error_handler(static fn(): bool => true);

        try {
            $value = unserialize($payload);
        } catch (Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }

        $ok = $value !== false;

        return $value;
    }

    private static function culprit(Throwable $error): ?string
    {
        return preg_match("/Serialization of '([^']+)'/", $error->getMessage(), $match) === 1 ? $match[1] : null;
    }
}
