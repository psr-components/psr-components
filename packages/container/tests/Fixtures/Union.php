<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Union
{
    public function __construct(public Timer|FileLogger $either) {}
}
