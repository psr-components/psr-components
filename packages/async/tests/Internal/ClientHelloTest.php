<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\ClientHello;
use PsrComponents\Async\Tests\Support\Hellos;

it('reads the server name and the offered protocols in order', function (): void {
    $hello = ClientHello::read(Hellos::record('b.test', ['h2', 'http/1.1']));

    expect($hello?->name)->toBe('b.test')->and($hello?->protocols)->toBe(['h2', 'http/1.1']);
});

it('reads a hello with no extensions as no name and no protocols', function (): void {
    $hello = ClientHello::read(Hellos::record(null));

    expect($hello)->toBeInstanceOf(ClientHello::class)
        ->and($hello?->name)->toBeNull()
        ->and($hello?->protocols)->toBe([]);
});

it('reads each extension alone, and past ones it does not know', function (): void {
    expect(ClientHello::read(Hellos::record('a.test'))?->protocols)->toBe([])
        ->and(ClientHello::read(Hellos::record(null, ['h2']))?->name)->toBeNull()
        ->and(ClientHello::read(Hellos::record(null, ['h2'], padding: 300))?->protocols)->toBe(['h2']);
});

it('lower-cases the name', function (): void {
    expect(ClientHello::read(Hellos::record('B.Example.TEST'))?->name)->toBe('b.example.test');
});

it('answers no name for one that is not a host name, and keeps the protocols', function (string $name): void {
    $hello = ClientHello::read(Hellos::record($name, ['h2']));

    expect($hello)->toBeInstanceOf(ClientHello::class)
        ->and($hello?->name)->toBeNull()
        ->and($hello?->protocols)->toBe(['h2']);
})->with([
    'a NUL' => ["a\0.test"],
    'a space' => ['a b.test'],
    '254 bytes' => [str_repeat('a', 254)],
]);

it('reads a name of 253 bytes', function (): void {
    expect(ClientHello::read(Hellos::record(str_repeat('a', 253)))?->name)->toBe(str_repeat('a', 253));
});

it('spans five bytes until the header is there, then the whole record', function (): void {
    $record = Hellos::record('b.test', ['h2']);

    foreach (range(0, 4) as $length) {
        expect(ClientHello::span(substr($record, 0, $length)))->toBe(5);
    }

    expect(ClientHello::span($record))->toBe(strlen($record))
        ->and(ClientHello::span(substr($record, 0, 20)))->toBe(strlen($record));
});

it('spans nothing for bytes that can never be a record it reads', function (string $bytes): void {
    expect(ClientHello::span($bytes))->toBeNull();
})->with([
    'application data' => ["\x17" . substr(Hellos::record('b.test'), 1)],
    'one byte of application data' => ["\x17"],
    'a version that is not 3' => ["\x16\x02"],
    'an empty record' => ["\x16\x03\x01\x00\x00"],
    'a record of 16,385 bytes' => ["\x16\x03\x01\x40\x01"],
    'plain text' => ['GET / HTTP/1.1'],
]);

it('spans a record of 16,384 bytes', function (): void {
    expect(ClientHello::span("\x16\x03\x03\x40\x00"))->toBe(ClientHello::LONGEST);
});

it('reads nothing from a prefix of a record, and raises nothing', function (): void {
    $record = Hellos::record('b.test', ['h2', 'http/1.1'], padding: 40);
    $read = [];
    set_error_handler(static function (int $level, string $message): never {
        throw new ErrorException($message, 0, $level);
    });

    try {
        for ($length = 0; $length < strlen($record); ++$length) {
            $read[] = ClientHello::read(substr($record, 0, $length));
        }
    } finally {
        restore_error_handler();
    }

    expect(array_filter($read))->toBe([]);
});

it('reads nothing from a hello longer than its record', function (): void {
    $records = Hellos::record('b.test', ['h2'], padding: 17_000);
    $first = substr($records, 0, (int) ClientHello::span($records));

    expect(strlen($first))->toBe(ClientHello::LONGEST)
        ->and(ClientHello::read($first))->toBeNull()
        ->and(ClientHello::read($records))->toBeNull();
});

it('reads nothing from a handshake message that is not a ClientHello', function (): void {
    $record = Hellos::record('b.test');
    $record[5] = "\x02";

    expect(ClientHello::read($record))->toBeNull();
});

it('reads nothing from a hello whose lengths do not add up', function (string $record): void {
    expect(ClientHello::read($record))->toBeNull();
})->with(static function (): array {
    $wrap = static function (string $body): string {
        $handshake = "\x01" . substr(pack('N', strlen($body)), 1) . $body;

        return "\x16\x03\x01" . pack('n', strlen($handshake)) . $handshake;
    };
    $start = "\x03\x03" . str_repeat("\x2a", 32) . "\x00" . "\x00\x02\x13\x01" . "\x01\x00";
    $extension = static fn(int $type, string $data): string => pack('nn', $type, strlen($data)) . $data;

    return [
        'a session id past the end' => [$wrap("\x03\x03" . str_repeat("\x2a", 32) . "\x20")],
        'no room for the extensions length' => [$wrap($start . "\x00")],
        'an extensions length past the end' => [$wrap($start . "\x00\x09" . $extension(0xff01, ''))],
        'an extension header cut short' => [$wrap($start . "\x00\x02\x00\x00")],
        'an extension past the extensions' => [$wrap($start . "\x00\x04\x00\x10\x00\x09")],
        'an empty name list' => [$wrap($start . pack('n', 6) . $extension(0, "\x00\x00"))],
        'a name list with no room for its length' => [$wrap($start . pack('n', 5) . $extension(0, "\x00"))],
        'a name longer than its list' => [$wrap($start . pack('n', 10) . $extension(0, "\x00\x04\x00\x00\x09a"))],
        'a name entry cut short' => [$wrap($start . pack('n', 8) . $extension(0, "\x00\x02\x00\x00"))],
        'an empty name' => [$wrap($start . pack('n', 9) . $extension(0, "\x00\x03\x00\x00\x00"))],
        'an empty protocol' => [$wrap($start . pack('n', 7) . $extension(16, "\x00\x01\x00"))],
        'a protocol list of the wrong length' => [$wrap($start . pack('n', 9) . $extension(16, "\x00\x05\x02h2"))],
        'a handshake longer than the record' => [substr_replace(Hellos::record('b.test'), "\x00\xff\xff", 6, 3)],
    ];
});

it('takes a name of another type in the list as no name', function (): void {
    $body = "\x03\x03" . str_repeat("\x2a", 32) . "\x00" . "\x00\x02\x13\x01" . "\x01\x00";
    $entries = "\x07\x00\x01x";
    $extension = pack('nn', 0, strlen($entries) + 2) . pack('n', strlen($entries)) . $entries;
    $body .= pack('n', strlen($extension)) . $extension;
    $handshake = "\x01" . substr(pack('N', strlen($body)), 1) . $body;
    $hello = ClientHello::read("\x16\x03\x01" . pack('n', strlen($handshake)) . $handshake);

    expect($hello)->toBeInstanceOf(ClientHello::class)->and($hello?->name)->toBeNull();
});
