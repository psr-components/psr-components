<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Exceptions;

use LogicException;

final class InvalidMiddleware extends LogicException
{
    /** @internal */
    public function __construct(public readonly int $position, public readonly string $entry, public readonly string $reason)
    {
        parent::__construct(\sprintf('Pipeline entry %d (%s) %s', $position, addcslashes($entry, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
