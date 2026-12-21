<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use LogicException;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\DataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\NewToken;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathChallenge;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamDataBlocked;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StreamsBlocked;
use PsrComponents\Http\Client\Internal\Quic\VarInt;

/**
 * @internal
 */
final class FrameCodec
{
    private const int MAX_STREAM_COUNT = 1 << 60;

    private const int MAX_CONNECTION_ID_LENGTH = 20;

    private const int HIGHEST_FRAME_TYPE = 0x1e;

    private const array HANDSHAKE_FRAME_TYPES = [0x00, 0x01, 0x02, 0x03, 0x06, 0x1c];

    /**
     * @return list<object>
     */
    public static function parse(string $payload, PacketType $type): array
    {
        $restricted = match ($type) {
            PacketType::Initial, PacketType::Handshake => true,
            PacketType::OneRtt => false,
            default => throw new LogicException(sprintf('%s packets carry no frames this client processes; do not pass them to FrameCodec::parse().', $type->name)),
        };

        if ($payload === '') {
            throw new ProtocolError(TransportError::ProtocolViolation, 'The packet carried no frames; close the connection with PROTOCOL_VIOLATION.');
        }

        $buffer = new Buffer($payload);
        $frames = [];

        while (!$buffer->done()) {
            $frames[] = self::frame($buffer, $payload, $restricted);
        }

        return $frames;
    }

    public static function encode(object $frame): string
    {
        return match (true) {
            $frame instanceof Padding => "\x00",
            $frame instanceof Ping => "\x01",
            $frame instanceof Ack => self::encodeAck($frame),
            $frame instanceof ResetStream => "\x04" . VarInt::encode($frame->streamId) . VarInt::encode($frame->errorCode) . VarInt::encode($frame->finalSize),
            $frame instanceof StopSending => "\x05" . VarInt::encode($frame->streamId) . VarInt::encode($frame->errorCode),
            $frame instanceof Crypto => "\x06" . VarInt::encode($frame->offset) . Wire::vector($frame->data),
            $frame instanceof NewToken => "\x07" . Wire::vector($frame->token),
            $frame instanceof Stream => chr(0x0a | ($frame->offset > 0 ? 0x04 : 0) | ($frame->fin ? 0x01 : 0)) . VarInt::encode($frame->streamId) . ($frame->offset > 0 ? VarInt::encode($frame->offset) : '') . Wire::vector($frame->data),
            $frame instanceof MaxData => "\x10" . VarInt::encode($frame->maximum),
            $frame instanceof MaxStreamData => "\x11" . VarInt::encode($frame->streamId) . VarInt::encode($frame->maximum),
            $frame instanceof MaxStreams => ($frame->bidi ? "\x12" : "\x13") . VarInt::encode($frame->maximum),
            $frame instanceof DataBlocked => "\x14" . VarInt::encode($frame->limit),
            $frame instanceof StreamDataBlocked => "\x15" . VarInt::encode($frame->streamId) . VarInt::encode($frame->limit),
            $frame instanceof StreamsBlocked => ($frame->bidi ? "\x16" : "\x17") . VarInt::encode($frame->limit),
            $frame instanceof NewConnectionId => "\x18" . VarInt::encode($frame->sequence) . VarInt::encode($frame->retirePriorTo) . pack('C', strlen($frame->connectionId)) . $frame->connectionId . $frame->resetToken,
            $frame instanceof RetireConnectionId => "\x19" . VarInt::encode($frame->sequence),
            $frame instanceof PathChallenge => "\x1a" . $frame->data,
            $frame instanceof PathResponse => "\x1b" . $frame->data,
            $frame instanceof ConnectionClose => $frame->application
                ? "\x1d" . VarInt::encode($frame->code) . Wire::vector($frame->reason)
                : "\x1c" . VarInt::encode($frame->code) . VarInt::encode($frame->frameType) . Wire::vector($frame->reason),
            $frame instanceof HandshakeDone => "\x1e",
            default => throw new LogicException(sprintf('%s is not a QUIC frame; encode only the classes in the Frames namespace.', $frame::class)),
        };
    }

