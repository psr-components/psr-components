<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use RuntimeException;

final class Exploding
{
    public function __construct()
    {
        throw new RuntimeException('boom');
    }
}
