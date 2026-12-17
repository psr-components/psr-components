<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use RuntimeException;

final class StreamFailed extends RuntimeException
{
    public function __construct(
        public readonly string $operation,
        string $reason,
    ) {
        parent::__construct("Cannot {$operation} the stream: {$reason}.");
    }
}
