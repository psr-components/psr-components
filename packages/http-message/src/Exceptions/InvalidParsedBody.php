<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidParsedBody extends InvalidArgumentException
{
    public function __construct(public readonly string $type)
    {
        parent::__construct("A parsed body must be null, an array or an object; got {$type}.");
    }
}
