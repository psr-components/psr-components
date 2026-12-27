<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Closure;
use DateInterval;
use Psr\SimpleCache\CacheInterface;
use Throwable;

final class RecordingCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $values = [];

    /** @var array<string, int|null> */
    public array $ttls = [];

    /** @var list<string> */
    public array $deleted = [];

    public ?Throwable $getError = null;

    public ?Throwable $setError = null;

    public bool $refuseSet = false;

    public ?Closure $onSet = null;

    public function get(string $key, mixed $default = null): mixed
    {
        if ($this->getError instanceof Throwable) {
            throw $this->getError;
        }

        return $this->values[$key] ?? $default;
    }

    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        if ($this->setError instanceof Throwable) {
            throw $this->setError;
        }

        if ($this->refuseSet) {
            return false;
        }

        $this->values[$key] = $value;
        $this->ttls[$key] = \is_int($ttl) ? $ttl : null;

        if ($this->onSet instanceof Closure) {
            ($this->onSet)();
        }

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->values[$key], $this->ttls[$key]);
        $this->deleted[] = $key;

        return true;
    }

    public function clear(): bool
    {
        $this->values = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        return [];
    }

    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        return true;
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }
}
