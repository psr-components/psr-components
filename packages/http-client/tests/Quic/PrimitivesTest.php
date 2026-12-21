<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\Buffer;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketNumber;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\Wire;
use PsrComponents\Http\Client\Internal\Tls13\Alert;

it('reads the RFC 9000 variable-length integer examples', function (string $hex, int $value): void {
    $buffer = new Buffer((string) hex2bin($hex));

    expect($buffer->varint())->toBe($value)
        ->and($buffer->done())->toBeTrue();
})->with([
    'eight bytes' => ['c2197c5eff14e88c', 151_288_809_941_952_652],
    'four bytes' => ['9d7f3e7d', 494_878_333],
    'two bytes' => ['7bbd', 15_293],
    'one byte' => ['25', 37],
    'two bytes, not shortest' => ['4025', 37],
]);

it('encodes variable-length integers in the shortest form', function (int $value, string $hex): void {
    expect(bin2hex(Wire::varint($value)))->toBe($hex)
        ->and(Wire::varintLength($value))->toBe(intdiv(strlen($hex), 2));
})->with([
    [0, '00'],
    [37, '25'],
    [63, '3f'],
    [64, '4040'],
    [15_293, '7bbd'],
    [16_383, '7fff'],
    [16_384, '80004000'],
    [494_878_333, '9d7f3e7d'],
    [1_073_741_823, 'bfffffff'],
    [1_073_741_824, 'c000000040000000'],
    [151_288_809_941_952_652, 'c2197c5eff14e88c'],
    [4_611_686_018_427_387_903, 'ffffffffffffffff'],
]);

it('rejects integers a variable-length integer cannot hold', function (int $value): void {
    expect(static fn(): string => Wire::varint($value))->toThrow(LogicException::class)
        ->and(static fn(): int => Wire::varintLength($value))->toThrow(LogicException::class);
})->with([-1, PHP_INT_MAX, 4_611_686_018_427_387_904]);

it('prefixes a vector with its length', function (): void {
    expect(Wire::vector(''))->toBe("\x00")
        ->and(Wire::vector('abc'))->toBe("\x03abc")
        ->and(bin2hex(substr(Wire::vector(str_repeat('a', 64)), 0, 2)))->toBe('4040');
});

it('reads fixed-width integers, byte runs and the rest', function (): void {
    $buffer = new Buffer("\x01\x02\x03\x04\x05\x06\x07\x08abcdef");

    expect($buffer->u8())->toBe(1)
        ->and($buffer->u16())->toBe(0x0203)
        ->and($buffer->u32())->toBe(0x04050607)
        ->and($buffer->offset())->toBe(7)
        ->and($buffer->remaining())->toBe(7)
        ->and($buffer->done())->toBeFalse()
        ->and($buffer->bytes(2))->toBe("\x08a")
        ->and($buffer->bytes(0))->toBe('')
        ->and($buffer->rest())->toBe('bcdef')
        ->and($buffer->done())->toBeTrue()
        ->and($buffer->rest())->toBe('');
});

it('throws a frame encoding error on every overrun', function (Closure $read): void {
    $error = null;

    try {
        $read(new Buffer("\x01"));
    } catch (ProtocolError $error) {
    }

    expect($error)->toBeInstanceOf(ProtocolError::class)
        ->and($error?->getCode())->toBe(TransportError::FrameEncodingError->value);
})->with([
    'u8' => [static function (Buffer $buffer): void {
        $buffer->u8();
        $buffer->u8();
    }],
    'u16' => [static fn(Buffer $buffer): int => $buffer->u16()],
    'u32' => [static fn(Buffer $buffer): int => $buffer->u32()],
    'bytes' => [static fn(Buffer $buffer): string => $buffer->bytes(2)],
    'varint' => [static function (Buffer $buffer): void {
        $buffer->bytes(1);
        $buffer->varint();
    }],
    'truncated varint' => [static fn(): int => new Buffer("\x80\x00")->varint()],
    'negative length' => [static fn(Buffer $buffer): string => $buffer->bytes(-1)],
]);

it('throws the code the caller chose on an overrun', function (): void {
    $buffer = new Buffer('', TransportError::TransportParameterError);

    expect(static fn(): int => $buffer->u8())->toThrow(
        static fn(ProtocolError $error): bool => $error->getCode() === 0x08 && $error->frameType === 0,
    );

    $raw = new Buffer('', 0x0123);

    expect(static fn(): int => $raw->u8())->toThrow(static fn(ProtocolError $error): bool => $error->getCode() === 0x0123);
});

