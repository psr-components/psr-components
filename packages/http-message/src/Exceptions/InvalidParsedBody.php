<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidParsedBody extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $type)
    {
        parent::__construct("A parsed body must be null, an array or an object; got {$type}. Decode the body first, such as with json_decode(\$body, true), or pass null.");
    }
}
