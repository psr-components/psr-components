<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Override;
use Psr\Http\Message\UriInterface;

final readonly class ForgedUri implements UriInterface
{
    public function __construct(private UriInterface $inner, private string $host, private ?int $port = null) {}

    #[Override]
    public function getHost(): string
    {
        return $this->host;
    }

    #[Override]
    public function withHost(string $host): UriInterface
    {
        return new self($this->inner, $host, $this->port);
    }

    #[Override]
    public function __toString(): string
    {
        return $this->inner->getScheme() . '://' . $this->host . $this->inner->getPath();
    }

    #[Override]
    public function getScheme(): string
    {
        return $this->inner->getScheme();
    }

    #[Override]
    public function getAuthority(): string
    {
        return $this->inner->getAuthority();
    }

    #[Override]
    public function getUserInfo(): string
    {
        return $this->inner->getUserInfo();
    }

    #[Override]
    public function getPort(): ?int
    {
        return $this->port ?? $this->inner->getPort();
    }

    #[Override]
    public function getPath(): string
    {
        return $this->inner->getPath();
    }

    #[Override]
    public function getQuery(): string
    {
        return $this->inner->getQuery();
    }

    #[Override]
    public function getFragment(): string
    {
        return $this->inner->getFragment();
    }

    #[Override]
    public function withScheme(string $scheme): UriInterface
    {
        return new self($this->inner->withScheme($scheme), $this->host, $this->port);
    }

    #[Override]
    public function withUserInfo(string $user, ?string $password = null): UriInterface
    {
        return new self($this->inner->withUserInfo($user, $password), $this->host, $this->port);
    }

    #[Override]
    public function withPort(?int $port): UriInterface
    {
        return new self($this->inner->withPort($port), $this->host);
    }

    #[Override]
    public function withPath(string $path): UriInterface
    {
        return new self($this->inner->withPath($path), $this->host, $this->port);
    }

    #[Override]
    public function withQuery(string $query): UriInterface
    {
        return new self($this->inner->withQuery($query), $this->host, $this->port);
    }

    #[Override]
    public function withFragment(string $fragment): UriInterface
    {
        return new self($this->inner->withFragment($fragment), $this->host, $this->port);
    }
}
