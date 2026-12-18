<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Events;

final readonly class ValueComputed
{
    public function __construct(
        public string $namespace,
        public string $key,
        public float $duration,
        public bool $early,
    ) {}
}
