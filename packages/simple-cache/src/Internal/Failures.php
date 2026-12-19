<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Internal;

use Psr\Cache\InvalidArgumentException as PoolInvalidArgument;
use PsrComponents\Cache\Exceptions\ValueNotSerializable as PoolValueNotSerializable;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;

/**
 * @internal
 */
final class Failures
{
    public static function from(string $key, PoolInvalidArgument $failure): InvalidKey|ValueNotSerializable
    {
        if ($failure instanceof PoolValueNotSerializable) {
            return new ValueNotSerializable($failure->key, $failure->type, $failure);
        }

        return new InvalidKey($key, 'was rejected by the pool: ' . rtrim($failure->getMessage(), '.'), $failure);
    }
}
