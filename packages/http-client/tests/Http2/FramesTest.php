<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Frame;
use PsrComponents\Http\Client\Internal\Http2\Frames;
use PsrComponents\Http\Client\Internal\Http2\FrameType;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;
use PsrComponents\Http\Client\Internal\Http2\Setting;
use Random\Engine\Mt19937;
use Random\Randomizer;

function frameBytes(int $type, int $flags, int $stream, string $payload): string
{
    $length = strlen($payload);

    return chr($length >> 16) . chr(($length >> 8) & 0xff) . chr($length & 0xff) . chr($type) . chr($flags) . pack('N', $stream) . $payload;
}

function frameFailure(string $bytes, int $max = 16_384): ?ProtocolError
{
    try {
        $offset = 0;
        new Frames()->decode($bytes, $offset, $max);
    } catch (ProtocolError $error) {
        return $error;
    }

    return null;
}

it('round-trips every frame type', function (Frame $frame): void {
    $codec = new Frames();
    $bytes = $codec->encode($frame);
    $offset = 0;

    expect($codec->decode($bytes, $offset, 16_384))->toEqual($frame)->and($offset)->toBe(strlen($bytes));
})->with([
    'DATA' => [Frames::data(1, 'hello', true)],
    'empty DATA' => [Frames::data(3, '', false)],
    'SETTINGS' => [Frames::settings([Setting::EnablePush->value => 0, Setting::InitialWindowSize->value => 4_194_304])],
    'SETTINGS ACK' => [Frames::settings([], true)],
    'PING' => [Frames::ping('12345678', false)],
    'PING ACK' => [Frames::ping('abcdefgh', true)],
    'WINDOW_UPDATE' => [Frames::windowUpdate(0, 16_711_681)],
    'RST_STREAM' => [Frames::rst(5, ErrorCode::Cancel)],
    'GOAWAY' => [Frames::goaway(7, ErrorCode::EnhanceYourCalm, 'slow down')],
    'PRIORITY' => [new Frame(FrameType::Priority, 0, 9, "\x00\x00\x00\x01\x10")],
    'PUSH_PROMISE' => [new Frame(FrameType::PushPromise, Frame::END_HEADERS, 1, "\x00\x00\x00\x02")],
    'CONTINUATION' => [new Frame(FrameType::Continuation, Frame::END_HEADERS, 1, 'block')],
]);

it('parses the payloads of control frames', function (): void {
    expect(Frames::parseSettings(Frames::settings([1 => 4096, 3 => 100, 1 => 0])))->toBe([1 => 0, 3 => 100])
        ->and(Frames::parseWindowUpdate(new Frame(FrameType::WindowUpdate, 0, 0, "\xff\xff\xff\xff")))->toBe(0x7fffffff)
        ->and(Frames::parseRst(Frames::rst(1, ErrorCode::RefusedStream)))->toBe(ErrorCode::RefusedStream)
        ->and(Frames::parseRst(new Frame(FrameType::RstStream, 0, 1, "\x00\x00\x01\x00")))->toBe(256)
        ->and(Frames::parseGoaway(Frames::goaway(3, ErrorCode::NoError, 'bye')))->toBe([3, ErrorCode::NoError, 'bye'])
        ->and(Frames::parseGoaway(new Frame(FrameType::Goaway, 0, 0, "\x80\x00\x00\x05\x00\x00\x00\x63")))->toBe([5, 99, '']);
});

it('waits for the rest of a frame', function (): void {
    $codec = new Frames();
    $bytes = $codec->encode(Frames::data(1, 'hello', false));
    $partial = substr($bytes, 0, 8);
    $short = substr($bytes, 0, 12);

    $offset = 0;

    expect($codec->decode($partial, $offset, 16_384))->toBeNull()
        ->and($codec->decode($short, $offset, 16_384))->toBeNull()
        ->and($offset)->toBe(0);
});

it('decodes frames in order from one buffer', function (): void {
    $codec = new Frames();
    $buffer = $codec->encode(Frames::ping('aaaaaaaa', false)) . $codec->encode(Frames::data(1, 'x', true)) . 'tail';

    $offset = 0;

    expect($codec->decode($buffer, $offset, 16_384)?->type)->toBe(FrameType::Ping)
        ->and($codec->decode($buffer, $offset, 16_384)?->type)->toBe(FrameType::Data)
        ->and($codec->decode($buffer, $offset, 16_384))->toBeNull()
        ->and(substr($buffer, $offset))->toBe('tail');
});

