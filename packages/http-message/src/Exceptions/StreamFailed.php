<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use RuntimeException;

final class StreamFailed extends RuntimeException
{
    /** @internal */
    public function __construct(
        public readonly string $operation,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf(
            "Cannot %s the stream: %s. Check isReadable(), isWritable() or isSeekable() first, and don't use a stream after close() or detach().",
            $operation,
            addcslashes($reason, "\0..\37\177"),
        ));
    }
}
