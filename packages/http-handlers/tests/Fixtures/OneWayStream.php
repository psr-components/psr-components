<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Tests\Fixtures;

use Closure;
use Override;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class OneWayStream implements StreamInterface
{
    public int $reads = 0;

    public int $stalls = 0;

    public bool $timedOut = false;

    public bool $readable = true;

    private string $remaining;

    public function __construct(string|Closure $content)
    {
        $this->remaining = '';
        $this->pending = $content;
    }

    private string|Closure|null $pending;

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
        return null;
    }

    #[Override]
    public function tell(): int
    {
        throw new RuntimeException('Not seekable.');
    }

    #[Override]
    public function eof(): bool
    {
        $this->load();

        return $this->remaining === '';
    }

    #[Override]
    public function isSeekable(): bool
    {
        return false;
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new RuntimeException('Not seekable.');
    }

    #[Override]
    public function rewind(): void
    {
        throw new RuntimeException('Not seekable.');
    }

    #[Override]
    public function isWritable(): bool
    {
        return false;
    }

    #[Override]
    public function write(string $string): int
    {
        throw new RuntimeException('Not writable.');
    }

    #[Override]
    public function isReadable(): bool
    {
        return $this->readable;
    }

    #[Override]
    public function read(int $length): string
    {
        $this->reads++;
        $this->load();

        if ($this->stalls > 0) {
            $this->stalls--;

            return '';
        }

        $chunk = substr($this->remaining, 0, $length);
        $this->remaining = substr($this->remaining, \strlen($chunk));

        return $chunk;
    }

    private function load(): void
    {
        if ($this->pending !== null) {
            $this->remaining = \is_string($this->pending) ? $this->pending : (string) ($this->pending)();
            $this->pending = null;
        }
    }

    #[Override]
    public function getContents(): string
    {
        return $this->read(PHP_INT_MAX);
    }

    #[Override]
    public function getMetadata(?string $key = null): mixed
    {
        $metadata = ['timed_out' => $this->timedOut];

        return $key === null ? $metadata : $metadata[$key] ?? null;
    }
}