    private static function frame(Buffer $buffer, string $payload, bool $restricted): object
    {
        $start = $buffer->offset();
        $type = $buffer->varint();

        if ($buffer->offset() - $start !== VarInt::length($type)) {
            throw new ProtocolError(TransportError::ProtocolViolation, sprintf('Frame type 0x%x is not in its shortest encoding; close the connection with PROTOCOL_VIOLATION.', $type), $type);
        }

        if ($type > self::HIGHEST_FRAME_TYPE) {
            throw new ProtocolError(TransportError::FrameEncodingError, sprintf('Unknown frame type 0x%x; close the connection with FRAME_ENCODING_ERROR.', $type), $type);
        }

        if ($restricted && !in_array($type, self::HANDSHAKE_FRAME_TYPES, true)) {
            throw new ProtocolError(TransportError::ProtocolViolation, sprintf('Frame type 0x%x is not allowed in an Initial or Handshake packet; close the connection with PROTOCOL_VIOLATION.', $type), $type);
        }

        return match (true) {
            $type === 0x00 => self::padding($buffer, $payload, $start),
            $type === 0x01 => new Ping(),
            $type <= 0x03 => self::ack($buffer, $type),
            $type === 0x04 => new ResetStream($buffer->varint(), $buffer->varint(), $buffer->varint()),
            $type === 0x05 => new StopSending($buffer->varint(), $buffer->varint()),
            $type === 0x06 => self::crypto($buffer),
            $type === 0x07 => self::newToken($buffer),
            $type <= 0x0f => self::stream($buffer, $type),
            $type === 0x10 => new MaxData($buffer->varint()),
            $type === 0x11 => new MaxStreamData($buffer->varint(), $buffer->varint()),
            $type <= 0x13 => new MaxStreams(self::streamCount($buffer, $type), $type === 0x12),
            $type === 0x14 => new DataBlocked($buffer->varint()),
            $type === 0x15 => new StreamDataBlocked($buffer->varint(), $buffer->varint()),
            $type <= 0x17 => new StreamsBlocked(self::streamCount($buffer, $type), $type === 0x16),
            $type === 0x18 => self::newConnectionId($buffer),
            $type === 0x19 => new RetireConnectionId($buffer->varint()),
            $type === 0x1a => new PathChallenge($buffer->bytes(8)),
            $type === 0x1b => new PathResponse($buffer->bytes(8)),
            $type <= 0x1d => self::connectionClose($buffer, $type),
            default => new HandshakeDone(),
        };
    }

    private static function padding(Buffer $buffer, string $payload, int $start): Padding
    {
        $run = strspn($payload, "\0", $start);
        $buffer->bytes($run - 1);

        return new Padding();
    }

    private static function ack(Buffer $buffer, int $type): Ack
    {
        $largest = $buffer->varint();
        $delay = $buffer->varint();
        $count = $buffer->varint();
        $low = $largest - $buffer->varint();

        if ($low < 0) {
            throw new ProtocolError(TransportError::FrameEncodingError, "An ACK frame's first range reaches below packet number 0; close the connection with FRAME_ENCODING_ERROR.", $type);
        }

        $ranges = [[$low, $largest]];

        for ($i = 0; $i < $count; ++$i) {
            $high = $low - $buffer->varint() - 2;
            $low = $high - $buffer->varint();

            if ($low < 0) {
                throw new ProtocolError(TransportError::FrameEncodingError, "An ACK frame's ranges reach below packet number 0; close the connection with FRAME_ENCODING_ERROR.", $type);
            }

            $ranges[] = [$low, $high];
        }

        return new Ack($largest, $delay, $ranges, $type === 0x03 ? [$buffer->varint(), $buffer->varint(), $buffer->varint()] : null);
    }

