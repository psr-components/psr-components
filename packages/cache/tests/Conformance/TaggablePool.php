<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Conformance;

use Cache\TagInterop\TaggableCacheItemInterface;
use Cache\TagInterop\TaggableCacheItemPoolInterface;
use Override;
use Psr\Cache\CacheItemInterface;
use PsrComponents\Cache\Cache;
use PsrComponents\Cache\Exceptions\InvalidTag;

final readonly class TaggablePool implements TaggableCacheItemPoolInterface
{
    public function __construct(private Cache $inner) {}

    #[Override]
    public function getItem(string $key): TaggableCacheItemInterface
    {
        return new TaggableItem($this->inner->getItem($key));
    }

    #[Override]
    public function getItems(array $keys = []): iterable
    {
        foreach ($this->inner->getItems($keys) as $key => $item) {
            yield $key => new TaggableItem($item);
        }
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        return $this->inner->hasItem($key);
    }

    #[Override]
    public function clear(): bool
    {
        return $this->inner->clear();
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        return $this->inner->deleteItem($key);
    }

    #[Override]
    public function deleteItems(array $keys): bool
    {
        return $this->inner->deleteItems($keys);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        return $this->inner->save($item instanceof TaggableItem ? $item->toInner() : $item);
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->inner->saveDeferred($item instanceof TaggableItem ? $item->toInner() : $item);
    }

    #[Override]
    public function commit(): bool
    {
        return $this->inner->commit();
    }

    #[Override]
    public function invalidateTag(string $tag): bool
    {
        return $this->inner->invalidateTags($tag);
    }

    #[Override]
    public function invalidateTags(array $tags): bool
    {
        foreach ($tags as $tag) {
            if (!is_string($tag)) {
                throw new InvalidTag(get_debug_type($tag), 'is not a string');
            }
        }

        return $this->inner->invalidateTags(...array_values($tags));
    }
}
