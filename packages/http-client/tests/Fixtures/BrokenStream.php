<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Override;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

final class BrokenStream implements StreamInterface
{
    /** @var resource */
    private $resource;

    /** @param list<string> $failing */
    public function __construct(string $contents = '', private readonly array $failing = [], private readonly ?Throwable $error = null)
    {
        $resource = fopen('php://temp', 'w+b');
        assert($resource !== false);
        fwrite($resource, $contents);
        rewind($resource);
        $this->resource = $resource;
    }

    #[Override]
    public function __toString(): string
    {
        return (string) stream_get_contents($this->resource, -1, 0);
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
        return fstat($this->resource)['size'] ?? null;
    }

    #[Override]
    public function tell(): int
    {
        $this->check('tell');

        return (int) ftell($this->resource);
    }

    #[Override]
    public function eof(): bool
    {
        return feof($this->resource);
    }

    #[Override]
    public function isSeekable(): bool
    {
        return true;
    }

    #[Override]
    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->check('seek');
        fseek($this->resource, $offset, $whence);
    }

    #[Override]
    public function rewind(): void
    {
        $this->check('rewind');
        rewind($this->resource);
    }

    #[Override]
    public function isWritable(): bool
    {
        return true;
    }

    #[Override]
    public function write(string $string): int
    {
        $this->check('write');

        return (int) fwrite($this->resource, $string);
    }

    #[Override]
    public function isReadable(): bool
    {
        return true;
    }

    #[Override]
    public function read(int $length): string
    {
        $this->check('read');

        return (string) fread($this->resource, max(1, $length));
    }

    #[Override]
    public function getContents(): string
    {
        $this->check('getContents');

        return (string) stream_get_contents($this->resource);
    }

    #[Override]
    public function getMetadata(?string $key = null): mixed
    {
        return $key === null ? [] : null;
    }

    private function check(string $method): void
    {
        if (in_array($method, $this->failing, true)) {
            throw $this->error ?? new RuntimeException("The stream cannot {$method}.");
        }
    }
}
