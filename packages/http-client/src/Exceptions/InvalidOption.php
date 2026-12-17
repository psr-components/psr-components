<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Exceptions;

use InvalidArgumentException;

final class InvalidOption extends InvalidArgumentException
{
    public function __construct(public readonly string $option, string $problem)
    {
        parent::__construct(sprintf('The %s option %s.', $option, addcslashes($problem, "\0..\37\177")));
    }
}
