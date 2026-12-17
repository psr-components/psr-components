<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Internal\Headers;
use PsrComponents\Http\Message\Internal\Message;
use PsrComponents\Http\Message\Internal\Requests;

final readonly class Request implements RequestInterface
{
    use Message;
    use Requests;

    private string $method;

    private UriInterface $uri;

    private Headers $headers;

    private StreamInterface $body;

    private string $protocol;

    private ?string $target;

    /** @param array<array-key, mixed> $headers */
    public function __construct(
        string $method,
        UriInterface|string $uri,
        array $headers = [],
        StreamInterface|string $body = '',
        string $protocolVersion = '1.1',
    ) {
        $this->method = self::method($method);
        $this->uri = self::uri($uri);
        $parsed = Headers::from($headers);
        $this->headers = $parsed->has('Host') ? $parsed : self::host($parsed, $this->uri);
        $this->body = self::body($body);
        $this->protocol = self::protocol($protocolVersion);
        $this->target = null;
    }
}
