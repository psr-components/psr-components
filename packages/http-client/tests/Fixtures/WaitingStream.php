<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Fixtures;

use Closure;
use Override;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Factory\HttpFactory;

final class WaitingStream implements StreamInterface
{
    public function __construct(private readonly StreamInterface $inner, private readonly float $seconds, private readonly ?Condition $writing = null) {}

    /** @return Closure(int, list<array{string, string}>): BodySink */
    public static function sinkFor(float $seconds, ?Condition $writing = null): Closure
    {
        return static fn(): BodySink => BodySink::open(new FailingStreams(static fn(string $filename, string $mode): StreamInterface => new self(new HttpFactory()->createStreamFromFile($filename, $mode), $seconds, $writing)), null, null, null);
    }

    /** @return Closure(int, list<array{string, string}>): BodySink */
    public static function sinkOpenedAfter(float $seconds, Condition $opening): Closure
    {
        return static fn(): BodySink => BodySink::open(new FailingStreams(static function (string $filename, string $mode) use ($seconds, $opening): StreamInterface {
            $opening->wake();
            Task::sleep($seconds);

            return new HttpFactory()->createStreamFromFile($filename, $mode);
        }), null, null, null);
    }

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
        return null;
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
        $this->writing?->wake();
        Task::sleep($this->seconds);

        return $this->inner->write($string);
    }

    #[Override]
    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    #[Override]
    public function read(int $length): string
    {
        Task::sleep($this->seconds);

        return $this->inner->read($length);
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
