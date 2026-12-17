<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

final readonly class RawHeaderRequest implements RequestInterface
{
    public function __construct(private RequestInterface $inner, private string $name, private string $value) {}

    #[Override]
    public function getProtocolVersion(): string
    {
        return $this->inner->getProtocolVersion();
    }

    #[Override]
    public function withProtocolVersion(string $version): RequestInterface
    {
        return new self($this->inner->withProtocolVersion($version), $this->name, $this->value);
    }

    #[Override]
    public function getHeaders(): array
    {
        return [...$this->inner->getHeaders(), $this->name => [$this->value]];
    }

    #[Override]
    public function hasHeader(string $name): bool
    {
        return strcasecmp($name, $this->name) === 0 || $this->inner->hasHeader($name);
    }

    #[Override]
    public function getHeader(string $name): array
    {
        return strcasecmp($name, $this->name) === 0 ? [$this->value] : $this->inner->getHeader($name);
    }

    #[Override]
    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    #[Override]
    public function withHeader(string $name, $value): RequestInterface
    {
        return new self($this->inner->withHeader($name, $value), $this->name, $this->value);
    }

    #[Override]
    public function withAddedHeader(string $name, $value): RequestInterface
    {
        return new self($this->inner->withAddedHeader($name, $value), $this->name, $this->value);
    }

    #[Override]
    public function withoutHeader(string $name): RequestInterface
    {
        return new self($this->inner->withoutHeader($name), $this->name, $this->value);
    }

    #[Override]
    public function getBody(): StreamInterface
    {
        return $this->inner->getBody();
    }

    #[Override]
    public function withBody(StreamInterface $body): RequestInterface
    {
        return new self($this->inner->withBody($body), $this->name, $this->value);
    }

    #[Override]
    public function getRequestTarget(): string
    {
        return $this->inner->getRequestTarget();
    }

    #[Override]
    public function withRequestTarget(string $requestTarget): RequestInterface
    {
        return new self($this->inner->withRequestTarget($requestTarget), $this->name, $this->value);
    }

    #[Override]
    public function getMethod(): string
    {
        return $this->inner->getMethod();
    }

    #[Override]
    public function withMethod(string $method): RequestInterface
    {
        return new self($this->inner->withMethod($method), $this->name, $this->value);
    }

    #[Override]
    public function getUri(): UriInterface
    {
        return $this->inner->getUri();
    }

    #[Override]
    public function withUri(UriInterface $uri, bool $preserveHost = false): RequestInterface
    {
        return new self($this->inner->withUri($uri, $preserveHost), $this->name, $this->value);
    }
}
