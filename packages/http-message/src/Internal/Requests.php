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
    private const array METHODS = ['GET' => true, 'POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true, 'HEAD' => true, 'OPTIONS' => true];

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
        $new = clone $this;
        $new->target = self::requestTarget($requestTarget);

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

    /**
     * @param array<array-key, mixed> $headers
     */
    private function seedHeaders(array $headers): void
    {
        $host = self::hostLine($this->uri);

        if ($headers !== []) {
            [$this->headers, $this->headerNames] = Headers::parse($headers, $host);

            return;
        }

        if ($host === '') {
            $this->headers = [];
            $this->headerNames = [];

            return;
        }

        $this->headers = ['Host' => [$this->uri instanceof Uri ? $host : Headers::host($host)]];
        $this->headerNames = ['host' => 'Host'];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function restoreRequest(array $data): void
    {
        $method = $data['method'] ?? null;
        $uri = $data['uri'] ?? null;
        $target = $data['target'] ?? null;

        if (!is_string($method) || !$uri instanceof UriInterface || ($target !== null && !is_string($target))) {
            throw self::invalidSerialization();
        }

        $this->method = self::method($method);
        $this->uri = $uri;
        $this->target = $target === null ? null : self::requestTarget($target);
        $this->restoreMessage($data);
    }

    private static function requestTarget(string $target): string
    {
        if (preg_match('/^[\x21-\x7E]+$/D', $target) !== 1) {
            throw new InvalidRequestTarget($target);
        }

        return $target;
    }

    private static function method(string $method): string
    {
        if (!isset(self::METHODS[$method]) && !Headers::isToken($method)) {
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
