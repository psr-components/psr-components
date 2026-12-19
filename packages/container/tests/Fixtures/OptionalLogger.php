<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class OptionalLogger
{
    public function __construct(public ?LoggerContract $logger = null) {}
}
