<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Fiber;

final class Suspending
{
    public function __construct()
    {
        if (Fiber::getCurrent() instanceof Fiber) {
            Fiber::suspend();
        }
    }
}
