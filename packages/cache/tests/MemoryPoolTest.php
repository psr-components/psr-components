<?php

declare(strict_types=1);

use PsrComponents\Cache\CacheItem;
use PsrComponents\Cache\Events\CacheWriteFailed;
use PsrComponents\Cache\Events\Operation;
use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\InvalidOption;
use PsrComponents\Cache\Exceptions\ValueNotSerializable;
use PsrComponents\Cache\Internal\Core;
use PsrComponents\Cache\Internal\Items;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\Cache\Tests\Fixtures\ScriptedStore;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

final class ThrowsOnSerialize
{
    public function __serialize(): array
    {
        throw new RuntimeException('nope');
    }
}

function scriptedCore(ScriptedStore $store, ?FakeEventDispatcher $events = null, string $namespace = 'app'): Core
{
    return new Core($store, $namespace, null, 10.0, new FakeClock('2026-12-18T00:00:00+00:00'), $events, new Random\Randomizer());
}

it('evicts the least recently used item past maxItems', function (): void {
    $pool = new MemoryPool(maxItems: 2);
    $pool->save($pool->getItem('a')->set(1));
    $pool->save($pool->getItem('b')->set(2));
    $pool->getItem('a');
    $pool->save($pool->getItem('c')->set(3));

    expect($pool->hasItem('a'))->toBeTrue()
        ->and($pool->hasItem('b'))->toBeFalse()
        ->and($pool->hasItem('c'))->toBeTrue();
});

it('validates its options', function (Closure $make, string $option): void {
    try {
        $make();
        $this->fail('No exception');
    } catch (InvalidOption $error) {
        expect($error->option)->toBe($option);
    }
})->with([
    'maxItems' => [static fn() => new MemoryPool(maxItems: 0), 'maxItems'],
    'defaultLifetime' => [static fn() => new MemoryPool(defaultLifetime: -1), 'defaultLifetime'],
    'zero defaultLifetime' => [static fn() => new MemoryPool(defaultLifetime: 0), 'defaultLifetime'],
    'zero lockTimeout' => [static fn() => new MemoryPool(lockTimeout: 0), 'lockTimeout'],
    'infinite lockTimeout' => [static fn() => new MemoryPool(lockTimeout: INF), 'lockTimeout'],
    'namespace' => [static fn() => new MemoryPool(namespace: 'a:b'), 'namespace'],
]);

it('holds 1000 items by default', function (): void {
    $bounded = new MemoryPool();
    $unbounded = new MemoryPool(maxItems: null);

    foreach (range(0, 1000) as $index) {
        $bounded->save($bounded->getItem('k' . $index)->set($index));
        $unbounded->save($unbounded->getItem('k' . $index)->set($index));
    }

    expect($bounded->hasItem('k0'))->toBeFalse()
        ->and($bounded->hasItem('k1000'))->toBeTrue()
        ->and($unbounded->hasItem('k0'))->toBeTrue();
});

it('keeps tag counters outside maxItems', function (): void {
    $pool = new MemoryPool(maxItems: 1);
    $pool->save($pool->getItem('k')->set('v')->tag('a', 'b'));

    expect($pool->hasItem('k'))->toBeTrue();
});

it('treats a counter another process creates mid-invalidation as invalidated', function (): void {
    $store = new ScriptedStore();
    $store->onFetch = static function () use ($store): void {
        $store->inner->add('tag@t', 5);
    };

    expect(scriptedCore($store)->invalidateTags('t'))->toBeTrue()
        ->and($store->inner->fetch(['tag@t']))->toBe(['tag@t' => 6]);
});

it('keeps the exception a value threw while serializing', function (): void {
    $pool = new MemoryPool();

    try {
        $pool->save($pool->getItem('k')->set(new ThrowsOnSerialize()));
        $this->fail('No exception');
    } catch (ValueNotSerializable $error) {
        expect($error->type)->toBe(ThrowsOnSerialize::class)
            ->and($error->getPrevious())->toBeInstanceOf(RuntimeException::class);
    }
});

it('keeps pools apart', function (): void {
    $one = new MemoryPool();
    $two = new MemoryPool();
    $one->save($one->getItem('k')->set('v'));

    expect($two->hasItem('k'))->toBeFalse();
});

it('returns false and reports a store that fails', function (): void {
    $store = new ScriptedStore();
    $events = new FakeEventDispatcher();
    $core = scriptedCore($store, $events);
    $store->writable = false;
    $clock = new FakeClock();

    expect($core->save(Items::miss('a', $clock)->set(1)))->toBeFalse()
        ->and($core->saveDeferred(Items::miss('b', $clock)->set(2)))->toBeTrue()
        ->and($core->commit())->toBeFalse()
        ->and($core->deleteItem('a'))->toBeFalse()
        ->and($core->clear())->toBeFalse();

    foreach ([[Operation::Save, ['a']], [Operation::Commit, ['b']], [Operation::Delete, ['a']], [Operation::Clear, []]] as [$operation, $keys]) {
        $events->assertDispatched(CacheWriteFailed::class, static fn(CacheWriteFailed $event): bool => $event->operation === $operation && $event->keys === $keys && $event->namespace === 'app', 1);
    }
});

