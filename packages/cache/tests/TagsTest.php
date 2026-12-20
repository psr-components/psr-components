<?php

declare(strict_types=1);

use PsrComponents\Cache\Events\CacheWriteFailed;
use PsrComponents\Cache\Events\Operation;
use PsrComponents\Cache\Events\TagsInvalidated;
use PsrComponents\Cache\Internal\Core;
use PsrComponents\Cache\Internal\Items;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\Cache\Tests\Fixtures\ScriptedStore;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

function taggedCore(ScriptedStore $store, ?FakeEventDispatcher $events = null): Core
{
    return new Core($store, 'app', null, 10.0, new FakeClock('2026-12-18T00:00:00+00:00'), $events, new Random\Randomizer(new Random\Engine\Xoshiro256StarStar(1)));
}

it('misses items whose tag was invalidated and keeps the rest', function (): void {
    $pool = new MemoryPool();
    $pool->save($pool->getItem('alice')->set(1)->tag('users', 'admins'));
    $pool->save($pool->getItem('bob')->set(2)->tag('users'));
    $pool->save($pool->getItem('report')->set(3)->tag('reports'));
    $pool->save($pool->getItem('plain')->set(4));

    expect($pool->invalidateTags('admins'))->toBeTrue()
        ->and($pool->hasItem('alice'))->toBeFalse()
        ->and($pool->hasItem('bob'))->toBeTrue()
        ->and($pool->invalidateTags('users', 'never-used'))->toBeTrue()
        ->and($pool->hasItem('bob'))->toBeFalse()
        ->and($pool->hasItem('report'))->toBeTrue()
        ->and($pool->hasItem('plain'))->toBeTrue()
        ->and($pool->getItem('report')->tags)->toBe(['reports']);
});

it('caches again under a tag after invalidating it', function (): void {
    $pool = new MemoryPool();
    $pool->save($pool->getItem('k')->set(1)->tag('t'));
    $pool->invalidateTags('t');
    $pool->save($pool->getItem('k')->set(2)->tag('t'));

    expect($pool->getItem('k')->get())->toBe(2);
});

it('misses a deferred item whose tag was invalidated before commit', function (): void {
    $pool = new MemoryPool();
    $pool->saveDeferred($pool->getItem('k')->set(1)->tag('t'));
    $pool->invalidateTags('t');

    expect($pool->hasItem('k'))->toBeFalse()
        ->and($pool->commit())->toBeTrue()
        ->and($pool->hasItem('k'))->toBeFalse();
});

it('costs one counter write per tag, however many items carry it', function (): void {
    $store = new ScriptedStore();
    $core = taggedCore($store);
    $clock = new FakeClock();

    foreach (range(1, 20) as $n) {
        $core->save(Items::miss('item' . $n, $clock)->set($n)->tag('a', 'b'));
    }

    $store->calls = [];
    $core->invalidateTags('a', 'b');
    $writes = array_filter($store->calls, static fn(string $call): bool => str_starts_with($call, 'increment') || str_starts_with($call, 'add') || str_starts_with($call, 'store'));

    expect(array_values($writes))->toHaveCount(2);
});

it('misses when a tag counter vanished, even after re-creation', function (): void {
    $store = new ScriptedStore();
    $core = taggedCore($store);
    $clock = new FakeClock();
    $core->save(Items::miss('k', $clock)->set(1)->tag('t'));
    $counter = substr((string) array_values(array_filter($store->calls, static fn(string $call): bool => str_starts_with($call, 'add ')))[0], 4);

    $store->inner->delete([$counter]);

    expect($core->hasItem('k'))->toBeFalse();

    $core->save(Items::miss('other', $clock)->set(2)->tag('t'));

    expect($core->hasItem('k'))->toBeFalse()
        ->and($core->hasItem('other'))->toBeTrue();
});

it('reads the tags of many items in one extra fetch', function (): void {
    $store = new ScriptedStore();
    $core = taggedCore($store);
    $clock = new FakeClock();

    foreach (range(1, 50) as $n) {
        $core->save(Items::miss('item' . $n, $clock)->set($n)->tag('t' . ($n % 10)));
    }

    $store->calls = [];
    $items = iterator_to_array($core->getItems(array_map(static fn(int $n): string => 'item' . $n, range(1, 50))));
    $fetches = array_filter($store->calls, static fn(string $call): bool => str_starts_with($call, 'fetch'));

    expect($fetches)->toHaveCount(2)
        ->and(array_filter($items, static fn($item): bool => $item->isHit()))->toHaveCount(50);
});

it('dispatches TagsInvalidated', function (): void {
    $events = new FakeEventDispatcher();
    $pool = new MemoryPool(namespace: 'app', dispatcher: $events);
    $pool->invalidateTags('users', 'admins');

    $events->assertDispatched(TagsInvalidated::class, static fn(TagsInvalidated $event): bool => $event->namespace === 'app' && $event->tags === ['users', 'admins'], 1);
});

it('reports a counter that cannot be written', function (): void {
    $store = new ScriptedStore();
    $events = new FakeEventDispatcher();
    $core = taggedCore($store, $events);
    $core->save(Items::miss('old', new FakeClock())->set(0)->tag('t'));
    $store->writable = false;

    expect($core->invalidateTags('t'))->toBeFalse()
        ->and($core->invalidateTags('never-used'))->toBeTrue()
        ->and($core->save(Items::miss('k', new FakeClock())->set(1)->tag('fresh')))->toBeFalse()
        ->and($core->saveDeferred(Items::miss('d', new FakeClock())->set(1)->tag('fresh')))->toBeFalse()
        ->and($core->hasItem('d'))->toBeFalse();

    $events->assertDispatched(CacheWriteFailed::class, static fn(CacheWriteFailed $event): bool => $event->operation === Operation::InvalidateTags && $event->keys === [], 1);
    $events->assertDispatched(CacheWriteFailed::class, static fn(CacheWriteFailed $event): bool => $event->operation === Operation::Save && in_array($event->keys, [['k'], ['d']], true), 2);
    $events->assertDispatched(TagsInvalidated::class, static fn(TagsInvalidated $event): bool => $event->tags === ['never-used'], 1);
});

it('uses the counter another writer created first', function (): void {
    $store = new ScriptedStore();
    $store->loseAdds = true;
    $core = taggedCore($store);
    $other = taggedCore($store);
    $clock = new FakeClock();
    $core->save(Items::miss('a', $clock)->set(1)->tag('t'));
    $other->save(Items::miss('b', $clock)->set(2)->tag('t'));

    expect($core->hasItem('a'))->toBeTrue()
        ->and($core->hasItem('b'))->toBeTrue()
        ->and($store->inner->fetch(['tag@t']))->toBe(['tag@t' => 7]);
});
