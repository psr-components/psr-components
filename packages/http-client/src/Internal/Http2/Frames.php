<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http2;

use Override;

/**
 * @internal
 */
final class Frames implements FrameCodec
{
    private const int HEADER = 9;

    #[Override]
    public function encode(Frame $frame): string
    {
        $length = strlen($frame->payload);

        return pack('CnCCN', $length >> 16, $length & 0xffff, $frame->type->value ?? 0xff, $frame->flags, $frame->stream & 0x7fffffff) . $frame->payload;
    }

    #[Override]
    public function decode(string $buffer, int &$offset, int $maxFrameSize): ?Frame
    {
        $available = strlen($buffer) - $offset;

        if ($available < self::HEADER) {
            return null;
        }

        $length = (ord($buffer[$offset]) << 16) | (ord($buffer[$offset + 1]) << 8) | ord($buffer[$offset + 2]);

        if ($length > $maxFrameSize) {
            throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a frame of %d bytes, above the maximum of %d', $length, $maxFrameSize));
        }

        if ($available < self::HEADER + $length) {
            return null;
        }

        $stream = (ord($buffer[$offset + 5]) << 24 | ord($buffer[$offset + 6]) << 16 | ord($buffer[$offset + 7]) << 8 | ord($buffer[$offset + 8])) & 0x7fffffff;
        $frame = new Frame(FrameType::tryFrom(ord($buffer[$offset + 3])), ord($buffer[$offset + 4]), $stream, substr($buffer, $offset + self::HEADER, $length));
        $offset += self::HEADER + $length;

        if ($frame->type instanceof FrameType) {
            self::validate($frame, $frame->type);
        }

        return $frame;
    }

    /** @param array<int, int> $values */
    public static function settings(array $values, bool $ack = false): Frame
    {
        $payload = '';

        foreach ($values as $id => $value) {
            $payload .= pack('nN', $id, $value);
        }

        return new Frame(FrameType::Settings, $ack ? Frame::ACK : 0, 0, $payload);
    }

    /** @return array<int, int> */
    public static function parseSettings(Frame $frame): array
    {
        $values = [];

        foreach (str_split($frame->payload, 6) as $entry) {
            if (strlen($entry) === 6) {
                $values[(ord($entry[0]) << 8) | ord($entry[1])] = self::uint32(substr($entry, 2));
            }
        }

        return $values;
    }

    public static function windowUpdate(int $stream, int $increment): Frame
    {
        return new Frame(FrameType::WindowUpdate, 0, $stream, pack('N', $increment & 0x7fffffff));
    }

    public static function parseWindowUpdate(Frame $frame): int
    {
        return self::uint32($frame->payload) & 0x7fffffff;
    }

    public static function rst(int $stream, ErrorCode $code): Frame
    {
        return new Frame(FrameType::RstStream, 0, $stream, pack('N', $code->value));
    }

    public static function parseRst(Frame $frame): ErrorCode|int
    {
        $code = self::uint32($frame->payload);

        return ErrorCode::tryFrom($code) ?? $code;
    }

    public static function goaway(int $lastStream, ErrorCode $code, string $debug = ''): Frame
    {
        return new Frame(FrameType::Goaway, 0, 0, pack('NN', $lastStream & 0x7fffffff, $code->value) . $debug);
    }

    /** @return array{int, ErrorCode|int, string} */
    public static function parseGoaway(Frame $frame): array
    {
        $code = self::uint32(substr($frame->payload, 4, 4));

        return [self::uint32($frame->payload) & 0x7fffffff, ErrorCode::tryFrom($code) ?? $code, substr($frame->payload, 8)];
    }

    public static function ping(string $opaque, bool $ack): Frame
    {
        return new Frame(FrameType::Ping, $ack ? Frame::ACK : 0, 0, $opaque);
    }

    /** @return list<Frame> */
    public static function headers(int $stream, string $block, bool $endStream, int $maxFrameSize): array
    {
        $pieces = $block === '' ? [''] : str_split($block, max(1, $maxFrameSize));
        $last = count($pieces) - 1;
        $frames = [];

        foreach ($pieces as $index => $piece) {
            $flags = ($index === 0 && $endStream ? Frame::END_STREAM : 0) | ($index === $last ? Frame::END_HEADERS : 0);
            $frames[] = new Frame($index === 0 ? FrameType::Headers : FrameType::Continuation, $flags, $stream, $piece);
        }

        return $frames;
    }

    public static function data(int $stream, string $bytes, bool $endStream): Frame
    {
        return new Frame(FrameType::Data, $endStream ? Frame::END_STREAM : 0, $stream, $bytes);
    }

    public static function unpad(Frame $frame): string
    {
        $payload = $frame->payload;
        $padding = 0;

        if ($frame->has(Frame::PADDED)) {
            $padding = ord($payload[0]);
            $payload = substr($payload, 1);
        }

        if ($frame->type === FrameType::Headers && $frame->has(Frame::PRIORITY)) {
            $payload = substr($payload, 5);
        }

        return substr($payload, 0, strlen($payload) - $padding);
    }

    private static function validate(Frame $frame, FrameType $type): void
    {
        $length = strlen($frame->payload);
        $connectionLevel = in_array($type, [FrameType::Settings, FrameType::Ping, FrameType::Goaway], true);

        if ($connectionLevel !== ($frame->stream === 0) && $type !== FrameType::WindowUpdate) {
            throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a %s frame on stream %d', $type->label(), $frame->stream));
        }

        $sizeIsWrong = match ($type) {
            FrameType::Settings => $length % 6 !== 0 || ($frame->has(Frame::ACK) && $length > 0),
            FrameType::Ping => $length !== 8,
            FrameType::WindowUpdate, FrameType::RstStream => $length !== 4,
            FrameType::Goaway => $length < 8,
            FrameType::Headers => $length < ($frame->has(Frame::PADDED) ? 1 : 0) + ($frame->has(Frame::PRIORITY) ? 5 : 0),
            FrameType::Data => $frame->has(Frame::PADDED) && $length < 1,
            default => false,
        };

        if ($type === FrameType::Priority && $length !== 5) {
            throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a PRIORITY frame of %d bytes on stream %d', $length, $frame->stream), $frame->stream);
        }

        if ($sizeIsWrong) {
            throw new ProtocolError(ErrorCode::FrameSizeError, sprintf('the server sent a %s frame of %d bytes, a size RFC 9113 does not allow', $type->label(), $length));
        }

        if (($type === FrameType::Data || $type === FrameType::Headers) && $frame->has(Frame::PADDED)) {
            $fixed = 1 + ($type === FrameType::Headers && $frame->has(Frame::PRIORITY) ? 5 : 0);

            if (ord($frame->payload[0]) > $length - $fixed) {
                throw new ProtocolError(ErrorCode::ProtocolError, sprintf('the server sent a %s frame whose padding is longer than its payload', $type->label()));
            }
        }
    }

    private static function uint32(string $bytes): int
    {
        return (ord($bytes[0]) << 24) | (ord($bytes[1]) << 16) | (ord($bytes[2]) << 8) | ord($bytes[3]);
    }
}
