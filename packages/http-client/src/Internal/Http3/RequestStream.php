<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

use Closure;
use LogicException;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Decoder as BodyDecoder;
use PsrComponents\Http\Client\Internal\Fields\ResponseFields;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
use PsrComponents\Http\Client\Internal\Io\Budget;
use Throwable;

/**
 * @internal
 */
final class RequestStream
{
    public const int MAX_HEADERS = 65_536;


    public private(set) int $id = -1;

    public private(set) int $written = 0;

    public private(set) bool $stopped = false;

    public private(set) bool $sendClosed = false;

    public private(set) bool $ended = false;

    public private(set) ?Throwable $error = null;

    private int $status = 0;

    /** @var list<array{string, string}> */
    private array $fields = [];

    private ?BodySink $sink = null;

    private ?int $expected = null;

    private int $received = 0;

    private bool $trailed = false;

    private bool $begun = false;

    private readonly FrameReader $frames;

    /** @param Closure(int, list<array{string, string}>): BodySink $sinkFor */
    public function __construct(private readonly bool $head, private readonly Closure $sinkFor, private readonly Decoder $decoder)
    {
        $this->frames = new FrameReader(self::MAX_HEADERS);
    }

    public function opened(int $id): void
    {
        $this->id = $id;
    }

    public function wrote(int $bytes): void
    {
        $this->written += $bytes;
    }

    public function closeSending(): void
    {
        $this->sendClosed = true;
    }

    public function stoppedByServer(): void
    {
        $this->stopped = true;
    }

    public function fail(Throwable $error): void
    {
        $this->error = $error;
    }

    public function answered(): bool
    {
        return $this->status !== 0;
    }

    public function begun(): bool
    {
        return $this->begun;
    }

    public function open(): bool
    {
        return !$this->ended && !$this->error instanceof Throwable;
    }

    public function uploading(): bool
    {
        return $this->open() && !$this->stopped;
    }

    /** @param ?Closure(): mixed $pace */
    public function receive(string $bytes, bool $fin, ?Closure $pace = null): ?ErrorCode
    {
        $this->frames->push($bytes);
        $this->begun = $this->begun || $bytes !== '';

        try {
            while ($this->open()) {
                if ($pace instanceof Closure) {
                    $pace();
                }

                $frame = $this->open() ? $this->frames->next($this->sink?->decodes() === true ? BodyDecoder::SLICE : Budget::BYTES) : null;

                if (!$frame instanceof Frame) {
                    break;
                }

                $this->frame($frame);
            }

            if ($fin && $this->open()) {
                $this->finish();
            }
        } catch (Malformed $error) {
            $this->fail($error);

            return ErrorCode::MessageError;
        }

        return $this->error instanceof Throwable ? ErrorCode::RequestCancelled : null;
    }

    /** @return array{int, list<array{string, string}>, BodySink} */
    public function result(): array
    {
        if ($this->error instanceof Throwable) {
            throw $this->error;
        }

        return [$this->status, $this->fields, $this->sink ?? throw new LogicException('The response has no body yet.')];
    }

    private function frame(Frame $frame): void
    {
        if ($this->trailed) {
            throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d after the trailers, which end the response', $frame->type, $this->id));
        }

        match ($frame->type) {
            FrameType::HEADERS => $this->headers($frame->payload),
            FrameType::DATA => $this->data($frame->payload),
            FrameType::PUSH_PROMISE => throw new ProtocolError(ErrorCode::IdError, sprintf('the server sent PUSH_PROMISE on request stream %d, though this client allowed no pushes', $this->id)),
            default => throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on request stream %d, where HTTP/3 forbids it', $frame->type, $this->id)),
        };
    }

    private function headers(string $section): void
    {
        $fields = $this->decoder->decode($section) ?? throw new Malformed(sprintf('the response field section is larger than %d bytes or %d lines', $this->decoder->maxSize, $this->decoder->maxLines));

        if ($this->status !== 0) {
            ResponseFields::trailers($fields);
            $this->trailed = true;

            return;
        }

        [$status, $headers] = ResponseFields::check($fields);

        if ($status < 200) {
            return;
        }

        $this->status = $status;
        $this->fields = $headers;
        $this->expected = ResponseFields::contentLength($headers);

        $opened = false;

        try {
            $this->sink = ($this->sinkFor)($status, $headers);
            $opened = true;
        } catch (Malformed $error) {
            $opened = true;
            $this->error = $error;
        } finally {
            if (!$opened) {
                $this->unstored();
            }
        }
    }

    private function data(string $bytes): void
    {
        if (!$this->sink instanceof BodySink) {
            throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent DATA on request stream %d before the response headers', $this->id));
        }

        if ($bytes === '') {
            return;
        }

        $this->received += strlen($bytes);

        if ($this->bodiless()) {
            throw new Malformed(sprintf('the server sent DATA with %s, which has no body', $this->head ? 'the response to HEAD' : sprintf('a %d response', $this->status)));
        }

        if ($this->expected !== null && $this->received > $this->expected) {
            throw $this->mismatch();
        }

        $stored = false;

        try {
            $this->sink->push($bytes);
            $stored = true;
        } catch (Malformed $error) {
            $stored = true;
            $this->error = $error;
        } finally {
            if (!$stored) {
                $this->unstored();
            }
        }
    }

    private function unstored(): void
    {
        if ($this->open()) {
            $this->error = BodySink::interrupted();
        }
    }

    private function finish(): void
    {
        if ($this->frames->midFrame()) {
            throw new Malformed('the response stream ended in the middle of a frame');
        }

        if ($this->status === 0) {
            throw new Malformed('the response stream ended before the final response headers');
        }

        if (!$this->bodiless() && $this->expected !== null && $this->expected !== $this->received) {
            throw $this->mismatch();
        }

        $this->ended = true;
    }

    private function bodiless(): bool
    {
        return $this->head || $this->status === 204 || $this->status === 304;
    }

    private function mismatch(): Malformed
    {
        return new Malformed(sprintf('the response body has %s%d bytes, not the %d its Content-Length declares', $this->received > (int) $this->expected ? 'at least ' : '', $this->received, (int) $this->expected));
    }
}
