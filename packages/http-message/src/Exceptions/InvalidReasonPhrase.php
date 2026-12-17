<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidReasonPhrase extends InvalidArgumentException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('A reason phrase cannot contain control characters such as line breaks; got "' . addcslashes($reason, "\0..\37\177") . '".');
    }
}
