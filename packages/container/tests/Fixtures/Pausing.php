<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Fiber;
use PsrComponents\Container\Scoped;

#[Scoped]
final readonly class Pausing
{
    public function __construct(public Timer $timer)
    {
        if (Fiber::getCurrent() instanceof Fiber) {
            Fiber::suspend();
        }
    }
}
