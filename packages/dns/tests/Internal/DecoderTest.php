<?php

declare(strict_types=1);

use PsrComponents\Dns\Internal\Decoder;
use PsrComponents\Dns\Internal\Malformed;
use PsrComponents\Dns\Internal\Message;
use PsrComponents\Dns\Record\A;
use PsrComponents\Dns\Record\Cname;
use PsrComponents\Dns\Record\Mx;
use PsrComponents\Dns\Record\Raw;
use PsrComponents\Dns\Record\Soa;
use PsrComponents\Dns\Record\Txt;
use PsrComponents\Dns\RecordInterface;

$question = "\x07example\x03com\x00\x00\x01\x00\x01";
$header = static fn(int $questions = 1, int $answers = 0, int $authority = 0, int $additional = 0, int $flags = 0x8180): string => "\x12\x34" . pack('n5', $flags, $questions, $answers, $authority, $additional);
$record = static fn(string $data, int $type = 1, string $name = "\xc0\x0c", int $class = 1, int $ttl = 300): string => $name . pack('nnNn', $type, $class, $ttl, \strlen($data)) . $data;
$addresses = $header(answers: 2) . $question . $record("\xc0\x00\x02\x01") . $record("\xc0\x00\x02\x02");

it('reads the 61-byte reply the benchmarks decode', function () use ($addresses): void {
    $message = Decoder::message($addresses);

    expect(\strlen($addresses))->toBe(61)
        ->and(get_object_vars($message))->toEqual([
            'id' => 0x1234,
            'flags' => 0x8180,
            'rcode' => 0,
            'name' => 'example.com',
            'type' => 1,
            'answers' => [new A('example.com', 1, 300, "\xc0\x00\x02\x01", '192.0.2.1'), new A('example.com', 1, 300, "\xc0\x00\x02\x02", '192.0.2.2')],
            'authority' => [],
            'additional' => [],
            'udpSize' => null,
        ])
        ->and($message->answers)->each->toBeInstanceOf(A::class);
});

it('refuses every proper prefix of that reply', function () use ($addresses): void {
    for ($length = 0; $length < 61; ++$length) {
        expect(static fn(): Message => Decoder::message(substr($addresses, 0, $length)))->toThrow(Malformed::class);
    }
});

it('reads the 1,089-byte reply the benchmarks decode', function () use ($header, $question, $record): void {
    $string = str_repeat('abcdefghij', 4);
    $bytes = $header(answers: 20) . "\x07example\x03com\x00\x00\x10\x00\x01" . str_repeat($record("\x28" . $string, 16), 20);
    $message = Decoder::message($bytes);

    expect(\strlen($bytes))->toBe(1_089)
        ->and($message->type)->toBe(16)
        ->and($message->answers)->toHaveCount(20)
        ->and($message->answers)->each->toEqual(new Txt('example.com', 16, 300, "\x28" . $string, [$string], $string));
});

it('reads records in all three sections', function () use ($header, $question, $record): void {
    $soa = "\x03ns1\xc0\x0c\x0ahostmaster\xc0\x0c" . pack('N5', 1, 2, 3, 4, 5);
    $message = Decoder::message(
        $header(answers: 2, authority: 1, additional: 1)
        . $question
        . $record("\x03www\xc0\x0c", 5)
        . $record("\xc0\x00\x02\x01", 1, "\xc0\x29")
        . $record($soa, 6, ttl: 60)
        . $record("\xc0\x00\x02\x35", 1, "\x03ns1\xc0\x0c"),
    );

    expect($message->answers)->toEqual([new Cname('example.com', 5, 300, "\x03www\x07example\x03com\x00", 'www.example.com'), new A('www.example.com', 1, 300, "\xc0\x00\x02\x01", '192.0.2.1')])
        ->and($message->authority)->toEqual([new Soa('example.com', 6, 60, "\x03ns1\x07example\x03com\x00\x0ahostmaster\x07example\x03com\x00" . pack('N5', 1, 2, 3, 4, 5), 'ns1.example.com', 'hostmaster.example.com', 1, 2, 3, 4, 5)])
        ->and($message->additional)->toEqual([new A('ns1.example.com', 1, 300, "\xc0\x00\x02\x35", '192.0.2.53')]);
});