it('stores many in one write and reports a failed batch once', function (): void {
    $store = new ScriptedStore();
    $events = new FakeEventDispatcher();
    $core = scriptedCore($store, $events);

    expect($core->putMany(['a' => 1, 'b' => 2]))->toBeTrue()
        ->and($store->calls)->toBe(['store a,b']);

    $store->writable = false;

    expect($core->putMany(['c' => 3, 'd' => 4]))->toBeFalse();
    $events->assertDispatched(CacheWriteFailed::class, static fn(CacheWriteFailed $event): bool => $event->operation === Operation::Save && $event->keys === ['c', 'd'], 1);
});

it('reports a failed delete of an already-expired save', function (): void {
    $store = new ScriptedStore();
    $events = new FakeEventDispatcher();
    $core = scriptedCore($store, $events);
    $store->writable = false;

    expect($core->save(Items::miss('a', new FakeClock())->set(1)->expiresAfter(-1)))->toBeFalse();
    $events->assertDispatched(CacheWriteFailed::class, static fn(CacheWriteFailed $event): bool => $event->operation === Operation::Save, 1);
});

it('treats a corrupt serialized payload as a miss', function (): void {
    $store = new ScriptedStore();
    $store->put('k', ['O:8:"stdClass":1:{', true, null, 0.0, []]);

    expect(scriptedCore($store)->getItem('k')->isHit())->toBeFalse();
});

it('treats a payload whose wakeup throws as a miss', function (): void {
    $store = new ScriptedStore();
    $store->put('k', [serialize(new ArrayIterator([1])), true, null, 0.0, []]);
    $store->put('bad', ['O:11:"ArrayObject":0:{}', true, null, 0.0, []]);

    expect(scriptedCore($store)->getItem('k')->isHit())->toBeTrue()
        ->and(scriptedCore($store)->getItem('bad')->isHit())->toBeFalse();
});

it('reads a serialized false as a hit and a payload that is not a string as a miss', function (): void {
    $store = new ScriptedStore();
    $store->put('f', ['b:0;', true, null, 0.0, []]);
    $store->put('n', [42, true, null, 0.0, []]);
    $core = scriptedCore($store);

    expect($core->getItem('f')->isHit())->toBeTrue()
        ->and($core->getItem('f')->get())->toBeFalse()
        ->and($core->getItem('n')->isHit())->toBeFalse();
});

it('stores scalars and arrays of scalars without serializing', function (): void {
    $store = new ScriptedStore();
    $core = scriptedCore($store);
    $clock = new FakeClock();
    $core->save(Items::miss('a', $clock)->set(['x' => [1, 'y', null, true, 1.5]]));
    $core->save(Items::miss('o', $clock)->set(new stdClass()));

    expect($store->inner->fetch(['a'])['a'])->toBe([['x' => [1, 'y', null, true, 1.5]]])
        ->and($store->inner->fetch(['o'])['o'])->toBe([serialize(new stdClass()), true, null, 0.0]);
});

it('rejects a key that names a tag counter or is empty, even once tags exist', function (): void {
    $pool = new MemoryPool();
    $pool->save($pool->getItem('k')->set(1)->tag('users'));

    expect(static fn(): CacheItem => $pool->getItem('tag@users'))->toThrow(InvalidKey::class)
        ->and(static fn(): CacheItem => $pool->getItem(''))->toThrow(InvalidKey::class)
        ->and($pool->getItem('k')->get())->toBe(1);
});

it('reads plain and expiring items on a clock that is not the system clock', function (): void {
    $clock = new FakeClock('2026-12-18T00:00:00+00:00');
    $pool = new MemoryPool(clock: $clock);
    $pool->save($pool->getItem('plain')->set(1));
    $pool->save($pool->getItem('ttl')->set(2)->expiresAfter(60));
    $fresh = $pool->getItem('ttl');
    $clock->advance(59);
    $late = $pool->getItem('ttl');
    $clock->advance(1);

    expect($pool->getItem('plain')->get())->toBe(1)
        ->and($fresh->isHit())->toBeTrue()
        ->and($fresh->get())->toBe(2)
        ->and($fresh->expiresAt?->format(DATE_ATOM))->toBe('2026-12-18T00:01:00+00:00')
        ->and($late->isHit())->toBeTrue()
        ->and($pool->getItem('ttl')->isHit())->toBeFalse()
        ->and($pool->getItem('ttl')->get())->toBeNull();
});

it('reads a deferred item through the same paths as a saved one', function (): void {
    $pool = new MemoryPool();
    $pool->saveDeferred($pool->getItem('plain')->set(1));
    $pool->saveDeferred($pool->getItem('ttl')->set(2)->expiresAfter(60));

    expect($pool->getItem('plain')->get())->toBe(1)
        ->and($pool->getItem('ttl')->get())->toBe(2)
        ->and($pool->getItem('ttl')->expiresAt)->not->toBeNull();
});
