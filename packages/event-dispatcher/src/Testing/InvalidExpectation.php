<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Testing;

use InvalidArgumentException;

final class InvalidExpectation extends InvalidArgumentException
{
    public function __construct(public readonly string $expectation, string $message)
    {
        parent::__construct($message);
    }
}
