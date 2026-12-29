<?php

declare(strict_types=1);

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Internal\Decoder;
use PsrComponents\Dns\Internal\Encoder;
use PsrComponents\Dns\Internal\Message;
use PsrComponents\Dns\Internal\Records;

it('writes a query', function (): void {
    $plain = "\x12\x34\x01\x00\x00\x01\x00\x00\x00\x00\x00\x00\x07example\x03com\x00\x00\x01\x00\x01";

    expect(Encoder::query(0x1234, 'example.com', 1, false))->toBe($plain)
        ->and(Encoder::query(0x1234, 'example.com', 1))->toBe(substr($plain, 0, 11) . "\x01" . substr($plain, 12) . "\x00\x00\x29\x04\xd0\x00\x00\x00\x00\x00\x00")
        ->and(Encoder::query(0x1234, 'example.com', 1, true))->toBe(Encoder::query(0x1234, 'example.com', 1));
});

it('writes a query the decoder reads back', function (int $id, string $name, int $type, bool $edns): void {
    $bytes = Encoder::query($id, $name, $type, $edns);

    expect(Decoder::peek($bytes))->toBe([$id, 0x0100, $name, $type])
        ->and(Decoder::message($bytes))->toEqual(new Message($id, 0x0100, 0, $name, $type, udpSize: $edns ? 1_232 : null));
})->with([
    'an address' => [0, 'example.com', 1, true],
    'the root' => [65_535, '.', 2, false],
    'a type with no class of its own' => [0xbeef, '_443._tcp.Example.com', 65_535, true],
    'a label with a dot in it' => [1, 'a\.b.example', 16, false],
]);

it('refuses to write a query for a name that cannot go on the wire', function (): void {
    expect(static fn(): string => Encoder::query(1, 'a..b', 1))->toThrow(InvalidName::class);
});

it('writes a message the decoder reads back as the same message', function (Closure $build): void {
    $message = $build();

    expect($message)->toBeInstanceOf(Message::class)
        ->and(Decoder::message(Encoder::message($message)))->toEqual($message);
})->with([
    'records in all three sections, an OPT record and an extended code' => [static fn(): Message => new Message(
        0x1234,
        0x8587,
        23,
        'example.com',
        15,
        [Records::from('example.com', 15, 300, "\x00\x0a\x04mail\x07example\x03com\x00"), Records::from('example.com', 15, 0, "\x00\x14\x00")],
        [Records::from('example.com', 6, 60, "\x03ns1\x07example\x03com\x00\x0ahostmaster\x07example\x03com\x00" . pack('N5', 1, 2, 3, 4, 5)), Records::from('example.com', 2, 2_147_483_647, "\x03ns1\x07example\x03com\x00")],
        [Records::from('mail.example.com', 1, 300, "\xc0\x00\x02\x01"), Records::from('mail.example.com', 28, 300, "\x20\x01\x0d\xb8" . str_repeat("\x00", 11) . "\x01"), Records::from('a\.b.example.com', 99, 1, '')],
        1_232,
    )],
    'no question and no records' => [static fn(): Message => new Message(7, 0x8000, 0, null, 0)],
    'a question alone' => [static fn(): Message => new Message(7, 0x8403, 3, '.', 255)],
    'an OPT record alone' => [static fn(): Message => new Message(65_535, 0xffff, 4_095, 'example.com', 1, udpSize: 65_535)],
    'every typed record' => [static fn(): Message => new Message(1, 0x8180, 0, 'example.com', 255, [
        Records::from('example.com', 1, 1, "\xc0\x00\x02\x01"),
        Records::from('example.com', 28, 2, str_repeat("\x00", 15) . "\x01"),
        Records::from('example.com', 5, 3, "\x03www\x07example\x03com\x00"),
        Records::from('example.com', 39, 4, "\x07example\x03net\x00"),
        Records::from('example.com', 2, 5, "\x03ns1\x07example\x03com\x00"),
        Records::from('example.com', 12, 6, "\x04host\x07example\x03com\x00"),
        Records::from('example.com', 15, 7, "\x00\x0a\x04mail\x07example\x03com\x00"),
        Records::from('example.com', 16, 8, "\x05hello\x05world"),
        Records::from('example.com', 6, 9, "\x00\x00" . pack('N5', 1, 2, 3, 4, 5)),
        Records::from('example.com', 33, 10, pack('n3', 10, 60, 5060) . "\x03sip\x07example\x03com\x00"),
        Records::from('example.com', 35, 11, pack('n2', 100, 10) . "\x01S\x07SIP+D2U\x00\x04_sip\x04_udp\x07example\x03com\x00"),
        Records::from('example.com', 257, 12, "\x80\x05issueca1.example.net"),
        Records::from('example.com', 64, 13, "\x00\x10\x03foo\x07example\x03org\x00\x00\x00\x00\x04\x00\x01\x00\x04\x00\x01\x00\x09\x02h2\x05h3-19\x00\x04\x00\x04\xc0\x00\x02\x01"),
        Records::from('example.com', 65, 14, "\x00\x00\x03foo\x07example\x03com\x00"),
        Records::from('example.com', 52, 15, "\x00\x00\x01" . str_repeat("\xab", 32)),
        Records::from('example.com', 44, 16, "\x02\x01" . str_repeat("\xcd", 20)),
        Records::from('example.com', 99, 17, "\x0bv=spf1 -all"),
    ])],
]);

it('writes every record in full, with no compression', function (): void {
    $message = new Message(0x1234, 0x8180, 0, 'example.com', 1, [Records::from('example.com', 1, 300, "\xc0\x00\x02\x01")], [], [Records::from('example.com', 16, 5, "\x02hi")], 1_232);

    expect(Encoder::message($message))->toBe(
        "\x12\x34\x81\x80\x00\x01\x00\x01\x00\x00\x00\x02"
        . "\x07example\x03com\x00\x00\x01\x00\x01"
        . "\x07example\x03com\x00\x00\x01\x00\x01\x00\x00\x01\x2c\x00\x04\xc0\x00\x02\x01"
        . "\x07example\x03com\x00\x00\x10\x00\x01\x00\x00\x00\x05\x00\x03\x02hi"
        . "\x00\x00\x29\x04\xd0\x00\x00\x00\x00\x00\x00",
    );
});

it('writes the bits of the response code above the header\'s four into the OPT record', function (): void {
    expect(substr(Encoder::message(new Message(1, 0x8187, 23, null, 0, udpSize: 512)), 12))->toBe("\x00\x00\x29\x02\x00\x01\x00\x00\x00\x00\x00")
        ->and(substr(Encoder::message(new Message(1, 0x8187, 7, null, 0)), 2))->toBe("\x81\x87" . str_repeat("\x00", 8));
});

it('reads back what it wrote from the 61-byte reply as that reply\'s message', function (): void {
    $reply = "\x12\x34\x81\x80\x00\x01\x00\x02\x00\x00\x00\x00\x07example\x03com\x00\x00\x01\x00\x01"
        . "\xc0\x0c\x00\x01\x00\x01\x00\x00\x01\x2c\x00\x04\xc0\x00\x02\x01"
        . "\xc0\x0c\x00\x01\x00\x01\x00\x00\x01\x2c\x00\x04\xc0\x00\x02\x02";
    $message = Decoder::message($reply);
    $written = Encoder::message($message);

    expect(\strlen($written))->toBe(61 + 2 * 11)
        ->and(Decoder::message($written))->toEqual($message);
});
