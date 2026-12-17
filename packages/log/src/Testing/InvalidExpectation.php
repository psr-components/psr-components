<?php

declare(strict_types=1);

namespace PsrComponents\Log\Testing;

use InvalidArgumentException;

final class InvalidExpectation extends InvalidArgumentException
{
    public function __construct(public readonly int $times)
    {
        parent::__construct("The expected number of log records must be zero or greater; got {$times}.");
    }
}
