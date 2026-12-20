<?php

declare(strict_types=1);

use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\Events\ValueComputed;
use PsrComponents\Cache\Exceptions\InvalidBeta;
use PsrComponents\Cache\Internal\Core;
use PsrComponents\Cache\Internal\Entry;
use PsrComponents\Cache\Internal\InFlight;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\Cache\Tests\Fixtures\FiberScheduler;
use PsrComponents\Cache\Tests\Fixtures\ScriptedStore;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Clock\Waiting;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

function getClock(): FakeClock
{
    return new FakeClock('2026-12-18T00:00:00+00:00');
}

function getCore(ScriptedStore $store, FakeClock $clock, ?FakeEventDispatcher $events = null, float $lockTimeout = 10.0, int $seed = 1): Core
{
    return new Core($store, 'app', null, $lockTimeout, $clock, $events, new Randomizer(new Xoshiro256StarStar($seed)));
}

function counting(mixed $value = 'fresh'): Closure
{
    $calls = 0;

    return static function (?CacheItem $item = null) use (&$calls, $value): mixed {
        if ($item === null) {
            return $calls;
        }

        ++$calls;

        return $value;
    };
}

it('computes once on a miss and hits afterwards', function (): void {
    $pool = new MemoryPool(clock: getClock());
    $compute = counting('v');

    expect($pool->get('k', $compute))->toBe('v')
        ->and($pool->get('k', $compute))->toBe('v')
        ->and($compute())->toBe(1)
        ->and($pool->getItem('k')->get())->toBe('v');
});

it('lets compute set expiry and tags', function (): void {
    $clock = getClock();
    $pool = new MemoryPool(clock: $clock);
    $compute = static function (CacheItem $item): string {
        $item->expiresAfter(60)->tag('users');

        return 'v';
    };

    $pool->get('k', $compute);

    expect($pool->getItem('k')->tags)->toBe(['users'])
        ->and($pool->getItem('k')->expiration?->format('H:i:s'))->toBe('00:01:00');

    $pool->invalidateTags('users');

    expect($pool->hasItem('k'))->toBeFalse();
});

it('recomputes early per XFetch', function (float $left, float $beta, bool $early): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $store->put('k', new Entry('old', false, (float) $clock->now()->format('U') + $left, 1.0, []));
    $compute = counting();

    expect(getCore($store, $clock)->get('k', $compute, $beta))->toBe($early ? 'fresh' : 'old')
        ->and($compute())->toBe($early ? 1 : 0);
})->with([
    'half a second left' => [0.5, 1.0, true],
    '100 s left' => [100.0, 1.0, false],
    'beta 0' => [0.001, 0.0, false],
    'beta INF' => [100_000.0, INF, true],
]);

it('forces a recompute with an infinite beta even without an expiry', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $store->put('k', new Entry('old', false, null, 0.0, []));

    expect(getCore($store, $clock)->get('k', counting(), INF))->toBe('fresh');
});

it('returns the current value when another caller holds the lock for an early recompute', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $store->lockable = false;
    $store->put('k', new Entry('old', false, (float) $clock->now()->format('U') + 1.0, 1.0, []));
    $compute = counting();

    expect(getCore($store, $clock)->get('k', $compute, INF))->toBe('old')
        ->and($compute())->toBe(0);
    $clock->assertNothingSlept();
});

it('rejects a negative or NaN beta', function (float $beta): void {
    new MemoryPool()->get('k', counting(), $beta);
})->with([-0.5, NAN])->throws(InvalidBeta::class);

it('waits for another process holding the lock, then reads its value', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $store->lockable = false;
    $store->onFetch = static function (int $fetch) use ($store): void {
        if ($fetch === 4) {
            $store->put('k', new Entry('theirs', false, null, 0.0, []));
        }
    };
    $compute = counting();

    expect(getCore($store, $clock)->get('k', $compute))->toBe('theirs')
        ->and($compute())->toBe(0);
    $clock->assertSlept(0.01, 3);
});

it('re-checks the store after taking the lock', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $store->onFetch = static function (int $fetch) use ($store): void {
        if ($fetch === 2) {
            $store->put('k', new Entry('theirs', false, null, 0.0, []));
        }
    };
    $compute = counting();

    expect(getCore($store, $clock)->get('k', $compute))->toBe('theirs')
        ->and($compute())->toBe(0)
        ->and(array_values(array_filter($store->calls, static fn(string $call): bool => str_starts_with($call, 'unlock'))))->toBe(['unlock k']);
});

