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
        ->toBe([true, true, true, true, false, false, false, false])
        ->and(array_map(FrameType::known(...), [0x00, 0x01, 0x03, 0x04, 0x05, 0x07, 0x0d, 0x02, 0x06, 0x21, 0x0e]))
        ->toBe([true, true, true, true, true, true, true, false, false, false, false]);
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
    $payload = substr(str_repeat('0123456789', 419_431), 0, 4_194_304);
    $chunks = str_split(Frames::encode(FrameType::DATA, $payload), 1000);
    unset($payload);
    $reader = new FrameReader(65_536);
    $hash = hash_init('sha256');
    $pieces = 0;
    $odd = 0;
    $base = memory_get_usage();
    $grown = 0;

    foreach ($chunks as $index => $chunk) {
        $reader->push($chunk);
        unset($chunks[$index], $chunk);

        while (($frame = $reader->next()) !== null) {
            $odd += $frame->type !== FrameType::DATA || $frame->payload === '' ? 1 : 0;
            hash_update($hash, $frame->payload);
            ++$pieces;
        }

        $grown = max($grown, memory_get_usage() - $base);
    }

    expect(hash_final($hash))->toBe(hash('sha256', substr(str_repeat('0123456789', 419_431), 0, 4_194_304)))
        ->and($pieces)->toBeGreaterThan(4000)
        ->and($odd)->toBe(0)
        ->and($grown)->toBeLessThan(262_144)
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
    }

    expect($got)->toBe([[1, 'h1'], [0, 'b'], [0, 'o'], [0, 'd'], [0, 'y'], [0, 'm'], [0, 'o'], [0, 'r'], [0, 'e'], [1, 'trailers']]);
});

it('holds none of a large unknown frame it skips', function (): void {
    $chunks = str_split(Frames::encode(0x21, str_repeat('x', 4_194_304)) . Frames::encode(FrameType::HEADERS, 'h'), 1000);
    $reader = new FrameReader(65_536);
    $got = [];
    $base = memory_get_usage();
    $grown = 0;

    foreach ($chunks as $index => $chunk) {
        $reader->push($chunk);
        unset($chunks[$index], $chunk);

        while (($frame = $reader->next()) !== null) {
            $got[] = [$frame->type, $frame->payload];
        }

        $grown = max($grown, memory_get_usage() - $base);
    }

    expect($got)->toBe([[1, 'h']])
        ->and($grown)->toBeLessThan(262_144)
        ->and($reader->midFrame())->toBeFalse();
});

it('yields DATA, also of no bytes, HEADERS and nothing for skipped frames when pushed whole', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push(Frames::encode(FrameType::HEADERS, 'a') . Frames::encode(0x21, 'zzz') . Frames::encode(FrameType::DATA, '') . Frames::encode(FrameType::DATA, 'd') . Frames::encode(0x40, '') . Frames::encode(FrameType::HEADERS, 'b'));

    $got = [];

    while (($frame = $reader->next()) !== null) {
        $got[] = $frame->type . ':' . $frame->payload;
    }

    expect($got)->toBe(['1:a', '0:', '0:d', '1:b']);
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

it('returns each of half a million zero-length DATA frames', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push(str_repeat("\x00\x00", 500_000) . Frames::encode(FrameType::HEADERS, 'x'));
    $empty = 0;

    while (($frame = $reader->next()) instanceof Frame && $frame->type === FrameType::DATA && $frame->payload === '') {
        ++$empty;
    }

    expect($empty)->toBe(500_000)
        ->and($frame)->toEqual(new Frame(FrameType::HEADERS, 'x'))
        ->and($reader->next())->toBeNull()
        ->and($reader->midFrame())->toBeFalse();
});

it('returns a zero-length DATA frame whose header arrives a byte at a time', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push("\x00");
    $first = $reader->next();
    $reader->push("\x00");

    expect($first)->toBeNull()
        ->and($reader->next())->toEqual(new Frame(FrameType::DATA, ''))
        ->and($reader->next())->toBeNull()
        ->and($reader->midFrame())->toBeFalse();
});

it('reads many small frames from one push in linear time', function (): void {
    $reader = new FrameReader(65_536);
    $reader->push(str_repeat("\x21\x01a", 200_000) . str_repeat(Frames::encode(FrameType::HEADERS, 'x'), 10));
    $start = hrtime(true);
    $seen = 0;

    while ($reader->next() !== null) {
        ++$seen;
    }

    expect($seen)->toBe(10)->and((hrtime(true) - $start) / 1e9)->toBeLessThan(2.0);
});
