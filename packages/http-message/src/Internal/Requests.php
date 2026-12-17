<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Internal;

use NoDiscard;
use Override;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Exceptions\InvalidMethod;
use PsrComponents\Http\Message\Exceptions\InvalidRequestTarget;
use PsrComponents\Http\Message\Uri;

trait Requests
{
    #[Override]
    public function getRequestTarget(): string
    {
        if ($this->target !== null) {
            return $this->target;
        }

        $path = $this->uri->getPath();
        $query = $this->uri->getQuery();

        return ($path === '' ? '/' : $path) . ($query === '' ? '' : '?' . $query);
    }

    #[Override]
    #[NoDiscard]
    public function withRequestTarget(string $requestTarget): static
    {
        if (preg_match('/^[\x21-\x7E]+$/D', $requestTarget) !== 1) {
            throw new InvalidRequestTarget($requestTarget);
        }

        return clone($this, ['target' => $requestTarget]);
    }

    #[Override]
    public function getMethod(): string
    {
        return $this->method;
    }

    #[Override]
    #[NoDiscard]
    public function withMethod(string $method): static
    {
        return clone($this, ['method' => self::method($method)]);
    }

    #[Override]
    public function getUri(): UriInterface
    {
        return $this->uri;
    }

    #[Override]
    #[NoDiscard]
    public function withUri(UriInterface $uri, bool $preserveHost = false): static
    {
        $headers = $preserveHost && $this->headers->has('Host') ? $this->headers : self::host($this->headers, $uri);

        return clone($this, ['uri' => $uri, 'headers' => $headers]);
    }

    private static function method(string $method): string
    {
        if (preg_match("/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]+$/D", $method) !== 1) {
            throw new InvalidMethod($method);
        }

        return $method;
    }

    private static function uri(UriInterface|string $uri): UriInterface
    {
        return is_string($uri) ? new Uri($uri) : $uri;
    }

    private static function host(Headers $headers, UriInterface $uri): Headers
    {
        $host = $uri->getHost();

        if ($host === '') {
            return $headers;
        }

        $port = $uri->getPort();

        return $headers->withFirst('Host', $port === null ? $host : $host . ':' . $port);
    }
}
