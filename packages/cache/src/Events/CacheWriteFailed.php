<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Events;

final readonly class CacheWriteFailed
{
    /**
     * @param list<string> $keys
     */
    public function __construct(
        public string $namespace,
        public array $keys,
        public Operation $operation,
    ) {}
}
