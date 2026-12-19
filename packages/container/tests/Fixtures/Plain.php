<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use PsrComponents\Container\Lazy;

#[Lazy]
final class Plain
{
    public string $state = 'ready';
}
