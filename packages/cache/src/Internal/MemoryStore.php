<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

use Override;

/**
 * @internal
 */
final class MemoryStore implements Store
{
    /** @var array<array-key, Entry|int> */
    private array $items = [];

    public function __construct(private readonly ?int $maxItems = null) {}

    #[Override]
    public function scope(): string
    {
        return 'memory:' . spl_object_id($this);
    }

    #[Override]
    public function fetch(array $keys): array
    {
        $found = [];

        foreach ($keys as $key) {
            if (!isset($this->items[$key])) {
                continue;
            }

            $value = $this->items[$key];
            $found[$key] = $value;

            if ($this->maxItems !== null) {
                unset($this->items[$key]);
                $this->items[$key] = $value;
            }
        }

        return $found;
    }

    #[Override]
    public function store(array $entries, float $now): bool
    {
        foreach ($entries as $key => $entry) {
            $this->put((string) $key, $entry);
        }

        return true;
    }

    #[Override]
    public function delete(array $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->items[$key]);
        }

        return true;
    }

    #[Override]
    public function add(string $key, int $value): bool
    {
        if (isset($this->items[$key])) {
            return false;
        }

        $this->put($key, $value);

        return true;
    }

    #[Override]
    public function increment(string $key): ?int
    {
        $value = $this->items[$key] ?? null;

        if (!is_int($value)) {
            return null;
        }

        $this->items[$key] = ++$value;

        return $value;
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

        return true;
    }

    private function put(string $key, Entry|int $value): void
    {
        unset($this->items[$key]);
        $this->items[$key] = $value;

        while ($this->maxItems !== null && count($this->items) > $this->maxItems) {
            unset($this->items[(string) array_key_first($this->items)]);
        }
    }
}
