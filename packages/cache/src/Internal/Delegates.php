<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Closure;
use DateInterval;
use Override;
use Psr\Cache\CacheItemInterface;
use PsrComponents\Cache\CacheItem;

/**
 * @internal
 */
trait Delegates
{
    private readonly Core $core;

    #[Override]
    public function getItem(string $key): CacheItem
    {
        return $this->core->getItem($key);
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, CacheItem>
     */
    #[Override]
    public function getItems(array $keys = []): iterable
    {
        return $this->core->getItems($keys);
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        return $this->core->hasItem($key);
    }

    #[Override]
    public function clear(): bool
    {
        return $this->core->clear();
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        return $this->core->deleteItem($key);
    }

    /**
     * @param array<array-key, string> $keys
     */
    #[Override]
    public function deleteItems(array $keys): bool
    {
        return $this->core->deleteItems($keys);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->core->save($item);
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->core->saveDeferred($item);
    }

    #[Override]
    public function commit(): bool
    {
        return $this->core->commit();
    }

    #[Override]
    public function get(string $key, Closure $compute, float $beta = 1.0): mixed
    {
        return $this->core->get($key, $compute, $beta);
    }

    #[Override]
    public function fetch(string $key, mixed $default = null): mixed
    {
        return $this->core->fetch($key, $default);
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, mixed>
     */
    #[Override]
    public function fetchMany(array $keys, mixed $default = null): iterable
    {
        return $this->core->fetchMany($keys, $default);
    }

    #[Override]
    public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        return $this->core->put($key, $value, $ttl);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    #[Override]
    public function putMany(array $values, int|DateInterval|null $ttl = null): bool
    {
        return $this->core->putMany($values, $ttl);
    }

    #[Override]
    public function invalidateTags(string ...$tags): bool
    {
        return $this->core->invalidateTags(...$tags);
    }
}
