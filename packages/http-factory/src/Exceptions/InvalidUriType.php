<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Exceptions;

use InvalidArgumentException;

final class InvalidUriType extends InvalidArgumentException
{
    public function __construct(public readonly string $type)
    {
        parent::__construct("A URI must be a string or a UriInterface; got {$type}.");
    }
}
