<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use PsrComponents\Container\Scoped;

#[Scoped]
final readonly class Visit
{
    public function __construct(public CurrentUser $user, public Timer $timer) {}
}
