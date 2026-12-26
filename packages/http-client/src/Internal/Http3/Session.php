<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

use Closure;
use Fiber;
use LogicException;
use Override;
use PsrComponents\Async\Condition;
use PsrComponents\Async\Runtime;
use PsrComponents\Http\Client\Internal\BodySink;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Multiplexed;
use PsrComponents\Http\Client\Internal\Oversized;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Internal\Unprocessed;
use PsrComponents\Http\Client\NetworkFailure;
use Throwable;

/**
 * @internal
 */
final class Session implements Multiplexed
{
    private bool $open = true;

    /** @var array<int, RequestStream> */
    private array $requests = [];

    /** @var array<int, RequestStream> */
    private array $writers = [];

    private readonly PeerStreams $peers;

    private string $preface;

    private ?int $control = null;

    private int $credit;

    /**
     * @psalm-var Fiber|null
     * @phpstan-var Fiber<mixed, mixed, mixed, mixed>|null
     */
    private ?Fiber $pumping = null;

    private int $passed = 0;

    /**
     * @psalm-var array<int, Fiber>
     * @phpstan-var array<int, Fiber<mixed, mixed, mixed, mixed>>
     */
    private array $parked = [];

    private bool $reading = false;

    private bool $stale = false;

    private readonly Condition $waiters;

    private readonly Condition $kick;

    public function __construct(
        private readonly QuicConnection $quic,
        private readonly Encoder $encoder = new Encoder(),
        private readonly Decoder $decoder = new Decoder(),
        private readonly ?Closure $onLimit = null,
        ?Condition $kick = null,
    ) {
        $this->waiters = new Condition();
        $this->kick = $kick ?? new Condition();
        $this->peers = new PeerStreams($quic);
        $this->preface = VarInt::encode(PeerStreams::CONTROL) . Frames::settings([Setting::MAX_FIELD_SECTION_SIZE => $decoder->maxSize]);
        $this->credit = $quic->availableBidirectional();
        $this->settle();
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
        $stream = new RequestStream($head, $sinkFor, $this->decoder);

        try {
            $this->open($stream, $fields, $deadline);
            $this->upload($stream, $fields, $body, $deadline);
            $this->await(static fn(): bool => !$stream->open(), $deadline);
            $result = $stream->result();
            $this->quietly(fn() => $this->conclude($stream, ErrorCode::NoError));

            return $result;
        } catch (Throwable $error) {
            $this->quietly(function () use ($stream): void {
                if ($stream->id >= 0 && $stream->open() && !$this->closed()) {
                    $this->abandon($stream, ErrorCode::RequestCancelled);
                }

                $this->conclude($stream, ErrorCode::RequestCancelled);
            });

            if ($error instanceof Failure && $error->sent === null) {
                $error = new Failure($error->failure, $error->failure === NetworkFailure::Timeout ? 'the timeout passed' : $error->getMessage(), $stream->written > 0, $error->stale, $error);
            }

            throw $error;
        } finally {
            unset($this->requests[$stream->id]);
            $this->quic->keepAlive($this->requests !== []);
            $this->drive();

            if (Runtime::running()) {
                $this->interrupt();
            } elseif ($this->pumping instanceof Fiber) {
                Loop::running()->interrupt($this->pumping);
            }
        }
    }

    #[Override]
    public function streams(): int
    {
        return count($this->requests);
    }

    #[Override]
    public function limit(): int
    {
        return $this->closed() ? 0 : count($this->requests) + $this->quic->availableBidirectional();
    }

    #[Override]
    public function draining(): bool
    {
        return $this->peers->goaway() !== null;
    }

    #[Override]
    public function closed(): bool
    {
        return !$this->open || $this->quic->closed();
    }

    #[Override]
    public function alive(): bool
    {
        $this->drive();

        return !$this->closed() && !$this->draining();
    }

    private function drive(): void
    {
        try {
            if (!$this->closed()) {
                $this->guarded(function (): void {
                    $this->quic->process();
                    $this->pass();
                });
            }
        } catch (Failure $failure) {
            $this->broken($failure);
        }
    }

    /** @param list<array{string, string}> $fields */
    private function open(RequestStream $stream, array $fields, Deadline $deadline): void
    {
        $this->await(fn(): bool => $this->closed() || $this->draining() || $this->quic->availableBidirectional() > 0, $deadline);

        if ($this->closed()) {
            throw new Failure(NetworkFailure::Closed, 'the HTTP/3 connection closed before the request was sent', false, true);
        }

        if ($this->draining()) {
            throw self::goingAway();
        }

        Oversized::check($fields, $this->peers->maxFieldSection, 'SETTINGS_MAX_FIELD_SECTION_SIZE');
        $stream->opened($this->quic->openBidirectional() ?? throw new LogicException('QUIC granted no bidirectional stream despite reporting credit.'));
        $this->stale = true;
        $this->requests[$stream->id] = $stream;
        $this->quic->keepAlive(true);
        --$this->credit;
    }

