<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2\Hpack;

/**
 * @internal
 */
final class DynamicTable
{
    /** @var array<int, array{string, string}> */
    private array $entries = [];

    private int $size = 0;

    private int $oldest = 0;

    private int $next = 0;

    private bool $indexed = false;

    /** @var array<string, int> */
    private array $names = [];

    /** @var array<string, int> */
    private array $pairs = [];

    public function __construct(private int $capacity) {}

    public function add(string $name, string $value): void
    {
        $id = $this->next++;
        $this->entries[$id] = [$name, $value];
        $this->size += strlen($name) + strlen($value) + 32;

        if ($this->indexed) {
            $this->names[$name] = $id;
            $this->pairs[self::pair($name, $value)] = $id;
        }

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
        return $this->entries[$this->next - $index] ?? null;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** @return array{int, bool} */
    public function find(string $name, string $value): array
    {
        if (!$this->indexed) {
            foreach ($this->entries as $id => [$entryName, $entryValue]) {
                $this->names[$entryName] = $id;
                $this->pairs[self::pair($entryName, $entryValue)] = $id;
            }

            $this->indexed = true;
        }

        $id = $this->pairs[self::pair($name, $value)] ?? null;

        if ($id !== null) {
            return [$this->next - $id, true];
        }

        $id = $this->names[$name] ?? null;

        return [$id === null ? 0 : $this->next - $id, false];
    }

    /** @return list<array{string, string}> */
    public function entries(): array
    {
        return array_reverse(array_values($this->entries));
    }

    public function size(): int
    {
        return $this->size;
    }

    private static function pair(string $name, string $value): string
    {
        return strlen($name) . ':' . $name . $value;
    }

    private function evict(): void
    {
        while ($this->size > $this->capacity && isset($this->entries[$this->oldest])) {
            [$name, $value] = $this->entries[$this->oldest];
            unset($this->entries[$this->oldest]);
            $this->size -= strlen($name) + strlen($value) + 32;

            if ($this->indexed) {
                $pair = self::pair($name, $value);

                if (($this->names[$name] ?? null) === $this->oldest) {
                    unset($this->names[$name]);
                }

                if (($this->pairs[$pair] ?? null) === $this->oldest) {
                    unset($this->pairs[$pair]);
                }
            }

            ++$this->oldest;
        }
    }
}
