<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidStream extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $type)
    {
        parent::__construct("A stream needs a string or a stream resource; got {$type}. Pass the body as a string, or a resource from fopen().");
    }
}