    /**
     * @param list<array{string, string}> $fields
     * @param Closure(): ?string $body
     */
    private function upload(RequestStream $stream, array $fields, Closure $body, Deadline $deadline): void
    {
        $pending = $body();
        $this->write($stream, Frames::encode(FrameType::HEADERS, $this->encoder->encode($fields)), $pending === null, $deadline);

        while ($pending !== null && $stream->uploading()) {
            $next = $body();
            $this->write($stream, Frames::encode(FrameType::DATA, $pending), $next === null, $deadline);
            $pending = $next;
        }
    }

    private function write(RequestStream $stream, string $bytes, bool $fin, Deadline $deadline): void
    {
        try {
            while ($stream->uploading()) {
                if ($this->turn($stream)) {
                    $written = $this->quic->write($stream->id, $bytes, $fin);
                    $this->stale = true;
                    $stream->wrote($written);
                    $bytes = substr($bytes, $written);

                    if ($bytes === '') {
                        if ($fin) {
                            $stream->closeSending();
                        }

                        return;
                    }

                    $this->leave($stream);
                }

                $this->writers[$stream->id] ??= $stream;
                $this->await(fn(): bool => !$stream->uploading() || ($this->turn($stream) && $this->quic->writable($stream->id) > 0), $deadline);
            }
        } finally {
            $this->leave($stream);
        }
    }

    private function turn(RequestStream $stream): bool
    {
        foreach ($this->writers as $id => $waiting) {
            if ($id === $stream->id) {
                return true;
            }

            if ($waiting->uploading() && $this->quic->writable($id) > 0) {
                return false;
            }
        }

        return true;
    }

    private function leave(RequestStream $stream): void
    {
        if (!isset($this->writers[$stream->id])) {
            return;
        }

        unset($this->writers[$stream->id]);
        $this->wake();

        if (Runtime::running()) {
            $this->interrupt();
        } elseif ($this->pumping instanceof Fiber && $this->pumping !== Fiber::getCurrent()) {
            Loop::running()->interrupt($this->pumping);
        }
    }

    /** @param Closure(): bool $done */
    private function await(Closure $done, Deadline $deadline): void
    {
        if (Runtime::running()) {
            while (!$done()) {
                $this->take($done, $deadline);
            }

            return;
        }

        while (!$done()) {
            if ($this->pumping instanceof Fiber) {
                $this->park($deadline);

                continue;
            }

            $this->pumping = Fiber::getCurrent();

            try {
                $this->guarded(fn() => Driver::until($this->quic, function () use ($done): bool {
                    $this->pass();

                    return $done();
                }, $deadline));
            } finally {
                $this->pumping = null;
                $this->wake();
            }
        }
    }

    /** @param Closure(): bool $done */
    private function take(Closure $done, Deadline $deadline): void
    {
        if ($this->reading) {
            if ($this->stale) {
                $this->stale = false;
                $this->kick->wake();
            }

            if (!$this->waiters->wait($deadline->remaining())) {
                throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
            }

            return;
        }

        $this->reading = true;

        try {
            $this->guarded(fn() => Driver::until($this->quic, function () use ($done): bool {
                $this->pass();
                $this->stale = false;

                return $done();
            }, $deadline, $this->kick));
        } finally {
            $this->reading = false;
            $this->waiters->wakeAll();
        }
    }

    private function interrupt(): void
    {
        if ($this->reading) {
            $this->kick->wake();
        }
    }

    /** @param Closure(): void $cleanup */
    private function quietly(Closure $cleanup): void
    {
        try {
            $cleanup();
        } catch (Failure) {
        }
    }

    /** @param Closure(): void $run */
    private function guarded(Closure $run): void
    {
        try {
            $run();
        } catch (ProtocolError $error) {
            $this->fail($error);
        } catch (Failure $failure) {
            if (!$this->quic->closed()) {
                throw $failure;
            }

            $this->broken($failure);
        }
    }

    private function park(Deadline $deadline): void
    {
        $fiber = Fiber::getCurrent() ?? throw new LogicException('An HTTP/3 stream waits only inside Loop::run().');
        $id = spl_object_id($fiber);
        $this->parked[$id] = $fiber;

        $timer = $this->closed() ? null : $this->quic->nextTimer();
        $due = $timer === null ? null : hrtime(true) + (int) ($timer * 1e9);

        try {
            $woken = Loop::running()->park($timer === null ? $deadline : $deadline->earlier(Deadline::in($timer)));
        } finally {
            unset($this->parked[$id]);
        }

        if ($woken) {
            return;
        }

        if ($deadline->passed()) {
            throw new Failure(NetworkFailure::Timeout, 'the timeout passed');
        }

        if ($due !== null && $this->passed >= $due) {
            return;
        }

        $this->drive();

        if ($this->pumping instanceof Fiber) {
            Loop::running()->interrupt($this->pumping);
        }
    }

