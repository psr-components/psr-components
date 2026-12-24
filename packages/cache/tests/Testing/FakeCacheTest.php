<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\Exceptions\ValueNotSerializable;
use PsrComponents\Cache\Testing\AssertionFailed;
use PsrComponents\Cache\Testing\Cached;
use PsrComponents\Cache\Testing\FakeCache;
use PsrComponents\Cache\Testing\InvalidExpectation;
use PsrComponents\Clock\Testing\FakeClock;

function fakeCache(): FakeCache
{
    return new FakeCache(new FakeClock('2026-12-18T00:00:00+00:00'));
}

it('records a put as a save', function (): void {
    $cache = fakeCache();
    $cache->put('k', 'v', 60);

    expect($cache->cached())->toEqual([new Cached('k', 'v', new DateTimeImmutable('2026-12-18T00:01:00+00:00'), [])]);
});

it('records each of many puts as a save', function (): void {
    $cache = fakeCache();
    $cache->putMany(['a' => 1, 'b' => 2], 60);

    expect($cache->cached())->toEqual([
        new Cached('a', 1, new DateTimeImmutable('2026-12-18T00:01:00+00:00'), []),
        new Cached('b', 2, new DateTimeImmutable('2026-12-18T00:01:00+00:00'), []),
    ]);
});

it('records none of many puts when one cannot be stored', function (): void {
    $cache = fakeCache();

    expect(static fn(): bool => $cache->putMany(['a' => 1, 'b' => static fn(): int => 1]))->toThrow(ValueNotSerializable::class);
    $cache->assertNothingCached();
});

it('never evicts', function (): void {
    $cache = fakeCache();

    foreach (range(0, 1000) as $index) {
        $cache->save($cache->getItem('k' . $index)->set($index));
    }

    expect($cache->hasItem('k0'))->toBeTrue();
});

it('records saved values as they were when saved', function (): void {
    $cache = fakeCache();
    $value = new ArrayObject(['n' => 1]);
    $cache->save($cache->getItem('k')->set($value));
    $value['n'] = 2;

    $cache->assertCached('k', static fn(Cached $cached): bool => $cached->value instanceof ArrayObject && $cached->value['n'] === 1);
    expect($cache->cached()[0]->value)->toEqual(new ArrayObject(['n' => 1]));
});

it('records save, saveDeferred and get in order', function (): void {
    $cache = fakeCache();
    $cache->save($cache->getItem('a')->set(1)->tag('users'));
    $cache->saveDeferred($cache->getItem('b')->set(['x' => true])->expiresAfter(60));
    $cache->get('c', static function (CacheItem $item): string {
        $item->tag('reports');

        return 'computed';
    });
    $cache->get('c', static fn(): string => 'not again');

    $saved = $cache->cached();

    expect($saved)->toHaveCount(3)->each->toBeInstanceOf(Cached::class)
        ->and(array_map(static fn(Cached $entry): string => $entry->key, $saved))->toBe(['a', 'b', 'c'])
        ->and($saved[0]->value)->toBe(1)
        ->and($saved[0]->tags)->toBe(['users'])
        ->and($saved[0]->expiresAt)->toBeNull()
        ->and($saved[1]->expiresAt?->format(DATE_ATOM))->toBe('2026-12-18T00:01:00+00:00')
        ->and($saved[2]->value)->toBe('computed')
        ->and($saved[2]->tags)->toBe(['reports']);

    $cache->reset();

    expect($cache->cached())->toBe([]);
    $cache->assertNothingCached();
});

it('asserts what was cached, how often and with what value', function (): void {
    $cache = fakeCache();
    $cache->save($cache->getItem('token')->set('abc'));
    $cache->save($cache->getItem('token')->set('def'));

    $cache->assertCached('token');
    $cache->assertCached('token', times: 2);
    $cache->assertCached('token', static fn(Cached $cached): bool => $cached->value === 'def', 1);
    $cache->assertNotCached('other');
    $cache->assertNotCached('token', static fn(Cached $cached): bool => $cached->value === 'xyz');

    expect(static fn() => $cache->assertCached('other'))->toThrow(AssertionFailed::class, "Expected \"other\" to be cached. Cached:\n- token => 'abc'\n- token => 'def'")
        ->and(static fn() => $cache->assertCached('token', times: 1))->toThrow(AssertionFailed::class, 'Expected "token" to be cached 1 time, but it was cached 2 times.')
        ->and(static fn() => $cache->assertCached('token', static fn(Cached $cached): bool => $cached->value === 'x'))->toThrow(AssertionFailed::class, 'Expected "token" to be cached matching the given callback.')
        ->and(static fn() => $cache->assertCached('token', static fn(Cached $cached): bool => false, 3))->toThrow(AssertionFailed::class, 'Expected "token" to be cached 3 times matching the given callback, but it was cached 0 times.')
        ->and(static fn() => $cache->assertNotCached('token'))->toThrow(AssertionFailed::class, 'Expected "token" not to be cached, but it was cached 2 times.')
        ->and(static fn() => $cache->assertNotCached('token', static fn(Cached $cached): bool => $cached->value === 'abc'))->toThrow(AssertionFailed::class, "Expected \"token\" not to be cached matching the given callback, but it was cached 1 time. Cached:\n- token => 'abc'")
        ->and(static fn() => $cache->assertNothingCached())->toThrow(AssertionFailed::class, "Expected nothing to be cached. Cached:\n- token => 'abc'")
        ->and(static fn() => fakeCache()->assertCached('token'))->toThrow(AssertionFailed::class, 'Expected "token" to be cached. Nothing was cached.');
});