it('reads an owner name however it is written', function (string $name, string $owner) use ($header, $question, $record): void {
    expect(Decoder::message($header(answers: 1) . $question . $record("\xc0\x00\x02\x01", 1, $name))->answers)
        ->toEqual([new A($owner, 1, 300, "\xc0\x00\x02\x01", '192.0.2.1')]);
})->with([
    'a pointer to the question' => ["\xc0\x0c", 'example.com'],
    'in full' => ["\x07example\x03com\x00", 'example.com'],
    'in another letter case' => ["\x07EXAMPLE\x03com\x00", 'EXAMPLE.com'],
    'a pointer into the question' => ["\xc0\x14", 'com'],
    'a label and a pointer to the question' => ["\x03www\xc0\x0c", 'www.example.com'],
    'the root' => ["\x00", '.'],
]);

it('reads a reply with no question', function () use ($header, $record): void {
    $message = Decoder::message($header(questions: 0, answers: 1) . $record("\xc0\x00\x02\x01", 1, "\x07example\x03com\x00"));

    expect($message->name)->toBeNull()
        ->and($message->type)->toBe(0)
        ->and($message->answers)->toEqual([new A('example.com', 1, 300, "\xc0\x00\x02\x01", '192.0.2.1')]);
});

it('refuses a pointer to offset 12 where no question was read', function () use ($header, $record): void {
    expect(static fn(): Message => Decoder::message($header(questions: 0, answers: 1) . $record("\xc0\x00\x02\x01")))->toThrow(Malformed::class, 'does not point back');
});

it('counts a TTL with its top bit set as 0', function () use ($header, $question, $record): void {
    $message = Decoder::message($header(answers: 2) . $question . $record("\xc0\x00\x02\x01", ttl: 0x80000001) . $record("\xc0\x00\x02\x02", ttl: 0x7fffffff));

    expect(substr($record("\xc0\x00\x02\x01", ttl: 0x80000001), 6, 4))->toBe("\x80\x00\x00\x01")
        ->and(array_map(static fn(RecordInterface $answer): int => $answer->ttl, $message->answers))->toBe([0, 2_147_483_647]);
});

it('reads the OPT record into the size and the response code and leaves it out of the records', function () use ($header, $question, $record): void {
    $opt = $record('', 41, "\x00", 1_232, 0x01000000);
    $message = Decoder::message($header(additional: 2, flags: 0x8180) . $question . $opt . $record("\xc0\x00\x02\x01"));

    expect($message->udpSize)->toBe(1_232)
        ->and($message->rcode)->toBe(16)
        ->and($message->flags)->toBe(0x8180)
        ->and($message->additional)->toEqual([new A('example.com', 1, 300, "\xc0\x00\x02\x01", '192.0.2.1')]);
});

it('reads the response code from the header and the OPT record together', function (int $flags, ?int $extended, int $rcode, ?int $size) use ($header, $question, $record): void {
    $message = Decoder::message($header(additional: $extended === null ? 0 : 1, flags: $flags) . $question . ($extended === null ? '' : $record("\x00\x0a\x00\x00", 41, "\x00", 4_096, ($extended << 24) | 0x8000)));

    expect([$message->rcode, $message->udpSize, $message->flags, $message->additional])->toBe([$rcode, $size, $flags, []]);
})->with([
    'no such name, without an OPT record' => [0x8183, null, 3, null],
    'no such name, with one' => [0x8183, 0, 3, 4_096],
    'a bad version (16)' => [0x8180, 1, 16, 4_096],
    'a bad cookie (23)' => [0x8187, 1, 23, 4_096],
    'the highest code' => [0x818f, 255, 4_095, 4_096],
]);

