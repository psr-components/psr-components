<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

use Closure;
use Fiber;
use LogicException;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Http2\Hpack\HpackCodec;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

final class Session
{
    public const string PREFACE = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";

    private const int STREAM_WINDOW = 4_194_304;

    private const int CONNECTION_WINDOW = 16_777_216;

    private const int DEFAULT_WINDOW = 65_535;

    private const int MAX_WINDOW = 0x7fffffff;

    private const int MAX_BLOCK = 65_536;

    private const int RECEIVE_FRAME_SIZE = 16_384;

    private const int MAX_FIELDS = 200;

    private const int MAX_CONTROL_FRAMES = 100;

    private int $maxStreams = 100;

    private bool $started = false;

    private bool $open = true;

    private int $nextId = 1;

    /** @var array<int, Stream> */
    private array $streams = [];

    private string $buffer = '';

    private int $maxFrameSize = 16_384;

    private int $initialWindow = self::DEFAULT_WINDOW;

    private int $sendWindow = self::DEFAULT_WINDOW;

    private int $unacked = 0;

    private ?int $continuing = null;

    private string $block = '';

    private bool $blockEnds = false;

    private ?int $lastStream = null;

    private string $goaway = '';

    private int $controlSince = 0;

    private int $controlFrames = 0;

    /**
     * @psalm-var Fiber|null
     * @phpstan-var Fiber<mixed, mixed, mixed, mixed>|null
     */
    private ?Fiber $reader = null;

    private bool $writing = false;

