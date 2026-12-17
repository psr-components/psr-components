<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidRequestTarget extends InvalidArgumentException
{
    public function __construct(public readonly string $target)
    {
        parent::__construct('A request target cannot contain whitespace; got "' . addcslashes($target, "\0..\37\177") . '".');
    }
}