it('ignores the reserved bit of a stream id', function (): void {
    $buffer = frameBytes(0, 0, 0x80000003, 'x');
    $offset = 0;

    expect(new Frames()->decode($buffer, $offset, 16_384)?->stream)->toBe(3);
});

it('reads frames of unknown type without a type', function (): void {
    $buffer = frameBytes(0xfa, 0x3, 1, 'whatever');
    $offset = 0;
    $frame = new Frames()->decode($buffer, $offset, 16_384);

    expect($frame?->type)->toBeNull()->and($frame?->payload)->toBe('whatever');
});

it('splits a large header block into HEADERS and CONTINUATION frames', function (): void {
    $frames = Frames::headers(1, str_repeat('h', 40_000), true, 16_384);

    expect(array_map(static fn(Frame $frame): ?FrameType => $frame->type, $frames))->toBe([FrameType::Headers, FrameType::Continuation, FrameType::Continuation])
        ->and(array_map(static fn(Frame $frame): int => $frame->flags, $frames))->toBe([Frame::END_STREAM, 0, Frame::END_HEADERS])
        ->and(array_sum(array_map(static fn(Frame $frame): int => strlen($frame->payload), $frames)))->toBe(40_000)
        ->and(Frames::headers(3, 'small', false, 16_384))->toEqual([new Frame(FrameType::Headers, Frame::END_HEADERS, 3, 'small')]);
});

it('strips padding and priority fields', function (): void {
    expect(Frames::unpad(new Frame(FrameType::Data, Frame::PADDED, 1, "\x03abcXYZ")))->toBe('abc')
        ->and(Frames::unpad(new Frame(FrameType::Headers, Frame::PADDED | Frame::PRIORITY | Frame::END_HEADERS, 1, "\x02\x00\x00\x00\x03\x10blockPP")))->toBe('block')
        ->and(Frames::unpad(new Frame(FrameType::Headers, Frame::PRIORITY, 1, "\x00\x00\x00\x03\x10block")))->toBe('block')
        ->and(Frames::unpad(new Frame(FrameType::Data, 0, 1, 'plain')))->toBe('plain');
});

it('refuses frames that break RFC 9113', function (string $bytes, ErrorCode $code, string $message): void {
    $error = frameFailure($bytes);

    expect($error?->error)->toBe($code)
        ->and($error?->stream)->toBeNull()
        ->and($error?->getMessage())->toContain($message);
})->with([
    'a frame longer than the maximum' => [frameBytes(0, 0, 1, str_repeat('x', 16_385)), ErrorCode::FrameSizeError, '16385'],
    'DATA on stream 0' => [frameBytes(0, 0, 0, 'x'), ErrorCode::ProtocolError, 'DATA'],
    'HEADERS on stream 0' => [frameBytes(1, 0, 0, 'x'), ErrorCode::ProtocolError, 'HEADERS'],
    'CONTINUATION on stream 0' => [frameBytes(9, 0, 0, 'x'), ErrorCode::ProtocolError, 'CONTINUATION'],
    'RST_STREAM on stream 0' => [frameBytes(3, 0, 0, "\x00\x00\x00\x00"), ErrorCode::ProtocolError, 'RST_STREAM'],
    'PRIORITY on stream 0' => [frameBytes(2, 0, 0, "\x00\x00\x00\x00\x00"), ErrorCode::ProtocolError, 'PRIORITY'],
    'PUSH_PROMISE on stream 0' => [frameBytes(5, 0, 0, "\x00\x00\x00\x02"), ErrorCode::ProtocolError, 'PUSH_PROMISE'],
    'SETTINGS on a stream' => [frameBytes(4, 0, 1, ''), ErrorCode::ProtocolError, 'SETTINGS'],
    'PING on a stream' => [frameBytes(6, 0, 1, '12345678'), ErrorCode::ProtocolError, 'PING'],
    'GOAWAY on a stream' => [frameBytes(7, 0, 1, "\x00\x00\x00\x00\x00\x00\x00\x00"), ErrorCode::ProtocolError, 'GOAWAY'],
    'SETTINGS of 7 bytes' => [frameBytes(4, 0, 0, '1234567'), ErrorCode::FrameSizeError, 'SETTINGS'],
    'SETTINGS ACK with a payload' => [frameBytes(4, 1, 0, '123456'), ErrorCode::FrameSizeError, 'SETTINGS'],
    'PING of 7 bytes' => [frameBytes(6, 0, 0, '1234567'), ErrorCode::FrameSizeError, 'PING'],
    'WINDOW_UPDATE of 3 bytes' => [frameBytes(8, 0, 0, '123'), ErrorCode::FrameSizeError, 'WINDOW_UPDATE'],
    'RST_STREAM of 5 bytes' => [frameBytes(3, 0, 1, '12345'), ErrorCode::FrameSizeError, 'RST_STREAM'],
    'GOAWAY of 7 bytes' => [frameBytes(7, 0, 0, '1234567'), ErrorCode::FrameSizeError, 'GOAWAY'],
    'padded DATA with no pad length' => [frameBytes(0, 0x8, 1, ''), ErrorCode::FrameSizeError, 'DATA'],
    'padding longer than DATA' => [frameBytes(0, 0x8, 1, "\x05abc"), ErrorCode::ProtocolError, 'padding'],
    'padding longer than HEADERS with priority' => [frameBytes(1, 0x28, 1, "\x01\x00\x00\x00\x00\x10"), ErrorCode::ProtocolError, 'padding'],
    'HEADERS too short for its priority fields' => [frameBytes(1, 0x20, 1, "\x00\x00"), ErrorCode::FrameSizeError, 'HEADERS'],
]);

