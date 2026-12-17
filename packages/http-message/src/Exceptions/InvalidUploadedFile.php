<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use InvalidArgumentException;

final class InvalidUploadedFile extends InvalidArgumentException
{
    public function __construct(public readonly string $given, string $message)
    {
        parent::__construct($message);
    }
}
