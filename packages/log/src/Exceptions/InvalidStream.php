<?php

declare(strict_types=1);

namespace PsrComponents\Log\Exceptions;

use Psr\Log\InvalidArgumentException;

final class InvalidStream extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $type)
    {
        parent::__construct(sprintf('The log stream must be a path or an open stream resource; got %s. Pass a file path, or an open stream such as STDERR.', $type));
    }
}
