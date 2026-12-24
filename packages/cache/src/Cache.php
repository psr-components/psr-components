<?php

declare(strict_types=1);

namespace PsrComponents\Cache;

use Closure;
use DateInterval;
use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\Exceptions\InvalidBeta;
use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\InvalidTag;
use PsrComponents\Cache\Exceptions\ValueNotSerializable;

interface Cache extends CacheItemPoolInterface
{
    /**
     * @param Closure(CacheItem): mixed $compute
     * @throws InvalidKey
     * @throws InvalidBeta
     * @throws ValueNotSerializable
     */
    public function get(string $key, Closure $compute, float $beta = 1.0): mixed;

    /**
     * @throws InvalidTag
     */
    public function invalidateTags(string ...$tags): bool;

    /**
     * @throws InvalidKey
     */
    public function fetch(string $key, mixed $default = null): mixed;

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, mixed>
     * @throws InvalidKey
     */
    public function fetchMany(array $keys, mixed $default = null): iterable;

    /**
     * @throws InvalidKey
     * @throws ValueNotSerializable
     */
    public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool;

    /**
     * @param array<array-key, mixed> $values
     * @throws InvalidKey
     * @throws ValueNotSerializable
     */
    public function putMany(array $values, int|DateInterval|null $ttl = null): bool;
}