it('takes an OPT record in any section and under any name, and never as a record', function (int $answers, int $authority, int $additional, string $name, int $size) use ($header, $question, $record): void {
    $message = Decoder::message($header(answers: $answers, authority: $authority, additional: $additional) . $question . $record('', 41, $name, $size, 0x01000000));

    expect([$message->udpSize, $message->rcode, $message->answers, $message->authority, $message->additional])->toBe([$size, 16, [], [], []]);
})->with([
    'among the answers' => [1, 0, 0, "\x00", 1_232],
    'in the authority section' => [0, 1, 0, "\x00", 1_232],
    'among the additional records' => [0, 0, 1, "\x00", 1_232],
    'under the name of the question' => [0, 0, 1, "\xc0\x0c", 4_096],
    'offering one byte, which reads as class IN' => [1, 0, 0, "\x00", 1],
]);

it('takes the last OPT record of several', function () use ($header, $question, $record): void {
    $message = Decoder::message($header(additional: 3) . $question . $record('', 41, "\x00", 512, 0x02000000) . $record('', 41, "\x00", 1_232, 0x01000000) . $record('', 41, "\x00", 4_096, 0));

    expect([$message->udpSize, $message->rcode, $message->additional])->toBe([4_096, 0, []]);
});

it('leaves out a record of a class other than IN without reading its data', function () use ($header, $question, $record): void {
    $message = Decoder::message($header(answers: 3) . $question . $record("\xc0\x00\x02\x01") . $record("\x07", 1, "\xc0\x0c", 3) . $record("\xc0\x00\x02\x02"));

    expect($message->answers)->toEqual([new A('example.com', 1, 300, "\xc0\x00\x02\x01", '192.0.2.1'), new A('example.com', 1, 300, "\xc0\x00\x02\x02", '192.0.2.2')]);
});

it('keeps a type with no class of its own as its data', function () use ($header, $question, $record): void {
    expect(Decoder::message($header(answers: 1) . $question . $record("\x03www\xc0\x0c", 99))->answers)->toEqual([new Raw('example.com', 99, 300, "\x03www\xc0\x0c")]);
});

it('ignores bytes after the last record', function () use ($addresses): void {
    expect(Decoder::message($addresses . "\x00\xff trailing"))->toEqual(Decoder::message($addresses));
});

