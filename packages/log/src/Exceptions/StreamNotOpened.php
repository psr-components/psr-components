<?php

declare(strict_types=1);

namespace PsrComponents\Log\Exceptions;

use RuntimeException;

final class StreamNotOpened extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $stream, public readonly string $reason)
    {
        parent::__construct(sprintf('Cannot open the log stream "%s": %s.', addcslashes($stream, "\0..\37\177"), addcslashes(rtrim($reason, '.'), "\0..\37\177")));
    }
}
