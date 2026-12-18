<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

/**
 * @internal
 */
interface Store
{
    public function scope(): string;

    /**
     * @param list<string> $keys
     * @return array<array-key, Entry|int>
     */
    public function fetch(array $keys): array;

    /**
     * @param array<array-key, Entry> $entries
     */
    public function store(array $entries, float $now): bool;

    /**
     * @param list<string> $keys
     */
    public function delete(array $keys): bool;

    public function add(string $key, int $value): bool;

    public function increment(string $key): ?int;

    public function lock(string $key): bool;

    public function unlock(string $key): void;

    public function clear(): bool;
}
