<?php

declare(strict_types=1);

use PsrComponents\Cache\Internal\Codec;
use PsrComponents\Cache\Internal\Entry;
use PsrComponents\Cache\Internal\FileFormat;

it('round-trips entries', function (Closure $make, mixed $value): void {
    $entry = $make();
    $decoded = FileFormat::decode(FileFormat::encode($entry, 'k'), 'k');

    expect($decoded)->toBeInstanceOf(Entry::class)
        ->and($decoded?->expiresAt)->toBe($entry->expiresAt)
        ->and($decoded?->delta)->toBe($entry->delta)
        ->and($decoded?->tags)->toBe($entry->tags)
        ->and($decoded instanceof Entry ? Codec::unpack($decoded) : null)->toEqual([true, $value]);
})->with([
    'raw, no expiry, no tags' => [static fn(): Entry => new Entry(['a' => 1], false, null, 0.0, []), ['a' => 1]],
    'serialized, expiry, tags' => [static fn(): Entry => new Entry(serialize(new ArrayObject([1])), true, 1797552060.25, 0.125, ['users' => 4_611_686_018_427_387_904, '42' => 7]), new ArrayObject([1])],
    'false' => [static fn(): Entry => new Entry(false, false, 1797552060.0, 0.0, []), false],
]);

it('round-trips counters', function (): void {
    expect(FileFormat::decode(FileFormat::counter(4_611_686_018_427_387_904)))->toBe(4_611_686_018_427_387_904);
});

it('reads every truncation of a valid file as a miss, without a warning', function (Closure $make): void {
    $bytes = $make();

    foreach (range(0, strlen($bytes) - 1) as $length) {
        $decoded = FileFormat::decode(substr($bytes, 0, $length));

        expect($decoded === null || ($decoded instanceof Entry && !Codec::unpack($decoded)[0]))->toBeTrue("truncated to {$length} bytes");
    }
})->with([
    'entry' => [static fn(): string => FileFormat::encode(new Entry(['name' => 'Ada'], false, 1797552060.0, 0.5, ['users' => 9, 'admins' => 3]), 'k')],
    'counter' => [static fn(): string => FileFormat::counter(42)],
]);

it('rejects files it did not write', function (Closure $make): void {
    expect(FileFormat::decode($make()))->toBeNull();
})->with([
    'another format' => [static fn(): string => '<?php return 1;'],
    'a later version' => [static fn(): string => "PSRC\x02" . str_repeat("\0", 30) . 'N;'],
    'a long counter' => [static fn(): string => FileFormat::counter(1) . 'x'],
    'no payload' => [static fn(): string => substr(FileFormat::encode(new Entry('x', false, null, 0.0, []), 'k'), 0, 25)],
]);

it('reads the expiry from the header alone', function (): void {
    expect(FileFormat::expiry(FileFormat::encode(new Entry('x', false, 1797552060.5, 0.0, []), 'k')))->toBe(1797552060.5)
        ->and(FileFormat::expiry(FileFormat::encode(new Entry('x', false, null, 0.0, []), 'k')))->toBeNull()
        ->and(FileFormat::expiry(FileFormat::counter(3)))->toBeNull();
});

it('reads an entry only under the key it was written for', function (): void {
    $bytes = FileFormat::encode(new Entry('v', false, null, 0.0, []), 'user.42');

    expect(FileFormat::decode($bytes, 'user.42'))->toBeInstanceOf(Entry::class)
        ->and(FileFormat::decode($bytes, 'user.43'))->toBeNull()
        ->and(FileFormat::decode($bytes))->toBeInstanceOf(Entry::class);
});