    private static function encodeAck(Ack $ack): string
    {
        $low = $ack->ranges[0][0];
        $encoded = VarInt::encode($ack->largest) . VarInt::encode($ack->delay) . VarInt::encode(count($ack->ranges) - 1) . VarInt::encode($ack->largest - $low);

        foreach (array_slice($ack->ranges, 1) as [$rangeLow, $rangeHigh]) {
            $encoded .= VarInt::encode($low - $rangeHigh - 2) . VarInt::encode($rangeHigh - $rangeLow);
            $low = $rangeLow;
        }

        if ($ack->ecn === null) {
            return "\x02" . $encoded;
        }

        return "\x03" . $encoded . VarInt::encode($ack->ecn[0]) . VarInt::encode($ack->ecn[1]) . VarInt::encode($ack->ecn[2]);
    }

    private static function crypto(Buffer $buffer): Crypto
    {
        $offset = $buffer->varint();
        $data = $buffer->bytes($buffer->varint());
        self::checkEnd($offset, $data, 0x06);

        return new Crypto($offset, $data);
    }

    private static function stream(Buffer $buffer, int $type): Stream
    {
        $streamId = $buffer->varint();
        $offset = ($type & 0x04) !== 0 ? $buffer->varint() : 0;
        $data = ($type & 0x02) !== 0 ? $buffer->bytes($buffer->varint()) : $buffer->rest();
        self::checkEnd($offset, $data, $type);

        return new Stream($streamId, $offset, $data, ($type & 0x01) !== 0);
    }

    private static function checkEnd(int $offset, string $data, int $type): void
    {
        if ($offset + strlen($data) > Wire::MAX_VARINT) {
            throw new ProtocolError(TransportError::FrameEncodingError, "A frame's offset plus length exceeds 2^62 - 1; close the connection with FRAME_ENCODING_ERROR.", $type);
        }
    }

    private static function newToken(Buffer $buffer): NewToken
    {
        $token = $buffer->bytes($buffer->varint());

        if ($token === '') {
            throw new ProtocolError(TransportError::FrameEncodingError, 'A NEW_TOKEN frame carried an empty token; close the connection with FRAME_ENCODING_ERROR.', 0x07);
        }

        return new NewToken($token);
    }

    private static function streamCount(Buffer $buffer, int $type): int
    {
        $count = $buffer->varint();

        if ($count > self::MAX_STREAM_COUNT) {
            throw new ProtocolError(TransportError::FrameEncodingError, 'A stream count exceeds 2^60; close the connection with FRAME_ENCODING_ERROR.', $type);
        }

        return $count;
    }

    private static function newConnectionId(Buffer $buffer): NewConnectionId
    {
        $sequence = $buffer->varint();
        $retirePriorTo = $buffer->varint();
        $length = $buffer->u8();

        if ($length < 1 || $length > self::MAX_CONNECTION_ID_LENGTH) {
            throw new ProtocolError(TransportError::FrameEncodingError, sprintf('A NEW_CONNECTION_ID frame carried a connection ID of %d bytes; it must be 1 to 20, so close the connection with FRAME_ENCODING_ERROR.', $length), 0x18);
        }

        if ($retirePriorTo > $sequence) {
            throw new ProtocolError(TransportError::FrameEncodingError, 'A NEW_CONNECTION_ID frame retires past its own sequence number; close the connection with FRAME_ENCODING_ERROR.', 0x18);
        }

        return new NewConnectionId($sequence, $retirePriorTo, $buffer->bytes($length), $buffer->bytes(16));
    }

    private static function connectionClose(Buffer $buffer, int $type): ConnectionClose
    {
        $code = $buffer->varint();
        $frameType = $type === 0x1c ? $buffer->varint() : 0;

        return new ConnectionClose($type === 0x1d, $code, $frameType, $buffer->bytes($buffer->varint()));
    }
}
