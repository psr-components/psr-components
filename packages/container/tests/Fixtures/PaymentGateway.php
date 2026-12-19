<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class PaymentGateway
{
    public function __construct(public Timer $timer) {}
}
