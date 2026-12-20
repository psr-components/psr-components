<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Repository
{
    public function __construct(public string $class, public string $table = 'rows') {}
}
