<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class LazyA
{
    public function __construct(public LazyB $b) {}
}
