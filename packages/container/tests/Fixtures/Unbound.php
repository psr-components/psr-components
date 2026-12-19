<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Unbound
{
    public function __construct(public LoggerContract $logger) {}
}
