<?php

declare(strict_types=1);

use PsrComponents\Cache\Internal\Codec;
use PsrComponents\Cache\Internal\FileFormat;

it('round-trips entries', function (Closure $make, mixed $value): void {
    $entry = $make();
    $decoded = FileFormat::decode(FileFormat::encode($entry, 'k'), 'k');

    $ok = null;
    $thawed = is_array($decoded) ? Codec::thaw($decoded[0], $ok) : null;

    expect($decoded)->toBeArray()
        ->and(is_array($decoded) ? [$decoded[1] ?? false, $decoded[2] ?? null, $decoded[3] ?? 0.0, $decoded[4] ?? []] : null)->toBe([true, $entry[2] ?? null, $entry[3] ?? 0.0, $entry[4] ?? []])
        ->and([$ok, $thawed])->toEqual([true, $value]);
})->with([
    'raw, no expiry, no tags' => [static fn(): array => [['a' => 1]], ['a' => 1]],
    'serialized, expiry, tags' => [static fn(): array => [serialize(new ArrayObject([1])), true, 1797552060.25, 0.125, ['users' => 4_611_686_018_427_387_904, '42' => 7]], new ArrayObject([1])],
    'false' => [static fn(): array => [false, false, 1797552060.0, 0.0], false],
]);

it('round-trips counters', function (): void {
    expect(FileFormat::decode(FileFormat::counter(4_611_686_018_427_387_904)))->toBe(4_611_686_018_427_387_904);
});

it('reads every truncation of a valid file as a miss, without a warning', function (Closure $make): void {
    $bytes = $make();

    foreach (range(0, strlen($bytes) - 1) as $length) {
        $decoded = FileFormat::decode(substr($bytes, 0, $length));
        $ok = null;

        if (is_array($decoded)) {
            Codec::thaw($decoded[0], $ok);
        }

        expect($decoded === null || $ok === false)->toBeTrue("truncated to {$length} bytes");
    }
})->with([
    'entry' => [static fn(): string => FileFormat::encode([['name' => 'Ada'], false, 1797552060.0, 0.5, ['users' => 9, 'admins' => 3]], 'k')],
    'counter' => [static fn(): string => FileFormat::counter(42)],
]);

it('rejects files it did not write', function (Closure $make): void {
    expect(FileFormat::decode($make()))->toBeNull();
})->with([
    'another format' => [static fn(): string => '<?php return 1;'],
    'a later version' => [static fn(): string => "PSRC\x02" . str_repeat("\0", 30) . 'N;'],
    'a long counter' => [static fn(): string => FileFormat::counter(1) . 'x'],
    'no payload' => [static fn(): string => substr(FileFormat::encode(['x', false, null, 0.0, []], 'k'), 0, 25)],
]);

it('reads the expiry from the header alone', function (): void {
    expect(FileFormat::expiry(FileFormat::encode(['x', false, 1797552060.5, 0.0, []], 'k')))->toBe(1797552060.5)
        ->and(FileFormat::expiry(FileFormat::encode(['x', false, null, 0.0, []], 'k')))->toBeNull()
        ->and(FileFormat::expiry(FileFormat::counter(3)))->toBeNull();
});

it('reads an entry only under the key it was written for', function (): void {
    $bytes = FileFormat::encode(['v', false, null, 0.0, []], 'user.42');

    expect(FileFormat::decode($bytes, 'user.42'))->toBeArray()
        ->and(FileFormat::decode($bytes, 'user.43'))->toBeNull()
        ->and(FileFormat::decode($bytes))->toBeArray();
});
