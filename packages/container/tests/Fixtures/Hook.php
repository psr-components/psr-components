<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Closure;

final class Hook
{
    public ?Closure $run = null;
}