it('refuses a message that is not what its header says', function (string $bytes, string $what): void {
    expect(static fn(): Message => Decoder::message($bytes))->toThrow(Malformed::class, $what);
})->with([
    'nothing' => ['', 'the header is cut off'],
    'eleven bytes' => [str_repeat("\x00", 11), 'the header is cut off'],
    'two questions' => [$header(questions: 2) . $question . $question, 'more than one question'],
    'a question of class 3' => [$header() . "\x07example\x03com\x00\x00\x01\x00\x03", 'the question is not of class IN'],
    'a question promised and absent' => [$header(), 'a name runs past the end'],
    'a question cut inside its type' => [$header() . "\x07example\x03com\x00\x00", 'the question is cut off'],
    'a question cut inside its class' => [$header() . "\x07example\x03com\x00\x00\x01\x00", 'the question is cut off'],
    'a question whose name points at itself' => [$header() . "\xc0\x0c\x00\x01\x00\x01", 'does not point back'],
    'an answer promised and absent' => [$header(answers: 1) . $question, 'a name runs past the end'],
    'three answers promised and two there' => [$header(answers: 3) . $question . $record("\xc0\x00\x02\x01") . $record("\xc0\x00\x02\x02"), 'a name runs past the end'],
    'an authority record promised and absent' => [$header(authority: 1) . $question, 'a name runs past the end'],
    'an additional record promised and absent' => [$header(additional: 65_535) . $question . $record("\xc0\x00\x02\x01"), 'a name runs past the end'],
    'a record cut after its name' => [$header(answers: 1) . $question . "\xc0\x0c", 'a record is cut off'],
    'a record cut inside its length' => [$header(answers: 1) . $question . "\xc0\x0c\x00\x01\x00\x01\x00\x00\x01\x2c\x00", 'a record is cut off'],
    'a record whose data runs past the end' => [$header(answers: 1) . $question . "\xc0\x0c\x00\x01\x00\x01\x00\x00\x01\x2c\x00\x04\xc0\x00\x02", 'the data of a record runs past the end'],
    'a record of another class whose data runs past the end' => [$header(answers: 1) . $question . "\xc0\x0c\x00\x01\x00\x03\x00\x00\x01\x2c\x00\x04\xc0\x00\x02", 'the data of a record runs past the end'],
    'an OPT record whose data runs past the end' => [$header(additional: 1) . $question . "\x00\x00\x29\x04\xd0\x00\x00\x00\x00\x00\x01", 'the data of a record runs past the end'],
    'an owner name that points forward' => [$header(answers: 1) . $question . $record("\xc0\x00\x02\x01", 1, "\xc0\x30"), 'does not point back'],
    'an owner name cut inside a pointer' => [$header(answers: 1) . $question . "\xc0", 'cut off'],
    'an A record of five bytes' => [$header(answers: 1) . $question . $record("\xc0\x00\x02\x01\x00"), 'an A record is not 4 bytes long'],
    'an A record of five bytes in the additional section' => [$header(additional: 1) . $question . $record("\xc0\x00\x02\x01\x00"), 'an A record is not 4 bytes long'],
    'SVCB keys that do not strictly increase' => [$header(answers: 1) . $question . $record("\x00\x01\x00\x00\x03\x00\x02\x00\x35\x00\x03\x00\x02\x00\x35", 64), 'do not strictly increase'],
    'a CNAME whose name runs into the next record' => [$header(answers: 2) . $question . "\xc0\x0c" . pack('nnNn', 5, 1, 300, 2) . "\x03www\xc0\x0c" . $record("\xc0\x00\x02\x01"), 'is not one name'],
]);

it('throws nothing but its own error on bytes that are no message', function (string $bytes): void {
    try {
        Decoder::message($bytes);
        $thrown = null;
    } catch (Throwable $exception) {
        $thrown = $exception::class;
    }

    expect($thrown)->toBeIn([null, Malformed::class])
        ->and(Decoder::peek($bytes))->toBeNull();
})->with([
    'bytes above 0x7f' => [str_repeat("\xff", 64)],
    'zeroes with counts of 65,535' => [str_repeat("\x00", 4) . str_repeat("\xff", 8) . str_repeat("\x00", 64)],
    'text' => ["\x00\x01 not a message"],
    'a header alone that promises a question' => ["\x12\x34\x81\x80\x00\x01\x00\x00\x00\x00\x00\x00"],
]);

it('peeks at the header and the question', function () use ($addresses, $header, $question): void {
    expect(Decoder::peek($addresses))->toBe([0x1234, 0x8180, 'example.com', 1])
        ->and(Decoder::peek($header(flags: 0x0100) . "\x03WWW\x07Example\x03com\x00\x00\x1c\x00\x01"))->toBe([0x1234, 0x0100, 'WWW.Example.com', 28])
        ->and(Decoder::peek($header(answers: 9) . $question))->toBe([0x1234, 0x8180, 'example.com', 1]);
});

