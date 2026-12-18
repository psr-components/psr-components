<?php

declare(strict_types=1);

use PsrComponents\Cache\Exceptions\InvalidTag;
use PsrComponents\Cache\Internal\Items;
use PsrComponents\Clock\Testing\FakeClock;

function itemClock(): FakeClock
{
    return new FakeClock('2026-12-18T00:00:00+00:00');
}

it('starts as a miss holding nothing', function (): void {
    $item = Items::miss('user.42', itemClock());

    expect($item->getKey())->toBe('user.42')
        ->and($item->isHit())->toBeFalse()
        ->and($item->get())->toBeNull()
        ->and($item->tags)->toBe([])
        ->and($item->expiration)->toBeNull();
});

it('starts at the default lifetime', function (): void {
    expect(Items::miss('k', itemClock(), 30)->expiration?->format('H:i:s'))->toBe('00:00:30');
});

it('sets a value without becoming a hit', function (): void {
    $item = Items::miss('k', itemClock())->set('v');

    expect($item->get())->toBe('v')
        ->and($item->isHit())->toBeFalse();
});

it('computes the same expiry from seconds, an interval and a time', function (): void {
    $clock = itemClock();
    $at = $clock->now()->modify('+10 seconds');

    expect(Items::miss('k', $clock)->expiresAfter(10)->expiration)->toEqual($at)
        ->and(Items::miss('k', $clock)->expiresAfter(new DateInterval('PT10S'))->expiration)->toEqual($at)
        ->and(Items::miss('k', $clock)->expiresAt(new DateTime('2026-12-18T00:00:10+00:00'))->expiration)->toEqual($at)
        ->and(Items::miss('k', $clock)->expiresAfter(-5)->expiration?->format('H:i:s'))->toBe('23:59:55');
});

it('goes back to the default lifetime on null', function (): void {
    $clock = itemClock();

    expect(Items::miss('k', $clock)->expiresAfter(10)->expiresAfter(null)->expiration)->toBeNull()
        ->and(Items::miss('k', $clock, 60)->expiresAfter(10)->expiresAt(null)->expiration?->format('H:i:s'))->toBe('00:01:00');
});

it('collects unique tags', function (): void {
    expect(Items::miss('k', itemClock())->tag('a', 'a')->tag('b', 'a')->tags)->toBe(['a', 'b']);
});

it('rejects an invalid tag', function (): void {
    Items::miss('k', itemClock())->tag('a:b');
})->throws(InvalidTag::class);

it('reads back a stored hit', function (): void {
    $at = new DateTimeImmutable('2027-01-15T08:00:00.5+00:00');
    $item = Items::hit('k', ['v'], $at, ['t'], itemClock());

    expect($item->isHit())->toBeTrue()
        ->and($item->get())->toBe(['v'])
        ->and($item->expiration)->toBe($at)
        ->and($item->tags)->toBe(['t']);
});
