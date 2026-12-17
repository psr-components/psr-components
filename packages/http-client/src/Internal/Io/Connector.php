<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Client\NetworkFailure;

final readonly class Connector
{
    public function __construct(private Loop $loop) {}

    public static function origin(UriInterface $uri): string
    {
        $scheme = strtolower($uri->getScheme());

        return $scheme . '://' . strtolower($uri->getHost()) . ':' . ($uri->getPort() ?? ($scheme === 'https' ? 443 : 80));
    }

    public function open(UriInterface $uri, float $connectTimeout): Connection
    {
        $origin = self::origin($uri);
        $address = sprintf('tcp://%s:%d', $uri->getHost(), $uri->getPort() ?? (strtolower($uri->getScheme()) === 'https' ? 443 : 80));
        [$socket, $warning] = Quietly::run(static fn(): mixed => stream_socket_client($address, $code, $message, $connectTimeout, STREAM_CLIENT_CONNECT));

        if (!is_resource($socket)) {
            $detail = (string) $warning;
            $resolve = str_contains($detail, 'getaddrinfo') || str_contains($detail, 'php_network_getaddresses');

            throw new Failure($resolve ? NetworkFailure::Resolve : NetworkFailure::Connect, $detail === '' ? 'the connection failed' : str_replace('stream_socket_client(): ', '', $detail));
        }

        stream_set_blocking($socket, false);

        return new Connection($origin, $socket, $this->loop);
    }
}
