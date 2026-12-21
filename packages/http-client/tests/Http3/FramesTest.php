<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\Frame;
use PsrComponents\Http\Client\Internal\Http3\FrameReader;
use PsrComponents\Http\Client\Internal\Http3\Frames;
use PsrComponents\Http\Client\Internal\Http3\FrameType;
use PsrComponents\Http\Client\Tests\Support\Http3\Caught;

it('encodes the SETTINGS frame we send byte for byte', function (): void {
    expect(bin2hex(Frames::settings([0x06 => 65536])))->toBe('04050680010000');
});

it('gives each frame type its RFC 9114 value', function (): void {
    expect([FrameType::DATA, FrameType::HEADERS, FrameType::CANCEL_PUSH, FrameType::SETTINGS, FrameType::PUSH_PROMISE, FrameType::GOAWAY, FrameType::MAX_PUSH_ID])
        ->toBe([0x00, 0x01, 0x03, 0x04, 0x05, 0x07, 0x0d])
        ->and(array_map(FrameType::http2Only(...), [0x02, 0x06, 0x08, 0x09, 0x00, 0x01, 0x21, 0x0a]))
        ->toBe([true, true, true, true, false, false, false, false]);
});

it('round-trips HEADERS, DATA and GOAWAY frames', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push(Frames::encode(FrameType::HEADERS, 'abc') . Frames::encode(FrameType::DATA, 'hello') . Frames::encode(FrameType::GOAWAY, "\x44\x00"));

    $frames = [];

    while (($frame = $reader->next()) !== null) {
        $frames[] = [$frame->type, $frame->payload];
    }

    expect($frames)->toBe([[1, 'abc'], [0, 'hello'], [7, "\x44\x00"]])
        ->and(Frames::parseGoaway("\x44\x00"))->toBe(0x400)
        ->and($reader->midFrame())->toBeFalse();
});

it('streams a large DATA frame in pieces without holding it', function (): void {
    $payload = substr(str_repeat('0123456789', 104_858) . '01234', 0, 1_048_576);
    $reader = new FrameReader(65_536);
    $wire = Frames::encode(FrameType::DATA, $payload);
    $held = 0;
    $received = '';
    $pieces = 0;

    foreach (str_split($wire, 1000) as $chunk) {
        $reader->push($chunk);

        while (($frame = $reader->next()) !== null) {
            expect($frame->type)->toBe(FrameType::DATA)->and($frame->payload)->not->toBe('');
            $received .= $frame->payload;
            ++$pieces;
        }

        $held = max($held, strlen((string) new ReflectionProperty($reader, 'buffer')->getValue($reader)) - (int) new ReflectionProperty($reader, 'position')->getValue($reader));
    }

    expect($received === $payload)->toBeTrue()
        ->and($pieces)->toBeGreaterThan(1000)
        ->and($held)->toBe(0)
        ->and($reader->midFrame())->toBeFalse();
});

it('skips unknown and reserved frames without buffering them', function (): void {
    $wire = Frames::encode(FrameType::HEADERS, 'h1')
        . Frames::encode(FrameType::DATA, 'body')
        . Frames::encode(0x21, str_repeat('x', 10_240))
        . Frames::encode(FrameType::DATA, 'more')
        . Frames::encode(FrameType::HEADERS, 'trailers');
    $reader = new FrameReader(65_536);
    $got = [];

    foreach (str_split($wire) as $byte) {
        $reader->push($byte);

        while (($frame = $reader->next()) !== null) {
            $got[] = [$frame->type, $frame->payload];
        }

        expect(strlen((string) new ReflectionProperty($reader, 'buffer')->getValue($reader)))->toBeLessThan(20);
    }

    expect($got)->toBe([[1, 'h1'], [0, 'b'], [0, 'o'], [0, 'd'], [0, 'y'], [0, 'm'], [0, 'o'], [0, 'r'], [0, 'e'], [1, 'trailers']]);
});

it('yields DATA, HEADERS and nothing for skipped frames when pushed whole', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push(Frames::encode(FrameType::HEADERS, 'a') . Frames::encode(0x21, 'zzz') . Frames::encode(FrameType::DATA, '') . Frames::encode(FrameType::DATA, 'd') . Frames::encode(0x40, '') . Frames::encode(FrameType::HEADERS, 'b'));

    $got = [];

    while (($frame = $reader->next()) !== null) {
        $got[] = $frame->type . ':' . $frame->payload;
    }

    expect($got)->toBe(['1:a', '0:d', '1:b']);
});

