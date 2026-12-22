<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Factory\HttpFactory;

final readonly class DownloadFile implements StreamFactoryInterface
{
    public function __construct(private string $path, private HttpFactory $factory = new HttpFactory()) {}

    #[Override]
    public function createStream(string $content = ''): StreamInterface
    {
        $stream = $this->createStreamFromFile($this->path);
        $stream->write($content);

        return $stream;
    }

    #[Override]
    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        return $this->factory->createStreamFromResource(fopen($this->path, 'w+b'));
    }

    #[Override]
    public function createStreamFromResource($resource): StreamInterface
    {
        return $this->factory->createStreamFromResource($resource);
    }
}
