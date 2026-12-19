<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class CycleB
{
    public function __construct(public CycleA $a) {}
}
