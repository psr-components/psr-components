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
use PsrComponents\Http\Factory\Exceptions\FileNotOpened;
use PsrComponents\Http\Factory\Exceptions\InvalidFileMode;
use PsrComponents\Http\Factory\Exceptions\InvalidResource;
use PsrComponents\Http\Factory\Exceptions\InvalidUriType;
use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\UploadedFile;
use PsrComponents\Http\Message\Uri;
use ValueError;

final readonly class HttpFactory implements RequestFactoryInterface, ResponseFactoryInterface, ServerRequestFactoryInterface, StreamFactoryInterface, UploadedFileFactoryInterface, UriFactoryInterface
{
    private const array MODES = ['r' => true, 'rb' => true, 'r+' => true, 'r+b' => true, 'w' => true, 'wb' => true, 'w+' => true, 'w+b' => true, 'a' => true, 'ab' => true, 'a+' => true, 'x' => true, 'c' => true];

    private Response $response;

    public function __construct()
    {
        $this->response = new Response();
    }

    #[Override]
    public function createRequest(string $method, mixed $uri): RequestInterface
    {
        return new Request($method, self::uri($uri));
    }

    #[Override]
    public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
    {
        return $this->response->withStatus($code, $reasonPhrase);
    }

    /** @param array<array-key, mixed> $serverParams */
    #[Override]
    public function createServerRequest(string $method, mixed $uri, array $serverParams = []): ServerRequestInterface
    {
        return new ServerRequest($method, self::uri($uri), serverParams: $serverParams);
    }

    #[Override]
    public function createStream(string $content = ''): StreamInterface
    {
        return new Stream($content);
    }

    #[Override]
    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        if (!isset(self::MODES[$mode]) && preg_match('/^[rwaxc][bten]*\+?[bten]*$/D', $mode) !== 1) {
            throw new InvalidFileMode($mode);
        }

        if ($filename === '') {
            throw new FileNotOpened($filename, $mode, 'the filename is empty');
        }

        $error = null;
        set_error_handler(static function (int $level, string $message) use (&$error): bool {
            $error ??= $message;

            return true;
        });

        try {
            if (is_dir($filename)) {
                throw new FileNotOpened($filename, $mode, 'it is a directory');
            }

            $resource = fopen($filename, $mode);
        } catch (ValueError $exception) {
            $error ??= $exception->getMessage();
            $resource = false;
        } finally {
            restore_error_handler();
        }

        if ($resource === false) {
            throw new FileNotOpened($filename, $mode, self::reason($filename, $error ?? 'fopen() failed'));
        }

        return new Stream($resource);
    }

    /** @psalm-param mixed $resource */
    #[Override]
    public function createStreamFromResource(mixed $resource): StreamInterface
    {
        if (!is_resource($resource) || get_resource_type($resource) !== 'stream') {
            throw new InvalidResource(get_debug_type($resource));
        }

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
        if (!$stream->isReadable()) {
            throw new InvalidUploadedFile('stream', 'An uploaded file needs a readable stream; open it with a readable mode such as "r" or "r+".');
        }

        return new UploadedFile($stream, $size ?? $stream->getSize(), $error, $clientFilename, $clientMediaType);
    }

    #[Override]
    public function createUri(string $uri = ''): UriInterface
    {
        return new Uri($uri);
    }

    private static function reason(string $filename, string $error): string
    {
        foreach (['is_dir(): ', 'fopen(): ', "fopen({$filename}): "] as $prefix) {
            if (str_starts_with($error, $prefix)) {
                $error = substr($error, strlen($prefix));

                break;
            }
        }

        return str_starts_with($error, 'Failed to open stream: ') ? substr($error, 23) : $error;
    }

    private static function uri(mixed $uri): UriInterface|string
    {
        if (!is_string($uri) && !$uri instanceof UriInterface) {
            throw new InvalidUriType(get_debug_type($uri));
        }

        return $uri;
    }
}
