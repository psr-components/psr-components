<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
use PsrComponents\SimpleCache\Testing\AssertionFailed;
use PsrComponents\SimpleCache\Testing\FakeSimpleCache;
use PsrComponents\SimpleCache\Testing\InvalidExpectation;
use PsrComponents\SimpleCache\Testing\Written;

function fakeSimpleCache(?FakeClock $clock = null): FakeSimpleCache
{
    return new FakeSimpleCache($clock ?? new FakeClock('2026-12-19T00:00:00+00:00'));
}

it('records writes in order with snapshots and expiry', function (): void {
    $cache = fakeSimpleCache();
    $value = new ArrayObject(['n' => 1]);
    $cache->set('a', $value, 60);
    $value['n'] = 2;
    $cache->setMultiple((static function (): Generator {
        yield 'b' => [1];
        yield 'c' => 'two';
    })(), new DateInterval('PT1H'));
    $cache->set('d', null);

    expect($cache->written())->toEqual([
        new Written('a', new ArrayObject(['n' => 1]), new DateTimeImmutable('2026-12-19T00:01:00+00:00')),
        new Written('b', [1], new DateTimeImmutable('2026-12-19T01:00:00+00:00')),
        new Written('c', 'two', new DateTimeImmutable('2026-12-19T01:00:00+00:00')),
        new Written('d', null, null),
    ])
        ->and($cache->get('a'))->toEqual(new ArrayObject(['n' => 1]))
        ->and($cache->get('c'))->toBe('two');

    $cache->assertWritten('a', static fn(Written $written): bool => $written->value instanceof ArrayObject && $written->value['n'] === 1, 1);
});

it('records a past TTL as a delete', function (): void {
    $cache = fakeSimpleCache();
    $cache->set('a', 'v', 0);
    $cache->setMultiple(['b' => 1], new DateInterval('PT0S'));

    expect($cache->written())->toBe([]);

    $cache->assertNothingWritten();
    $cache->assertDeleted('a', 1);
    $cache->assertDeleted('b');
});

it('records deletes and clears', function (): void {
    $cache = fakeSimpleCache();
    $cache->delete('a');
    $cache->deleteMultiple((static function (): Generator {
        yield 'b';
        yield 'a';
    })());
    $cache->clear();

    $cache->assertDeleted('a', 2);
    $cache->assertDeleted('b', 1);
    $cache->assertCleared();
    $cache->assertCleared(1);
    $cache->assertNothingWritten();

    expect($cache->deleted())->toBe(['a', 'b', 'a'])
        ->and($cache->cleared())->toBe(1);
});

it('passes each record to the match callback', function (): void {
    $cache = fakeSimpleCache();
    $cache->set('user.42', ['id' => 42], 3600);
    $cache->set('user.42', ['id' => 42]);

    $cache->assertWritten('user.42', static fn(Written $written): bool => $written->key === 'user.42'
        && $written->value === ['id' => 42]
        && $written->expiresAt?->format(DATE_ATOM) === '2026-12-19T01:00:00+00:00', 1);
    $cache->assertNotWritten('user.42', static fn(Written $written): bool => $written->value === null);
    $cache->assertNotWritten('other', static fn(Written $written): bool => true);
});

it('records nothing for a call that throws', function (): void {
    $cache = fakeSimpleCache();

    expect(static fn(): bool => $cache->set('a:b', 1))->toThrow(InvalidKey::class)
        ->and(static fn(): bool => $cache->setMultiple(['a' => 1, 'b' => static fn(): int => 1]))->toThrow(ValueNotSerializable::class)
        ->and(static fn(): bool => $cache->delete(''))->toThrow(InvalidKey::class)
        ->and(static fn(): bool => $cache->deleteMultiple(['a', '']))->toThrow(InvalidKey::class);

    $cache->assertNothingWritten();
    $cache->assertDeleted('a', 0);
    $cache->assertCleared(0);
});

it('reads like a cache', function (): void {
    $clock = new FakeClock('2026-12-19T00:00:00+00:00');
    $cache = fakeSimpleCache($clock);
    $cache->setMultiple(['a' => 1, 'b' => 2], 10);

    expect($cache->get('a'))->toBe(1)
        ->and($cache->has('b'))->toBeTrue()
        ->and(iterator_to_array($cache->getMultiple(['a', 'z'], 'd')))->toBe(['a' => 1, 'z' => 'd']);

    $clock->advance(11);

    expect($cache->get('a', 'd'))->toBe('d');
});

it('forgets what it recorded on reset', function (): void {
    $cache = fakeSimpleCache();
    $cache->set('a', 1);
    $cache->delete('a');
    $cache->clear();
    $cache->reset();

    expect($cache->written())->toBe([])
        ->and($cache->deleted())->toBe([])
        ->and($cache->cleared())->toBe(0);

    $cache->assertDeleted('a', 0);
    $cache->assertCleared(0);
});

