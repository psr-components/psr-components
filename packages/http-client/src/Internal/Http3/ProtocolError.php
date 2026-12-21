<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

use RuntimeException;

/**
 * @internal
 */
final class ProtocolError extends RuntimeException
{
    public function __construct(public readonly ErrorCode $error, string $message)
    {
        parent::__construct($message);
    }
}