it('carries a code, a reason and a frame type', function (): void {
    $error = new ProtocolError(TransportError::FlowControlError, 'Peer exceeded the window.', 0x08);

    expect($error->getCode())->toBe(3)
        ->and($error->getMessage())->toBe('Peer exceeded the window.')
        ->and($error->frameType)->toBe(8)
        ->and(new ProtocolError(0x1234, 'x')->getCode())->toBe(0x1234)
        ->and(new ProtocolError(0x1234, 'x')->frameType)->toBe(0);
});

it('maps a TLS alert to a crypto error code', function (): void {
    $error = ProtocolError::crypto(Alert::BadCertificate, 'Certificate rejected.');

    expect($error->getCode())->toBe(0x12a)
        ->and($error->getMessage())->toBe('Certificate rejected.')
        ->and($error->frameType)->toBe(0)
        ->and(ProtocolError::crypto(Alert::NoApplicationProtocol, 'x')->getCode())->toBe(0x178);
});

it('names every RFC 9000 transport error code', function (): void {
    $expected = [
        0x00 => 'NO_ERROR',
        0x01 => 'INTERNAL_ERROR',
        0x02 => 'CONNECTION_REFUSED',
        0x03 => 'FLOW_CONTROL_ERROR',
        0x04 => 'STREAM_LIMIT_ERROR',
        0x05 => 'STREAM_STATE_ERROR',
        0x06 => 'FINAL_SIZE_ERROR',
        0x07 => 'FRAME_ENCODING_ERROR',
        0x08 => 'TRANSPORT_PARAMETER_ERROR',
        0x09 => 'CONNECTION_ID_LIMIT_ERROR',
        0x0a => 'PROTOCOL_VIOLATION',
        0x0b => 'INVALID_TOKEN',
        0x0c => 'APPLICATION_ERROR',
        0x0d => 'CRYPTO_BUFFER_EXCEEDED',
        0x0e => 'KEY_UPDATE_ERROR',
        0x0f => 'AEAD_LIMIT_REACHED',
        0x10 => 'NO_VIABLE_PATH',
    ];
    $actual = [];

    foreach (TransportError::cases() as $case) {
        $actual[$case->value] = $case->label();
    }

    expect($actual)->toBe($expected);
});

it('encodes packet numbers as in RFC 9000 appendix A.2', function (): void {
    expect(bin2hex(PacketNumber::encode(0xac5c02, 0xabe8b3)))->toBe('5c02')
        ->and(bin2hex(PacketNumber::encode(0xace8fe, 0xabe8b3)))->toBe('ace8fe')
        ->and(bin2hex(PacketNumber::encode(0, -1)))->toBe('00')
        ->and(bin2hex(PacketNumber::encode(1, 0)))->toBe('01')
        ->and(bin2hex(PacketNumber::encode(0x3f, -1)))->toBe('3f')
        ->and(bin2hex(PacketNumber::encode(0x7f, -1)))->toBe('007f')
        ->and(bin2hex(PacketNumber::encode(0x1_0000_0000 + 5, 0)))->toBe('00000005');
});

it('decodes packet numbers as in RFC 9000 appendix A.3', function (): void {
    expect(PacketNumber::decode(0x9b32, 16, 0xa82f30eb))->toBe(0xa82f9b32)
        ->and(PacketNumber::decode(0x01, 8, 0))->toBe(1)
        ->and(PacketNumber::decode(0xff, 8, 0x100))->toBe(0xff)
        ->and(PacketNumber::decode(0x00, 8, 0xff))->toBe(0x100)
        ->and(PacketNumber::decode(0x00, 8, 0x1_0000_00f0))->toBe(0x1_0000_0100)
        ->and(PacketNumber::decode(0xff, 8, 0x1_0000_0010))->toBe(0xffff_ffff);
});

it('round-trips encoded packet numbers', function (int $full, int $acked): void {
    $encoded = PacketNumber::encode($full, $acked);

    expect(PacketNumber::decode((int) hexdec(bin2hex($encoded)), strlen($encoded) * 8, $acked + 1))->toBe($full);
})->with([[0, -1], [1, -1], [300, 100], [70_000, 5], [0xace8fe, 0xabe8b3], [2 ** 40, 2 ** 40 - 1000]]);
