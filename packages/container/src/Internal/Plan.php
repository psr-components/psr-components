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

    /**
     * @param array{bool, bool, list<array{string, ?string, string, bool}>} $exported
     */
    public static function import(string $class, array $exported): self
    {
        /** @var class-string $class */
        return new self($class, $exported[2], $exported[0], $exported[1]);
    }

    /**
     * @return array{bool, bool, list<array{string, ?string, string, bool}>}
     */
    public function export(): array
    {
        return [$this->lazy, $this->scoped, $this->parameters];
    }
}
