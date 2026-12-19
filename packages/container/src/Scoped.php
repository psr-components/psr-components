<?php

declare(strict_types=1);

namespace PsrComponents\Container;

use Attribute;
use Closure;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Scoped
{
    public function __construct(public Closure|Autowire|Lazy|string|null $definition = null) {}
}
