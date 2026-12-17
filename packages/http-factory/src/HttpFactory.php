<?php

declare(strict_types=1);

namespace PsrComponents\Http\Factory;

use Override;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Factory\Exceptions\InvalidUriType;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\UploadedFile;
use PsrComponents\Http\Message\Uri;

final class HttpFactory implements RequestFactoryInterface, ResponseFactoryInterface, ServerRequestFactoryInterface, StreamFactoryInterface, UploadedFileFactoryInterface, UriFactoryInterface
{
    #[Override]
    public function createRequest(string $method, mixed $uri): RequestInterface
    {
        return new Request($method, self::uri($uri));
    }

    #[Override]
    public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
    {
        return new Response($code, reason: $reasonPhrase);
    }

    /** @param array<array-key, mixed> $serverParams */
    #[Override]
    public function createServerRequest(string $method, mixed $uri, array $serverParams = []): ServerRequestInterface
    {
        return new ServerRequest($method, self::uri($uri), $serverParams);
    }

    #[Override]
    public function createStream(string $content = ''): StreamInterface
    {
        return new Stream($content);
    }

    #[Override]
    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        return new Stream(fopen($filename, $mode));
    }

    #[Override]
    public function createStreamFromResource(mixed $resource): StreamInterface
    {
        return new Stream($resource);
    }

    #[Override]
    public function createUploadedFile(
        StreamInterface $stream,
        ?int $size = null,
        int $error = UPLOAD_ERR_OK,
        ?string $clientFilename = null,
        ?string $clientMediaType = null,
    ): UploadedFileInterface {
        return new UploadedFile($stream, $size ?? $stream->getSize(), $error, $clientFilename, $clientMediaType);
    }

    #[Override]
    public function createUri(string $uri = ''): UriInterface
    {
        return new Uri($uri);
    }

    private static function uri(mixed $uri): UriInterface|string
    {
        if (!is_string($uri) && !$uri instanceof UriInterface) {
            throw new InvalidUriType(get_debug_type($uri));
        }

        return $uri;
    }
}
