<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;

final class Departing
{
    public function __construct(private readonly Closure $leave) {}

    public function __destruct()
    {
        ($this->leave)();
    }
}
