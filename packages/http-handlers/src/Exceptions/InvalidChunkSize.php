<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Exceptions;

use InvalidArgumentException;

final class InvalidChunkSize extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly int $chunkSize)
    {
        parent::__construct(\sprintf('The chunk size must be at least 1 byte; got %d. Pass a positive size such as 8192.', $chunkSize));
    }
}
