<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use RuntimeException;

/**
 * @internal
 */
final class HandshakeFailure extends RuntimeException
{
    public function __construct(public readonly Alert $alert, string $message)
    {
        parent::__construct($message);
    }
}
