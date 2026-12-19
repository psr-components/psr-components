<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Reporter
{
    public function __construct(public LoggerContract $logger) {}
}
