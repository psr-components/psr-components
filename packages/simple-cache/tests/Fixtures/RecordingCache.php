<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Fixtures;

use Closure;
use DateInterval;
use Override;
use Psr\Cache\CacheItemInterface;
use PsrComponents\Cache\Cache;
use PsrComponents\Cache\CacheItem;
use Throwable;

final class RecordingCache implements Cache
{
    /** @var list<string> */
    public array $calls = [];

    public ?Throwable $failure = null;

    public function __construct(private readonly Cache $inner) {}

    #[Override]
    public function getItem(string $key): CacheItem
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->getItem($key);
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, CacheItem>
     */
    #[Override]
    public function getItems(array $keys = []): iterable
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->getItems($keys);
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->hasItem($key);
    }

    #[Override]
    public function clear(): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->clear();
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->deleteItem($key);
    }

    /**
     * @param array<array-key, string> $keys
     */
    #[Override]
    public function deleteItems(array $keys): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->deleteItems($keys);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->save($item);
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->saveDeferred($item);
    }

    #[Override]
    public function commit(): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->commit();
    }

    #[Override]
    public function get(string $key, Closure $compute, float $beta = 1.0): mixed
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->get($key, $compute, $beta);
    }

    #[Override]
    public function invalidateTags(string ...$tags): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->invalidateTags(...$tags);
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, mixed>
     */
    #[Override]
    public function fetchMany(array $keys, mixed $default = null): iterable
    {
        $this->calls[] = __FUNCTION__;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->inner->fetchMany($keys, $default);
    }

    #[Override]
    public function put(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->put($key, $value, $ttl);
    }

    /**
     * @param array<array-key, mixed> $values
     */
    #[Override]
    public function putMany(array $values, int|DateInterval|null $ttl = null): bool
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->putMany($values, $ttl);
    }

    #[Override]
    public function fetch(string $key, mixed $default = null): mixed
    {
        $this->calls[] = __FUNCTION__;

        return $this->inner->fetch($key, $default);
    }
}
