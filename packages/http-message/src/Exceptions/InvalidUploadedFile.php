<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidUploadedFile extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $given, public readonly string $reason)
    {
        parent::__construct(addcslashes($reason, "\0..\37\177"));
    }
}
