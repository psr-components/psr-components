<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

/**
 * @internal
 * @psalm-type Entry = list{0: mixed, 1?: bool, 2?: float|null, 3?: float, 4?: array<array-key, int>}
 */
interface Store
{
    public function scope(): string;

    /**
     * @return Entry|int|null
     */
    public function one(string $key): array|int|null;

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
