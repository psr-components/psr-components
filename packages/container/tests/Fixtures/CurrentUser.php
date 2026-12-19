<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use PsrComponents\Container\Scoped;

#[Scoped]
final class CurrentUser
{
    public string $name = 'guest';
}
