<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use RuntimeException;

final class UploadedFileMoveFailed extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly ?string $target, public readonly string $reason)
    {
        $shown = addcslashes($reason, "\0..\37\177");

        parent::__construct($target === null
            ? sprintf('The uploaded file is not available: %s. Check getError() before using it, and move it only once.', $shown)
            : sprintf('Cannot move the uploaded file to "%s": %s. Check that the directory exists and that PHP can write to it.', addcslashes($target, "\0..\37\177"), $shown));
    }
}
