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
        $host = self::hostLine($uri);

        if ($host === '' || ($preserveHost && isset($this->headerNames['host']))) {
            return clone($this, ['uri' => $uri]);
        }

        [$headers, $names] = Headers::withHost($this->headers, $this->headerNames, $host);

        return clone($this, ['uri' => $uri, 'headers' => $headers, 'headerNames' => $names]);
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
