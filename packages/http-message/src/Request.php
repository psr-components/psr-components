<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Internal\Headers;
use PsrComponents\Http\Message\Internal\Message;
use PsrComponents\Http\Message\Internal\Requests;

final class Request implements RequestInterface
{
    use Message;
    use Requests;

    private string $method;

    private UriInterface $uri;

    /** @var array<string, list<string>> */
    private array $headers;

    /** @var array<string, string> */
    private array $headerNames;

    private ?StreamInterface $body;

    private string $protocol;

    private ?string $target = null;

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
        [$this->headers, $this->headerNames] = Headers::parse($headers, self::hostLine($this->uri));
        $this->body = $body === '' ? null : (is_string($body) ? new Stream($body) : $body);
        $this->protocol = $protocolVersion === '1.1' ? '1.1' : self::protocol($protocolVersion);
    }

    /**
     * @return array{method: string, uri: UriInterface, headers: array<string, list<string>>, body: ?StreamInterface, protocol: string, target: ?string}
     */
    public function __serialize(): array
    {
        return [
            'method' => $this->method,
            'uri' => $this->uri,
            'headers' => $this->headers,
            'body' => $this->body,
            'protocol' => $this->protocol,
            'target' => $this->target,
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->restoreRequest($data);
    }
}
