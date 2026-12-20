<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Exceptions;

use InvalidArgumentException;

final class InvalidFileMode extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $mode)
    {
        parent::__construct(sprintf('"%s" is not a mode this factory accepts; use r, w, a, x or c, optionally with "+" and the flags b, t, e or n.', addcslashes($mode, "\0..\37\177")));
    }
}
