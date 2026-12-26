<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic;

use Closure;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

/**
 * @internal
 */
final class Failures
{
    private const int MAX_REASON_LENGTH = 256;

    public static function local(int $code, string $message): Failure
    {
        return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with %s (0x%x) because the server broke the protocol: %s Retry the request; if this keeps happening, report it to the server operator.', self::name($code), $code, $message));
    }

    public static function internal(Throwable $error): Failure
    {
        return new Failure(NetworkFailure::Closed, sprintf('the client closed the QUIC connection with INTERNAL_ERROR (0x1) on an error of its own while it read a packet (%s: %s). This is a defect in psr-components/http-client; please report it.', $error::class, $error->getMessage()), previous: $error);
    }

    public static function handshake(int $alert, string $message, ?Throwable $previous = null): Failure
    {
        $known = Alert::tryFrom($alert);
        $reason = $message;

        if ($alert === Alert::NoApplicationProtocol->value) {
            $reason = rtrim($reason, '.') . '. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.';
        }

        return new Failure(NetworkFailure::Tls, sprintf('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x%x, TLS alert %s): %s', 0x0100 + $alert, $known instanceof Alert ? $known->name : (string) $alert, $reason), previous: $previous);
    }

    public static function versionNegotiation(): Failure
    {
        return new Failure(NetworkFailure::Connect, 'the server does not speak QUIC version 1; connect to it over TCP instead.');
    }

    /** @param (Closure(int): string)|null $applicationError */
    public static function peerClosed(bool $application, int $code, string $reason, ?Closure $applicationError = null): Failure
    {
        return new Failure(NetworkFailure::Closed, sprintf('the server closed the QUIC connection with %s: %s. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.', self::code($application, $code, $applicationError), self::reason($reason)));
    }

    /** @param (Closure(int): string)|null $applicationError */
    public static function closed(int $code, string $reason, ?Closure $applicationError = null): Failure
    {
        return new Failure(NetworkFailure::Closed, sprintf('this client closed the QUIC connection with %s: %s. Open a new connection to send more requests.', self::code(true, $code, $applicationError), self::reason($reason)));
    }

    public static function socketClosed(): Failure
    {
        return new Failure(NetworkFailure::Closed, 'the UDP socket of this QUIC connection was closed from outside the connection. Open a new connection to send more requests.');
    }

    public static function descriptorLimit(): Failure
    {
        return new Failure(NetworkFailure::Connect, 'the UDP socket of this QUIC connection has descriptor 1024 or higher, which is beyond what stream_select() can watch, and the PHP QUIC transport checks its socket with stream_select() on every PHP version. Keep fewer files and sockets open, or set http3: Http3::Off');
    }

    public static function idle(int $nanoseconds, bool $replied): Failure
    {
        $seconds = rtrim(rtrim(sprintf('%.3f', (float) $nanoseconds / 1e9), '0'), '.');

        return $replied
            ? new Failure(NetworkFailure::Timeout, sprintf('the server sent nothing for %s seconds, so the QUIC connection timed out. Retry the request on a new connection.', $seconds))
            : new Failure(NetworkFailure::Connect, sprintf('the server did not reply within %s seconds. Check that it accepts QUIC on this UDP port, or connect to it over TCP instead.', $seconds));
    }

    public static function statelessReset(): Failure
    {
        return new Failure(NetworkFailure::Closed, 'the server reset the connection with a QUIC stateless reset: it no longer holds state for it, for example after a restart. Retry the request on a new connection.');
    }

    public static function unreachable(bool $established = true): Failure
    {
        if (!$established) {
            return new Failure(NetworkFailure::Connect, 'the server answered over UDP, then the network reported it unreachable and nothing more arrived from it through two retransmission timeouts, before the QUIC handshake finished; set http3: Http3::Off if UDP is blocked');
        }

        return new Failure(NetworkFailure::Closed, 'the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.');
    }

    public static function refused(int $port): Failure
    {
        return new Failure(NetworkFailure::Connect, sprintf('nothing answered on UDP port %d; set http3: Http3::Off if UDP is blocked', $port));
    }

    public static function undialable(string $host, int $port): ?Failure
    {
        $bare = trim($host, '[]');

        if ($bare === '' || str_contains($bare, "\x00")) {
            return new Failure(NetworkFailure::Resolve, $bare === '' ? 'the host name is empty' : 'the host name contains a null byte');
        }

        return $port < 1 || $port > 65_535 ? self::dial($host, $port, 'a port must be between 1 and 65535') : null;
    }

    public static function resolve(string $host, string $detail): Failure
    {
        return new Failure(NetworkFailure::Resolve, sprintf('getaddrinfo for %s failed: %s', $host, $detail));
    }

    public static function dial(string $host, int $port, string $detail): Failure
    {
        return new Failure(NetworkFailure::Connect, sprintf('Unable to connect to udp://%s:%d (%s)', $host, $port, $detail));
    }

    /** @param (Closure(int): string)|null $applicationError */
    private static function code(bool $application, int $code, ?Closure $applicationError): string
    {
        return $application ? ($applicationError instanceof Closure ? $applicationError($code) : sprintf('application error 0x%x', $code)) : sprintf('%s (0x%x)', self::name($code), $code);
    }

    private static function reason(string $reason): string
    {
        return $reason === '' ? 'no reason given' : addcslashes(substr($reason, 0, self::MAX_REASON_LENGTH), "\0..\37\177");
    }

    private static function name(int $code): string
    {
        return TransportError::tryFrom($code)?->label() ?? ($code >= 0x100 && $code <= 0x1ff ? 'CRYPTO_ERROR' : 'an unknown transport error');
    }
}