it('fails each assertion with what it recorded', function (Closure $assert, string $message): void {
    $cache = fakeSimpleCache();
    $cache->set("x\ny", ['k' => true], 60);
    $cache->set('z', new ArrayObject());
    $cache->delete('gone');

    expect(static fn() => $assert($cache))->toThrow(AssertionFailed::class, $message);
})->with([
    'written' => [static fn(FakeSimpleCache $cache) => $cache->assertWritten('a'), "Expected \"a\" to be written. Written:\n- x\\ny => ['k' => true] (expires 2026-12-19T00:01:00+00:00)\n- z => object(ArrayObject)"],
    'written matching' => [static fn(FakeSimpleCache $cache) => $cache->assertWritten('z', static fn(Written $written): bool => false), 'Expected "z" to be written matching the given callback.'],
    'written matching times' => [static fn(FakeSimpleCache $cache) => $cache->assertWritten('z', static fn(Written $written): bool => true, 2), 'Expected "z" to be written 2 times matching the given callback, but it was written 1 time.'],
    'written times' => [static fn(FakeSimpleCache $cache) => $cache->assertWritten('z', null, 2), 'Expected "z" to be written 2 times, but it was written 1 time.'],
    'not written' => [static fn(FakeSimpleCache $cache) => $cache->assertNotWritten('z'), 'Expected "z" not to be written, but it was written 1 time.'],
    'not written matching' => [static fn(FakeSimpleCache $cache) => $cache->assertNotWritten('z', static fn(Written $written): bool => $written->expiresAt === null), "Expected \"z\" not to be written matching the given callback, but it was written 1 time. Written:\n"],
    'nothing written' => [static fn(FakeSimpleCache $cache) => $cache->assertNothingWritten(), 'Expected nothing to be written. Written:'],
    'deleted' => [static fn(FakeSimpleCache $cache) => $cache->assertDeleted('z'), 'Expected "z" to be deleted. Deleted: gone.'],
    'deleted times' => [static fn(FakeSimpleCache $cache) => $cache->assertDeleted('gone', 3), 'Expected "gone" to be deleted 3 times, but it was deleted 1 time. Deleted: gone.'],
    'cleared' => [static fn(FakeSimpleCache $cache) => $cache->assertCleared(), 'Expected the cache to be cleared, but it was not cleared.'],
    'cleared times' => [static fn(FakeSimpleCache $cache) => $cache->assertCleared(2), 'Expected the cache to be cleared 2 times, but it was cleared 0 times.'],
]);

it('says when nothing was written or deleted', function (): void {
    $cache = fakeSimpleCache();

    expect(static fn() => $cache->assertWritten('a'))->toThrow(AssertionFailed::class, 'Expected "a" to be written. Nothing was written.')
        ->and(static fn() => $cache->assertDeleted('a'))->toThrow(AssertionFailed::class, 'Expected "a" to be deleted. Nothing was deleted.');
});

it('rejects impossible expectations', function (Closure $assert, string $expectation, string $message): void {
    $cache = fakeSimpleCache();
    $cache->set('a', 1);

    try {
        $assert($cache);
    } catch (InvalidExpectation $exception) {
        expect($exception->expectation)->toBe($expectation)
            ->and($exception->getMessage())->toBe($message);

        return;
    }

    throw new RuntimeException('InvalidExpectation was not thrown.');
})->with([
    'written' => [static fn(FakeSimpleCache $cache) => $cache->assertWritten('a', null, -1), 'times', 'The expected number of times must be zero or greater; got -1.'],
    'deleted' => [static fn(FakeSimpleCache $cache) => $cache->assertDeleted('a', -1), 'times', 'The expected number of times must be zero or greater; got -1.'],
    'cleared' => [static fn(FakeSimpleCache $cache) => $cache->assertCleared(-1), 'times', 'The expected number of times must be zero or greater; got -1.'],
    'match' => [static fn(FakeSimpleCache $cache) => $cache->assertWritten('a', static fn(Written $written): int => 1), 'match', 'The match callback must return true or false; it returned int.'],
    'not written match' => [static fn(FakeSimpleCache $cache) => $cache->assertNotWritten('a', static fn(Written $written): string => 'no'), 'match', 'The match callback must return true or false; it returned string.'],
]);

it('counts passing assertions toward PHPUnit', function (): void {
    $cache = fakeSimpleCache();
    $before = Assert::getCount();
    $cache->assertNothingWritten();
    $cache->assertNotWritten('k');
    $cache->assertNotWritten('k', static fn(Written $written): bool => true);
    $cache->assertDeleted('k', 0);
    $cache->assertCleared(0);

    expect(Assert::getCount())->toBe($before + 5);
});