    private function wake(): void
    {
        foreach ($this->parked as $fiber) {
            Loop::running()->wake($fiber);
        }
    }

    private function pass(): void
    {
        $this->passed = hrtime(true);
        $this->settle();

        if ($this->control !== null && $this->quic->stopReceived($this->control) !== null) {
            throw new ProtocolError(ErrorCode::ClosedCriticalStream, "the server sent STOP_SENDING on this client's control stream, which must stay open as long as the connection");
        }

        $this->peers->read();
        $goaway = $this->peers->goaway();

        foreach ($this->requests as $stream) {
            if ($stream->open()) {
                $this->receive($stream);
            }

            if ($stream->open() && $goaway !== null && $stream->id >= $goaway) {
                $stream->fail(self::goingAway($stream->begun()));
                $this->abandon($stream, ErrorCode::RequestCancelled);
            }
        }

        $this->wake();
        $this->waiters->wakeAll();
        $available = $this->quic->availableBidirectional();

        if ($available > $this->credit && $this->onLimit instanceof Closure) {
            ($this->onLimit)();
        }

        $this->credit = $available;
    }

    private function settle(): void
    {
        if ($this->preface === '') {
            return;
        }

        $this->control ??= $this->quic->openUnidirectional();
        $this->stale = true;

        if ($this->control !== null) {
            $this->preface = substr($this->preface, $this->quic->write($this->control, $this->preface));
        }
    }

    private function receive(RequestStream $stream): void
    {
        $reset = $this->quic->resetReceived($stream->id);

        if ($reset !== null) {
            $stream->fail(self::refused($reset, $stream->begun() || ($this->quic->resetFinalSize($stream->id) ?? 0) > 0));

            return;
        }

        if ($this->quic->stopReceived($stream->id) !== null) {
            $stream->stoppedByServer();
        }

        $code = $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));

        if ($code instanceof ErrorCode) {
            $this->abandon($stream, $code);
        }
    }

    private static function refused(int $code, bool $begun): Unprocessed|Failure
    {
        if ($code === ErrorCode::RequestRejected->value) {
            return $begun
                ? new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s after it had begun to answer, so sending the request again may repeat its effect', ErrorCode::describe($code)), true)
                : new Unprocessed(sprintf('the server refused the request with %s before processing it', ErrorCode::describe($code)));
        }

        return new Failure(NetworkFailure::Closed, sprintf('the server reset the request stream with %s. Retry the request; if it keeps happening, report it to the server operator.', ErrorCode::describe($code)), true);
    }

    private static function goingAway(bool $begun = false): Unprocessed|Failure
    {
        return $begun
            ? new Failure(NetworkFailure::Closed, 'the server is closing the HTTP/3 connection (GOAWAY) and abandoned this request after it had begun to answer, so sending the request again may repeat its effect', true)
            : new Unprocessed('the server is closing the HTTP/3 connection (GOAWAY) before processing the request');
    }

    private function abandon(RequestStream $stream, ErrorCode $code): void
    {
        $this->quic->stop($stream->id, $code->value);
        $this->quic->reset($stream->id, $code->value);
        $this->stale = true;
        $stream->closeSending();
    }

    private function conclude(RequestStream $stream, ErrorCode $code): void
    {
        if ($stream->id >= 0 && !$stream->sendClosed && !$this->closed() && $this->quic->stopReceived($stream->id) === null) {
            $this->quic->reset($stream->id, $code->value);
            $this->stale = true;
            $stream->closeSending();
        }
    }

    private function fail(ProtocolError $error): void
    {
        $broke = new ProtocolError($error->error, sprintf('the server broke HTTP/3: %s, so this client closed the connection with %s', lcfirst(rtrim($error->getMessage(), '.')), ErrorCode::describe($error->error->value)));
        $this->open = false;

        foreach ($this->requests as $stream) {
            if ($stream->open()) {
                $stream->fail($broke);
            }
        }

        $this->kick->wake();
        $this->quic->close($error->error->value, $error->getMessage());
    }

    private function broken(Failure $failure): void
    {
        $this->open = false;

        foreach ($this->requests as $stream) {
            $this->salvage($stream);

            if ($stream->open()) {
                $stream->fail(new Failure($failure->failure, $failure->getMessage(), $stream->written > 0, !$stream->answered(), $failure));
            }
        }
    }

    private function salvage(RequestStream $stream): void
    {
        try {
            if ($stream->open()) {
                $stream->receive($this->quic->read($stream->id), $this->quic->finished($stream->id));
            }
        } catch (Failure|ProtocolError) {
        }
    }
}
