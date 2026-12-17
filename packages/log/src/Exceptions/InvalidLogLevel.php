<?php

declare(strict_types=1);

namespace PsrComponents\Log\Exceptions;

use Psr\Log\InvalidArgumentException;

final class InvalidLogLevel extends InvalidArgumentException
{
    /** @psalm-capabilities write-this-props */
    public function __construct(public readonly string $level)
    {
        parent::__construct(sprintf('"%s" is not a PSR-3 log level; use one of emergency, alert, critical, error, warning, notice, info or debug.', addcslashes($level, "\0..\37\177")));
    }
}
