<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\HttpMessage;

use Closure;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\Uri as GuzzleUri;
use InvalidArgumentException;
use Nyholm\Psr7\Request as NyholmRequest;
use Nyholm\Psr7\Response as NyholmResponse;
use Nyholm\Psr7\Uri as NyholmUri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\Uri;

final readonly class Implementation
{
    /**
     * @param Closure(string, string, array<string, string>): RequestInterface $request
     * @param Closure(int, array<string, string>, string): ResponseInterface $response
     * @param Closure(string): UriInterface $uri
     */
    private function __construct(
        public Closure $request,
        public Closure $response,
        public Closure $uri,
    ) {}

    public static function named(string $name): self
    {
        return match ($name) {
            'psr-components' => new self(
                static fn(string $method, string $uri, array $headers): RequestInterface => new Request($method, $uri, $headers),
                static fn(int $status, array $headers, string $body): ResponseInterface => new Response($status, $headers, $body),
                static fn(string $uri): UriInterface => new Uri($uri),
            ),
            'nyholm' => new self(
                static fn(string $method, string $uri, array $headers): RequestInterface => new NyholmRequest($method, $uri, $headers),
                static fn(int $status, array $headers, string $body): ResponseInterface => new NyholmResponse($status, $headers, $body),
                static fn(string $uri): UriInterface => new NyholmUri($uri),
            ),
            'guzzle' => new self(
                static fn(string $method, string $uri, array $headers): RequestInterface => new GuzzleRequest($method, $uri, $headers),
                static fn(int $status, array $headers, string $body): ResponseInterface => new GuzzleResponse($status, $headers, $body),
                static fn(string $uri): UriInterface => new GuzzleUri($uri),
            ),
            default => throw new InvalidArgumentException("Unknown implementation \"{$name}\"."),
        };
    }
}
