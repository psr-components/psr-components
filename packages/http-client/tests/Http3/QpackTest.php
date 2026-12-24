<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Fields\Primitives;
use PsrComponents\Http\Client\Internal\Http3\ErrorCode;
use PsrComponents\Http\Client\Internal\Http3\ProtocolError;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Decoder;
use PsrComponents\Http\Client\Internal\Http3\Qpack\DecoderInstructions;
use PsrComponents\Http\Client\Internal\Http3\Qpack\Encoder;
use PsrComponents\Http\Client\Internal\Http3\Qpack\EncoderInstructions;
use PsrComponents\Http\Client\Internal\Http3\Qpack\StaticTable;
use PsrComponents\Http\Client\Internal\Redaction;
use PsrComponents\Http\Client\Tests\Support\Http3\Caught;

it('names every HTTP/3 and QPACK error code', function (): void {
    expect(ErrorCode::cases())->toHaveCount(20)
        ->and(ErrorCode::RequestRejected->label())->toBe('H3_REQUEST_REJECTED')
        ->and(ErrorCode::NoError->label())->toBe('H3_NO_ERROR')
        ->and(ErrorCode::QpackDecompressionFailed->label())->toBe('QPACK_DECOMPRESSION_FAILED')
        ->and(ErrorCode::QpackEncoderStreamError->label())->toBe('QPACK_ENCODER_STREAM_ERROR')
        ->and(ErrorCode::QpackDecoderStreamError->label())->toBe('QPACK_DECODER_STREAM_ERROR')
        ->and(ErrorCode::describe(0x10b))->toBe('H3_REQUEST_REJECTED (0x10b)')
        ->and(ErrorCode::describe(0x200))->toBe('QPACK_DECOMPRESSION_FAILED (0x200)')
        ->and(ErrorCode::describe(0x1234))->toBe('error code 0x1234');
});

it('gives each error code its RFC value', function (string $name, int $value): void {
    expect(constant(ErrorCode::class . '::' . $name)->value)->toBe($value);
})->with([
    ['NoError', 0x100], ['GeneralProtocolError', 0x101], ['InternalError', 0x102], ['StreamCreationError', 0x103],
    ['ClosedCriticalStream', 0x104], ['FrameUnexpected', 0x105], ['FrameError', 0x106], ['ExcessiveLoad', 0x107],
    ['IdError', 0x108], ['SettingsError', 0x109], ['MissingSettings', 0x10a], ['RequestRejected', 0x10b],
    ['RequestCancelled', 0x10c], ['RequestIncomplete', 0x10d], ['MessageError', 0x10e], ['ConnectError', 0x10f],
    ['VersionFallback', 0x110], ['QpackDecompressionFailed', 0x200], ['QpackEncoderStreamError', 0x201], ['QpackDecoderStreamError', 0x202],
]);

it('carries its error code on a protocol error', function (): void {
    $error = new ProtocolError(ErrorCode::FrameError, 'the frame is wrong');

    expect($error->error)->toBe(ErrorCode::FrameError)->and($error->getMessage())->toBe('the frame is wrong');
});

it('holds the 99 entries of RFC 9204 Appendix A', function (): void {
    expect(StaticTable::ENTRIES)->toHaveCount(99)
        ->and(array_is_list(StaticTable::ENTRIES))->toBeTrue()
        ->and(StaticTable::ENTRIES[0])->toBe([':authority', ''])
        ->and(StaticTable::ENTRIES[1])->toBe([':path', '/'])
        ->and(StaticTable::ENTRIES[17])->toBe([':method', 'GET'])
        ->and(StaticTable::ENTRIES[25])->toBe([':status', '200'])
        ->and(StaticTable::ENTRIES[30])->toBe(['accept', 'application/dns-message'])
        ->and(StaticTable::ENTRIES[52])->toBe(['content-type', 'text/html; charset=utf-8'])
        ->and(StaticTable::ENTRIES[58])->toBe(['strict-transport-security', 'max-age=31536000; includesubdomains; preload'])
        ->and(StaticTable::ENTRIES[85])->toBe(['content-security-policy', "script-src 'none'; object-src 'none'; base-uri 'none'"])
        ->and(StaticTable::ENTRIES[98])->toBe(['x-frame-options', 'sameorigin']);
});

