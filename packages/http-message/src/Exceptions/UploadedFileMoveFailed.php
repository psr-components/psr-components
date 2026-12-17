<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Exceptions;

use RuntimeException;

final class UploadedFileMoveFailed extends RuntimeException
{
    public function __construct(string $reason, public readonly ?string $target = null)
    {
        parent::__construct($target === null
            ? "The uploaded file is not available: {$reason}."
            : "Cannot move the uploaded file to \"{$target}\": {$reason}.");
    }
}
