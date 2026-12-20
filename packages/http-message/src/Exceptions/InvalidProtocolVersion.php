<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidProtocolVersion extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $version)
    {
        parent::__construct('"' . addcslashes($version, "\0..\37\177") . '" is not a valid HTTP protocol version; use a version such as "1.1" or "2".');
    }
}
