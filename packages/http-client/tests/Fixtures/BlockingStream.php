<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Closure;
use Override;
use Psr\Http\Message\StreamInterface;

final class BlockingStream implements StreamInterface
{
    public private(set) int $written = 0;

    public private(set) int $read = 0;

    /**
     * @param ?Closure(int): void $onWrite
     * @param ?Closure(): void $onRead
     */
    public function __construct(private readonly StreamInterface $inner, private readonly int $micros, private readonly ?Closure $onWrite = null, private readonly ?Closure $onRead = null) {}

    #[Override]
    public function __toString(): string
    {
        return (string) $this->inner;
    }

    #[Override]
    public function close(): void
    {
        $this->inner->close();
    }

    #[Override]
    public function detach()
    {
        return $this->inner->detach();
    }

    #[Override]
    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    #[Override]
    public function tell(): int
    {
        return $this->inner->tell();
    }

    #[Override]
    public function eof(): bool
    {
        return $this->inner->eof();
    }

    #[Override]
    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->inner->seek($offset, $whence);
    }

    #[Override]
    public function rewind(): void
    {
        $this->inner->rewind();
    }

    #[Override]
    public function isWritable(): bool
    {
        return $this->inner->isWritable();
    }

    #[Override]
    public function write(string $string): int
    {
        usleep($this->micros);
        $written = $this->inner->write($string);
        $this->written += $written;

        if ($this->onWrite instanceof Closure) {
            ($this->onWrite)($this->written);
        }

        return $written;
    }

    #[Override]
    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    #[Override]
    public function read(int $length): string
    {
        usleep($this->micros);

        if ($this->onRead instanceof Closure) {
            ($this->onRead)();
        }

        $bytes = $this->inner->read($length);
        $this->read += strlen($bytes);

        return $bytes;
    }

    #[Override]
    public function getContents(): string
    {
        return $this->inner->getContents();
    }

    #[Override]
    public function getMetadata(?string $key = null)
    {
        return $this->inner->getMetadata($key);
    }
}
