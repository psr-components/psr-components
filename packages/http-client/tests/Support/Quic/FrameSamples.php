<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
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
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\Wire;

final class FrameSamples
{
    /**
     * @return array<string, object>
     */
    public static function frames(): array
    {
        return [
            'padding' => new Padding(),
            'ping' => new Ping(),
            'ack single' => new Ack(0, 0, [[0, 0]]),
            'ack ranges' => new Ack(10, 5, [[8, 10], [3, 5], [0, 0]]),
            'ack ecn' => new Ack(10, 5, [[8, 10]], [1, 2, 3]),
            'ack max' => new Ack(Wire::MAX_VARINT, Wire::MAX_VARINT, [[0, Wire::MAX_VARINT]], [Wire::MAX_VARINT, 0, 1]),
            'reset stream' => new ResetStream(4, 0x0101, 1_000),
            'reset stream max' => new ResetStream(Wire::MAX_VARINT, Wire::MAX_VARINT, Wire::MAX_VARINT),
            'stop sending' => new StopSending(3, 0x10c),
            'crypto' => new Crypto(0, 'hello'),
            'crypto empty' => new Crypto(7, ''),
            'crypto at limit' => new Crypto(Wire::MAX_VARINT - 3, 'abc'),
            'new token' => new NewToken('token'),
            'stream' => new Stream(0, 0, 'data', false),
            'stream fin' => new Stream(8, 0, '', true),
            'stream offset' => new Stream(12, 300, 'payload', true),
            'stream at limit' => new Stream(Wire::MAX_VARINT, Wire::MAX_VARINT - 2, 'ab', true),
            'max data' => new MaxData(16_777_216),
            'max stream data' => new MaxStreamData(3, 4_194_304),
            'max streams bidi' => new MaxStreams(1 << 60, true),
            'max streams uni' => new MaxStreams(16, false),
            'data blocked' => new DataBlocked(65_536),
            'stream data blocked' => new StreamDataBlocked(2, 99),
            'streams blocked bidi' => new StreamsBlocked(1 << 60, true),
            'streams blocked uni' => new StreamsBlocked(0, false),
            'new connection id' => new NewConnectionId(5, 3, str_repeat("\x07", 8), str_repeat("\xab", 16)),
            'new connection id max' => new NewConnectionId(1, 1, str_repeat("\x01", 20), str_repeat("\x00", 16)),
            'new connection id min' => new NewConnectionId(0, 0, "\x09", str_repeat("\x11", 16)),
            'retire connection id' => new RetireConnectionId(2),
            'path challenge' => new PathChallenge('12345678'),
            'path response' => new PathResponse('abcdefgh'),
            'connection close' => new ConnectionClose(false, 0x0a, 0x06, 'bad frame'),
            'connection close empty' => new ConnectionClose(false, 0, 0, ''),
            'application close' => new ConnectionClose(true, 0x0100, 0, 'bye'),
            'handshake done' => new HandshakeDone(),
        ];
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function levels(): array
    {
        $samples = [];

        foreach (self::frames() as $name => $frame) {
            $samples[$name] = [FrameCodec::encode($frame), in_array($frame::class, self::handshakeFrames(), true) && !($frame instanceof ConnectionClose && $frame->application)];
        }

        return $samples;
    }

    /**
     * @return list<string>
     */
    public static function handshakeFrames(): array
    {
        return [Padding::class, Ping::class, Ack::class, Crypto::class, ConnectionClose::class];
    }

    public static function failure(string $payload, PacketType $type): ?ProtocolError
    {
        try {
            FrameCodec::parse($payload, $type);
        } catch (ProtocolError $error) {
            return $error;
        }

        return null;
    }

    public static function hex(string $hex): string
    {
        return (string) hex2bin(str_replace(' ', '', $hex));
    }
}
