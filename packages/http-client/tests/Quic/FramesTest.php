<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreamData;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\Wire;
use PsrComponents\Http\Client\Tests\Support\Quic\FrameSamples;
use PsrComponents\Http\Client\Tests\Support\Quic\RfcVectors;

const FRAME_ENCODING = 0x07;
const PROTOCOL_VIOLATION = 0x0a;

it('round trips every frame', function (object $frame): void {
    expect(FrameCodec::parse(FrameCodec::encode($frame), PacketType::OneRtt))->toEqual([$frame]);
})->with(FrameSamples::frames());

it('parses the RFC 9001 A.2 client Initial payload', function (): void {
    $frames = FrameCodec::parse(str_pad(RfcVectors::bytes(RfcVectors::CLIENT_INITIAL_CRYPTO_FRAME), 1162, "\0"), PacketType::Initial);

    expect($frames)->toHaveCount(2)
        ->and($frames[0])->toBeInstanceOf(Crypto::class)
        ->and($frames[0]->offset)->toBe(0)
        ->and($frames[0]->data)->toBe(substr(RfcVectors::bytes(RfcVectors::CLIENT_INITIAL_CRYPTO_FRAME), 4))
        ->and($frames[1])->toEqual(new Padding());
});

it('encodes frames to the RFC 9000 wire format', function (): void {
    $hex = static fn(object $frame): string => bin2hex(FrameCodec::encode($frame));

    expect($hex(new Ack(10, 5, [[8, 10], [3, 5]])))->toBe('020a05010201' . '02')
        ->and($hex(new Ack(10, 5, [[8, 10]], [1, 2, 3])))->toBe('030a0500' . '02' . '010203')
        ->and($hex(new Stream(4, 0, 'ab', false)))->toBe('0a040261' . '62')
        ->and($hex(new Stream(4, 300, 'a', true)))->toBe('0f04412c0161')
        ->and($hex(new ConnectionClose(false, 10, 6, 'x')))->toBe('1c0a060178')
        ->and($hex(new ConnectionClose(true, 10, 6, 'x')))->toBe('1d0a0178')
        ->and($hex(new Crypto(0, 'a')))->toBe('06000161')
        ->and($hex(new MaxData(300)))->toBe('10412c')
        ->and($hex(new MaxData(16_777_216)))->toBe('1081000000')
        ->and($hex(new MaxStreamData(4, 4_194_304)))->toBe('110480400000')
        ->and($hex(new MaxStreamData(3, 37)))->toBe('110325');
});

it('collapses runs of padding to one frame', function (): void {
    expect(FrameCodec::parse("\0\0\0\x01\0\0", PacketType::OneRtt))->toEqual([new Padding(), new Ping(), new Padding()]);
});

it('reads a STREAM frame without a length to the end of the payload', function (): void {
    expect(FrameCodec::parse("\x08\x04rest", PacketType::OneRtt))->toEqual([new Stream(4, 0, 'rest', false)]);
});

it('allows each frame only in the packet types RFC 9000 Table 3 names', function (string $payload, bool $handshakeOk, string $name): void {
    $type = ord($payload[0]);

    foreach ([PacketType::Initial, PacketType::Handshake] as $level) {
        $failure = FrameSamples::failure($payload, $level);

        if ($handshakeOk) {
            expect($failure)->toBeNull();
        } else {
            expect($failure)->toBeInstanceOf(ProtocolError::class)
                ->and($failure->getCode())->toBe(PROTOCOL_VIOLATION)
                ->and($failure->frameType)->toBe($type);
        }
    }

    expect(FrameSamples::failure($payload, PacketType::OneRtt))->toBeNull();
})->with(static fn(): array => array_map(static fn(array $row, string $name): array => [...$row, $name], FrameSamples::levels(), array_keys(FrameSamples::levels())));

it('does not process frames of packet types that carry none', function (PacketType $type): void {
    FrameCodec::parse("\x01", $type);
})->with([PacketType::ZeroRtt, PacketType::Retry, PacketType::VersionNegotiation])->throws(LogicException::class);

it('rejects an empty payload as a protocol violation', function (): void {
    $failure = FrameSamples::failure('', PacketType::OneRtt);

    expect($failure?->getCode())->toBe(PROTOCOL_VIOLATION);
});

