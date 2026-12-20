<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

use RuntimeException;

/**
 * @internal
 */
final class ProtocolError extends RuntimeException
{
    public function __construct(public readonly ErrorCode $error, string $message, public readonly ?int $stream = null)
    {
        parent::__construct($message);
    }
}
