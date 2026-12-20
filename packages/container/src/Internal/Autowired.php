<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

/**
 * @internal
 */
final readonly class Autowired
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public string $class,
        public array $arguments = [],
        public bool $scoped = false,
        public bool $lazy = false,
    ) {}
}
