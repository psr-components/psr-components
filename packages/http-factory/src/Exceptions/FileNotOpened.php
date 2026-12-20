<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Exceptions;

use RuntimeException;

final class FileNotOpened extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly string $filename, public readonly string $mode, public readonly string $reason)
    {
        parent::__construct(sprintf('Cannot open "%s" with mode "%s": %s', addcslashes($filename, "\0..\37\177"), addcslashes($mode, "\0..\37\177"), addcslashes($reason, "\0..\37\177")) . (preg_match('/[.?!]$/D', $reason) === 1 ? '' : '.'));
    }
}
