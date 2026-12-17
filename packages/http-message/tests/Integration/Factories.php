<?php

declare(strict_types=1);

namespace PsrComponents\Http\Message\Tests\Integration;

use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\UploadedFile;
use PsrComponents\Http\Message\Uri;

final class UriFactory implements UriFactoryInterface
{
    #[Override]
    public function createUri(string $uri = ''): UriInterface
    {
        return new Uri($uri);
    }
}

final class StreamFactory implements StreamFactoryInterface
{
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
    public function createStreamFromResource($resource): StreamInterface
    {
        return new Stream($resource);
    }
}

final class UploadedFileFactory implements UploadedFileFactoryInterface
{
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
}

if (!defined('URI_FACTORY')) {
    define('URI_FACTORY', UriFactory::class);
    define('STREAM_FACTORY', StreamFactory::class);
    define('UPLOADED_FILE_FACTORY', UploadedFileFactory::class);
}
