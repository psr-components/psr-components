<?php

declare(strict_types=1);

namespace PsrComponents\Container;

use Attribute;
use Closure;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Lazy
{
    public function __construct(public Autowire|Scoped|Closure|string|null $definition = null) {}
}