it('resets only the stream of a PRIORITY frame of the wrong size', function (): void {
    $error = frameFailure(frameBytes(2, 0, 5, '1234'));

    expect($error?->error)->toBe(ErrorCode::FrameSizeError)
        ->and($error?->stream)->toBe(5)
        ->and($error?->getMessage())->toContain('PRIORITY');
});

it('decodes random frame sequences fed in random slices', function (): void {
    $random = new Randomizer(new Mt19937(11));
    $codec = new Frames();

    for ($run = 1; $run <= 50; ++$run) {
        $frames = [];

        for ($i = $random->getInt(1, 12); $i > 0; --$i) {
            $stream = $random->getInt(0, 100) * 2 + 1;
            $size = $random->getInt(0, 3_000);
            $bytes = $size === 0 ? '' : $random->getBytes($size);
            $frames[] = match ($random->getInt(0, 6)) {
                0 => Frames::data($stream, $bytes, $random->getInt(0, 1) === 1),
                1 => new Frame(FrameType::Headers, Frame::END_HEADERS, $stream, $bytes),
                2 => Frames::settings([1 => $random->getInt(0, 65_535), 4 => $random->getInt(0, 0x7fffffff)]),
                3 => Frames::ping($random->getBytes(8), $random->getInt(0, 1) === 1),
                4 => Frames::windowUpdate($stream, $random->getInt(1, 0x7fffffff)),
                5 => Frames::rst($stream, ErrorCode::from($random->getInt(0, 13))),
                default => Frames::goaway($stream, ErrorCode::NoError, $bytes),
            };
        }

        $wire = implode('', array_map($codec->encode(...), $frames));
        $buffer = '';
        $offset = 0;
        $decoded = [];

        while ($wire !== '') {
            $slice = $random->getInt(1, 4_000);
            $buffer .= substr($wire, 0, $slice);
            $wire = substr($wire, $slice);

            while (($frame = $codec->decode($buffer, $offset, 16_384)) instanceof Frame) {
                $decoded[] = $frame;
            }
        }

        expect($decoded)->toEqual($frames)->and($offset)->toBe(strlen($buffer));
    }
});

it('skips a malformed frame before reporting it', function (): void {
    $buffer = frameBytes(0x2, 0, 1, 'xx') . frameBytes(0x6, 0, 0, '12345678');
    $offset = 0;
    $codec = new Frames();

    try {
        $codec->decode($buffer, $offset, 16_384);
    } catch (ProtocolError) {
    }

    expect($offset)->toBe(11)
        ->and($codec->decode($buffer, $offset, 16_384)?->type)->toBe(FrameType::Ping);
});
