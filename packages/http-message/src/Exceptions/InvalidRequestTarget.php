<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidRequestTarget extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $target)
    {
        parent::__construct('A request target must be visible ASCII with no whitespace; got "' . addcslashes($target, "\0..\37\177") . '".');
    }
}
