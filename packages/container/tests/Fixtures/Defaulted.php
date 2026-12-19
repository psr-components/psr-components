<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Defaulted
{
    public function __construct(public LoggerContract $logger = new FileLogger()) {}
}