it('passes each record to the match callback', function (): void {
    $cache = fakeCache();
    $cache->save($cache->getItem('user.42')->set(['id' => 42])->tag('users')->expiresAfter(3600));

    $cache->assertCached('user.42', static fn(Cached $cached): bool => $cached->key === 'user.42'
        && $cached->value === ['id' => 42]
        && $cached->tags === ['users']
        && $cached->expiresAt?->format(DATE_ATOM) === '2026-12-18T01:00:00+00:00');
    $cache->assertNotCached('user.42', static fn(Cached $cached): bool => $cached->tags === []);
});

it('describes saved values, tags and expiry on one line each', function (): void {
    $cache = fakeCache();
    $cache->save($cache->getItem('user')->set(['name' => "Ada\nLovelace", 'roles' => ['admin'], 'since' => null, 'object' => new ArrayObject()])->tag('users', 'admins')->expiresAfter(60));
    $cache->save($cache->getItem('flag')->set(false));

    expect(static fn() => $cache->assertNothingCached())->toThrow(AssertionFailed::class, "Cached:\n- user => ['name' => 'Ada\\nLovelace', 'roles' => [0 => 'admin'], 'since' => NULL, 'object' => object(ArrayObject)] (tags: users, admins; expires 2026-12-18T00:01:00+00:00)\n- flag => false");
});

it('asserts invalidated tags', function (): void {
    $cache = fakeCache();
    $cache->invalidateTags('users', 'admins');
    $cache->invalidateTags('users');

    $cache->assertInvalidated('users');
    $cache->assertInvalidated('users', 2);
    $cache->assertInvalidated('admins', 1);

    expect($cache->invalidated())->toBe(['users', 'admins', 'users']);

    expect(static fn() => $cache->assertInvalidated('reports'))->toThrow(AssertionFailed::class, 'Expected the tag "reports" to be invalidated. Invalidated: users, admins, users.')
        ->and(static fn() => $cache->assertInvalidated('users', 1))->toThrow(AssertionFailed::class, 'Expected the tag "users" to be invalidated 1 time, but it was invalidated 2 times.')
        ->and(static fn() => fakeCache()->assertInvalidated('users'))->toThrow(AssertionFailed::class, 'Expected the tag "users" to be invalidated. No tags were invalidated.');

    $cache->reset();

    expect($cache->invalidated())->toBe([])
        ->and(static fn() => $cache->assertInvalidated('users'))->toThrow(AssertionFailed::class, 'No tags were invalidated.');
});

it('rejects impossible expectations', function (): void {
    $cache = fakeCache();
    $cache->save($cache->getItem('k')->set(1));

    expect(static fn() => $cache->assertCached('k', times: -1))->toThrow(InvalidExpectation::class, 'The expected number of times must be zero or greater; got -1.')
        ->and(static fn() => $cache->assertInvalidated('t', -2))->toThrow(InvalidExpectation::class, 'got -2.')
        ->and(static fn() => $cache->assertCached('k', static fn(Cached $cached): int => 1))->toThrow(InvalidExpectation::class, 'The match callback must return true or false; it returned int.')
        ->and(static fn() => $cache->assertNotCached('k', static fn(Cached $cached): int => 1))->toThrow(InvalidExpectation::class, 'The match callback must return true or false; it returned int.');

    try {
        $cache->assertCached('k', times: -1);
    } catch (InvalidExpectation $error) {
        expect($error->expectation)->toBe('times');
    }

    try {
        $cache->assertCached('k', static fn(): string => 'yes');
    } catch (InvalidExpectation $error) {
        expect($error->expectation)->toBe('match')
            ->and($error->getMessage())->toBe('The match callback must return true or false; it returned string.');
    }
});

it('counts passing assertions toward PHPUnit', function (): void {
    $cache = fakeCache();
    $before = Assert::getCount();
    $cache->assertNothingCached();
    $cache->assertNotCached('k');
    $cache->assertNotCached('k', static fn(Cached $cached): bool => true);

    expect(Assert::getCount())->toBe($before + 3);
});

it('keeps the same semantics as the real pools', function (): void {
    $clock = new FakeClock('2026-12-18T00:00:00+00:00');
    $cache = new FakeCache($clock, new Random\Randomizer(new Random\Engine\Xoshiro256StarStar(1)));
    $cache->save($cache->getItem('k')->set('v')->expiresAfter(10)->tag('t'));
    $clock->advance(5);

    expect($cache->getItem('k')->get())->toBe('v');

    $cache->invalidateTags('t');

    expect($cache->hasItem('k'))->toBeFalse();
});
