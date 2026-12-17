<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Exceptions;

use InvalidArgumentException;

final class InvalidListener extends InvalidArgumentException
{
    public function __construct(public readonly string $listener, string $problem)
    {
        parent::__construct(sprintf('The listener %s %s.', addcslashes($listener, "\0..\37\177"), $problem));
    }
}
