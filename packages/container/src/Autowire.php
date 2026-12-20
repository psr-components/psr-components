<?php

declare(strict_types=1);

namespace PsrComponents\Container;

final readonly class Autowire
{
    public ?string $class;

    /** @var array<array-key, mixed> */
    public array $arguments;

    public function __construct(mixed ...$arguments)
    {
        $this->class = null;
        $this->arguments = $arguments;
    }

    public static function of(string $concrete, mixed ...$arguments): self
    {
        return clone(new self(...$arguments), ['class' => $concrete]);
    }
}