it('peeks at nothing it cannot read, and never throws', function (string $bytes): void {
    expect(Decoder::peek($bytes))->toBeNull();
})->with([
    'the first 11 bytes' => [substr($addresses, 0, 11)],
    'nothing' => [''],
    'no question' => [$header(questions: 0, answers: 1) . $record("\xc0\x00\x02\x01", 1, "\x07example\x03com\x00")],
    'two questions' => [$header(questions: 2) . $question . $question],
    'a question of class 3' => [$header() . "\x07example\x03com\x00\x00\x01\x00\x03"],
    'a question whose name is a pointer to itself' => [$header() . "\xc0\x0c\x00\x01\x00\x01"],
    'a question whose name runs past the end' => [$header() . "\x07example\x03com"],
    'a question cut inside its type' => [$header() . "\x07example\x03com\x00\x00"],
    'a question cut inside its class' => [$header() . "\x07example\x03com\x00\x00\x01\x00"],
]);

it('agrees with the whole message about every reply it peeks at', function () use ($addresses, $header, $question, $record): void {
    foreach ([$addresses, $header(additional: 1, flags: 0x8583) . $question . $record('', 41, "\x00", 1_232, 0)] as $bytes) {
        $message = Decoder::message($bytes);

        expect(Decoder::peek($bytes))->toBe([$message->id, $message->flags, $message->name, $message->type]);
    }
});

it('reads one whole record that stands alone', function (): void {
    $mx = Decoder::record("\x07example\x03com\x00" . pack('nnNn', 15, 1, 300, 20) . "\x00\x0a\x04mail\x07example\x03com\x00");

    expect($mx)->toBeInstanceOf(Mx::class)
        ->and(get_object_vars($mx))->toBe(['name' => 'example.com', 'type' => 15, 'ttl' => 300, 'data' => "\x00\x0a\x04mail\x07example\x03com\x00", 'preference' => 10, 'exchange' => 'mail.example.com'])
        ->and(Decoder::record("\x00" . pack('nnNn', 1, 1, 0x80000000, 4) . "\xc0\x00\x02\x01"))->toEqual(new A('.', 1, 0, "\xc0\x00\x02\x01", '192.0.2.1'))
        ->and(Decoder::record("\x01a\x00" . pack('nnNn', 99, 1, 5, 0)))->toEqual(new Raw('a', 99, 5, ''));
});

it('refuses bytes that are not one whole record', function (string $bytes, string $what): void {
    expect(static fn(): RecordInterface => Decoder::record($bytes))->toThrow(Malformed::class, $what);
})->with([
    'nothing' => ['', 'a name runs past the end'],
    'a name alone' => ["\x07example\x03com\x00", 'a record is cut off'],
    'cut inside its length' => ["\x07example\x03com\x00" . substr(pack('nnNn', 1, 1, 300, 4), 0, 9), 'a record is cut off'],
    'data cut by one byte' => ["\x07example\x03com\x00" . pack('nnNn', 1, 1, 300, 4) . "\xc0\x00\x02", 'the data of a record runs past the end'],
    'one byte after its data' => ["\x07example\x03com\x00" . pack('nnNn', 1, 1, 300, 4) . "\xc0\x00\x02\x01\x00", 'bytes follow a record that should stand alone'],
    'a class other than IN' => ["\x07example\x03com\x00" . pack('nnNn', 1, 3, 300, 4) . "\xc0\x00\x02\x01", 'a record is not of class IN'],
    'data that does not fit its type' => ["\x07example\x03com\x00" . pack('nnNn', 1, 1, 300, 5) . "\xc0\x00\x02\x01\x00", 'an A record is not 4 bytes long'],
    'a name that is a pointer' => ["\xc0\x00" . pack('nnNn', 1, 1, 300, 4) . "\xc0\x00\x02\x01", 'does not point back'],
    'data that points at the name' => ["\x07example\x03com\x00" . pack('nnNn', 5, 1, 300, 6) . "\x03www\xc0\x00", 'does not point back'],
    'data that points into itself' => ["\x07example\x03com\x00" . pack('nnNn', 15, 1, 300, 4) . "\x00\x0a\xc0\x00", 'a name is compressed in data that stands alone'],
]);