it('rejects an unknown frame type', function (string $hex): void {
    $failure = FrameSamples::failure(FrameSamples::hex($hex), PacketType::OneRtt);

    expect($failure?->getCode())->toBe(FRAME_ENCODING);
})->with(['1f', '4040', '80004000', 'c000000040000000']);

it('rejects a frame type that is not in its shortest encoding', function (string $hex): void {
    $failure = FrameSamples::failure(FrameSamples::hex($hex), PacketType::OneRtt);

    expect($failure?->getCode())->toBe(PROTOCOL_VIOLATION)
        ->and($failure->frameType)->toBe(1);
})->with(['4001', '80000001', 'c000000000000001']);

it('rejects a truncated frame type and truncated bodies', function (string $hex): void {
    $failure = FrameSamples::failure(FrameSamples::hex($hex), PacketType::OneRtt);

    expect($failure?->getCode())->toBe(FRAME_ENCODING);
})->with(['40', '06', '0600', '06000561', '1c0a06', '1c0a060561', '0a04ff', '1a0102', '18010108aa']);

it('rejects invalid frames with FRAME_ENCODING_ERROR', function (string $name, string $hex): void {
    $failure = FrameSamples::failure(FrameSamples::hex($hex), PacketType::OneRtt);

    expect($failure)->toBeInstanceOf(ProtocolError::class)
        ->and($failure->getCode())->toBe(TransportError::FrameEncodingError->value);
})->with([
    'ack first range below zero' => ['ack first', '02 05 00 00 06'],
    'ack gap below zero' => ['ack gap', '02 05 00 01 00 05 00'],
    'ack length below zero' => ['ack length', '02 0a 00 01 00 00 09'],
    'crypto past 2^62' => ['crypto', '06 ffffffffffffffff 01 61'],
    'stream past 2^62' => ['stream', '0e 00 ffffffffffffffff 01 61'],
    'max streams bidi past 2^60' => ['max streams', '12 d000000000000001'],
    'max streams uni past 2^60' => ['max streams', '13 d000000000000001'],
    'streams blocked bidi past 2^60' => ['streams blocked', '16 d000000000000001'],
    'streams blocked uni past 2^60' => ['streams blocked', '17 d000000000000001'],
    'connection id length zero' => ['cid', '18 01 00 00' . str_repeat('00', 16)],
    'connection id length 21' => ['cid', '18 01 00 15' . str_repeat('00', 37)],
    'retire prior to above sequence' => ['cid', '18 01 02 01 aa' . str_repeat('00', 16)],
    'empty token' => ['token', '07 00'],
    'reason longer than the frame' => ['reason', '1c 00 00 05 6162'],
]);

it('accepts the boundary values of the strict rules', function (string $hex, object $frame): void {
    expect(FrameCodec::parse(FrameSamples::hex($hex), PacketType::OneRtt))->toEqual([$frame]);
})->with([
    'crypto ends at 2^62-1' => ['06 fffffffffffffffc 03 616263', new Crypto(Wire::MAX_VARINT - 3, 'abc')],
    'ack reaches zero' => ['02 05 00 00 05', new Ack(5, 0, [[0, 5]])],
]);

it('round trips an ACK with 64 ranges', function (): void {
    $ranges = [];

    for ($i = 63; $i >= 0; --$i) {
        $ranges[] = [$i * 4, $i * 4 + 1];
    }

    $ack = new Ack(253, 9, $ranges);

    expect(FrameCodec::parse(FrameCodec::encode($ack), PacketType::Handshake))->toEqual([$ack])
        ->and(count($ranges))->toBe(64);
});

it('refuses to encode an object that is not a frame', function (): void {
    FrameCodec::encode(new stdClass());
})->throws(LogicException::class);

it('parses arbitrary bytes into frames that re-encode to the same frames or throws ProtocolError', function (): void {
    $random = new Random\Randomizer(new Random\Engine\Mt19937(9000));
    $parsed = 0;

    for ($i = 0; $i < 3000; ++$i) {
        $payload = $random->getBytes($random->getInt(1, 24));
        $payload[0] = chr($random->getInt(0, 0x1e));

        try {
            $frames = FrameCodec::parse($payload, PacketType::OneRtt);
        } catch (ProtocolError) {
            continue;
        }

        ++$parsed;
        expect(FrameCodec::parse(implode('', array_map(FrameCodec::encode(...), $frames)), PacketType::OneRtt))->toEqual($frames);
    }

    expect($parsed)->toBeGreaterThan(100);
});
