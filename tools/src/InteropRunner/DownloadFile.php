<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Override;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Http\Factory\HttpFactory;
use RuntimeException;

final class DownloadFile implements StreamFactoryInterface
{
    /** @var list<StreamInterface> */
    private array $opened = [];

    public function __construct(private readonly string $path, private readonly HttpFactory $factory = new HttpFactory()) {}

    #[Override]
    public function createStream(string $content = ''): StreamInterface
    {
        $stream = $this->createStreamFromFile($this->path, 'w+b');
        $stream->write($content);

        return $stream;
    }

    #[Override]
    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        unset($filename);

        $reason = 'Failed to open stream';
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = $message;

            return true;
        });

        try {
            $resource = fopen($this->path, $mode);
        } finally {
            restore_error_handler();
        }

        if ($resource === false) {
            throw new RuntimeException(\sprintf('Cannot open %s: %s', $this->path, $reason));
        }

        return $this->opened[] = $this->factory->createStreamFromResource($resource);
    }

    public function close(): void
    {
        foreach ($this->opened as $stream) {
            $stream->close();
        }

        $this->opened = [];
    }

    #[Override]
    public function createStreamFromResource($resource): StreamInterface
    {
        return $this->factory->createStreamFromResource($resource);
    }
}
