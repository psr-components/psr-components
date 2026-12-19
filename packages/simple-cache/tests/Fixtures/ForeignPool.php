<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Tests\Fixtures;

use Override;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Throwable;

final class ForeignPool implements CacheItemPoolInterface
{
    /** @var list<string> */
    public array $calls = [];

    public bool $scrambled = false;

    public ?Throwable $failure = null;

    private readonly ArrayAdapter $inner;

    public function __construct(ClockInterface $clock, ?int $defaultLifetime = null)
    {
        $this->inner = new ArrayAdapter(defaultLifetime: $defaultLifetime ?? 0, clock: $clock);
        $this->inner->setLogger(new NullLogger());
    }

    #[Override]
    public function getItem(string $key): CacheItemInterface
    {
        $this->record(__FUNCTION__);

        return $this->inner->getItem($key);
    }

    /**
     * @param array<array-key, string> $keys
     * @return iterable<string, CacheItemInterface>
     */
    #[Override]
    public function getItems(array $keys = []): iterable
    {
        $this->record(__FUNCTION__);
        $items = [];

        foreach ($this->inner->getItems($keys) as $key => $item) {
            if (!$this->scrambled || $item->isHit()) {
                $items[$key] = $item;
            }
        }

        return $this->scrambled ? array_reverse($items, true) : $items;
    }

    #[Override]
    public function hasItem(string $key): bool
    {
        $this->record(__FUNCTION__);

        return $this->inner->hasItem($key);
    }

    #[Override]
    public function clear(): bool
    {
        $this->record(__FUNCTION__);

        return $this->inner->clear();
    }

    #[Override]
    public function deleteItem(string $key): bool
    {
        $this->record(__FUNCTION__);

        return $this->inner->deleteItem($key);
    }

    /**
     * @param array<array-key, string> $keys
     */
    #[Override]
    public function deleteItems(array $keys): bool
    {
        $this->record(__FUNCTION__);

        return $this->inner->deleteItems($keys);
    }

    #[Override]
    public function save(CacheItemInterface $item): bool
    {
        $this->record(__FUNCTION__);

        return $this->inner->save($item);
    }

    #[Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        $this->record(__FUNCTION__);

        return $this->inner->saveDeferred($item);
    }

    #[Override]
    public function commit(): bool
    {
        $this->record(__FUNCTION__);

        return $this->inner->commit();
    }

    private function record(string $call): void
    {
        $this->calls[] = $call;

        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
