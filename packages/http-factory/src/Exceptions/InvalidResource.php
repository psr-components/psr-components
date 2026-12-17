<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Exceptions;

use InvalidArgumentException;

final class InvalidResource extends InvalidArgumentException
{
    public function __construct(public readonly string $type)
    {
        parent::__construct("createStreamFromResource() needs a stream resource; got {$type}. Pass a string to createStream() instead.");
    }
}
