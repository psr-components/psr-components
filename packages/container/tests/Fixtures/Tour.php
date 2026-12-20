<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use PsrComponents\Container\Scoped;

#[Scoped]
final readonly class Tour
{
    public function __construct(public Hooked $hooked) {}
}