it('looks entries up by name and value', function (): void {
    expect(StaticTable::index(':method', 'GET'))->toBe(17)
        ->and(StaticTable::index(':method', 'PATCH'))->toBeNull()
        ->and(StaticTable::index('x-custom', ''))->toBeNull()
        ->and(StaticTable::nameIndex(':method'))->toBe(15)
        ->and(StaticTable::nameIndex('content-type'))->toBe(44)
        ->and(StaticTable::nameIndex('x-custom'))->toBeNull();
});

it('decodes the field section of RFC 9204 B.1', function (): void {
    expect(new Decoder()->decode(hex2bin('0000510b2f696e6465782e68746d6c')))->toBe([[':path', '/index.html']]);
});

it('encodes a static match as one Indexed Field Line', function (int $index): void {
    [$name, $value] = StaticTable::ENTRIES[$index];
    $line = $index < 63 ? chr(0xc0 | $index) : chr(0xff) . chr($index - 63);
    $section = new Encoder()->encode([[$name, $value]]);

    if (!str_starts_with($name, ':') && Redaction::sensitive($name)) {
        expect(ord($section[2]) & 0xf0)->toBe(0x70);
    } else {
        expect($section)->toBe("\x00\x00" . $line);
    }

    expect(new Decoder()->decode($section))->toBe([[$name, $value]]);
})->with(range(0, 98));

it('encodes a static name with another value as a Literal with Name Reference', function (int $index): void {
    [$name] = StaticTable::ENTRIES[$index];
    $section = new Encoder()->encode([[$name, 'another-value']]);
    $sensitive = !str_starts_with($name, ':') && Redaction::sensitive($name);

    expect(ord($section[2]) & 0xf0)->toBe($sensitive ? 0x70 : 0x50)
        ->and(new Decoder()->decode($section))->toBe([[$name, 'another-value']]);
})->with(fn(): array => array_keys(array_unique(array_column(StaticTable::ENTRIES, 0))));

it('encodes a name outside the table as a Literal with Literal Name', function (): void {
    $section = new Encoder()->encode([['x-custom', 'a'], ['x-other', str_repeat('b', 300)]]);

    expect(ord($section[2]) & 0xf0)->toBe(0x20)
        ->and(new Decoder()->decode($section))->toBe([['x-custom', 'a'], ['x-other', str_repeat('b', 300)]]);
});

it('never indexes sensitive fields', function (string $name, string $value, int $first): void {
    $section = new Encoder(['x-trace-id'])->encode([[$name, $value]]);

    expect(ord($section[2]) & 0xf0)->toBe($first)
        ->and(new Decoder()->decode($section))->toBe([[$name, $value]]);
})->with([
    'authorization with a static name' => ['authorization', 'Bearer abc', 0x70],
    'authorization with its static value' => ['authorization', '', 0x70],
    'cookie' => ['cookie', 'a=b', 0x70],
    'set-cookie' => ['set-cookie', 'a=b', 0x70],
    'a name Redaction flags' => ['x-api-token', 'abc', 0x30],
    'a configured credential header' => ['x-trace-id', 'abc', 0x30],
    'a custom header' => ['x-custom', 'abc', 0x20],
    'a pseudo-header Redaction would flag' => [':authority', 'example.com', 0x50],
    'a pseudo-header with a static value' => [':path', '/', 0xc0],
]);

