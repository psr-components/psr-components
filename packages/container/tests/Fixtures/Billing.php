<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Billing
{
    public function __construct(public ApiClient $client) {}
}
