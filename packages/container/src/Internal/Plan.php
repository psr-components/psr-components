<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

final readonly class Plan
{
    /**
     * @param class-string $class
     * @param list<array{string, ?string, string, bool}> $parameters name, class type, type label, optional
     */
    public function __construct(
        public string $class,
        public array $parameters,
        public bool $lazy = false,
        public bool $scoped = false,
    ) {}
}
