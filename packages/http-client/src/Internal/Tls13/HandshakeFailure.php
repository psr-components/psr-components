<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use RuntimeException;
use Throwable;

/**
 * @internal
 */
final class HandshakeFailure extends RuntimeException
{
    public function __construct(public readonly Alert $alert, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
