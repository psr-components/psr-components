<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Connection
{
    public function __construct(public string $dsn, public int $retries = 1) {}
}
