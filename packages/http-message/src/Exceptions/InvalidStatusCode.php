<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidStatusCode extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly int $status)
    {
        parent::__construct("{$status} is not a valid HTTP status code; use a code from 100 to 599.");
    }
}
