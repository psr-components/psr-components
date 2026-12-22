<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\DataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamsBlocked;

/**
 * @internal
 */
final class Streams
{
    private const int BIDI = 0;

    private const int UNI = 1;

    private readonly FlowCredit $sendData;

    private readonly FlowCredit $receiveData;

    /** @var array{FlowCredit, FlowCredit} */
    private readonly array $opening;

    /** @var array{FlowCredit, FlowCredit} */
    private readonly array $accepting;

    /** @var array{int, int} */
    private array $closed = [0, 0];

    private int $retired = 0;

    /** @var array<int, SendStream> */
    private array $sends = [];

    /** @var array<int, ReceiveStream> */
    private array $receives = [];

    /** @var list<int> */
    private array $incoming = [];

    public function __construct(private readonly Role $role, private readonly TransportParameters $local, private readonly TransportParameters $peer)
    {
        $this->sendData = new FlowCredit($peer->initialMaxData);
        $this->receiveData = new FlowCredit($local->initialMaxData);
        $this->opening = [new FlowCredit($peer->initialMaxStreamsBidi), new FlowCredit($peer->initialMaxStreamsUni)];
        $this->accepting = [new FlowCredit($local->initialMaxStreamsBidi), new FlowCredit($local->initialMaxStreamsUni)];
    }

    public function openBidirectional(): ?int
    {
        return $this->open(self::BIDI);
    }

    public function availableBidirectional(): int
    {
        return $this->opening[self::BIDI]->available();
    }

    public function openUnidirectional(): ?int
    {
        return $this->open(self::UNI);
    }

    public function send(int $id): ?SendStream
    {
        if ($this->role->initiated($id)) {
            $this->opened($id);
        } elseif (self::UNI === self::type($id)) {
            throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent MAX_STREAM_DATA or STOP_SENDING for stream %d, which only the peer sends on; close the connection.', $id));
        } else {
            $this->accept($id);
        }

        return $this->sends[$id] ?? null;
    }

    public function receive(int $id): ?ReceiveStream
    {
        if (!$this->role->initiated($id)) {
            $this->accept($id);
        } elseif (self::UNI === self::type($id)) {
            throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent STREAM, RESET_STREAM or STREAM_DATA_BLOCKED for stream %d, which only we send on; close the connection.', $id));
        } else {
            $this->opened($id);
        }

        return $this->receives[$id] ?? null;
    }

    /**
     * @return list<int>
     */
    public function incoming(): array
    {
        $incoming = $this->incoming;
        $this->incoming = [];

        return $incoming;
    }

    public function holds(int $id): bool
    {
        return isset($this->sends[$id]) || isset($this->receives[$id]);
    }

    public function maxData(MaxData $frame): void
    {
        $this->sendData->raise($frame->maximum);
    }

    public function maxStreams(MaxStreams $frame): void
    {
        $this->opening[$frame->bidi ? self::BIDI : self::UNI]->raise($frame->maximum);
    }

    public function connectionData(int $bytes): void
    {
        if ($bytes > $this->receiveData->available()) {
            throw new ProtocolError(TransportError::FlowControlError, \sprintf('The peer sent stream data past the MAX_DATA %d we advertised; close the connection.', $this->receiveData->limit()));
        }

        $this->receiveData->consume($bytes);
    }

    /**
     * @return list<MaxData|MaxStreamData|MaxStreams>
     */
    public function updates(): array
    {
        $frames = [];
        $consumed = $this->retired;

        foreach ($this->receives as $stream) {
            $frame = $stream->update();
            if (null !== $frame) {
                $frames[] = $frame;
            }
            $consumed += $stream->consumed();
        }

        $maximum = $this->receiveData->advance($consumed, $this->local->initialMaxData);
        if (null !== $maximum) {
            $frames[] = new MaxData($maximum);
        }

        $this->release();

        foreach ([self::BIDI => $this->local->initialMaxStreamsBidi, self::UNI => $this->local->initialMaxStreamsUni] as $type => $initial) {
            $maximum = $this->accepting[$type]->advance($this->closed[$type], $initial);
            if (null !== $maximum) {
                $frames[] = new MaxStreams($maximum, self::BIDI === $type);
            }
        }

        return $frames;
    }

