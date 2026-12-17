<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Override;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

final readonly class ForgedRequest implements RequestInterface
{
    /** @param array<string, string> $headers */
    public function __construct(
        private RequestInterface $inner,
        private array $headers = [],
        private ?string $method = null,
        private ?string $target = null,
        private ?string $host = null,
    ) {}

    private function with(RequestInterface $inner): self
    {
        return new self($inner, $this->headers, $this->method, $this->target, $this->host);
    }

    private function forged(string $name): ?string
    {
        foreach ($this->headers as $forged => $value) {
            if (strcasecmp($forged, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    #[Override]
    public function getProtocolVersion(): string
    {
        return $this->inner->getProtocolVersion();
    }

    #[Override]
    public function withProtocolVersion(string $version): RequestInterface
    {
        return $this->with($this->inner->withProtocolVersion($version));
    }

    #[Override]
    public function getHeaders(): array
    {
        return [...$this->inner->getHeaders(), ...array_map(static fn(string $value): array => [$value], $this->headers)];
    }

    #[Override]
    public function hasHeader(string $name): bool
    {
        return $this->forged($name) !== null || $this->inner->hasHeader($name);
    }

    #[Override]
    public function getHeader(string $name): array
    {
        $forged = $this->forged($name);

        return $forged === null ? $this->inner->getHeader($name) : [$forged];
    }

    #[Override]
    public function getHeaderLine(string $name): string
    {
        return implode(', ', $this->getHeader($name));
    }

    #[Override]
    public function withHeader(string $name, $value): RequestInterface
    {
        return $this->with($this->inner->withHeader($name, $value));
    }

    #[Override]
    public function withAddedHeader(string $name, $value): RequestInterface
    {
        return $this->with($this->inner->withAddedHeader($name, $value));
    }

    #[Override]
    public function withoutHeader(string $name): RequestInterface
    {
        return $this->with($this->inner->withoutHeader($name));
    }

    #[Override]
    public function getBody(): StreamInterface
    {
        return $this->inner->getBody();
    }

    #[Override]
    public function withBody(StreamInterface $body): RequestInterface
    {
        return $this->with($this->inner->withBody($body));
    }

    #[Override]
    public function getRequestTarget(): string
    {
        return $this->target ?? $this->inner->getRequestTarget();
    }

    #[Override]
    public function withRequestTarget(string $requestTarget): RequestInterface
    {
        return $this->with($this->inner->withRequestTarget($requestTarget));
    }

    #[Override]
    public function getMethod(): string
    {
        return $this->method ?? $this->inner->getMethod();
    }

    #[Override]
    public function withMethod(string $method): RequestInterface
    {
        return $this->with($this->inner->withMethod($method));
    }

    #[Override]
    public function getUri(): UriInterface
    {
        return $this->host === null ? $this->inner->getUri() : new ForgedUri($this->inner->getUri(), $this->host);
    }

    #[Override]
    public function withUri(UriInterface $uri, bool $preserveHost = false): RequestInterface
    {
        return $this->with($this->inner->withUri($uri, $preserveHost));
    }
}
