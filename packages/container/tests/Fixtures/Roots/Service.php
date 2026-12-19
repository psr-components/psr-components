<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures\Roots;

use PsrComponents\Container\Tests\Fixtures\Timer;

final readonly class Service
{
    public function __construct(public Timer $timer) {}
}
