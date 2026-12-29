<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use LogicException;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathChallenge;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;

/**
 * @internal
 */
final class Transfer
{
    public const int SEND_BUFFER = 1_048_576;

    private Streams $streams;

    private int $held = 0;

    /** @var array<int, true> */
    private array $active = [];

    /** @var array<int, int> */
    private array $stops = [];

    public function __construct(private readonly TransportParameters $local, private readonly PacketSpace $space, private readonly ConnectionIds $cids)
    {
        $this->streams = new Streams(Role::Client, $local, new TransportParameters());
    }

    public function establish(TransportParameters $peer): void
    {
        $this->streams = new Streams(Role::Client, $this->local, $peer);
    }

    public function openBidirectional(): ?int
    {
        return $this->opened($this->streams->openBidirectional());
    }

    public function availableBidirectional(): int
    {
        return $this->streams->availableBidirectional();
    }

    public function openUnidirectional(): ?int
    {
        return $this->opened($this->streams->openUnidirectional());
    }

    public function write(int $id, string $bytes, bool $fin): int
    {
        $stream = $this->sending($id);
        $written = 0;

        if ($stream instanceof SendStream) {
            $room = self::SEND_BUFFER - $this->held;
            $whole = \strlen($bytes) <= $room;
            $written = $stream->write($whole ? $bytes : substr($bytes, 0, $room), $fin && $whole);
            $this->held += $written;
        }

        $this->active[$id] = true;
        $this->flow();

        return $written;
    }

    public function writable(int $id): int
    {
        return min($this->sending($id)?->writable() ?? 0, self::SEND_BUFFER - $this->held);
    }

    public function read(int $id): string
    {
        $bytes = $this->receiving($id)?->read() ?? '';
        $this->flow();

        return $bytes;
    }

    public function finished(int $id): bool
    {
        return $this->streams->known($id) && ($this->receiving($id)?->finished() ?? true);
    }

    /**
     * @return list<int>
     */
    public function incoming(): array
    {
        return $this->streams->incoming();
    }

    public function resetReceived(int $id): ?int
    {
        return $this->receiving($id)?->resetCode();
    }

    public function resetFinalSize(int $id): ?int
    {
        return $this->receiving($id)?->resetFinalSize();
    }

    public function stopReceived(int $id): ?int
    {
        return $this->stops[$id] ?? null;
    }

    public function reset(int $id, int $code): void
    {
        $stream = $this->sending($id);

        if ($stream instanceof SendStream) {
            $held = $stream->unacknowledged();
            $this->queue($stream->reset($code));
            $this->held -= $held - $stream->unacknowledged();
        }

        $this->flow();
    }

    public function stop(int $id, int $code): void
    {
        $this->queue($this->receiving($id)?->stop($code));
        $this->flow();
    }

    public function frame(object $frame): void
    {
        if ($frame instanceof Stream) {
            $this->streams->connectionData($this->streams->receive($frame->streamId)?->data($frame) ?? 0);
        } elseif ($frame instanceof ResetStream) {
            $this->streams->connectionData($this->streams->receive($frame->streamId)?->reset($frame) ?? 0);
        } elseif ($frame instanceof StopSending) {
            $stream = $this->streams->send($frame->streamId);

            if ($stream instanceof SendStream) {
                $this->stops[$frame->streamId] ??= $frame->errorCode;
                $held = $stream->unacknowledged();
                $this->queue($stream->stopped($frame->errorCode));
                $this->held -= $held - $stream->unacknowledged();
            }
        } elseif ($frame instanceof MaxData) {
            $this->streams->maxData($frame);
        } elseif ($frame instanceof MaxStreamData) {
            $this->streams->send($frame->streamId)?->credit($frame->maximum);
        } elseif ($frame instanceof MaxStreams) {
            $this->streams->maxStreams($frame);
        } elseif ($frame instanceof StreamDataBlocked) {
            $this->streams->receive($frame->streamId);
        } elseif ($frame instanceof NewConnectionId) {
            $this->queue(...$this->cids->add($frame));
        } elseif ($frame instanceof PathChallenge) {
            $this->queue(new PathResponse($frame->data));
        }
    }

    public function acked(object $frame): void
    {
        if ($frame instanceof Stream) {
            $stream = $this->streams->send($frame->streamId);

            if ($stream instanceof SendStream) {
                $held = $stream->unacknowledged();
                $stream->acked($frame->offset, \strlen($frame->data), $frame->fin);
                $this->held -= $held - $stream->unacknowledged();
            }
        } elseif ($frame instanceof ResetStream) {
            $this->streams->send($frame->streamId)?->resetAcknowledged();
        } elseif ($frame instanceof StopSending) {
            $this->streams->receive($frame->streamId)?->stopAcknowledged();
        } elseif ($frame instanceof RetireConnectionId) {
            $this->cids->retirementAcked($frame->sequence);
        }
    }

    public function lost(object $frame): void
    {
        if ($frame instanceof Stream) {
            $this->streams->send($frame->streamId)?->lost($frame->offset, \strlen($frame->data), $frame->fin);
            $this->active = [$frame->streamId => true] + $this->active;
        } elseif ($frame instanceof MaxData || $frame instanceof MaxStreamData || $frame instanceof MaxStreams) {
            $this->queue($this->streams->current($frame));
        } elseif ($frame instanceof ResetStream) {
            $this->queue($this->streams->send($frame->streamId)?->lostReset());
        } elseif ($frame instanceof StopSending) {
            $this->queue($this->streams->receive($frame->streamId)?->lostStop());
        } elseif (!$frame instanceof Ack && !$frame instanceof PathResponse) {
            $this->queue($frame);
        }
    }

    public function nextStream(int $room): ?Stream
    {
        foreach (array_keys($this->active) as $id) {
            unset($this->active[$id]);
            $frame = $this->streams->send($id)?->next($room);

            if ($frame instanceof Stream) {
                $this->active[$id] = true;

                return $frame;
            }
        }

        return null;
    }

    public function flow(): void
    {
        foreach ([...$this->streams->updates(), ...$this->streams->blocked()] as $frame) {
            $this->queue($frame);
        }

        $this->forgetStops();
    }

    private function forgetStops(): void
    {
        foreach (array_keys($this->stops) as $id) {
            if (!$this->streams->holds($id)) {
                unset($this->stops[$id]);
            }
        }
    }

    private function sending(int $id): ?SendStream
    {
        try {
            if ($this->streams->known($id)) {
                return $this->streams->send($id);
            }
        } catch (ProtocolError) {
        }

        throw new LogicException(\sprintf('Stream %d is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.', $id));
    }

    private function receiving(int $id): ?ReceiveStream
    {
        try {
            return $this->streams->known($id) ? $this->streams->receive($id) : null;
        } catch (ProtocolError $e) {
            throw new LogicException(\sprintf('Stream %d is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.', $id), previous: $e);
        }
    }

    private function opened(?int $id): ?int
    {
        $this->flow();

        return $id;
    }

    private function queue(?object ...$frames): void
    {
        foreach ($frames as $frame) {
            if ($frame !== null) {
                $this->space->queue($frame);
            }
        }
    }
}
