<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Client\Internal\TlsContext;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tls;

final readonly class Connector
{
    public function __construct(private Loop $loop) {}

    public static function origin(UriInterface $uri): string
    {
        $scheme = strtolower($uri->getScheme());

        return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
    }

    public function open(UriInterface $uri, Tls $tls, float $connectTimeout, Deadline $deadline): Connection
    {
        $secure = strtolower($uri->getScheme()) === 'https';
        $connectDeadline = $deadline->earlier(Deadline::in($connectTimeout));
        $origin = self::origin($uri);
        $address = sprintf('tcp://%s:%d', $uri->getHost(), $uri->getPort() ?? ($secure ? 443 : 80));
        $context = stream_context_create($secure ? ['ssl' => TlsContext::options($tls, trim($uri->getHost(), '[]'))] : []);
        [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client($address, $code, $message, $connectDeadline->remaining(), STREAM_CLIENT_CONNECT, $context));

        if (!is_resource($socket)) {
            $detail = (string) $warning;
            $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');

            throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, $detail === '' ? 'the connection failed' : str_replace('stream_socket_client(): ', '', $detail));
        }

        stream_set_blocking($socket, false);

        if ($secure) {
            $this->handshake($socket, $connectTimeout, $connectDeadline);
        }

        return new Connection($origin, $socket, $this->loop);
    }

    /** @param resource $socket */
    private function handshake($socket, float $connectTimeout, Deadline $deadline): void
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
                $this->loop->readable($socket, $deadline);
            } catch (Failure) {
                fclose($socket);

                throw new Failure(NetworkFailure::Tls, sprintf('the TLS handshake did not finish within %s seconds', $connectTimeout));
            }
        }
    }
}
