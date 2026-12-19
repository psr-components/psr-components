<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Backoff implements RetryPolicy
{
    public function __construct(public Timer $timer, public int $retries = 3) {}
}
