<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Psr\Http\Message\UriInterface;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tls;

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

    public static function open(UriInterface $uri, Tls $tls, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline, Http2 $http2 = Http2::Negotiate): Connection
    {
        $connection = Dial::tcp($uri, $tls, $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'], $resolver, $connectTimeout, $deadline);
        $negotiated = $connection->tls?->alpn;

        return new Connection(self::origin($uri), $connection, $negotiated === 'h2' || (!$connection->tls instanceof TlsInfo && $http2 === Http2::PriorKnowledge) ? '2' : '1.1');
    }

    /** @param (Closure(QuicConnection): void)|null $dialed */
    public static function quic(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline, ?Closure $dialed = null): Connection
    {
        $host = $uri->getHost();
        $port = $uri->getPort() ?? 443;
        $quic = Engine::connect(Engine::loaded(), $host, $port, $tls, ['h3'], ErrorCode::describe(...));
        $dialed?->__invoke($quic);

        $established = false;

        try {
            Driver::until($quic, $quic->established(...), $deadline->earlier(Deadline::in($connectTimeout)));
            $established = true;
        } catch (Failure $error) {
            throw $error->failure === NetworkFailure::Timeout
                ? new Failure(NetworkFailure::Connect, sprintf('the QUIC handshake with %s:%d did not finish within %s seconds. Check that the server accepts HTTP/3 on UDP port %d, or set http3: Http3::Off if this network blocks UDP', $host, $port, $connectTimeout, $port))
                : $error;
        } finally {
            if (!$established) {
                self::abandon($quic);
            }
        }

        return new Connection(self::origin($uri), $quic, '3');
    }

    private static function abandon(QuicConnection $quic): void
    {
        try {
            $quic->close(ErrorCode::NoError->value);
        } catch (Failure) {
        }
    }
}
