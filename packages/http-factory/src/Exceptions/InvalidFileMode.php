<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Exceptions;

use InvalidArgumentException;

final class InvalidFileMode extends InvalidArgumentException
{
    public function __construct(public readonly string $mode)
    {
        parent::__construct(sprintf('"%s" is not a valid fopen() mode; use one such as "r", "rb" or "w+".', addcslashes($mode, "\0..\37\177")));
    }
}
