<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Detonator
{
    public function __construct(public Exploding $exploding) {}
}