it('computes after lockTimeout when the holder never finishes', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $store->lockable = false;
    $compute = counting();

    expect(getCore($store, $clock, lockTimeout: 0.05)->get('k', $compute))->toBe('fresh')
        ->and($compute())->toBe(1)
        ->and(array_filter($store->calls, static fn(string $call): bool => str_starts_with($call, 'unlock')))->toBe([]);
    $clock->assertSlept(0.01, 5);
});

it('computes at once in a foreign fiber', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $store->lockable = false;
    $compute = counting();
    $fiber = new Fiber(static fn(): mixed => getCore($store, $clock)->get('k', $compute));
    $fiber->start();

    expect($fiber->getReturn())->toBe('fresh')
        ->and($compute())->toBe(1);
    $clock->assertNothingSlept();
});

it('releases everything when compute throws', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $core = getCore($store, $clock);
    $failure = new RuntimeException('upstream down');

    try {
        $core->get('k', static fn(): never => throw $failure);
    } catch (RuntimeException $caught) {
    }

    expect($caught ?? null)->toBe($failure)
        ->and(InFlight::busy($store->scope() . "\0app\0k"))->toBeFalse()
        ->and($core->hasItem('k'))->toBeFalse()
        ->and(array_values(array_filter($store->calls, static fn(string $call): bool => str_starts_with($call, 'unlock'))))->toBe(['unlock k']);

    $compute = counting();

    expect($core->get('k', $compute))->toBe('fresh')
        ->and($compute())->toBe(1);
    $clock->assertNothingSlept();
});

it('waits in-process without taking the store lock', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $core = getCore($store, $clock);
    $computed = 0;
    $compute = static function () use (&$computed, $clock): string {
        ++$computed;
        Waiting::wait($clock, 0.05);

        return 'shared';
    };

    $results = new FiberScheduler()->run([
        static fn(): mixed => $core->get('k', $compute),
        static fn(): mixed => $core->get('k', $compute),
    ]);

    expect($results)->toBe(['shared', 'shared'])
        ->and($computed)->toBe(1)
        ->and(array_values(array_filter($store->calls, static fn(string $call): bool => str_starts_with($call, 'lock'))))->toBe(['lock k']);
});

it('computes in-process after lockTimeout when the other caller never finishes', function (): void {
    $clock = getClock();
    $store = new ScriptedStore();
    $core = getCore($store, $clock, lockTimeout: 0.03);
    $calls = 0;
    $compute = static function () use (&$calls, $clock): string {
        $call = ++$calls;

        if ($call === 1) {
            foreach (range(1, 10) as $ignored) {
                Waiting::wait($clock, 0.01);
            }
        }

        return 'v' . $call;
    };

    $results = new FiberScheduler()->run([
        static fn(): mixed => $core->get('k', $compute),
        static fn(): mixed => $core->get('k', $compute),
    ]);

    expect($results)->toBe(['v1', 'v2']);
});

it('computes at once when the same caller asks again for a key it is computing', function (): void {
    $clock = getClock();
    $core = getCore(new ScriptedStore(), $clock);
    $start = $clock->now()->format('U.u');

    expect($core->get('k', static fn(): string => 'outer ' . $core->get('k', static fn(): string => 'inner')))->toBe('outer inner')
        ->and($clock->now()->format('U.u'))->toBe($start);
});

it('computes at once when a fiber asks again for a key it is computing', function (): void {
    $clock = getClock();
    $core = getCore(new ScriptedStore(), $clock);
    $start = $clock->now()->format('U.u');

    $results = new FiberScheduler()->run([
        static fn(): mixed => $core->get('k', static fn(): string => 'outer ' . $core->get('k', static fn(): string => 'inner')),
    ]);

    expect($results)->toBe(['outer inner'])
        ->and($clock->now()->format('U.u'))->toBe($start);
});

it('dispatches ValueComputed', function (): void {
    $clock = getClock();
    $events = new FakeEventDispatcher();
    $store = new ScriptedStore();
    $core = getCore($store, $clock, $events);
    $core->get('k', counting());
    $core->get('k', counting(), INF);

    $events->assertDispatched(ValueComputed::class, static fn(ValueComputed $event): bool => $event->namespace === 'app' && $event->key === 'k' && !$event->early && $event->duration >= 0.0, 1);
    $events->assertDispatched(ValueComputed::class, static fn(ValueComputed $event): bool => $event->early, 1);
});
