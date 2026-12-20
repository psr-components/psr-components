<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Exceptions;

use InvalidArgumentException;

final class InvalidListener extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $listener, public readonly string $reason)
    {
        parent::__construct(sprintf('The listener %s %s.', addcslashes($listener, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
