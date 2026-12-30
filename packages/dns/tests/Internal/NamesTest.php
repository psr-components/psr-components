<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Internal\Malformed;
use PsrComponents\Dns\Internal\Names;

dataset('names on the wire', [
    'plain' => ["\x07example\x03com\x00", 0, 'example.com', 13],
    'the root' => ["\x00", 0, '.', 1],
    'through a pointer' => ["\x07example\x03com\x00\x03www\xc0\x00", 13, 'www.example.com', 19],
    'a dot and a backslash inside a label' => ["\x04a.b\\\x00", 0, 'a\.b\\\\', 6],
    'bytes that do not print' => ["\x02\x00\xff\x00", 0, '\000\255', 4],
    '255 bytes on the wire' => [str_repeat("\x3f" . str_repeat('a', 63), 3) . "\x3d" . str_repeat('a', 61) . "\x00", 0, implode('.', [...array_fill(0, 3, str_repeat('a', 63)), str_repeat('a', 61)]), 255],
]);

it('reads a name', function (string $message, int $offset, string $name, int $after): void {
    expect(Names::read($message, $offset))->toBe([$name, $after]);
})->with('names on the wire');

it('refuses a name it cannot read safely', function (string $message, int $offset, string $what): void {
    expect(static fn(): array => Names::read($message, $offset))->toThrow(Malformed::class, $what);
})->with([
    'a pointer to itself' => ["\xc0\x00", 0, 'does not point back'],
    'a pointer forward' => ["\xc0\x02\x01a\x00", 0, 'does not point back'],
    'two pointers at each other' => ["\x01a\xc0\x04\x01b\xc0\x00", 4, 'does not point back'],
    'a pointer into its own piece' => ["\x01a\x01b\xc0\x02", 0, 'does not point back'],
    'a pointer cut in half' => ["\x01a\xc0", 0, 'cut off'],
    'a label past the end' => ["\x05ab", 0, 'past the end'],
    'no root before the end' => ["\x01a", 0, 'past the end'],
    'an offset past the end' => ["\x00", 1, 'past the end'],
    'a reserved label type' => ["\x40" . str_repeat('a', 64) . "\x00", 0, 'reserved'],
    'the other reserved label type' => ["\x80\x00", 0, 'reserved'],
    '257 bytes on the wire' => [str_repeat("\x3f" . str_repeat('a', 63), 4) . "\x00", 0, '255'],
    '257 bytes reached through a pointer' => [str_repeat("\x3f" . str_repeat('a', 63), 3) . "\x00" . "\x3f" . str_repeat('b', 63) . "\xc0\x00", 193, '255'],
]);

$chain = static function (int $pointers): array {
    $message = "\x01a\x00";

    for ($hop = 0; $hop < $pointers; ++$hop) {
        $message .= pack('n', 0xc000 | ($hop === 0 ? 0 : 1 + 2 * $hop));
    }

    return [$message, \strlen($message) - 2];
};

it('reads a name reached through 127 pointers, as many as a name of 255 bytes can need', function () use ($chain): void {
    [$message, $offset] = $chain(127);

    expect(Names::read($message, $offset))->toBe(['a', $offset + 2]);
});

it('refuses a name that follows more pointers than a name of 255 bytes can need', function (int $pointers) use ($chain): void {
    [$message, $offset] = $chain($pointers);

    expect(static fn(): array => Names::read($message, $offset))->toThrow(Malformed::class, 'follows too many compression pointers');
})->with(['128 pointers' => 128, '8,000 pointers' => 8_000]);

it('says in the message what was wrong', function (): void {
    expect(new Malformed('a label runs past the end of the message'))
        ->getMessage()->toContain('a label runs past the end of the message')
        ->what->toBe('a label runs past the end of the message');
});

it('checks a caller\'s name', function (string $given, string $checked): void {
    expect(Names::ascii($given))->toBe($checked);
})->with([
    ['example.com', 'example.com'], ['Example.COM.', 'Example.COM'], ['.', '.'], ['_443._tcp.example.com', '_443._tcp.example.com'],
    ['xn--bcher-kva.example', 'xn--bcher-kva.example'], [str_repeat('a', 63) . '.example', str_repeat('a', 63) . '.example'],
    '253 characters' => [implode('.', array_fill(0, 127, 'a')), implode('.', array_fill(0, 127, 'a'))],
    '253 characters and a trailing dot' => [implode('.', array_fill(0, 127, 'a')) . '.', implode('.', array_fill(0, 127, 'a'))],
]);

it('refuses a name that cannot be a DNS name', function (string $given, string $why): void {
    expect(static fn(): string => Names::ascii($given))->toThrow(InvalidName::class, $why);
})->with([
    ['', 'empty'], ['a..b', 'empty label'], ['..', 'empty label'], ['.example', 'empty label'], [str_repeat('a', 64) . '.example', '63'],
    [implode('.', array_fill(0, 128, 'a')), '253'], ['ex ample.com', 'letters, digits, hyphens and underscores'], ["a\x00b.example", 'letters, digits, hyphens and underscores'],
    ["a\nb.example", 'letters, digits, hyphens and underscores'],
]);

