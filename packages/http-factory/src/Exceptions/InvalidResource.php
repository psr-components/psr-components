<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Exceptions;

use InvalidArgumentException;

final class InvalidResource extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $type)
    {
        parent::__construct($type === 'resource (closed)'
            ? 'createStreamFromResource() got a closed resource; pass it before closing it, or open a new one.'
            : "createStreamFromResource() needs a stream resource; got {$type}. Pass a string to createStream() instead.");
    }
}
