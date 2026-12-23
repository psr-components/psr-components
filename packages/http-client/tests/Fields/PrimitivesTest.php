<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Fields\EncodingError;
use PsrComponents\Http\Client\Internal\Fields\Huffman;
use PsrComponents\Http\Client\Internal\Fields\Primitives;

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
    expect($call)->toThrow(EncodingError::class, $message);
})->with([
    'an integer past 2^31 - 1' => [function (): void {
        $offset = 0;
        Primitives::readInteger("\x1f\xff\xff\xff\xff\x0f", $offset, 5);
    }, 'an integer is larger than 2^31 - 1'],
    'an endless integer' => [function (): void {
        $offset = 0;
        Primitives::readInteger("\x1f" . str_repeat("\x80", 10) . "\x00", $offset, 5);
    }, 'an integer is encoded in too many bytes'],
    'an integer cut short' => [function (): void {
        $offset = 0;
        Primitives::readInteger("\x1f\x9a", $offset, 5);
    }, 'an integer is cut short'],
    'an empty block' => [function (): void {
        $offset = 0;
        Primitives::readInteger('', $offset, 5);
    }, 'an integer is cut short'],
    'a string longer than the block' => [function (): void {
        $offset = 0;
        Primitives::readString("\x0aabc", $offset, 100);
    }, 'a string is cut short'],
    'a plain string past the limit' => [function (): void {
        $offset = 0;
        Primitives::readString("\x05hello", $offset, 3);
    }, 'a string is longer than 3 bytes'],
    'Huffman padding of a whole byte' => [fn() => Huffman::decode("\x1f\xff", 10), 'a Huffman string has invalid padding'],
    'Huffman padding that is not all ones' => [fn() => Huffman::decode("\x18", 10), 'a Huffman string has invalid padding'],
    'the EOS symbol' => [fn() => Huffman::decode("\xff\xff\xff\xff", 10), 'a Huffman string contains the end-of-string symbol'],
    'Huffman output past the limit' => [fn() => Huffman::decode(Huffman::encode('hello'), 3), 'a Huffman string is longer than 3 bytes'],
    'the EOS symbol ending in the first half of a byte' => [fn() => Huffman::decode("\x07\xff\xff\xff\xff", 10), 'a Huffman string contains the end-of-string symbol'],
    'Huffman output past the limit in the first half of a byte' => [fn() => Huffman::decode(Huffman::encode('aa'), 1), 'a Huffman string is longer than 1 bytes'],
]);

it('writes and reads a string behind a 3-bit length prefix, as in RFC 9204 section 4.5.6', function (): void {
    $huffmanOffset = 0;
    $rawOffset = 0;
    $huffman = Primitives::string('www.example.com', 3, 0x20);
    $raw = Primitives::string("\x00\x01", 3, 0x20);

    expect(bin2hex($huffman))->toBe('2f05f1e3c2e5f23a6ba0ab90f4ff')
        ->and(Primitives::readString($huffman, $huffmanOffset, 100, 3))->toBe('www.example.com')
        ->and($huffmanOffset)->toBe(strlen($huffman))
        ->and(bin2hex($raw))->toBe('220001')
        ->and(Primitives::readString($raw, $rawOffset, 100, 3))->toBe("\x00\x01")
        ->and($rawOffset)->toBe(3);
});

it('keeps the pattern bits above a 3-bit literal-name string', function (): void {
    $offset = 0;
    $block = "\x33\x00\x01\x02\x3f\x05" . Huffman::encode('www.example.com');

    expect(Primitives::string("\x00\x01\x02", 3, 0x30))->toBe("\x33\x00\x01\x02")
        ->and(Primitives::string('www.example.com', 3, 0x30))->toBe(substr($block, 4))
        ->and(Primitives::readString($block, $offset, 100, 3))->toBe("\x00\x01\x02")
        ->and(Primitives::readString($block, $offset, 100, 3))->toBe('www.example.com')
        ->and($offset)->toBe(strlen($block));
});

it('reads the literal name custom-key of RFC 9204 Appendix B.2 behind a 5-bit length prefix', function (): void {
    $offset = 0;
    $bytes = (string) hex2bin('4a637573746f6d2d6b6579');

    expect(Primitives::readString($bytes, $offset, 100, 5))->toBe('custom-key')
        ->and($offset)->toBe(11);
});

it('refuses a 3-bit string cut short', function (): void {
    $offset = 0;

    expect(static function () use (&$offset): void {
        Primitives::readString("\x23ab", $offset, 100, 3);
    })->toThrow(EncodingError::class);
});
