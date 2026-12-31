<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

use Closure;
use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Fields\ResponseFields;
use PsrComponents\Http\Client\Internal\Http1\Malformed;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Hpack;
use PsrComponents\Http\Client\Internal\Http2\Hpack\HpackCodec;
use PsrComponents\Http\Client\Internal\Io\Budget;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Multiplexed;
use PsrComponents\Http\Client\Internal\Oversized;
use PsrComponents\Http\Client\Internal\Unprocessed;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

/**
 * @internal
 */
final class Session implements Multiplexed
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

    private const int MAX_CONTINUATIONS = 32;

    private const int RECENT_STREAMS = 100;

    private const int IDLE_READS = 16;

    private int $maxStreams = 100;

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

    private int $continuations = 0;

    /** @var array<int, int> */
    private array $closed = [];

    private string $outbox;

    private int $queued;

    private string $block = '';

    private bool $blockEnds = false;

    private ?int $lastStream = null;

    private ?int $maxHeaderList = null;

    private string $goaway = '';

    private int $controlSince = 0;

    private int $controlFrames = 0;

    private bool $reading = false;

    private bool $interrupted = false;

    private bool $flushing = false;

    private readonly Condition $waiters;

    private readonly Condition $flushed;

    public function __construct(
        private readonly Connection $connection,
        private readonly HpackCodec $hpack = new Hpack(),
        private readonly FrameCodec $frames = new Frames(),
        private readonly ?Closure $onLimit = null,
    ) {
        $this->outbox = self::PREFACE
            . $this->frames->encode(Frames::settings([
                Setting::HeaderTableSize->value => 4096,
                Setting::EnablePush->value => 0,
                Setting::InitialWindowSize->value => self::STREAM_WINDOW,
                Setting::MaxHeaderListSize->value => self::MAX_BLOCK,
            ]))
            . $this->frames->encode(Frames::windowUpdate(0, self::CONNECTION_WINDOW - self::DEFAULT_WINDOW));
        $this->queued = strlen($this->outbox);
        $this->waiters = new Condition();
        $this->flushed = new Condition();
    }

    /**
     * @param list<array{string, string}> $fields
     * @param Closure(): ?string $body
     * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     * @return array{int, list<array{string, string}>, BodySink}
     */
    #[Override]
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
            throw $stream->error instanceof Failure ? $stream->error : new Failure($failure->failure, $failure->getMessage(), $failure->sent ?? $stream->id > 0, $failure->stale, $failure);
        } finally {
            $this->cancel($stream);
            unset($this->streams[$stream->id]);
            $this->closed[$stream->id] = $stream->unacked;
            $this->closed = array_slice($this->closed, -self::RECENT_STREAMS, null, true);
        }
    }

    #[Override]
    public function streams(): int
    {
        return count($this->streams);
    }

    #[Override]
    public function limit(): int
    {
        return $this->maxStreams;
    }

    #[Override]
    public function draining(): bool
    {
        return $this->lastStream !== null;
    }

    #[Override]
    public function closed(): bool
    {
        return !$this->open;
    }

    #[Override]
    public function alive(): bool
    {
        try {
            for ($reads = 0; $this->open && $reads < self::IDLE_READS && ($data = $this->connection->available()) !== ''; ++$reads) {
                if ($data === null) {
                    $this->broken('the server closed the HTTP/2 connection');

                    break;
                }

                $this->feed($data);
            }
        } catch (ProtocolError $error) {
            $this->fail($error);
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
        if (!$this->open) {
            throw new Failure(NetworkFailure::Closed, 'the HTTP/2 connection closed before the request was sent', false, true);
        }

        if ($this->lastStream !== null) {
            throw $this->goingAway();
        }

        Oversized::check($fields, $this->maxHeaderList, 'SETTINGS_MAX_HEADER_LIST_SIZE');
        $stream->id = $this->nextId;
        $stream->sendWindow = $this->initialWindow;
        $stream->startsAt = $this->queued;
        $this->nextId += 2;
        $this->streams[$stream->id] = $stream;
        $out = '';

        foreach (Frames::headers($stream->id, $this->hpack->encode($fields), $end, $this->maxFrameSize) as $frame) {
            $out .= $this->frames->encode($frame);
        }

        $this->queue($out);

        if ($end && count($this->streams) > 1) {
            Task::pass();
        }

        $this->flush($deadline);
    }

    private function data(Stream $stream, string $bytes, bool $end, Deadline $deadline): bool
    {
        while ($bytes !== '') {
            $this->await(fn(): bool => $stream->ended || $stream->error instanceof Throwable || ($stream->sendWindow > 0 && $this->sendWindow > 0), $deadline);

            if ($stream->ended) {
                $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));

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
            $this->queue($this->frames->encode(Frames::data($stream->id, $piece, $end && $bytes === '')));
            $this->flush($deadline);
        }

        return true;
    }

    /** @param Closure(): bool $done */
    private function await(Closure $done, Deadline $deadline): void
    {
        while (!$done()) {
            $this->take($deadline);
        }
    }

    private function take(Deadline $deadline): void
    {
        if ($this->reading) {
            if (!$this->waiters->wait($deadline->remaining())) {
                throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
            }

            return;
        }

        $this->reading = true;

        try {
            $this->pump($deadline);
        } finally {
            $this->reading = false;
            $this->waiters->wakeAll();
        }
    }

    private function queue(string $bytes): void
    {
        $this->outbox .= $bytes;
        $this->queued += strlen($bytes);
    }

    private function reply(Frame $frame): void
    {
        $this->queue($this->frames->encode($frame));
        $this->nudge();
    }

    private function flush(Deadline $deadline): void
    {
        $until = $this->queued;

        try {
            while ($this->queued - strlen($this->outbox) < $until) {
                if ($this->flushing) {
                    if (!$this->flushed->wait($deadline->remaining())) {
                        throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
                    }

                    continue;
                }

                $this->flushing = true;

                try {
                    $this->connection->writeSome($this->outbox, $deadline);
                } finally {
                    $this->flushing = false;
                    $this->flushed->wakeAll();
                }
            }
        } catch (Failure $failure) {
            if ($failure->failure !== NetworkFailure::Timeout) {
                $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
            }

            throw $failure;
        }
    }

    private function nudge(): void
    {
        if ($this->flushing) {
            return;
        }

        try {
            $this->connection->drain($this->outbox);
        } catch (Failure) {
            $this->broken('the HTTP/2 connection broke while a frame was being sent', true);
        }
    }

    private function sent(Stream $stream): bool
    {
        return $stream->id > 0 && $this->queued - strlen($this->outbox) + $this->connection->uncounted > $stream->startsAt;
    }

    private function pump(Deadline $deadline): void
    {
        $this->nudge();

        if ($this->interrupted) {
            $this->feed('', true);

            return;
        }

        try {
            $data = $this->connection->read($deadline);
        } catch (Failure $failure) {
            if ($failure->failure === NetworkFailure::Closed) {
                $this->broken($failure->getMessage(), true);
            }

            throw $failure;
        }

        if ($data === '') {
            $this->broken('the server closed the HTTP/2 connection before the response was complete', true);

            return;
        }

        $this->feed($data, true);
    }

    private function feed(string $data, bool $paced = false): void
    {
        $this->buffer .= $data;
        $offset = 0;
        $this->interrupted = true;

        try {
            while (true) {
                if ($paced && $this->connection->budget->stored > Budget::BYTES) {
                    $this->connection->budget->pace();
                }

                try {
                    $frame = $this->frames->decode($this->buffer, $offset, self::RECEIVE_FRAME_SIZE);
                } catch (ProtocolError $error) {
                    if ($error->stream === null) {
                        throw $error;
                    }

                    $this->streamError($error->stream, $error->error, new Malformed($error->getMessage()));

                    continue;
                }

                if (!$frame instanceof Frame) {
                    $this->interrupted = false;

                    return;
                }

                $this->dispatch($frame);
            }
        } finally {
            $this->buffer = substr($this->buffer, $offset);
        }
    }

    private function dispatch(Frame $frame): void
    {
        if ($this->continuing !== null && ($frame->type !== FrameType::Continuation || $frame->stream !== $this->continuing)) {
            throw new ProtocolError(ErrorCode::ProtocolError, 'the server interrupted a header block with another frame');
        }

        match ($frame->type) {
            FrameType::Data => $this->onData($frame),
            FrameType::Headers => $this->onHeaders($frame),
            FrameType::Continuation => $this->onContinuation($frame),
            FrameType::RstStream => $this->onReset($frame),
            FrameType::Settings => $this->onSettings($frame),
            FrameType::Ping => $this->onPing($frame),
            FrameType::Goaway => $this->onGoaway($frame),
            FrameType::WindowUpdate => $this->onWindowUpdate($frame),
            FrameType::PushPromise => throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent PUSH_PROMISE, though push is disabled'),
            default => null,
        };
    }

    private function onData(Frame $frame): void
    {
        $this->opened($frame->stream);
        $length = strlen($frame->payload);
        $this->unacked += $length;

        if ($this->unacked >= self::CONNECTION_WINDOW / 2) {
            $this->reply(Frames::windowUpdate(0, $this->unacked));
            $this->unacked = 0;
        }

        if ($this->unackedOn($frame->stream, $length) > self::STREAM_WINDOW) {
            throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server sent more DATA on stream %d than its window of %d bytes allows', $frame->stream, self::STREAM_WINDOW));
        }

        $stream = $this->stream($frame->stream);

        if (!$stream instanceof Stream) {
            return;
        }

        $stream->answered = true;

        if (!$stream->sink instanceof BodySink) {
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed('the server sent DATA before the response headers'));

            return;
        }

        $bytes = Frames::unpad($frame);
        $stream->received += strlen($bytes);

        if ($bytes !== '' && self::bodiless($stream)) {
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent DATA with a %d response, which has no body', (int) $stream->status)));

            return;
        }

        $stored = false;

        try {
            $stream->sink->push($bytes);
            $stored = true;
        } catch (Malformed $error) {
            $stored = true;
            $this->streamError($stream->id, ErrorCode::Cancel, $error);

            return;
        } finally {
            if (!$stored) {
                $this->unstored($stream);
            }
        }

        if ($frame->has(Frame::END_STREAM)) {
            $this->end($stream);
        } elseif ($stream->unacked >= self::STREAM_WINDOW / 2) {
            $this->reply(Frames::windowUpdate($stream->id, $stream->unacked));
            $stream->unacked = 0;
        }
    }

    private function onHeaders(Frame $frame): void
    {
        $this->opened($frame->stream);
        $this->block = '';
        $this->continuations = 0;
        $this->blockEnds = $frame->has(Frame::END_STREAM);
        $this->append($frame, Frames::unpad($frame));
    }

    private function onContinuation(Frame $frame): void
    {
        if ($this->continuing === null) {
            throw new ProtocolError(ErrorCode::ProtocolError, 'the server sent CONTINUATION without a header block to continue');
        }

        if (++$this->continuations > self::MAX_CONTINUATIONS) {
            throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server split a header block over more than %d CONTINUATION frames', self::MAX_CONTINUATIONS));
        }

        $this->append($frame, $frame->payload);
    }

    private function append(Frame $frame, string $piece): void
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
                $this->fields($stream, $fields);
            } catch (Malformed $error) {
                $this->streamError($stream->id, ErrorCode::ProtocolError, $error);
            }
        }
    }

    /** @param ?list<array{string, string}> $fields */
    private function fields(Stream $stream, ?array $fields): void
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
            $this->end($stream);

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
        $stream->expected = ResponseFields::contentLength($headers);

        $opened = false;

        try {
            $stream->sink = ($stream->sinkFor)($status, $headers);
            $opened = true;
        } catch (Malformed $error) {
            $opened = true;
            $this->streamError($stream->id, ErrorCode::Cancel, $error);

            return;
        } finally {
            if (!$opened) {
                $this->unstored($stream);
            }
        }

        if ($this->blockEnds) {
            $this->end($stream);
        }
    }

    private static function bodiless(Stream $stream): bool
    {
        return $stream->head || $stream->status === 204 || $stream->status === 304;
    }

    private function end(Stream $stream): void
    {
        if (!self::bodiless($stream) && $stream->expected !== null && $stream->expected !== $stream->received) {
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the response body has %d bytes, not the %d its Content-Length declares', $stream->received, $stream->expected)));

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
            $begun = $stream->answered;
            $stream->answered = true;
            $stream->error = match (true) {
                $code !== ErrorCode::RefusedStream => new Failure(NetworkFailure::Closed, sprintf('the server reset the HTTP/2 stream with %s', $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code)), true),
                $begun => new Failure(NetworkFailure::Closed, 'the server reset the HTTP/2 stream with REFUSED_STREAM after it had begun to answer, so sending the request again may repeat its effect', true),
                default => new Unprocessed('the server refused the HTTP/2 stream (REFUSED_STREAM) without processing the request'),
            };
        }
    }

    private function onSettings(Frame $frame): void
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
                Setting::MaxHeaderListSize => $this->maxHeaderList = $value,
                Setting::MaxFrameSize => $this->maxFrameSize = $value >= 16_384 && $value <= 16_777_215 ? $value : throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent SETTINGS_MAX_FRAME_SIZE %d, outside 16384 to 16777215', $value)),
                default => null,
            };
        }

        $this->reply(Frames::settings([], true));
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
            if (($stream->sendWindow += $delta) > self::MAX_WINDOW) {
                throw new ProtocolError(ErrorCode::FlowControlError, sprintf('the server raised the window of stream %d above 2^31 - 1 with SETTINGS_INITIAL_WINDOW_SIZE', $stream->id));
            }
        }
    }

    private function onPing(Frame $frame): void
    {
        $this->control();

        if (!$frame->has(Frame::ACK)) {
            $this->reply(Frames::ping($frame->payload, true));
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
            throw new ProtocolError(ErrorCode::EnhanceYourCalm, sprintf('the server sent more than %d PING, SETTINGS or invalid stream frames in one second', self::MAX_CONTROL_FRAMES));
        }
    }

    private function onGoaway(Frame $frame): void
    {
        [$last, $code] = Frames::parseGoaway($frame);
        $this->lastStream = min($last, $this->lastStream ?? $last);
        $this->goaway = $code instanceof ErrorCode ? $code->label() : sprintf('error code 0x%x', $code);

        foreach ($this->streams as $stream) {
            if ($stream->id > $this->lastStream && $this->stream($stream->id) instanceof Stream) {
                $stream->error = $this->goingAway($stream->answered);
            }
        }
    }

    private function goingAway(bool $begun = false): Unprocessed|Failure
    {
        return $begun
            ? new Failure(NetworkFailure::Closed, sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect', $this->goaway), true)
            : new Unprocessed(sprintf('the server closed the HTTP/2 connection with %s (GOAWAY) before processing the request', $this->goaway));
    }

    private function onWindowUpdate(Frame $frame): void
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
            $this->streamError($stream->id, ErrorCode::ProtocolError, new Malformed(sprintf('the server sent a WINDOW_UPDATE of 0 on stream %d', $stream->id)));
        } elseif ($stream->sendWindow > self::MAX_WINDOW) {
            $this->streamError($stream->id, ErrorCode::FlowControlError, new Malformed(sprintf('the server raised the window of stream %d above 2^31 - 1', $stream->id)));
        }
    }

    private function unackedOn(int $id, int $length): int
    {
        if (isset($this->streams[$id])) {
            return $this->streams[$id]->unacked += $length;
        }

        return isset($this->closed[$id]) ? $this->closed[$id] += $length : 0;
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

    private function streamError(int $id, ErrorCode $code, Throwable $error): void
    {
        $this->control();
        $stream = $this->streams[$id] ?? null;

        if ($stream instanceof Stream && !$stream->ended && !$stream->error instanceof Throwable) {
            $stream->error = $error;
        }

        $this->reply(Frames::rst($id, $code));
    }

    private function unstored(Stream $stream): void
    {
        if (!$stream->ended && !$stream->error instanceof Throwable) {
            $stream->error = BodySink::interrupted();
            $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
        }
    }

    private function cancel(Stream $stream): void
    {
        if ($stream->id === 0 || $stream->ended || $stream->error instanceof Throwable) {
            return;
        }

        $stream->error = new Failure(NetworkFailure::Closed, 'the request was cancelled');
        $this->reply(Frames::rst($stream->id, ErrorCode::Cancel));
    }

    private function broken(string $why, bool $dead = false): void
    {
        $this->open = false;
        $this->connection->reusable = false;

        foreach ($this->streams as $stream) {
            if (!$stream->ended && !$stream->error instanceof Throwable) {
                $stream->error = new Failure(NetworkFailure::Closed, $why, $this->sent($stream), $dead && !$stream->answered);
            }
        }

        if ($dead) {
            $this->connection->close();
        }
    }

    private function fail(ProtocolError $error): void
    {
        $this->broken(sprintf('the HTTP/2 connection closed after a protocol error: %s', $error->getMessage()));
        $this->reply(Frames::goaway(0, $error->error));
    }
}
