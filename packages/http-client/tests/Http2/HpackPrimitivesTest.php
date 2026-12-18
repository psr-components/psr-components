<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http2\ErrorCode;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Huffman;
use PsrComponents\Http\Client\Internal\Http2\Hpack\Primitives;
use PsrComponents\Http\Client\Internal\Http2\Hpack\StaticTable;
use PsrComponents\Http\Client\Internal\Http2\ProtocolError;

function compressionError(Closure $call): ?ProtocolError
{
    try {
        $call();
    } catch (ProtocolError $error) {
        return $error;
    }

    return null;
}

it('encodes the integers of RFC 7541 C.1', function (int $value, int $prefix, string $hex): void {
    $offset = 0;
    $bytes = Primitives::integer($value, $prefix, 0);

    expect(bin2hex($bytes))->toBe($hex)
        ->and(Primitives::readInteger($bytes, $offset, $prefix))->toBe($value)
        ->and($offset)->toBe(strlen($bytes));
})->with([
    'ten in a 5-bit prefix' => [10, 5, '0a'],
    '1337 in a 5-bit prefix' => [1337, 5, '1f9a0a'],
    '42 in an 8-bit prefix' => [42, 8, '2a'],
    'the prefix maximum' => [31, 5, '1f00'],
]);

it('keeps the flag bits above an integer prefix', function (): void {
    $offset = 0;

    expect(bin2hex(Primitives::integer(10, 5, 0xe0)))->toBe('ea')
        ->and(Primitives::readInteger("\xea", $offset, 5))->toBe(10);
});

it('Huffman-codes the strings of RFC 7541 C.4', function (string $text, string $hex): void {
    expect(bin2hex(Huffman::encode($text)))->toBe($hex)
        ->and(Huffman::decode((string) hex2bin($hex), 100))->toBe($text)
        ->and(Huffman::length($text))->toBe(strlen($hex) / 2);
})->with([
    ['www.example.com', 'f1e3c2e5f23a6ba0ab90f4ff'],
    ['no-cache', 'a8eb10649cbf'],
    ['custom-key', '25a849e95ba97d7f'],
    ['custom-value', '25a849e95bb8e8b4bf'],
]);

it('Huffman-codes every byte value', function (): void {
    $all = implode('', array_map(chr(...), range(0, 255)));

    expect(Huffman::decode(Huffman::encode($all), 256))->toBe($all)
        ->and(Huffman::decode(Huffman::encode(strrev($all) . $all), 512))->toBe(strrev($all) . $all)
        ->and(Huffman::decode('', 0))->toBe('');
});

it('writes a string with Huffman coding only when it is shorter', function (): void {
    $offset = 0;
    $coded = Primitives::string('www.example.com');
    $plainOffset = 0;
    $plain = Primitives::string("\x00\x01");

    expect(bin2hex($coded))->toBe('8cf1e3c2e5f23a6ba0ab90f4ff')
        ->and(Primitives::readString($coded, $offset, 100))->toBe('www.example.com')
        ->and($offset)->toBe(13)
        ->and(bin2hex($plain))->toBe('020001')
        ->and(Primitives::readString($plain, $plainOffset, 100))->toBe("\x00\x01");
});

it('refuses malformed integers, strings and Huffman codes', function (Closure $call, string $message): void {
    $error = compressionError($call);

    expect($error?->error)->toBe(ErrorCode::CompressionError)
        ->and($error?->stream)->toBeNull()
        ->and($error?->getMessage())->toContain($message);
})->with([
    'an integer past 2^31 - 1' => [function (): void {
        $offset = 0;
        Primitives::readInteger("\x1f\xff\xff\xff\xff\x0f", $offset, 5);
    }, 'integer'],
    'an endless integer' => [function (): void {
        $offset = 0;
        Primitives::readInteger("\x1f" . str_repeat("\x80", 10) . "\x00", $offset, 5);
    }, 'integer'],
    'an integer cut short' => [function (): void {
        $offset = 0;
        Primitives::readInteger("\x1f\x9a", $offset, 5);
    }, 'ends'],
    'an empty block' => [function (): void {
        $offset = 0;
        Primitives::readInteger('', $offset, 5);
    }, 'ends'],
    'a string longer than the block' => [function (): void {
        $offset = 0;
        Primitives::readString("\x0aabc", $offset, 100);
    }, 'ends'],
    'a plain string past the limit' => [function (): void {
        $offset = 0;
        Primitives::readString("\x05hello", $offset, 3);
    }, 'longer than'],
    'Huffman padding of a whole byte' => [fn() => Huffman::decode("\x1f\xff", 10), 'padding'],
    'Huffman padding that is not all ones' => [fn() => Huffman::decode("\x18", 10), 'padding'],
    'the EOS symbol' => [fn() => Huffman::decode("\xff\xff\xff\xff", 10), 'end-of-string'],
    'Huffman output past the limit' => [fn() => Huffman::decode(Huffman::encode('hello'), 3), 'longer than'],
]);

it('finds entries in the static table', function (): void {
    expect(StaticTable::ENTRIES)->toHaveCount(61)
        ->and(StaticTable::ENTRIES[0])->toBe([':authority', ''])
        ->and(StaticTable::ENTRIES[60])->toBe(['www-authenticate', ''])
        ->and(StaticTable::find(':method', 'GET'))->toBe([2, true])
        ->and(StaticTable::find(':method', 'PUT'))->toBe([2, false])
        ->and(StaticTable::find(':status', '404'))->toBe([13, true])
        ->and(StaticTable::find('x-custom', ''))->toBe([0, false]);
});