    public function known(int $id): bool
    {
        return $this->role->initiated($id) || $id >> 2 < $this->accepting[self::type($id)]->used();
    }

    public function current(MaxData|MaxStreamData|MaxStreams $frame): MaxData|MaxStreamData|MaxStreams|null
    {
        return match (true) {
            $frame instanceof MaxData => new MaxData($this->receiveData->limit()),
            $frame instanceof MaxStreams => new MaxStreams($this->accepting[$frame->bidi ? self::BIDI : self::UNI]->limit(), $frame->bidi),
            default => ($this->receives[$frame->streamId] ?? null)?->maximum(),
        };
    }

    /**
     * @return list<DataBlocked|StreamDataBlocked|StreamsBlocked>
     */
    public function blocked(): array
    {
        $frames = [];

        $limit = $this->sendData->blocked();
        if (null !== $limit) {
            $frames[] = new DataBlocked($limit);
        }

        foreach ($this->sends as $stream) {
            $frame = $stream->blocked();
            if (null !== $frame) {
                $frames[] = $frame;
            }
        }

        foreach ([self::BIDI, self::UNI] as $type) {
            $limit = $this->opening[$type]->blocked();
            if (null !== $limit) {
                $frames[] = new StreamsBlocked($limit, self::BIDI === $type);
            }
        }

        return $frames;
    }

    private function open(int $type): ?int
    {
        $credit = $this->opening[$type];

        if (0 === $credit->want(1)) {
            return null;
        }

        $id = $credit->used() << 2 | $type << 1 | $this->role->value;
        $credit->consume(1);
        $this->create($id);

        return $id;
    }

    private function accept(int $id): void
    {
        $type = self::type($id);
        $credit = $this->accepting[$type];

        if ($id >> 2 >= $credit->limit()) {
            throw new ProtocolError(TransportError::StreamLimitError, \sprintf('The peer opened stream %d, beyond the %d %s streams we allow; close the connection.', $id, $credit->limit(), self::BIDI === $type ? 'bidirectional' : 'unidirectional'));
        }

        for ($index = $credit->used(); $index <= $id >> 2; ++$index) {
            $opened = $index << 2 | $type << 1 | ($id & 1);
            $credit->consume(1);
            $this->create($opened);
            $this->incoming[] = $opened;
        }
    }

    private function opened(int $id): void
    {
        if ($id >> 2 >= $this->opening[self::type($id)]->used()) {
            throw new ProtocolError(TransportError::StreamStateError, \sprintf('The peer sent a frame for stream %d, which we have not opened; close the connection.', $id));
        }
    }

    private function create(int $id): void
    {
        $local = $this->role->initiated($id);

        if (self::UNI === self::type($id)) {
            if ($local) {
                $this->sends[$id] = new SendStream($id, $this->peer->initialMaxStreamDataUni, $this->sendData);
            } else {
                $this->receives[$id] = new ReceiveStream($id, $this->local->initialMaxStreamDataUni);
            }

            return;
        }

        $this->sends[$id] = new SendStream($id, $local ? $this->peer->initialMaxStreamDataBidiRemote : $this->peer->initialMaxStreamDataBidiLocal, $this->sendData);
        $this->receives[$id] = new ReceiveStream($id, $local ? $this->local->initialMaxStreamDataBidiLocal : $this->local->initialMaxStreamDataBidiRemote);
    }

    private function release(): void
    {
        foreach (array_keys($this->sends + $this->receives) as $id) {
            $send = $this->sends[$id] ?? null;
            $receive = $this->receives[$id] ?? null;

            if (($send !== null && !$send->done()) || ($receive !== null && !$receive->done())) {
                continue;
            }

            $this->retired += $receive?->consumed() ?? 0;
            unset($this->sends[$id], $this->receives[$id]);

            if (!$this->role->initiated($id)) {
                ++$this->closed[self::type($id)];
            }
        }
    }

    /**
     * @return 0|1
     */
    private static function type(int $id): int
    {
        return $id >> 1 & 1;
    }
}
