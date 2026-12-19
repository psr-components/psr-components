<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Internal;

use Psr\Cache\InvalidArgumentException as PoolInvalidArgument;
use PsrComponents\Cache\Exceptions\InvalidKey as PoolInvalidKey;
use PsrComponents\Cache\Exceptions\ValueNotSerializable as PoolValueNotSerializable;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;

/**
 * @internal
 */
final class Failures
{
    private const string ADVICE = 'Use a key this pool accepts.';

    /**
     * @param non-empty-list<string> $keys
     */
    public static function from(array $keys, PoolInvalidArgument $failure): InvalidKey|ValueNotSerializable
    {
        if ($failure instanceof PoolValueNotSerializable) {
            return new ValueNotSerializable($failure->key, $failure->type, $failure);
        }

        $message = rtrim($failure->getMessage(), '.');
        $key = $failure instanceof PoolInvalidKey ? $failure->key : self::named($keys, $message);

        if ($key === null && count($keys) > 1) {
            return new InvalidKey(implode(', ', $keys), 'includes a key the pool rejected: ' . $message, $failure, self::ADVICE);
        }

        return new InvalidKey($key ?? $keys[0], 'was rejected by the pool: ' . $message, $failure, self::ADVICE);
    }

    /**
     * @param list<string> $keys
     */
    private static function named(array $keys, string $message): ?string
    {
        foreach ($keys as $key) {
            if (str_contains($message, '"' . $key . '"')) {
                return $key;
            }
        }

        return null;
    }
}
