<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Exceptions;

use RuntimeException;

final class HeadersAlreadySent extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly ?string $outputFile, public readonly ?int $outputLine, public readonly string $reason)
    {
        parent::__construct(\sprintf('The response cannot be emitted: %s. Nothing was sent. Remove the stray output, or emit before anything is echoed.', addcslashes($reason, "\0..\37\177")));
    }
}
