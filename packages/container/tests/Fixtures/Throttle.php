<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Throttle
{
    public function __construct(public int $limit = 10, public ?Timer $timer = null) {}
}