it('rejects the HTTP/2-only frame types', function (int $type): void {
    $reader = new FrameReader(65_536);
    $reader->push(Frames::encode($type, 'x'));

    $error = Caught::protocolError(static fn() => $reader->next());

    expect($error?->error)->toBe(ErrorCode::FrameUnexpected)
        ->and($error?->getMessage())->toContain(sprintf('0x%x', $type));
})->with([0x02, 0x06, 0x08, 0x09]);

it('rejects an oversized non-DATA frame as soon as its header is read', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push("\x01" . "\x80\x01\x00\x01");

    $error = Caught::protocolError(static fn() => $reader->next());

    expect($error?->error)->toBe(ErrorCode::ExcessiveLoad);

    $ok = new FrameReader(65_536);
    $ok->push(Frames::encode(FrameType::HEADERS, str_repeat('a', 65_536)));

    expect(strlen($ok->next()?->payload ?? ''))->toBe(65_536);
});

it('does not limit DATA or skipped frames by the payload cap', function (): void {
    $reader = new FrameReader(16);
    $reader->push(Frames::encode(FrameType::DATA, str_repeat('a', 100)) . Frames::encode(0x21, str_repeat('b', 100)));

    expect($reader->next()?->payload)->toBe(str_repeat('a', 100))
        ->and($reader->next())->toBeNull()
        ->and($reader->midFrame())->toBeFalse();
});

it('reports a frame in progress through midFrame', function (): void {
    $reader = new FrameReader(65_536);

    expect($reader->midFrame())->toBeFalse();

    $reader->push("\x01");

    expect($reader->midFrame())->toBeTrue()
        ->and($reader->next())->toBeNull()
        ->and($reader->midFrame())->toBeTrue();

    $reader->push("\x05ab");

    expect($reader->next())->toBeNull()
        ->and($reader->midFrame())->toBeTrue();

    $reader->push('cde');

    expect($reader->next())->toEqual(new Frame(FrameType::HEADERS, 'abcde'))
        ->and($reader->midFrame())->toBeFalse();

    $reader->push("\x21\x04ab");

    expect($reader->next())->toBeNull()
        ->and($reader->midFrame())->toBeTrue();

    $reader->push('cd');

    expect($reader->next())->toBeNull()
        ->and($reader->midFrame())->toBeFalse();
});

it('parses SETTINGS and ignores unknown identifiers', function (): void {
    $payload = substr(Frames::settings([0x06 => 65_536, 0x01 => 0, 0x7f => 9]), 2);

    expect(Frames::parseSettings($payload))->toBe([0x06 => 65_536, 0x01 => 0, 0x7f => 9])
        ->and(Frames::parseSettings(''))->toBe([]);
});

it('rejects HTTP/2-only and repeated settings', function (string $payload): void {
    $error = Caught::protocolError(static fn() => Frames::parseSettings($payload));

    expect($error?->error)->toBe(ErrorCode::SettingsError);
})->with([
    'id 0' => ["\x00\x01"],
    'id 2' => ["\x02\x01"],
    'id 3' => ["\x03\x01"],
    'id 4' => ["\x04\x01"],
    'id 5' => ["\x05\x01"],
    'repeated' => ["\x06\x01\x06\x02"],
]);

it('rejects malformed SETTINGS and GOAWAY payloads', function (Closure $parse): void {
    $error = Caught::protocolError($parse);

    expect($error?->error)->toBe(ErrorCode::FrameError);
})->with([
    'truncated settings value' => [static fn() => Frames::parseSettings("\x06")],
    'truncated varint value' => [static fn() => Frames::parseSettings("\x06\x80\x01")],
    'goaway trailing byte' => [static fn() => Frames::parseGoaway("\x04\x00")],
    'goaway empty' => [static fn() => Frames::parseGoaway('')],
]);

it('reads half a million zero-length DATA frames without recursing', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push(str_repeat("\x00\x00", 500_000) . Frames::encode(FrameType::HEADERS, 'x'));

    expect($reader->next())->toEqual(new Frame(FrameType::HEADERS, 'x'))
        ->and($reader->next())->toBeNull();
});

it('reads many small frames from one push in linear time', function (): void {
    $time = static function (int $count): float {
        $reader = new FrameReader(65_536);
        $reader->push(str_repeat("\x21\x01a", $count) . str_repeat(Frames::encode(FrameType::HEADERS, 'x'), 10));
        $start = hrtime(true);
        $seen = 0;

        while ($reader->next() !== null) {
            ++$seen;
        }

        expect($seen)->toBe(10);

        return (hrtime(true) - $start) / 1e9;
    };

    $small = $time(100_000);
    $large = $time(200_000);

    expect($large)->toBeLessThan(1.0)->and($large)->toBeLessThan(max($small, 0.01) * 6);
});
