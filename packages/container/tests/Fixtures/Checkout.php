<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Checkout
{
    public function __construct(public PaymentGateway $gateway, public Timer $timer) {}
}
