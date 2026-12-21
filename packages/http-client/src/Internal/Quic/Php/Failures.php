<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\NetworkFailure;

/**
 * @internal
 */
final class Failures
{
    public static function local(ProtocolError $error): Failure
    {
        return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with %s (0x%x) because the server broke the protocol: %s Retry the request; if this keeps happening, report it to the server operator.', self::name($error->getCode()), $error->getCode(), $error->getMessage()));
    }

    public static function handshake(HandshakeFailure $failure): Failure
    {
        return new Failure(NetworkFailure::Tls, sprintf('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x%x, TLS alert %s): %s', 0x0100 + $failure->alert->value, $failure->alert->name, $failure->getMessage()));
    }

    public static function versionNegotiation(): Failure
    {
        return new Failure(NetworkFailure::Connect, 'the server does not speak QUIC version 1; connect to it over TCP instead.');
    }

    private static function name(int $code): string
    {
        return TransportError::tryFrom($code)?->label() ?? 'CRYPTO_ERROR';
    }
}