it('rejects what a decoder cannot accept', function (string $hex, string $needle): void {
    $error = Caught::protocolError(static fn(): mixed => new Decoder()->decode(hex2bin($hex)));

    expect($error)->toBeInstanceOf(ProtocolError::class)
        ->and($error->error)->toBe(ErrorCode::QpackDecompressionFailed)
        ->and($error->getMessage())->toContain($needle);
})->with([
    'a Required Insert Count of 1' => ['0100', 'Required Insert Count'],
    'a Sign bit with a Required Insert Count of 0' => ['0080', 'negative Base'],
    'a Sign bit and a Delta Base with a Required Insert Count of 0' => ['0085' . 'd9', 'negative Base'],
    'a dynamic Indexed Field Line' => ['0000' . '81', 'dynamic table'],
    'a Post-Base Index line' => ['0000' . '10', 'post-base'],
    'a Post-Base Literal with Name Reference' => ['0000' . '00' . '00', 'post-base'],
    'a Literal with dynamic name reference' => ['0000' . '41' . '00', 'dynamic table'],
    'static index 99' => ['0000' . 'ff24', 'index 99'],
    'static name index 99' => ['0000' . '5f5400', 'index 99'],
    'an unterminated integer' => ['0000' . 'ffffffffffffffff', 'integer'],
    'a string longer than the section' => ['0000' . '2705', 'the QPACK field section cannot be decoded because a string is cut short'],
]);

it('rejects invalid Huffman data', function (): void {
    $error = Caught::protocolError(static fn(): mixed => new Decoder()->decode(hex2bin('000051' . '81ff')));

    expect($error?->error)->toBe(ErrorCode::QpackDecompressionFailed)
        ->and($error?->getMessage())->toStartWith('the QPACK field section ');
});

it('rejects a section truncated at every byte', function (): void {
    $section = hex2bin('0000510b2f696e6465782e68746d6c');

    foreach ([0, 1, ...range(3, 14)] as $length) {
        $error = Caught::protocolError(static fn(): mixed => new Decoder()->decode(substr($section, 0, $length)));

        expect($error?->error)->toBe(ErrorCode::QpackDecompressionFailed, "length $length");
    }

    expect(new Decoder()->decode(substr($section, 0, 2)))->toBe([]);
});

it('limits a decoded section to 65,536 bytes counted as name + value + 32', function (): void {
    $encoder = new Encoder();
    $atLimit = $encoder->encode([['x', str_repeat('a', 65_536 - 32 - 1)]]);
    $pastLimit = $encoder->encode([['x', str_repeat('a', 65_536 - 32)]]);

    expect(new Decoder()->decode($atLimit))->toHaveCount(1)
        ->and(new Decoder()->decode($pastLimit))->toBeNull();
});

it('limits a decoded section to 200 lines', function (): void {
    $encoder = new Encoder();
    $lines = static fn(int $count): array => array_fill(0, $count, ['x', '']);

    expect(new Decoder()->decode($encoder->encode($lines(200))))->toHaveCount(200)
        ->and(new Decoder()->decode($encoder->encode($lines(201))))->toBeNull();
});

it('treats one string past the section limit as too large, not malformed', function (string $value): void {
    $section = "\x00\x00" . Primitives::integer(1, 4, 0x50) . Primitives::string($value);

    expect(new Decoder()->decode($section))->toBeNull();
})->with([
    'a raw literal value of 70,000 bytes' => [str_repeat("\x00", 70_000)],
    'a Huffman-coded value decoding past 65,536' => [str_repeat('a', 66_000)],
]);

it('treats one literal name past the section limit as too large', function (): void {
    expect(new Decoder()->decode(new Encoder()->encode([[str_repeat("\x01", 70_000), 'v']])))->toBeNull()
        ->and(new Decoder()->decode(new Encoder()->encode([[str_repeat('a', 66_000), 'v']])))->toBeNull();
});

it('still rejects a literal that is cut short', function (): void {
    $section = "\x00\x00" . Primitives::integer(1, 4, 0x50) . Primitives::integer(70_000, 7, 0) . 'short';

    $error = Caught::protocolError(static fn(): mixed => new Decoder()->decode($section));

    expect($error?->error)->toBe(ErrorCode::QpackDecompressionFailed);
});

