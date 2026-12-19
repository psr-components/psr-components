<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Closure;

final readonly class Factory
{
    public function __construct(public Closure $factory, public bool $scoped = false) {}
}
