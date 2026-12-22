<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\TlsContext;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tls;
use Throwable;

/**
 * @internal
 */
final readonly class Connector
{
    public static function origin(UriInterface $uri): string
    {
        $scheme = strtolower($uri->getScheme());

        return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
    }

    /** @param (Closure(resource): void)|null $dialed */
    public static function open(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, Http2 $http2 = Http2::Negotiate, ?Closure $dialed = null): Connection
    {
        $secure = strtolower($uri->getScheme()) === 'https';
        $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
        $origin = self::origin($uri);
        $address = sprintf('tcp://%s:%d', $uri->getHost(), $uri->getPort() ?? ($secure ? 443 : 80));
        $context = stream_context_create(['socket' => ['tcp_nodelay' => true]] + ($secure ? ['ssl' => TlsContext::options($tls, trim($uri->getHost(), '[]'), $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'])] : []));
        $socket = self::dial($address, $context, $connectDeadline, true, $dialed);

        if (!self::connected($socket, $connectTimeout, $connectDeadline)) {
            fclose($socket);
            $socket = self::dial($address, $context, $connectDeadline, false, $dialed);
        }

        if (!$secure) {
            return new Connection($origin, $socket, $http2 === Http2::PriorKnowledge ? '2' : '1.1');
        }

        self::handshake($socket, $connectTimeout, $connectDeadline);
        return new Connection($origin, $socket, self::negotiatedH2(stream_get_meta_data($socket)['crypto'] ?? []) ? '2' : '1.1');
    }

    /** @param (Closure(QuicConnection): void)|null $dialed */
    public static function quic(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, ?Closure $dialed = null): Connection
    {
        $host = $uri->getHost();
        $port = $uri->getPort() ?? 443;
        $quic = PhpQuicConnection::connect($host, $port, $tls, ['h3'], applicationError: ErrorCode::describe(...));
        $dialed?->__invoke($quic);

        try {
            Driver::until($quic, $quic->established(...), $deadline->earlier(Deadline::in($connectTimeout)));
        } catch (Throwable $error) {
            $quic->close(ErrorCode::NoError->value);

            throw $error instanceof Failure && $error->failure === NetworkFailure::Timeout
                ? new Failure(NetworkFailure::Connect, sprintf('the QUIC handshake with %s:%d did not finish within %s seconds. Check that the server accepts HTTP/3 on UDP port %d, or set http3: Http3::Off if this network blocks UDP', $host, $port, $connectTimeout, $port))
                : $error;
        }

        return new Connection(self::origin($uri), $quic->socket(), '3', $quic);
    }

    /** @param array<array-key, mixed> $crypto */
    private static function negotiatedH2(array $crypto): bool
    {
        return ($crypto['alpn_protocol'] ?? null) === 'h2';
    }

    /**
     * @param resource $context
     * @param (Closure(resource): void)|null $dialed
     * @return resource
     */
    private static function dial(string $address, $context, Deadline $deadline, bool $async, ?Closure $dialed)
    {
        [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client($address, $code, $message, $deadline->remaining(), $async ? STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT : STREAM_CLIENT_CONNECT, $context));

        if (!is_resource($socket)) {
            $detail = (string) $warning;
            $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');

            throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, $detail === '' ? 'the connection failed' : str_replace('stream_socket_client(): ', '', $detail));
        }

        stream_set_blocking($socket, false);
        stream_set_read_buffer($socket, 0);
        $dialed?->__invoke($socket);

        return $socket;
    }

    /** @param resource $socket */
    private static function connected($socket, float $connectTimeout, Deadline $deadline): bool
    {
        try {
            Loop::running()->writable($socket, $deadline);
        } catch (Failure) {
            fclose($socket);

            throw new Failure(NetworkFailure::Connect, sprintf('the connection did not open within %s seconds', $connectTimeout));
        }

        return stream_socket_get_name($socket, true) !== false;
    }

    /** @param resource $socket */
    private static function handshake($socket, float $connectTimeout, Deadline $deadline): void
    {
        while (true) {
            [$result, $warning] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT));

            if ($result === true) {
                return;
            }

            if ($result === false) {
                fclose($socket);

                throw new Failure(NetworkFailure::Tls, $warning === null ? 'the TLS handshake failed' : str_replace('stream_socket_enable_crypto(): ', '', $warning));
            }

            try {
                Loop::running()->readable($socket, $deadline);
            } catch (Failure) {
                fclose($socket);

                throw new Failure(NetworkFailure::Tls, sprintf('the TLS handshake did not finish within %s seconds', $connectTimeout));
            }
        }
    }
}