it('takes its limits from the constructor', function (): void {
    $section = new Encoder()->encode([['x', 'a'], ['y', 'b']]);

    expect(new Decoder(maxLines: 2)->decode($section))->toHaveCount(2)
        ->and(new Decoder(maxLines: 1)->decode($section))->toBeNull()
        ->and(new Decoder(maxSize: 68)->decode($section))->toHaveCount(2)
        ->and(new Decoder(maxSize: 67)->decode($section))->toBeNull();
});

it('accepts the encoder-stream instruction that sets capacity 0', function (): void {
    $instructions = new EncoderInstructions();

    expect(static function () use ($instructions): void {
        $instructions->feed("\x20");
        $instructions->feed("\x20\x20");
        $instructions->feed('');
    })->not->toThrow(ProtocolError::class);
});

it('rejects encoder-stream instructions that touch the dynamic table', function (string $hex): void {
    $bytes = hex2bin($hex);

    for ($split = 0; $split <= strlen($bytes); $split++) {
        $error = Caught::protocolError(static function () use ($bytes, $split): void {
            $instructions = new EncoderInstructions();
            $instructions->feed(substr($bytes, 0, $split));
            $instructions->feed(substr($bytes, $split));
        });

        expect($error?->error)->toBe(ErrorCode::QpackEncoderStreamError, "split $split");
    }
})->with([
    'capacity 1' => ['21'],
    'a larger capacity' => ['3f00'],
    'insert with name reference' => ['c00161'],
    'insert with literal name' => ['4101616101' . '62'],
    'duplicate' => ['00'],
]);

it('accepts a stream cancellation however it is split', function (string $hex): void {
    $bytes = hex2bin($hex);

    for ($split = 0; $split <= strlen($bytes); $split++) {
        expect(static function () use ($bytes, $split): void {
            $instructions = new DecoderInstructions();
            $instructions->feed(substr($bytes, 0, $split));
            $instructions->feed(substr($bytes, $split));
        })->not->toThrow(ProtocolError::class);
    }
})->with([
    'stream 1' => ['41'],
    'stream 63' => ['7f00'],
    'stream 1337' => ['7fda09'],
    'two in a row' => ['4141'],
]);

it('rejects decoder-stream instructions about the dynamic table', function (string $hex): void {
    $bytes = hex2bin($hex);

    for ($split = 0; $split <= strlen($bytes); $split++) {
        $error = Caught::protocolError(static function () use ($bytes, $split): void {
            $instructions = new DecoderInstructions();
            $instructions->feed(substr($bytes, 0, $split));
            $instructions->feed(substr($bytes, $split));
        });

        expect($error?->error)->toBe(ErrorCode::QpackDecoderStreamError, "split $split");
    }
})->with([
    'a section acknowledgment' => ['81'],
    'an insert count increment' => ['01'],
    'an insert count increment after a cancellation' => ['4101'],
]);

it('limits the partial decoder-stream instruction it holds to 10 bytes', function (): void {
    expect(static function (): void {
        new DecoderInstructions()->feed("\x7f" . str_repeat("\xff", 9));
    })->not->toThrow(ProtocolError::class);

    $error = Caught::protocolError(static function (): void {
        new DecoderInstructions()->feed("\x7f" . str_repeat("\xff", 10));
    });

    expect($error?->error)->toBe(ErrorCode::QpackDecoderStreamError);
});

it('rejects a cancellation whose stream ID is out of range', function (): void {
    $error = Caught::protocolError(static function (): void {
        new DecoderInstructions()->feed("\x7f" . str_repeat("\xff", 5) . "\x01");
    });

    expect($error?->error)->toBe(ErrorCode::QpackDecoderStreamError)
        ->and($error?->getMessage())->toBe('the stream cancellation the server sent cannot be decoded because an integer is larger than 2^31 - 1');
});
