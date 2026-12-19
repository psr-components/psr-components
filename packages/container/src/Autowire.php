<?php

declare(strict_types=1);

namespace PsrComponents\Container;

final readonly class Autowire
{
    /** @var array<array-key, mixed> */
    public array $arguments;

    public function __construct(public ?string $class = null, mixed ...$arguments)
    {
        $this->arguments = $arguments;
    }
}
