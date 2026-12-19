<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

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
    public function get(string $key, callable $compute, float $beta = 1.0): mixed
    {
        return $this->core->get($key, $compute, $beta);
    }

    #[Override]
    public function fetch(string $key, mixed $default = null): mixed
    {
        return $this->core->fetch($key, $default);
    }

    #[Override]
    public function invalidateTags(string ...$tags): bool
    {
        return $this->core->invalidateTags(...$tags);
    }
}
