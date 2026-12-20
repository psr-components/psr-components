<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Internal;

use NoDiscard;
use Override;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Exceptions\InvalidMethod;
use PsrComponents\Http\Message\Exceptions\InvalidRequestTarget;
use PsrComponents\Http\Message\Uri;

/**
 * @internal
 */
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

        $new = clone $this;
        $new->target = $requestTarget;

        return $new;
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
        $new = clone $this;
        $new->method = self::method($method);

        return $new;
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
        $host = self::hostLine($uri);

        if ($host === '' || ($preserveHost && $this->getHeaderLine('Host') !== '')) {
            $new = clone $this;
            $new->uri = $uri;

            return $new;
        }

        [$headers, $names] = Headers::withHost($this->headers, $this->headerNames, $host);

        $new = clone $this;
        $new->uri = $uri;
        $new->headers = $headers;
        $new->headerNames = $names;

        return $new;
    }

    private static function method(string $method): string
    {
        if (!Headers::isToken($method)) {
            throw new InvalidMethod($method);
        }

        return $method;
    }

    private static function uri(UriInterface|string $uri): UriInterface
    {
        return is_string($uri) ? new Uri($uri) : $uri;
    }

    private static function hostLine(UriInterface $uri): string
    {
        $host = $uri->getHost();
        $port = $uri->getPort();

        return $host === '' || $port === null ? $host : $host . ':' . $port;
    }
}
