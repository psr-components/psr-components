<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache;

use DateInterval;
use Override;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException as PoolInvalidArgument;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Cache\Cache;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
use PsrComponents\SimpleCache\Internal\Failures;
use PsrComponents\SimpleCache\Internal\Keys;
use PsrComponents\SimpleCache\Internal\Ttl;

final readonly class SimpleCache implements CacheInterface
{
    private ?Cache $ours;

    public function __construct(private CacheItemPoolInterface $pool = new MemoryPool())
    {
        $this->ours = $pool instanceof Cache ? $pool : null;
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        Keys::key($key);

        try {
            if ($this->ours instanceof Cache) {
                return $this->ours->fetch($key, $default);
            }

            $item = $this->pool->getItem($key);

            return $item->isHit() ? $item->get() : $default;
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from($key, $failure);
        }
    }

    /**
     * @throws InvalidKey
     * @throws ValueNotSerializable
     */
    #[Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        Keys::key($key);

        try {
            if (Ttl::past($ttl)) {
                return $this->pool->deleteItem($key);
            }

            return $this->pool->save($this->pool->getItem($key)->set($value)->expiresAfter($ttl));
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from($key, $failure);
        }
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function delete(string $key): bool
    {
        Keys::key($key);

        try {
            return $this->pool->deleteItem($key);
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from($key, $failure);
        }
    }

    #[Override]
    public function clear(): bool
    {
        return $this->pool->clear();
    }

    /**
     * @param iterable<mixed> $keys
     * @return iterable<string, mixed>
     */
    #[Override]
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return [];
    }

    /**
     * @param iterable<mixed> $values
     */
    #[Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        return false;
    }

    /**
     * @param iterable<mixed> $keys
     */
    #[Override]
    public function deleteMultiple(iterable $keys): bool
    {
        return false;
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function has(string $key): bool
    {
        Keys::key($key);

        try {
            return $this->pool->hasItem($key);
        } catch (PoolInvalidArgument $failure) {
            throw Failures::from($key, $failure);
        }
    }
}
