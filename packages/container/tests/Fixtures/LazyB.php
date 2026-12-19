<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use PsrComponents\Container\Lazy;

#[Lazy]
final readonly class LazyB
{
    public function __construct(public LazyA $a) {}
}
