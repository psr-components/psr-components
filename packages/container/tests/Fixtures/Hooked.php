<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Closure;
use PsrComponents\Container\Scoped;

#[Scoped]
final readonly class Hooked
{
    public function __construct(public Hook $hook)
    {
        if ($hook->run instanceof Closure) {
            ($hook->run)();
        }
    }
}