    /**
     * @psalm-var array<int, Fiber>
     * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     */
    private array $parked = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly HpackCodec $hpack = new Hpack(),
        private readonly FrameCodec $frames = new Frames(),
        private readonly ?Closure $onLimit = null,
    ) {}

    /**
     * @param list<array{string, string}> $fields
     * @param Closure(): ?string $body
     * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     * @return array{int, list<array{string, string}>, BodySink}
     */
    public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array
    {
        $stream = new Stream($head, $sinkFor);

        try {
            $this->transmit($stream, $fields, $body, $deadline);
            $this->await(static fn(): bool => $stream->ended || $stream->error instanceof Throwable, $deadline);

            if ($stream->error instanceof Throwable) {
                throw $stream->error;
            }

            return [(int) $stream->status, $stream->fields, $stream->sink ?? throw new Malformed('the response ended without a body')];
        } catch (ProtocolError $error) {
            $this->fail($error);

            throw $error;
        } catch (Failure $failure) {
            $this->cancel($stream);

            throw $failure->sent === null ? new Failure($failure->failure, $failure->getMessage(), $stream->sent, $failure->stale) : $failure;
        } catch (Throwable $error) {
            $this->cancel($stream);

            throw $error;
        } finally {
            unset($this->streams[$stream->id]);
        }
    }

    public function streams(): int
    {
        return count($this->streams);
    }

    public function limit(): int
    {
        return $this->maxStreams;
    }

    public function draining(): bool
    {
        return $this->lastStream !== null;
    }

    public function closed(): bool
    {
        return !$this->open;
    }

    public function alive(): bool
    {
        try {
            while ($this->open && ($data = $this->connection->available()) !== '') {
                if ($data === null) {
                    $this->broken('the server closed the HTTP/2 connection');

                    break;
                }

                $this->feed($data, Deadline::in(1));
            }
        } catch (ProtocolError $error) {
            $this->fail($error);
        } catch (Failure) {
            $this->broken('the HTTP/2 connection stopped in the middle of a frame');
        }

        return $this->open && $this->lastStream === null;
    }

    /**
     * @param list<array{string, string}> $fields
     * @param Closure(): ?string $body
     */
    private function transmit(Stream $stream, array $fields, Closure $body, Deadline $deadline): void
    {
        $pending = $body();
        $this->open($stream, $fields, $pending === null, $deadline);

        if ($pending === null) {
            return;
        }

        while (($chunk = $body()) !== null) {
            if (!$this->data($stream, $pending, false, $deadline)) {
                return;
            }

            $pending = $chunk;
        }

        $this->data($stream, $pending, true, $deadline);
    }

    /** @param list<array{string, string}> $fields */
    private function open(Stream $stream, array $fields, bool $end, Deadline $deadline): void
    {
        $this->lock($deadline);

        try {
            if (!$this->open) {
                throw new Failure(NetworkFailure::Closed, 'the HTTP/2 connection closed before the request was sent', false, true);
            }

            if ($this->lastStream !== null) {
                throw $this->unprocessed();
            }

            $stream->id = $this->nextId;
            $stream->sendWindow = $this->initialWindow;
            $this->nextId += 2;
            $this->streams[$stream->id] = $stream;
            $out = $this->started ? '' : self::PREFACE
                . $this->frames->encode(Frames::settings([
                    Setting::HeaderTableSize->value => 4096,
                    Setting::EnablePush->value => 0,
                    Setting::InitialWindowSize->value => self::STREAM_WINDOW,
                    Setting::MaxHeaderListSize->value => self::MAX_BLOCK,
                ]))
                . $this->frames->encode(Frames::windowUpdate(0, self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
            $this->started = true;

            foreach (Frames::headers($stream->id, $this->hpack->encode($fields), $end, $this->maxFrameSize) as $frame) {
                $out .= $this->frames->encode($frame);
            }

            $this->put($out, $deadline);
            $stream->sent = true;
        } finally {
            $this->unlock();
        }
    }

    private function data(Stream $stream, string $bytes, bool $end, Deadline $deadline): bool
    {
        while ($bytes !== '') {
            $this->await(fn(): bool => $stream->ended || $stream->error instanceof Throwable || ($stream->sendWindow > 0 && $this->sendWindow > 0), $deadline);

            if ($stream->ended) {
                $this->write($this->frames->encode(Frames::rst($stream->id, ErrorCode::Cancel)), $deadline);

                return false;
            }

            if ($stream->error instanceof Throwable) {
                return false;
            }

            $size = min(strlen($bytes), $this->maxFrameSize, $stream->sendWindow, $this->sendWindow);
            $piece = substr($bytes, 0, $size);
            $bytes = substr($bytes, $size);
            $stream->sendWindow -= $size;
            $this->sendWindow -= $size;
            $this->write($this->frames->encode(Frames::data($stream->id, $piece, $end && $bytes === '')), $deadline);
        }

        return true;
    }

    /** @param Closure(): bool $done */
    private function await(Closure $done, Deadline $deadline): void
    {
        while (!$done()) {
            if ($this->reader instanceof Fiber) {
                $this->park($deadline);

                continue;
            }

            $this->reader = Fiber::getCurrent();

            try {
                $this->pump($deadline);
            } finally {
                $this->reader = null;
                $this->wake();
            }
        }
    }

    private function park(Deadline $deadline): void
    {
        $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/2 stream waits only inside Loop::run().');
        $id = spl_object_id($fiber);
        $this->parked[$id] = $fiber;

        try {
            if (!Loop::running()->park($deadline)) {
                throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
            }
        } finally {
            unset($this->parked[$id]);
        }
    }

    private function wake(): void
    {
        foreach ($this->parked as $fiber) {
            Loop::running()->wake($fiber);
        }
    }

    private function lock(Deadline $deadline): void
    {
        while ($this->writing) {
            $this->park($deadline);
        }

        $this->writing = true;
    }

    private function unlock(): void
    {
        $this->writing = false;
        $this->wake();
    }

    private function write(string $bytes, Deadline $deadline): void
    {
        $this->lock($deadline);

        try {
            $this->put($bytes, $deadline);
        } finally {
            $this->unlock();
        }
    }

    private function put(string $bytes, Deadline $deadline): void
    {
        try {
            $this->connection->write($bytes, $deadline);
        } catch (Throwable $error) {
            $this->broken('the HTTP/2 connection broke while a frame was being sent', true);

            throw $error;
        }
    }

    private function pump(Deadline $deadline): void
    {
        $data = $this->connection->read($deadline);

        if ($data === '') {
            $this->broken('the server closed the HTTP/2 connection before the response was complete', true);

            return;
        }

        try {
            $this->feed($data, $deadline);
        } catch (ProtocolError $error) {
            throw $error;
        } catch (Throwable $error) {
            $this->broken('the HTTP/2 connection stopped in the middle of a frame');

            throw $error;
        }
    }

    private function feed(string $data, Deadline $deadline): void
    {
        $this->buffer .= $data;

        while (true) {
            try {
                $frame = $this->frames->decode($this->buffer, self::RECEIVE_FRAME_SIZE);
            } catch (ProtocolError $error) {
                if ($error->stream === null) {
                    throw $error;
                }

                $this->streamError($error->stream, $error->error, new Malformed($error->getMessage()), $deadline);

                continue;
            }

            if (!$frame instanceof Frame) {
                return;
            }

            $this->dispatch($frame, $deadline);
        }
    }

    private function dispatch(Frame $frame, Deadline $deadline): void
    {
        if ($this->continuing !== null && ($frame->type !== FrameType::Continuation || $frame->stream !== $this->continuing)) {
            throw new ProtocolError(ErrorCode::ProtocolError, 'the server interrupted a header block with another frame');
        }

        match ($frame->type) {
            FrameType::Data => $this->onData($frame, $deadline),
            FrameType::Headers => $this->onHeaders($frame, $deadline),
            FrameType::Continuation => $this->onContinuation($frame, $deadline),
            FrameType::RstStream => $this->onReset($frame),
            FrameType::Settings => $this->onSettings($frame, $deadline),
            FrameType::Ping => $this->onPing($frame, $deadline),
            FrameType::Goaway => $this->onGoaway($frame),
            FrameType::WindowUpdate => $this->onWindowUpdate($frame, $deadline),
            FrameType::PushPromise => throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent PUSH_PROMISE, though push is disabled'),
            default => null,
        };
    }

    private function onData(Frame $frame, Deadline $deadline): void
    {
        $this->opened($frame->stream);
        $length = strlen($frame->payload);
        $this->unacked += $length;

        if ($this->unacked >= self::CONNECTION_WINDOW / 2) {
            $this->write($this->frames->encode(Frames::windowUpdate(0, $this->unacked)), $deadline);
            $this->unacked = 0;
        }

        $stream = $this->stream($frame->stream);

        if (!$stream instanceof Stream) {
            return;
        }

        $stream->unacked += $length;
        $stream->answered = true;

        if (!$stream->sink instanceof \PsrComponents\Http\Client\Internal\BodySink) {
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed('the server sent DATA before the response headers'), $deadline);

            return;
        }

        $bytes = Frames::unpad($frame);
        $stream->received += strlen($bytes);

        if ($bytes !== '' && self::bodiless($stream)) {
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent DATA with a %d response, which has no body', (int) $stream->status)), $deadline);

            return;
        }

        try {
            $stream->sink->push($bytes);
        } catch (Malformed $error) {
            $this->streamError($stream->id, ErrorCode::Cancel, $error, $deadline);

            return;
        }

        if ($frame->has(Frame::END_STREAM)) {
            $this->end($stream, $deadline);
        } elseif ($stream->unacked >= self::STREAM_WINDOW / 2) {
            $this->write($this->frames->encode(Frames::windowUpdate($stream->id, $stream->unacked)), $deadline);
            $stream->unacked = 0;
        }
    }

    private function onHeaders(Frame $frame, Deadline $deadline): void
    {
        $this->opened($frame->stream);
        $this->block = '';
        $this->blockEnds = $frame->has(Frame::END_STREAM);
        $this->append($frame, Frames::unpad($frame), $deadline);
    }

    private function onContinuation(Frame $frame, Deadline $deadline): void
    {
        if ($this->continuing === null) {
            throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent CONTINUATION without a header block to continue');
        }

        $this->append($frame, $frame->payload, $deadline);
    }

    private function append(Frame $frame, string $piece, Deadline $deadline): void
    {
        $this->block .= $piece;

        if (strlen($this->block) > self::MAX_BLOCK) {
            throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent a header block larger than %d bytes', self::MAX_BLOCK));
        }

        if (!$frame->has(Frame::END_HEADERS)) {
            $this->continuing = $frame->stream;

            return;
        }

        $this->continuing = null;
        $fields = $this->hpack->decode($this->block);
        $this->block = '';
        $stream = $this->stream($frame->stream);

        if ($stream instanceof Stream) {
            $stream->answered = true;

            try {
                $this->fields($stream, $fields, $deadline);
            } catch (Malformed $error) {
                $this->streamError($stream->id, ErrorCode::ProtocolError, $error, $deadline);
            }
        }
    }

    /** @param ?list<array{string, string}> $fields */
    private function fields(Stream $stream, ?array $fields, Deadline $deadline): void
    {
        if ($fields === null) {
            throw new Malformed(sprintf('the response header fields are larger than %d bytes', self::MAX_BLOCK));
        }

        if (count($fields) > self::MAX_FIELDS) {
            throw new Malformed(sprintf('the response has more than %d header fields', self::MAX_FIELDS));
        }

        if ($stream->sink instanceof BodySink) {
            if (!$this->blockEnds) {
                throw new Malformed('the response trailers do not end the stream');
            }

            ResponseFields::trailers($fields);
            $this->end($stream, $deadline);

            return;
        }

        [$status, $headers] = ResponseFields::check($fields);

        if ($status < 200) {
            if ($this->blockEnds) {
                throw new Malformed(sprintf('the stream ended with the informational status %d', $status));
            }

            return;
        }

        $stream->status = $status;
        $stream->fields = $headers;
        $stream->expected = self::contentLength($headers);

        try {
            $stream->sink = ($stream->sinkFor)($status, $headers);
        } catch (Malformed $error) {
            $this->streamError($stream->id, ErrorCode::Cancel, $error, $deadline);

            return;
        }

        if ($this->blockEnds) {
            $this->end($stream, $deadline);
        }
    }

    /** @param list<array{string, string}> $headers */
    private static function contentLength(array $headers): ?int
    {
        $values = [];

        foreach ($headers as [$name, $value]) {
            if ($name === 'content-length') {
                $values[] = $value;
            }
        }

        if ($values === []) {
            return null;
        }

        if (count(array_unique($values)) !== 1 || preg_match('/^[0-9]{1,18}$/', $values[0]) !== 1) {
            throw new Malformed(sprintf('the response has an invalid Content-Length: %s', implode(', ', $values)));
        }

        return (int) $values[0];
    }

    private static function bodiless(Stream $stream): bool
    {
        return $stream->head || $stream->status === 204 || $stream->status === 304;
    }

    private function end(Stream $stream, Deadline $deadline): void
    {
        if (!self::bodiless($stream) && $stream->expected !== null && $stream->expected !== $stream->received) {
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the response body has %d bytes, not the %d its Content-Length declares', $stream->received, $stream->expected)), $deadline);

            return;
        }

        $stream->ended = true;
    }

    private function onReset(Frame $frame): void
    {
        $this->opened($frame->stream);
        $stream = $this->stream($frame->stream);

        if ($stream instanceof Stream) {
            $code = Frames::parseRst($frame);
            $stream->answered = true;
            $stream->error = $code === ErrorCode::RefusedStream
                ? new Unprocessed('the server refused the HTTP/2 stream (REFUSED_STREAM) without processing the request')
                : new Failure(NetworkFailure::Closed, sprintf('the server reset the HTTP/2 stream with %s', $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code)), true);
        }
    }

    private function onSettings(Frame $frame, Deadline $deadline): void
    {
        $this->control();

        if ($frame->has(Frame::ACK)) {
            return;
        }

        foreach (Frames::parseSettings($frame) as $id => $value) {
            match (Setting::tryFrom($id)) {
                Setting::HeaderTableSize => $this->hpack->resize($value),
                Setting::EnablePush => $value > 1 ? throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_ENABLE_PUSH %d, which is neither 0 nor 1', $value)) : null,
                Setting::MaxConcurrentStreams => $this->limitTo($value),
                Setting::InitialWindowSize => $this->window($value),
                Setting::MaxFrameSize => $this->maxFrameSize = $value >= 16_384 && $value <= 16_777_215 ? $value : throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_MAX_FRAME_SIZE %d, outside 16384 to 16777215', $value)),
                default => null,
            };
        }

        $this->write($this->frames->encode(Frames::settings([], true)), $deadline);
    }

    private function limitTo(int $value): void
    {
        $this->maxStreams = $value;

        if ($this->onLimit instanceof Closure) {
            ($this->onLimit)();
        }
    }

    private function window(int $value): void
    {
        if ($value > self::MAX_WINDOW) {
            throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent SETTINGS_INITIAL_WINDOW_SIZE %d, above 2^31 - 1', $value));
        }

        $delta = $value - $this->initialWindow;
        $this->initialWindow = $value;

        foreach ($this->streams as $stream) {
            $stream->sendWindow += $delta;
        }
    }

    private function onPing(Frame $frame, Deadline $deadline): void
    {
        $this->control();

        if (!$frame->has(Frame::ACK)) {
            $this->write($this->frames->encode(Frames::ping($frame->payload, true)), $deadline);
        }
    }

    private function control(): void
    {
        $now = hrtime(true);

        if ($now - $this->controlSince > 1_000_000_000) {
            $this->controlSince = $now;
            $this->controlFrames = 0;
        }

        if (++$this->controlFrames > self::MAX_CONTROL_FRAMES) {
            throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent more than %d PING or SETTINGS frames in one second', self::MAX_CONTROL_FRAMES));
        }
    }

    private function onGoaway(Frame $frame): void
    {
        [$last, $code] = Frames::parseGoaway($frame);
        $this->lastStream = min($last, $this->lastStream ?? $last);
        $this->goaway = $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code);

        foreach ($this->streams as $stream) {
            if ($stream->id > $this->lastStream && $this->stream($stream->id) instanceof Stream) {
                $stream->error = $this->unprocessed();
            }
        }
    }

    private function unprocessed(): Unprocessed
    {
        return new Unprocessed(sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) before processing the request', $this->goaway));
    }

    private function onWindowUpdate(Frame $frame, Deadline $deadline): void
    {
        $increment = Frames::parseWindowUpdate($frame);

        if ($frame->stream === 0) {
            if ($increment === 0) {
                throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent a connection WINDOW_UPDATE of 0');
            }

            $this->sendWindow += $increment;

            if ($this->sendWindow > self::MAX_WINDOW) {
                throw new ProtocolError(ErrorCode::FlowControlError, 'the server raised the connection window above 2^31 - 1');
            }

            return;
        }

        $this->opened($frame->stream);
        $stream = $this->stream($frame->stream);

        if (!$stream instanceof Stream) {
            return;
        }

        $stream->sendWindow += $increment;

        if ($increment === 0) {
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent a WINDOW_UPDATE of 0 on stream %d', $stream->id)), $deadline);
        } elseif ($stream->sendWindow > self::MAX_WINDOW) {
            $this->streamError($stream->id, ErrorCode::FlowControlError, new Malformed(sprintf('the server raised the window of stream %d above 2^31 - 1', $stream->id)), $deadline);
        }
    }

    private function opened(int $id): void
    {
        if ($id >= $this->nextId || $id % 2 === 0) {
            throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a frame on stream %d, which the client never opened', $id));
        }
    }

    private function stream(int $id): ?Stream
    {
        $stream = $this->streams[$id] ?? null;

        return $stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable ? $stream : null;
    }

    private function streamError(int $id, ErrorCode $code, Throwable $error, Deadline $deadline): void
    {
        $stream = $this->streams[$id] ?? null;

        if ($stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable) {
            $stream->error = $error;
        }

        $this->write($this->frames->encode(Frames::rst($id, $code)), $deadline);
    }

    private function cancel(Stream $stream): void
    {
        if ($stream->id === 0 || $stream->ended || $stream->error instanceof Throwable) {
            return;
        }

        $stream->error = new Failure(NetworkFailure::Closed, 'the request was cancelled');

        if ($this->writing || !$this->connection->tryWrite($this->frames->encode(Frames::rst($stream->id, ErrorCode::Cancel)))) {
            $this->broken('the HTTP/2 connection broke while a request was being cancelled');
        }
    }

    private function broken(string $why, bool $dead = false): void
    {
        $this->open = false;
        $this->connection->reusable = false;

        foreach ($this->streams as $stream) {
            if (!$stream->ended && !$stream->error instanceof Throwable) {
                $stream->error = new Failure(NetworkFailure::Closed, $why, $stream->sent, $dead && !$stream->answered);
            }
        }
    }

    private function fail(ProtocolError $error): void
    {
        $this->broken(sprintf('the HTTP/2 connection closed after a protocol error: %s', $error->getMessage()));
        $this->connection->tryWrite($this->frames->encode(Frames::goaway(0, $error->error)));
    }
}
