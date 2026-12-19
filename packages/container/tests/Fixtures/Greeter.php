<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Greeter
{
    public function __construct(public CurrentUser $user) {}
}
