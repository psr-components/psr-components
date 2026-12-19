<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Welcome
{
    public function __construct(public Greeter $greeter) {}
}
