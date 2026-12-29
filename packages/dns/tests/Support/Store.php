<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use Closure;
use DateInterval;
use Override;
use Psr\SimpleCache\CacheException;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

final class Store implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    /** @var list<string> */
    public array $reads = [];

    /** @var list<array{string, mixed, DateInterval|int|null}> */
    public array $writes = [];

    public ?string $down = null;

    /** @var (Closure(): void)|null */
    public ?Closure $setting = null;

    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        $this->reads[] = $key;
        $this->fail('get');

        return array_key_exists($key, $this->values) ? $this->values[$key] : $default;
    }

    #[Override]
    public function set(string $key, mixed $value, DateInterval|int|null $ttl = null): bool
    {
        $this->fail('set');

        if ($this->setting instanceof Closure) {
            ($this->setting)();
        }

        $this->writes[] = [$key, $value, $ttl];
        $this->values[$key] = $value;

        return true;
    }

    #[Override]
    public function delete(string $key): bool
    {
        unset($this->values[$key]);

        return true;
    }

    #[Override]
    public function clear(): bool
    {
        $this->values = [];

        return true;
    }

    /**
     * @param iterable<string> $keys
     * @return array<string, mixed>
     */
    #[Override]
    public function getMultiple(iterable $keys, mixed $default = null): array
    {
        $values = [];

        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    /** @param iterable<string, mixed> $values */
    #[Override]
    public function setMultiple(iterable $values, DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    /** @param iterable<string> $keys */
    #[Override]
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    #[Override]
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    private function fail(string $call): void
    {
        if ($this->down === $call) {
            throw new class (sprintf('The store does not answer %s().', $call)) extends RuntimeException implements CacheException {};
        }
    }
}
