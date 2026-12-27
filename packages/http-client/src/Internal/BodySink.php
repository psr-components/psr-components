<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Io\Budget;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

/**
 * @internal
 */
final class BodySink
{
    private const int UNCHECKED = 16_777_216;

    private int $received = 0;

    private int $stored = 0;

    private function __construct(private readonly StreamInterface $body, private readonly ?int $limit, private readonly ?int $ratio, private readonly ?Decoder $decoder, private readonly ?Budget $budget) {}

    public static function open(StreamFactoryInterface $factory, ?int $limit, ?int $ratio, ?Decoder $decoder, ?Budget $budget = null): self
    {
        try {
            return new self($factory->createStreamFromFile('php://temp/maxmemory:2097152', 'w+b'), $limit, $ratio, $decoder, $budget);
        } catch (Throwable $error) {
            throw self::unstored($error);
        }
    }

    public static function interrupted(): Failure
    {
        return new Failure(NetworkFailure::Closed, 'the response body could not be stored because the task storing it for the shared connection was cancelled', true);
    }

    public function push(string $bytes): void
    {
        $this->received += strlen($bytes);

        if ($this->decoder instanceof Decoder) {
            $this->decoder->push($bytes, $this->write(...));
        } else {
            $this->write($bytes);
        }
    }

    public function decodes(): bool
    {
        return $this->decoder instanceof Decoder;
    }

    public function finish(): StreamInterface
    {
        $this->decoder?->finish($this->write(...));

        try {
            $this->body->rewind();
        } catch (Throwable $error) {
            throw self::unstored($error);
        }

        return $this->body;
    }

    private function write(string $bytes): void
    {
        $this->stored += strlen($bytes);
        $this->budget?->stored(strlen($bytes));

        if ($this->limit !== null && $this->stored > $this->limit) {
            throw new Malformed(sprintf('the response body is larger than the maxBodySize option of %d bytes', $this->limit));
        }

        if ($this->ratio !== null && $this->stored > self::UNCHECKED && $this->stored > $this->ratio * $this->received) {
            throw new Malformed(sprintf('the response body decompresses to more than the maxCompressionRatio option of %d times its compressed size', $this->ratio));
        }

        try {
            $this->body->write($bytes);
        } catch (Throwable $error) {
            throw self::unstored($error);
        }
    }

    private static function unstored(Throwable $error): Malformed
    {
        if ($error instanceof Cancelled) {
            throw $error;
        }

        return new Malformed('the response body could not be stored: ' . rtrim($error->getMessage(), '.'), 0, $error);
    }
}
