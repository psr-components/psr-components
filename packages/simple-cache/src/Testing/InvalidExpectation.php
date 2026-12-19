<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Testing;

use InvalidArgumentException;

final class InvalidExpectation extends InvalidArgumentException
{
    public function __construct(public readonly ?int $times = null, public readonly ?string $returned = null)
    {
        parent::__construct($times !== null
            ? "The expected number of times must be zero or greater; got {$times}."
            : "The match callback must return true or false; it returned {$returned}.");
    }
}
