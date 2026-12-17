<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory\Exceptions;

use RuntimeException;

final class FileNotOpened extends RuntimeException
{
    public function __construct(public readonly string $filename, public readonly string $mode, string $reason)
    {
        parent::__construct(sprintf('Cannot open "%s" with mode "%s": %s', addcslashes($filename, "\0..\37\177"), $mode, $reason) . (preg_match('/[.?!]$/D', $reason) === 1 ? '' : '.'));
    }
}
