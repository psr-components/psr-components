<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

use PsrComponents\Http\Client\Internal\Http3\Qpack\DecoderInstructions;
use PsrComponents\Http\Client\Internal\Http3\Qpack\EncoderInstructions;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final class PeerStreams
{
    public const int CONTROL = 0x00;

    public const int PUSH = 0x01;

    public const int ENCODER = 0x02;

    public const int DECODER = 0x03;

    public const int MAX_CONTROL_FRAME = 4_096;

    private const array NAMES = [self::CONTROL => 'control', self::ENCODER => 'QPACK encoder', self::DECODER => 'QPACK decoder'];

    /** @var array<int, string> */
    private array $untyped = [];

    /** @var array<int, int> */
    private array $critical = [];

    private ?string $head = '';

    private bool $settled = false;

    private ?int $goaway = null;

    public private(set) ?int $maxFieldSection = null;

    private readonly FrameReader $frames;

    private readonly EncoderInstructions $encoder;

    private readonly DecoderInstructions $decoder;

    public function __construct(private readonly QuicConnection $quic)
    {
        $this->frames = new FrameReader(self::MAX_CONTROL_FRAME);
        $this->encoder = new EncoderInstructions();
        $this->decoder = new DecoderInstructions();
    }

    public function goaway(): ?int
    {
        return $this->goaway;
    }

    public function read(): void
    {
        foreach ($this->quic->incoming() as $id) {
            $this->untyped[$id] = '';
        }

        foreach ($this->untyped as $id => $buffer) {
            $this->untyped[$id] = $buffer .= $this->quic->read($id);
            $offset = 0;
            $type = VarInt::read($buffer, $offset);

            if ($type !== null || $this->quic->finished($id)) {
                unset($this->untyped[$id]);
            }

            if ($type !== null) {
                $this->typed($id, $type, substr($buffer, $offset));
            }
        }

        foreach ($this->critical as $id => $type) {
            $closed = $this->quic->resetReceived($id) !== null;
            $this->deliver($type, $this->quic->read($id));

            if ($closed || $this->quic->finished($id)) {
                throw new ProtocolError(ErrorCode::ClosedCriticalStream, sprintf('the server closed its %s stream, which must stay open as long as the connection', self::NAMES[$type]));
            }
        }
    }

    private function typed(int $id, int $type, string $bytes): void
    {
        if ($type === self::PUSH) {
            throw new ProtocolError(ErrorCode::IdError, 'the server opened a push stream, though this client allowed no pushes');
        }

        if (!isset(self::NAMES[$type])) {
            $this->quic->stop($id, ErrorCode::StreamCreationError->value);

            return;
        }

        if (in_array($type, $this->critical, true)) {
            throw new ProtocolError(ErrorCode::StreamCreationError, sprintf('the server opened a second %s stream; HTTP/3 allows one', self::NAMES[$type]));
        }

        $this->critical[$id] = $type;
        $this->deliver($type, $bytes);
    }

    private function deliver(int $type, string $bytes): void
    {
        match ($type) {
            self::CONTROL => $this->control($bytes),
            self::ENCODER => $this->encoder->feed($bytes),
            default => $this->decoder->feed($bytes),
        };
    }

    private function control(string $bytes): void
    {
        if ($this->head !== null) {
            $bytes = $this->head .= $bytes;
            $offset = 0;
            $type = VarInt::read($bytes, $offset);

            if ($type === null) {
                return;
            }

            if ($type !== FrameType::SETTINGS) {
                throw new ProtocolError(ErrorCode::MissingSettings, sprintf('the server began its control stream with frame type 0x%x instead of SETTINGS', $type));
            }

            $this->head = null;
        }

        $this->frames->push($bytes);

        while (($frame = $this->frames->next()) instanceof Frame) {
            $this->frame($frame);
        }
    }

    private function frame(Frame $frame): void
    {
        if (!$this->settled) {
            $this->maxFieldSection = Frames::parseSettings($frame->payload)[Setting::MAX_FIELD_SECTION_SIZE] ?? null;
            $this->settled = true;

            return;
        }

        match ($frame->type) {
            FrameType::GOAWAY => $this->goingAway(Frames::parseGoaway($frame->payload)),
            FrameType::CANCEL_PUSH => throw new ProtocolError(ErrorCode::IdError, 'the server sent CANCEL_PUSH, though this client allowed no pushes'),
            default => throw new ProtocolError(ErrorCode::FrameUnexpected, sprintf('the server sent frame type 0x%x on its control stream, where HTTP/3 forbids it', $frame->type)),
        };
    }

    private function goingAway(int $id): void
    {
        if ($id % 4 !== 0) {
            throw new ProtocolError(ErrorCode::IdError, sprintf('the server sent GOAWAY with stream ID %d, which is not a client-initiated bidirectional stream', $id));
        }

        if ($this->goaway !== null && $id > $this->goaway) {
            throw new ProtocolError(ErrorCode::IdError, sprintf('the server raised its GOAWAY stream ID from %d to %d; it may only lower it', $this->goaway, $id));
        }

        $this->goaway = $id;
    }
}
