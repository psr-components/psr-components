<?php

declare(strict_types=1);

namespace PsrComponents\Log\Exceptions;

use RuntimeException;

final class StreamNotOpened extends RuntimeException
{
    public function __construct(public readonly string $stream, string $reason)
    {
        parent::__construct(sprintf('Cannot open the log stream "%s": %s.', addcslashes($stream, "\0..\37\177"), rtrim($reason, '.')));
    }
}