it('names the caller\'s name in the exception', function (): void {
    expect(static fn(): string => Names::ascii('ex ample.com.'))->toThrow(static function (InvalidName $exception): void {
        expect($exception->name)->toBe('ex ample.com.');
    });
});

it('writes a name back to its plain bytes', function (string $message, int $offset, string $name): void {
    expect(Names::wire($name))->toBe($offset === 0 ? $message : "\x03www\x07example\x03com\x00");
})->with('names on the wire');

it('writes escapes and plain names alike', function (string $name, string $wire): void {
    expect(Names::wire($name))->toBe($wire);
})->with([
    ['Example.COM', "\x07Example\x03COM\x00"],
    ['_443._tcp.example', "\x04_443\x04_tcp\x07example\x00"],
    ['a\b.c', "\x02ab\x01c\x00"],
    ['\065\066', "\x02AB\x00"],
    ['\06a', "\x0306a\x00"],
]);

it('refuses to write a name the wire cannot carry', function (string $name, string $why): void {
    expect(static fn(): string => Names::wire($name))->toThrow(InvalidName::class, $why);
})->with([
    'a label over 63 bytes' => [str_repeat('a', 64) . '.example', '63'],
    'a label over 63 bytes once unescaped' => [str_repeat('\097', 64), '63'],
    'an empty label' => ['a..b', 'empty label'],
    'an empty escaped label' => ['a\.b..c', 'empty label'],
    'a trailing dot' => ['example.', 'empty label'],
    'over 255 bytes' => [implode('.', array_fill(0, 4, str_repeat('a', 63))), '255'],
    'a lone backslash at the end' => ['a\\', 'backslash'],
    'an escape above 255' => ['a\256', '255'],
]);

it('compares names in ASCII letter case alone', function (): void {
    expect(Names::same('Example.COM', 'example.com'))->toBeTrue()
        ->and(Names::same('example.com', 'example.org'))->toBeFalse()
        ->and(Names::same("\xc4.example", "\xe4.example"))->toBeFalse()
        ->and(Names::same('a\.b', 'A\.B'))->toBeTrue();
});

it('takes as valid exactly what ascii() returns unchanged, for a name read from the wire', function (string $name, bool $valid): void {
    try {
        $same = Names::ascii($name) === $name;
    } catch (InvalidName) {
        $same = false;
    }

    expect([Names::valid($name), $same])->toBe([$valid, $valid]);
})->with([
    'a host name' => ['host.example.com', true],
    'letters in both cases, digits, hyphens and underscores' => ['Host-1_a.Example', true],
    'the root' => ['.', true],
    'a label of 63 characters' => [str_repeat('a', 63) . '.example', true],
    'an escaped space' => ['bad\\032host.example', false],
    'an escaped dot' => ['a\\.b.example', false],
    'a label of 64 characters' => [str_repeat('a', 64) . '.example', false],
    'longer than 253 characters' => [implode('.', array_fill(0, 4, str_repeat('a', 63))), false],
    'an empty label' => ['a..example', false],
]);

dataset('names at the limits of the quick check', function (): array {
    $cases = [
        'a label of 63 characters' => [str_repeat('a', 63), true],
        'a label of 64 characters' => [str_repeat('a', 64), false],
        'a label of 64 characters between two others' => ['a.' . str_repeat('a', 64) . '.b', false],
        'a name of 253 characters' => [implode('.', [str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 61)]), true],
        'a name of 254 characters' => [implode('.', [str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 62)]), false],
        'a name of 253 characters and one trailing dot' => [implode('.', [str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 61)]) . '.', true],
        'a name of 254 characters and one trailing dot' => [implode('.', [str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 63), str_repeat('a', 62)]) . '.', false],
        'one trailing dot' => ['example.com.', true],
        'two trailing dots' => ['example.com..', false],
        'an empty label in the middle' => ['a..b', false],
        'an empty label at the start' => ['.a', false],
    ];

    foreach (array_map(\chr(...), range(0, 0x7f)) as $char) {
        if ($char === '.') {
            continue;
        }

        $allowed = preg_match('/[A-Za-z0-9_-]/', $char) === 1;

        foreach (['start' => $char . 'ab', 'middle' => 'a' . $char . 'b', 'end' => 'ab' . $char] as $where => $label) {
            $cases[\sprintf('%s 0x%02x at the %s of a label', $allowed ? 'allowed' : 'refused', \ord($char), $where)] = [$label . '.example', $allowed];
        }
    }

    return $cases;
});

it('takes and refuses the same names on its quick check as on its full one', function (string $name, bool $valid): void {
    $fault = Closure::bind(static fn(string $name): ?string => Names::fault($name), null, Names::class);

    try {
        $quick = Names::ascii($name) === (str_ends_with($name, '.') ? substr($name, 0, -1) : $name);
    } catch (InvalidName) {
        $quick = false;
    }

    expect([$quick, $fault(str_ends_with($name, '.') ? substr($name, 0, -1) : $name) === null])->toBe([$valid, $valid]);
})->with('names at the limits of the quick check');
