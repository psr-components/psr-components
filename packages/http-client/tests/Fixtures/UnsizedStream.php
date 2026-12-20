<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Override;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class UnsizedStream implements StreamInterface
{
    private int $position = 0;

    public function __construct(private readonly string $content, private readonly ?int $size = null) {}

    #[Override]
    public function __toString(): string
    {
        return $this->getContents();
    }

    #[Override]
    public function close(): void {}

    #[Override]
    public function detach()
    {
        return null;
    }

    #[Override]
    public function getSize(): ?int
    {
        return $this->size;
    }

    #[Override]
    public function tell(): int
    {
        return $this->position;
    }

    #[Override]
    public function eof(): bool
    {
        return $this->position >= strlen($this->content);
    }

    #[Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('This stream is not seekable.');
    }

    #[Override]
    public function rewind(): void
    {
        throw new RuntimeException('This stream is not seekable.');
    }

    #[Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[Override]
    public function write(string $string): int
    {
        throw new RuntimeException('This stream is not writable.');
    }

    #[Override]
    public function isReadable(): bool
    {
        return true;
    }

    #[Override]
    public function read(int $length): string
    {
        $bytes = substr($this->content, $this->position, $length);
        $this->position += strlen($bytes);

        return $bytes;
    }

    #[Override]
    public function getContents(): string
    {
        return $this->read(PHP_INT_MAX);
    }

    #[Override]
    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
