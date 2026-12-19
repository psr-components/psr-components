<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Store
{
    public function __construct(public Billing $billing) {}
}
