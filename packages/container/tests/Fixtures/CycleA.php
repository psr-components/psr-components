<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class CycleA
{
    public function __construct(public CycleB $b) {}
}
