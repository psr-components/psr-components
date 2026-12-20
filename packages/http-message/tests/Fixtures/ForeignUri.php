<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Fixtures;

use Override;
use Psr\Http\Message\UriInterface;

final readonly class ForeignUri implements UriInterface
{
    public function __construct(private string $host, private ?int $port = null) {}

    #[Override]
    public function getScheme(): string
    {
        return 'http';
    }

    #[Override]
    public function getAuthority(): string
    {
        return $this->host;
    }

    #[Override]
    public function getUserInfo(): string
    {
        return '';
    }

    #[Override]
    public function getHost(): string
    {
        return $this->host;
    }

    #[Override]
    public function getPort(): ?int
    {
        return $this->port;
    }

    #[Override]
    public function getPath(): string
    {
        return '/';
    }

    #[Override]
    public function getQuery(): string
    {
        return '';
    }

    #[Override]
    public function getFragment(): string
    {
        return '';
    }

    #[Override]
    public function withScheme(string $scheme): UriInterface
    {
        return $this;
    }

    #[Override]
    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        return $this;
    }

    #[Override]
    public function withHost(string $host): UriInterface
    {
        return new self($host, $this->port);
    }

    #[Override]
    public function withPort(?int $port): UriInterface
    {
        return new self($this->host, $port);
    }

    #[Override]
    public function withPath(string $path): UriInterface
    {
        return $this;
    }

    #[Override]
    public function withQuery(string $query): UriInterface
    {
        return $this;
    }

    #[Override]
    public function withFragment(string $fragment): UriInterface
    {
        return $this;
    }

    #[Override]
    public function __toString(): string
    {
        return 'http://' . $this->host . '/';
    }
}
