<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Psr\Http\Message\UriInterface;
use PsrComponents\Async\Net\Connection as NetConnection;
use PsrComponents\Async\Net\TlsInfo;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Quote;
use PsrComponents\Http\Client\Internal\TlsClients;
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
        return self::opened($uri, Dial::tcp($uri, $tls, self::alpn($http2), $resolver, $connectTimeout, $deadline), $http2);
    }

    /** @return list<string> */
    public static function alpn(Http2 $http2): array
    {
        return $http2 === Http2::Off ? ['http/1.1'] : ['h2', 'http/1.1'];
    }

    public static function opened(UriInterface $uri, NetConnection $connection, Http2 $http2): Connection
    {
        $negotiated = $connection->tls?->alpn;

        return new Connection(self::origin($uri), $connection, $negotiated === 'h2' || (!$connection->tls instanceof TlsInfo && $http2 === Http2::PriorKnowledge) ? '2' : '1.1');
    }

    /**
     * @param (Closure(QuicConnection): void)|null $dialed
     * @param (Closure(string, string, int, Tls, list<string>, Closure(int): string): QuicConnection)|null $transport
     */
    public static function quic(UriInterface $uri, Tls $tls, ResolverInterface $resolver, float $connectTimeout, Deadline $deadline, ?Closure $dialed = null, ?Closure $transport = null): Connection
    {
        $dial = Dial::to($uri, $connectTimeout, $deadline);

        return self::handshake($uri, $dial, $dial->addresses($resolver)[0], $tls, $dialed, $transport);
    }

    /**
     * @param (Closure(QuicConnection): void)|null $dialed
     * @param (Closure(string, string, int, Tls, list<string>, Closure(int): string): QuicConnection)|null $transport
     */
    public static function handshake(UriInterface $uri, Dial $dial, string $address, Tls $tls, ?Closure $dialed = null, ?Closure $transport = null): Connection
    {
        $left = $dial->ensureTimeLeft([$address]);
        $host = TlsClients::certificateHost($dial->host);
        $quic = $transport instanceof Closure
            ? $transport($address, $host, $dial->port, $tls, ['h3'], ErrorCode::describe(...))
            : Engine::connect(Engine::loaded(), $address, $host, $dial->port, $tls, ['h3'], ErrorCode::describe(...));
        $dialed?->__invoke($quic);

        $established = false;

        try {
            Driver::until($quic, $quic->established(...), $dial->deadline);
            $established = true;
        } catch (Failure $error) {
            throw $error->failure === NetworkFailure::Timeout
                ? new Failure(NetworkFailure::Connect, sprintf('the QUIC handshake with %s:%d%s did not finish: %s, or check that the server accepts HTTP/3 on UDP port %d, or set http3: Http3::Off if this network blocks UDP', Quote::text($dial->host), $dial->port, $address === $dial->host ? '' : " ({$address})", $dial->afterLookup($left), $dial->port))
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
