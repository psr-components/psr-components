<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidMethod extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $method)
    {
        parent::__construct('"' . addcslashes($method, "\0..\37\177") . '" is not a valid HTTP method; use a token such as GET or POST.');
    }
}
