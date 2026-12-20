<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2\Hpack;

/**
 * @internal
 */
final class DynamicTable
{
    /** @var list<array{string, string}> */
    private array $entries = [];

    private int $size = 0;

    public function __construct(private int $capacity) {}

    public function add(string $name, string $value): void
    {
        $this->entries[] = [$name, $value];
        $this->size += strlen($name) + strlen($value) + 32;
        $this->evict();
    }

    public function resize(int $capacity): void
    {
        $this->capacity = $capacity;
        $this->evict();
    }

    /** @return array{string, string}|null */
    public function get(int $index): ?array
    {
        return $this->entries[count($this->entries) - $index] ?? null;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** @return array{int, bool} */
    public function find(string $name, string $value): array
    {
        $named = 0;
        $count = count($this->entries);

        for ($i = $count - 1; $i >= 0; --$i) {
            [$entryName, $entryValue] = $this->entries[$i];

            if ($entryName !== $name) {
                continue;
            }

            if ($entryValue === $value) {
                return [$count - $i, true];
            }

            if ($named === 0) {
                $named = $count - $i;
            }
        }

        return [$named, false];
    }

    /** @return list<array{string, string}> */
    public function entries(): array
    {
        return array_reverse($this->entries);
    }

    public function size(): int
    {
        return $this->size;
    }

    private function evict(): void
    {
        while ($this->size > $this->capacity && $this->entries !== []) {
            [$name, $value] = array_shift($this->entries);
            $this->size -= strlen($name) + strlen($value) + 32;
        }
    }
}
