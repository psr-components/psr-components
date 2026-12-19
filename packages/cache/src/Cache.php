<?php

declare(strict_types=1);

namespace PsrComponents\Cache;

use Psr\Cache\CacheItemPoolInterface;
use PsrComponents\Cache\Exceptions\InvalidBeta;
use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\InvalidTag;
use PsrComponents\Cache\Exceptions\ValueNotSerializable;

interface Cache extends CacheItemPoolInterface
{
    /**
     * @param callable(CacheItem): mixed $compute
     * @throws InvalidKey
     * @throws InvalidBeta
     * @throws ValueNotSerializable
     */
    public function get(string $key, callable $compute, float $beta = 1.0): mixed;

    /**
     * @throws InvalidTag
     */
    public function invalidateTags(string ...$tags): bool;

    /**
     * @throws InvalidKey
     */
    public function fetch(string $key, mixed $default = null): mixed;
}
