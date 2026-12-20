<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Override;

/**
 * @internal
 * @psalm-import-type Entry from Store
 */
final class MemoryStore implements Store
{
    /** @var array<array-key, Entry> */
    private array $items = [];

    /** @var array<array-key, int> */
    private array $counters = [];

    private int $sweepAt = 64;

    private ?string $last = null;

    public function __construct(private readonly ?int $maxItems = null) {}

    #[Override]
    public function scope(): string
    {
        return 'memory:' . spl_object_id($this);
    }

    #[Override]
    public function one(string $key): array|int|null
    {
        $entry = $this->items[$key] ?? null;

        if ($entry === null) {
            return $this->counters[$key] ?? null;
        }

        if ($this->maxItems !== null && $this->last !== $key) {
            unset($this->items[$key]);
            $this->items[$key] = $entry;
            $this->last = $key;
        }

        return $entry;
    }

    #[Override]
    public function fetch(array $keys): array
    {
        $found = [];

        foreach ($keys as $key) {
            $entry = $this->items[$key] ?? null;

            if ($entry === null) {
                if (isset($this->counters[$key])) {
                    $found[$key] = $this->counters[$key];
                }

                continue;
            }

            $found[$key] = $entry;

            if ($this->maxItems !== null) {
                unset($this->items[$key]);
                $this->items[$key] = $entry;
                $this->last = $key;
            }
        }

        return $found;
    }

    #[Override]
    public function store(array $entries, float $now): bool
    {
        foreach ($entries as $key => $entry) {
            unset($this->items[$key]);
            $this->items[$key] = $entry;
            $this->last = (string) $key;
        }

        while ($this->maxItems !== null && count($this->items) > $this->maxItems) {
            unset($this->items[(string) array_key_first($this->items)]);
        }

        if (count($this->items) > $this->sweepAt) {
            $this->items = array_filter($this->items, static fn(array $entry): bool => ($entry[2] ?? null) === null || $entry[2] > $now);
            $this->sweepAt = max(64, 2 * count($this->items));
        }

        return true;
    }

    #[Override]
    public function delete(array $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->items[$key], $this->counters[$key]);
        }

        return true;
    }

    #[Override]
    public function add(string $key, int $value): bool
    {
        if (isset($this->counters[$key])) {
            return false;
        }

        $this->counters[$key] = $value;

        return true;
    }

    #[Override]
    public function increment(string $key): ?int
    {
        if (!isset($this->counters[$key])) {
            return null;
        }

        return ++$this->counters[$key];
    }

    #[Override]
    public function lock(string $key): bool
    {
        return true;
    }

    #[Override]
    public function unlock(string $key): void {}

    #[Override]
    public function clear(): bool
    {
        $this->items = [];
        $this->counters = [];

        return true;
    }
}
