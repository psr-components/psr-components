<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Tls13\Alert;
use RuntimeException;

/**
 * @internal
 */
final class ProtocolError extends RuntimeException
{
    public function __construct(TransportError|int $code, string $reason, public readonly int $frameType = 0)
    {
        parent::__construct($reason, $code instanceof TransportError ? $code->value : $code);
    }

    public static function crypto(Alert $alert, string $reason): self
    {
        return new self(0x0100 + $alert->value, $reason);
    }
}
