<?php

declare(strict_types=1);

use PsrComponents\Cache\Exceptions\InvalidTag;
use PsrComponents\Cache\Internal\Items;
use PsrComponents\Clock\SystemClock;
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
        ->and($item->expiresAt)->toBeNull();
});

it('starts at the default lifetime', function (): void {
    expect(Items::miss('k', itemClock(), 30)->expiresAt?->format('H:i:s'))->toBe('00:00:30');
});

it('sets a value without becoming a hit', function (): void {
    $item = Items::miss('k', itemClock())->set('v');

    expect($item->get())->toBe('v')
        ->and($item->isHit())->toBeFalse();
});

it('computes the same expiry from seconds, an interval and a time', function (): void {
    $clock = itemClock();
    $at = $clock->now()->modify('+10 seconds');

    expect(Items::miss('k', $clock)->expiresAfter(10)->expiresAt)->toEqual($at)
        ->and(Items::miss('k', $clock)->expiresAfter(new DateInterval('PT10S'))->expiresAt)->toEqual($at)
        ->and(Items::miss('k', $clock)->expiresAt(new DateTime('2026-12-18T00:00:10+00:00'))->expiresAt)->toEqual($at)
        ->and(Items::miss('k', $clock)->expiresAfter(-5)->expiresAt?->format('H:i:s'))->toBe('23:59:55');
});

it('goes back to the default lifetime on null', function (): void {
    $clock = itemClock();

    expect(Items::miss('k', $clock)->expiresAfter(10)->expiresAfter(null)->expiresAt)->toBeNull()
        ->and(Items::miss('k', $clock, 60)->expiresAfter(10)->expiresAt(null)->expiresAt?->format('H:i:s'))->toBe('00:01:00');
});

it('collects unique tags', function (): void {
    expect(Items::miss('k', itemClock())->tag('a', 'a')->tag('b', 'a')->tags)->toBe(['a', 'b']);
});

it('rejects an invalid tag', function (): void {
    Items::miss('k', itemClock())->tag('a:b');
})->throws(InvalidTag::class);

it('reads back a stored hit', function (): void {
    $at = new DateTimeImmutable('2027-01-15T08:00:00.5+00:00');
    [, $hit] = Items::factory(itemClock(), 60);
    $item = $hit('k', ['v'], (float) $at->format('U.u'), ['t' => 3]);
    $forever = $hit('forever', 'w', null, []);

    expect($item->isHit())->toBeTrue()
        ->and($item->getKey())->toBe('k')
        ->and($item->get())->toBe(['v'])
        ->and($item->expiresAt)->toEqual($at)
        ->and($item->expiresAt?->getTimezone()->getName())->toBe('UTC')
        ->and($item->expiresAt)->toBe($item->expiresAt)
        ->and($item->tags)->toBe(['t'])
        ->and($forever->expiresAt)->toBeNull()
        ->and($forever->tags)->toBe([]);
});

it('expires a whole number of seconds after now on the system clock, in its timezone', function (): void {
    $clock = new SystemClock('Europe/Paris');
    $before = microtime(true);
    $item = Items::miss('k', $clock)->expiresAfter(10);
    $after = microtime(true);
    $expiresAt = (float) $item->expiresAt?->format('U.u');

    expect($expiresAt)->toBeGreaterThanOrEqual(floor(($before + 10.0) * 1e6) / 1e6)
        ->and($expiresAt)->toBeLessThanOrEqual($after + 10.0)
        ->and($item->expiresAt?->getTimezone()->getName())->toBe('Europe/Paris')
        ->and(Items::miss('k', $clock)->expiresAfter(10)->expiresAt(new DateTime('2030-01-01T00:00:00+00:00'))->expiresAt?->format('Y'))->toBe('2030')
        ->and(Items::miss('k', $clock)->expiresAfter(10)->expiresAfter(null)->expiresAt)->toBeNull()
        ->and(Items::miss('k', $clock)->expiresAfter(-5)->expiresAt?->getTimestamp())->toBeLessThan((int) $before);
});
