<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use DateInterval;
use Psr\SimpleCache\CacheInterface;
use Throwable;

final class ThrowingCache implements CacheInterface
{
    public function __construct(private readonly Throwable $error) {}

    public function get(string $key, mixed $default = null): mixed
    {
        throw $this->error;
    }

    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        throw $this->error;
    }

    public function delete(string $key): bool
    {
        throw $this->error;
    }

    public function clear(): bool
    {
        throw $this->error;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        throw $this->error;
    }

    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        throw $this->error;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        throw $this->error;
    }

    public function has(string $key): bool
    {
        throw $this->error;
    }
}
