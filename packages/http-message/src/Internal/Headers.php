<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Internal;

use PsrComponents\Http\Message\Exceptions\InvalidHeader;

final readonly class Headers
{
    /**
     * @param array<string, list<string>> $values
     * @param array<string, string> $names
     */
    private function __construct(
        private array $values = [],
        private array $names = [],
    ) {}

    /** @param array<array-key, mixed> $headers */
    public static function from(array $headers): self
    {
        $result = new self();

        foreach (array_keys($headers) as $name) {
            $result = $result->withAdded((string) $name, $headers[$name]);
        }

        return $result;
    }

    public function with(string $name, mixed $value): self
    {
        $values = self::values($name, $value);
        $without = $this->without($name);

        return new self([...$without->values, $name => $values], [...$without->names, strtolower($name) => $name]);
    }

    public function withFirst(string $name, string $value): self
    {
        $values = self::values($name, $value);
        $without = $this->without($name);

        return new self([$name => $values, ...$without->values], [strtolower($name) => $name, ...$without->names]);
    }

    public function withAdded(string $name, mixed $value): self
    {
        $values = self::values($name, $value);
        $existing = $this->names[strtolower($name)] ?? null;

        if ($existing === null) {
            return new self([...$this->values, $name => $values], [...$this->names, strtolower($name) => $name]);
        }

        return new self([...$this->values, $existing => [...$this->values[$existing], ...$values]], $this->names);
    }

    public function without(string $name): self
    {
        $lower = strtolower($name);
        $existing = $this->names[$lower] ?? null;

        if ($existing === null) {
            return $this;
        }

        $values = $this->values;
        $names = $this->names;
        unset($values[$existing], $names[$lower]);

        return new self($values, $names);
    }

    public function has(string $name): bool
    {
        return isset($this->names[strtolower($name)]);
    }

    /** @return list<string> */
    public function get(string $name): array
    {
        $existing = $this->names[strtolower($name)] ?? null;

        return $existing === null ? [] : $this->values[$existing];
    }

    public function line(string $name): string
    {
        return implode(', ', $this->get($name));
    }

    /** @return array<string, list<string>> */
    public function all(): array
    {
        return $this->values;
    }

    /** @return non-empty-list<string> */
    private static function values(string $name, mixed $value): array
    {
        if (preg_match("/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/D", $name) !== 1) {
            throw new InvalidHeader($name);
        }

        if (!is_array($value)) {
            return [self::value($name, $value)];
        }

        if ($value === []) {
            throw new InvalidHeader($name, type: 'an empty array');
        }

        return array_map(static fn(mixed $item): string => self::value($name, $item), array_values($value));
    }

    private static function value(string $name, mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new InvalidHeader($name, type: get_debug_type($value));
        }

        $value = trim((string) $value, " \t");

        if (preg_match('/^[\x20\x09\x21-\x7E\x80-\xFF]*$/D', $value) !== 1) {
            throw new InvalidHeader($name, $value);
        }

        return $value;
    }
}
