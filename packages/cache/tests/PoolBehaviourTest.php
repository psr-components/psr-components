<?php

declare(strict_types=1);

use PHPUnit\Framework\SkippedWithMessageException;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Cache\Cache;
use PsrComponents\Cache\Events\CacheHit;
use PsrComponents\Cache\Events\CacheMiss;
use PsrComponents\Cache\Events\CacheWriteFailed;
use PsrComponents\Cache\Events\CacheWritten;
use PsrComponents\Cache\Events\Operation;
use PsrComponents\Cache\Exceptions\InvalidKey;
use PsrComponents\Cache\Exceptions\ValueNotSerializable;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\Cache\Testing\FakeCache;
use PsrComponents\Cache\Tests\Fixtures\ApcuPools;
use PsrComponents\Cache\Tests\Fixtures\Filesystems;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

/**
 * @return array<string, array{Closure(FakeClock, ?EventDispatcherInterface=, ?int=): Cache}>
 */
function pools(): array
{
    return [
        'memory' => [static fn(FakeClock $clock, ?EventDispatcherInterface $dispatcher = null, ?int $defaultLifetime = null): Cache => new MemoryPool(defaultLifetime: $defaultLifetime, clock: $clock, dispatcher: $dispatcher)],
        'filesystem' => [static fn(FakeClock $clock, ?EventDispatcherInterface $dispatcher = null, ?int $defaultLifetime = null): Cache => Filesystems::pool($clock, $dispatcher, $defaultLifetime)],
        'fake' => [static function (FakeClock $clock, ?EventDispatcherInterface $dispatcher = null, ?int $defaultLifetime = null): Cache {
            if ($dispatcher !== null || $defaultLifetime !== null) {
                throw new SkippedWithMessageException('FakeCache takes no dispatcher or default lifetime.');
            }

            return new FakeCache($clock);
        }],
        'apcu' => [static fn(FakeClock $clock, ?EventDispatcherInterface $dispatcher = null, ?int $defaultLifetime = null): Cache => ApcuPools::make(clock: $clock, dispatcher: $dispatcher, defaultLifetime: $defaultLifetime)],
    ];
}

dataset('pools', pools());

function poolClock(): FakeClock
{
    return new FakeClock('2026-12-18T00:00:00+00:00');
}

it('misses, saves and hits', function (Closure $make): void {
    $pool = $make(poolClock());
    $item = $pool->getItem('user.42');

    expect($item->isHit())->toBeFalse()
        ->and($pool->hasItem('user.42'))->toBeFalse()
        ->and($pool->save($item->set(['name' => 'Ada'])))->toBeTrue()
        ->and($pool->getItem('user.42')->isHit())->toBeTrue()
        ->and($pool->getItem('user.42')->get())->toBe(['name' => 'Ada'])
        ->and($pool->hasItem('user.42'))->toBeTrue();
})->with('pools');

it('expires items on the clock', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock);
    $pool->save($pool->getItem('k')->set('v')->expiresAfter(60));

    $clock->advance(59);
    expect($pool->getItem('k')->isHit())->toBeTrue()
        ->and($pool->getItem('k')->expiresAt?->format('H:i:s'))->toBe('00:01:00')
        ->and(iterator_to_array($pool->fetchMany(['k'])))->toBe(['k' => 'v']);

    $clock->advance(2);
    expect($pool->getItem('k')->isHit())->toBeFalse()
        ->and(iterator_to_array($pool->getItems(['k']))['k']->isHit())->toBeFalse()
        ->and(iterator_to_array($pool->fetchMany(['k'], 'gone')))->toBe(['k' => 'gone']);
})->with('pools');

it('applies the default lifetime when the item sets none', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock, null, 30);
    $pool->save($pool->getItem('k')->set('v'));

    $clock->advance(29);
    expect($pool->getItem('k')->isHit())->toBeTrue();

    $clock->advance(2);
    expect($pool->getItem('k')->isHit())->toBeFalse();
})->with('pools');

it('counts the default lifetime from the save, not from getItem()', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock, null, 30);
    $item = $pool->getItem('k');
    $clock->advance(31);
    $pool->save($item->set('v'));

    expect($pool->getItem('k')->isHit())->toBeTrue()
        ->and($pool->getItem('k')->expiresAt?->format('H:i:s'))->toBe('00:01:01');
})->with('pools');

it('caches a value from get() that takes longer than the default lifetime to compute', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock, null, 30);
    $computed = 0;
    $compute = static function () use ($clock, &$computed): string {
        ++$computed;
        $clock->advance(31);

        return 'v';
    };

    $pool->get('k', $compute, 0.0);
    $pool->get('k', $compute, 0.0);

    expect($computed)->toBe(1);
})->with('pools');

it('removes an item saved already expired', function (Closure $make): void {
    $pool = $make(poolClock());
    $pool->save($pool->getItem('k')->set('v'));

    expect($pool->save($pool->getItem('k')->set('w')->expiresAfter(-1)))->toBeTrue()
        ->and($pool->hasItem('k'))->toBeFalse();
})->with('pools');

it('fetches a value or the default without an item', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock);

    expect($pool->fetch('k', 'd'))->toBe('d');

    $pool->save($pool->getItem('k')->set(null));
    $pool->save($pool->getItem('e')->set('v')->expiresAfter(10));
    $pool->save($pool->getItem('t')->set('v')->tag('x'));

    expect($pool->fetch('k', 'd'))->toBeNull()
        ->and($pool->fetch('e'))->toBe('v')
        ->and($pool->fetch('t'))->toBe('v');

    $clock->advance(11);
    $pool->invalidateTags('x');

    expect($pool->fetch('e', 'd'))->toBe('d')
        ->and($pool->fetch('t', 'd'))->toBe('d');
})->with('pools');

it('fetches deferred items before commit', function (Closure $make): void {
    $pool = $make(poolClock());
    $pool->saveDeferred($pool->getItem('k')->set('v'));

    expect($pool->fetch('k'))->toBe('v');
})->with('pools');

it('dispatches one hit or miss per fetch', function (Closure $make): void {
    $events = new FakeEventDispatcher();
    $pool = $make(poolClock(), $events);
    $pool->fetch('k');
    $pool->save($pool->getItem('k')->set('v'));
    $pool->fetch('k');

    $events->assertDispatched(CacheMiss::class, null, 2);
    $events->assertDispatched(CacheHit::class, null, 1);
})->with('pools');

it('rejects an invalid key in fetch', function (Closure $make): void {
    $pool = $make(poolClock());

    expect(static fn(): mixed => $pool->fetch('a:b'))->toThrow(InvalidKey::class);
})->with('pools');

it('puts a value without reading it first', function (Closure $make): void {
    $events = new FakeEventDispatcher();
    $clock = poolClock();
    $pool = $make($clock, $events);

    expect($pool->put('k', 'v', 10))->toBeTrue();

    $events->assertDispatched(CacheWritten::class, null, 1);
    $events->assertNotDispatched(CacheHit::class);
    $events->assertNotDispatched(CacheMiss::class);

    expect($pool->fetch('k'))->toBe('v');

    $clock->advance(11);

    expect($pool->fetch('k', 'd'))->toBe('d');
})->with('pools');

it('puts with a lifetime in seconds, an interval or the default', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock);
    $pool->put('seconds', 1, 10);
    $pool->put('interval', 2, new DateInterval('PT20S'));
    $pool->put('forever', 3);
    $clock->advance(11);

    expect($pool->fetch('seconds', 'd'))->toBe('d')
        ->and($pool->fetch('interval'))->toBe(2)
        ->and($pool->fetch('forever'))->toBe(3);
})->with('pools');

it('puts with the pool default lifetime', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock, null, 30);
    $pool->put('k', 'v');
    $clock->advance(31);

    expect($pool->fetch('k', 'd'))->toBe('d');
})->with('pools');

it('deletes on a put with a lifetime in the past', function (Closure $make, int|DateInterval $ttl): void {
    $pool = $make(poolClock());
    $pool->put('k', 'old');
    $pool->saveDeferred($pool->getItem('deferred')->set('old'));

    expect($pool->put('k', 'new', $ttl))->toBeTrue()
        ->and($pool->put('deferred', 'new', $ttl))->toBeTrue()
        ->and($pool->hasItem('k'))->toBeFalse()
        ->and($pool->hasItem('deferred'))->toBeFalse();
})->with('pools')->with([
    'zero' => [0],
    'negative' => [-5],
    'empty interval' => [new DateInterval('PT0S')],
    'inverted interval' => [DateInterval::createFromDateString('-5 seconds')],
]);

it('puts over a deferred item', function (Closure $make): void {
    $pool = $make(poolClock());
    $pool->saveDeferred($pool->getItem('k')->set('deferred'));
    $pool->put('k', 'put');
    $pool->commit();

    expect($pool->fetch('k'))->toBe('put');
})->with('pools');

it('rejects what put cannot store', function (Closure $make): void {
    $pool = $make(poolClock());

    expect(static fn(): bool => $pool->put('a:b', 1))->toThrow(InvalidKey::class)
        ->and(static fn(): bool => $pool->put('k', static fn(): int => 1))->toThrow(ValueNotSerializable::class)
        ->and($pool->hasItem('k'))->toBeFalse();
})->with('pools');

it('puts many with a lifetime in seconds, an interval or the default', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock);

    expect($pool->putMany(['seconds' => 1, 'nested' => ['a' => new ArrayObject([1])]], 10))->toBeTrue()
        ->and($pool->putMany(['interval' => 2], new DateInterval('PT20S')))->toBeTrue()
        ->and($pool->putMany(['forever' => 3, 123 => 'numeric']))->toBeTrue()
        ->and($pool->putMany([]))->toBeTrue()
        ->and($pool->fetch('nested'))->toEqual(['a' => new ArrayObject([1])]);

    $clock->advance(11);

    expect($pool->fetch('seconds', 'd'))->toBe('d')
        ->and($pool->fetch('nested', 'd'))->toBe('d')
        ->and($pool->fetch('interval'))->toBe(2)
        ->and($pool->fetch('forever'))->toBe(3)
        ->and($pool->fetch('123'))->toBe('numeric');
})->with('pools');

it('puts many with the pool default lifetime', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock, null, 30);
    $pool->putMany(['a' => 1, 'b' => 2]);
    $clock->advance(31);

    expect($pool->fetch('a', 'd'))->toBe('d')
        ->and($pool->fetch('b', 'd'))->toBe('d');
})->with('pools');

it('deletes on a putMany with a lifetime in the past', function (Closure $make, int|DateInterval $ttl): void {
    $pool = $make(poolClock());
    $pool->put('k', 'old');
    $pool->saveDeferred($pool->getItem('deferred')->set('old'));

    expect($pool->putMany(['k' => 'new', 'deferred' => 'new'], $ttl))->toBeTrue()
        ->and($pool->hasItem('k'))->toBeFalse()
        ->and($pool->hasItem('deferred'))->toBeFalse();
})->with('pools')->with([
    'zero' => [0],
    'negative' => [-5],
    'empty interval' => [new DateInterval('PT0S')],
    'inverted interval' => [DateInterval::createFromDateString('-5 seconds')],
]);

it('puts many over deferred items', function (Closure $make): void {
    $pool = $make(poolClock());
    $pool->saveDeferred($pool->getItem('k')->set('deferred'));
    $pool->putMany(['k' => 'put', 'other' => 1]);
    $pool->commit();

    expect($pool->fetch('k'))->toBe('put');
})->with('pools');

it('puts none of many when one key or value cannot be stored', function (Closure $make, array $values, string $exception): void {
    $pool = $make(poolClock());

    expect(static fn(): bool => $pool->putMany($values))->toThrow($exception)
        ->and($pool->hasItem('a'))->toBeFalse()
        ->and($pool->hasItem('z'))->toBeFalse();
})->with('pools')->with([
    'reserved key' => [['a' => 1, 'a:b' => 2, 'z' => 3], InvalidKey::class],
    'empty key' => [['a' => 1, '' => 2, 'z' => 3], InvalidKey::class],
    'closure' => [['a' => 1, 'b' => [static fn(): int => 1], 'z' => 3], ValueNotSerializable::class],
    'resource' => [['a' => 1, 'b' => [STDERR], 'z' => 3], ValueNotSerializable::class],
]);

it('dispatches a write event for each of many', function (Closure $make): void {
    $events = new FakeEventDispatcher();
    $pool = $make(poolClock(), $events);
    $pool->putMany(['a' => 1, 'b' => 2]);

    $events->assertDispatched(CacheWritten::class, static fn(CacheWritten $event): bool => in_array($event->key, ['a', 'b'], true), 2);
    $events->assertNotDispatched(CacheWriteFailed::class);
})->with('pools');

it('fetches many values in request order', function (Closure $make): void {
    $events = new FakeEventDispatcher();
    $pool = $make(poolClock(), $events);
    $pool->put('b', 2);
    $pool->put('123', 'numeric');
    $pool->saveDeferred($pool->getItem('deferred')->set('later'));

    $values = $pool->fetchMany(['a', 'b', '123', 'deferred'], 'd');
    $pairs = [];

    foreach ($values as $key => $value) {
        $pairs[] = [$key, $value];
    }

    expect($pairs)->toBe([['a', 'd'], ['b', 2], ['123', 'numeric'], ['deferred', 'later']])
        ->and(iterator_count($pool->fetchMany([])))->toBe(0)
        ->and(static fn(): iterable => $pool->fetchMany(['ok', 'a:b']))->toThrow(InvalidKey::class);

    $events->assertDispatched(CacheHit::class, null, 3);
    $events->assertDispatched(CacheMiss::class, static fn(CacheMiss $miss): bool => $miss->key === 'a', 1);
})->with('pools');

it('caches a self-referencing array', function (Closure $make): void {
    $pool = $make(poolClock());
    $value = ['x' => 1];
    $value['self'] = &$value;

    expect($pool->save($pool->getItem('k')->set($value)))->toBeTrue();

    $cached = $pool->getItem('k')->get();

    expect($cached)->toBeArray()
        ->and($cached['x'])->toBe(1)
        ->and($cached['self']['x'])->toBe(1);
})->with('pools');

it('treats falsy values as hits', function (Closure $make, mixed $value): void {
    $pool = $make(poolClock());
    $pool->save($pool->getItem('k')->set($value));

    expect($pool->getItem('k')->isHit())->toBeTrue()
        ->and($pool->getItem('k')->get())->toBe($value);
})->with('pools')->with([[null], [false], [0], [''], [[]], [0.0]]);

it('keeps saved arrays apart from references into them', function (Closure $make): void {
    $pool = $make(poolClock());
    $value = ['n' => 1];
    $reference = &$value['n'];
    $pool->save($pool->getItem('k')->set($value));
    $reference = 2;

    expect($pool->getItem('k')->get())->toBe(['n' => 1]);
})->with('pools');

it('keeps saved arrays apart from references nested inside them', function (Closure $make): void {
    $pool = $make(poolClock());
    $value = ['plain' => 1, 'inner' => ['n' => 1, 'list' => [1, 2]]];
    $reference = &$value['inner']['list'][1];
    $pool->save($pool->getItem('k')->set($value));
    $reference = 3;

    expect($pool->getItem('k')->get())->toBe(['plain' => 1, 'inner' => ['n' => 1, 'list' => [1, 2]]]);
})->with('pools');

it('keeps saved objects apart from later changes', function (Closure $make): void {
    $pool = $make(poolClock());
    $value = new ArrayObject(['a' => 1]);
    $pool->save($pool->getItem('k')->set($value));
    $value['a'] = 2;

    $first = $pool->getItem('k')->get();
    $first['a'] = 3;

    expect($pool->getItem('k')->get()->getArrayCopy())->toBe(['a' => 1]);
})->with('pools');

it('rejects values it cannot serialize', function (Closure $make, mixed $value, string $type): void {
    $pool = $make(poolClock());

    foreach (['save', 'saveDeferred'] as $method) {
        try {
            $pool->{$method}($pool->getItem('k')->set($value));
            $this->fail($method . ' accepted it');
        } catch (ValueNotSerializable $error) {
            expect($error->key)->toBe('k')->and($error->type)->toBe($type);
        }
    }

    expect($pool->hasItem('k'))->toBeFalse();
})->with('pools')->with([
    'a closure' => [static fn(): null => null, 'Closure'],
    'a nested closure' => [['a' => [static fn(): null => null]], 'Closure'],
    'a resource' => [STDOUT, 'resource (stream)'],
    'a nested resource' => [['a' => STDOUT], 'resource (stream)'],
    'a resource after an object' => [[new stdClass(), STDOUT], 'resource (stream)'],
    'a resource after a nested object' => [['a' => [1, [new stdClass()]], 'b' => [STDOUT]], 'resource (stream)'],
]);

it('defers saves until commit and commits on destruct', function (Closure $make): void {
    $pool = $make(poolClock());
    $item = $pool->getItem('k')->set('v');

    expect($pool->saveDeferred($item))->toBeTrue();
    $item->set('changed');

    expect($pool->hasItem('k'))->toBeTrue()
        ->and($pool->getItem('k')->get())->toBe('v')
        ->and($pool->commit())->toBeTrue()
        ->and($pool->getItem('k')->get())->toBe('v')
        ->and($pool->commit())->toBeTrue();
})->with('pools');

it('drops a deferred item that expires before commit', function (Closure $make): void {
    $clock = poolClock();
    $pool = $make($clock);
    $pool->saveDeferred($pool->getItem('k')->set('v')->expiresAfter(5));
    $clock->advance(6);

    expect($pool->hasItem('k'))->toBeFalse()
        ->and($pool->commit())->toBeTrue()
        ->and($pool->hasItem('k'))->toBeFalse();
})->with('pools');

it('reads many items at once, keyed like the request', function (Closure $make): void {
    $pool = $make(poolClock());
    $pool->save($pool->getItem('a')->set(1));
    $pool->saveDeferred($pool->getItem('b')->set(2));
    $items = $pool->getItems(['a', 'b', 'c', '42']);

    expect(array_map(static fn($item): bool => $item->isHit(), iterator_to_array($items)))->toBe(['a' => true, 'b' => true, 'c' => false, 42 => false])
        ->and([...$pool->getItems([])])->toBe([])
        ->and(array_keys(iterator_to_array($pool->getItems(['7']))))->toBe([7]);
})->with('pools');

it('deletes and clears', function (Closure $make): void {
    $pool = $make(poolClock());
    $pool->save($pool->getItem('a')->set(1));
    $pool->save($pool->getItem('b')->set(2));
    $pool->saveDeferred($pool->getItem('c')->set(3));

    expect($pool->deleteItem('a'))->toBeTrue()
        ->and($pool->hasItem('a'))->toBeFalse()
        ->and($pool->deleteItems(['b', 'c', 'missing']))->toBeTrue()
        ->and($pool->hasItem('b'))->toBeFalse()
        ->and($pool->hasItem('c'))->toBeFalse();

    $pool->save($pool->getItem('d')->set(4));
    $pool->saveDeferred($pool->getItem('e')->set(5));

    expect($pool->clear())->toBeTrue()
        ->and($pool->hasItem('d'))->toBeFalse()
        ->and($pool->hasItem('e'))->toBeFalse();
})->with('pools');

it('keeps numeric keys as strings when iterating', function (Closure $make): void {
    $keys = [];

    foreach ($make(poolClock())->getItems(['42']) as $key => $item) {
        $keys[] = $key;
    }

    expect($keys)->toBe(['42']);
})->with('pools');

it('computes a missing value through get', function (Closure $make): void {
    $pool = $make(poolClock());
    $calls = 0;
    $compute = static function () use (&$calls): string {
        ++$calls;

        return 'v';
    };

    expect($pool->get('k', $compute))->toBe('v')
        ->and($pool->get('k', $compute))->toBe('v')
        ->and($calls)->toBe(1);
})->with('pools');

it('validates tags when invalidating', function (Closure $make): void {
    $pool = $make(poolClock());

    expect($pool->invalidateTags('users'))->toBeTrue()
        ->and(static fn() => $pool->invalidateTags('a:b'))->toThrow(PsrComponents\Cache\Exceptions\InvalidTag::class);
})->with('pools');

it('validates keys on every method', function (Closure $make): void {
    $pool = $make(poolClock());

    expect(static fn() => $pool->getItem('a:b'))->toThrow(InvalidKey::class)
        ->and(static fn() => $pool->getItems(['ok', '']))->toThrow(InvalidKey::class)
        ->and(static fn() => $pool->hasItem('{'))->toThrow(InvalidKey::class)
        ->and(static fn() => $pool->deleteItem('@'))->toThrow(InvalidKey::class)
        ->and(static fn() => $pool->deleteItems(['ok', '/']))->toThrow(InvalidKey::class)
        ->and(static fn() => $pool->get('a:b', static fn(): int => 1))->toThrow(InvalidKey::class)
        ->and(static fn() => $pool->fetch(''))->toThrow(InvalidKey::class)
        ->and(static fn() => $pool->put('(', 1))->toThrow(InvalidKey::class);
})->with('pools');

it('reports the first bad key in a list', function (Closure $make): void {
    $pool = $make(poolClock());

    expect(static fn(): iterable => $pool->getItems(['ok', 'a:b', 42, '']))->toThrow(InvalidKey::class, 'Cache key "a:b" contains the reserved character ":"')
        ->and(static fn(): iterable => $pool->fetchMany(['ok', '', 'a/b']))->toThrow(InvalidKey::class, 'Cache key "" is empty')
        ->and(static fn(): bool => $pool->deleteItems(['ok', 42, 'a:b']))->toThrow(InvalidKey::class, 'Cache key "42" has type int, not string');
})->with('pools');

it('refuses keys that are not strings', function (Closure $make, mixed $key, string $shown, string $type): void {
    $pool = $make(poolClock());
    $keys = ['ok', $key];

    expect(static fn(): iterable => $pool->getItems($keys))->toThrow(InvalidKey::class, "Cache key \"{$shown}\" has type {$type}, not string.")
        ->and(static fn(): bool => $pool->deleteItems($keys))->toThrow(InvalidKey::class, "has type {$type}, not string")
        ->and(static fn(): iterable => $pool->fetchMany($keys))->toThrow(InvalidKey::class, "has type {$type}, not string");
})->with('pools')->with([
    'int' => [42, '42', 'int'],
    'null' => [null, 'NULL', 'null'],
    'float' => [2.5, '2.5', 'float'],
    'object' => [new stdClass(), 'stdClass', 'stdClass'],
]);

it('refuses items from other PSR-6 pools, whose expiry it cannot read', function (Closure $make): void {
    $pool = $make(poolClock());
    $pool->put('k', 'old');
    $foreign = new Symfony\Component\Cache\Adapter\ArrayAdapter()->getItem('k')->set('v')->expiresAfter(60);

    expect($pool->save($foreign))->toBeFalse()
        ->and($pool->saveDeferred($foreign))->toBeFalse()
        ->and($pool->commit())->toBeTrue()
        ->and($pool->getItem('k')->get())->toBe('old');
})->with('pools');

it('reports a refused foreign item as a failed save', function (Closure $make): void {
    $events = new FakeEventDispatcher();
    $pool = $make(poolClock(), $events);
    $foreign = new Symfony\Component\Cache\Adapter\ArrayAdapter()->getItem('k')->set('v');
    $pool->save($foreign);
    $pool->saveDeferred($foreign);

    $events->assertDispatched(CacheWriteFailed::class, static fn(CacheWriteFailed $event): bool => $event->keys === ['k'] && $event->operation === Operation::Save, 2);
    $events->assertNotDispatched(CacheWritten::class);
})->with('pools');

it('dispatches hit, miss and write events', function (Closure $make): void {
    $events = new FakeEventDispatcher();
    $pool = $make(poolClock(), $events);
    $pool->getItem('k');
    $pool->save($pool->getItem('k')->set('v'));
    $pool->saveDeferred($pool->getItem('d')->set('v'));
    $pool->commit();
    $pool->getItems(['k']);
    $pool->hasItem('k');

    $events->assertDispatched(CacheMiss::class, static fn(CacheMiss $event): bool => $event->key === 'k' && $event->namespace === '', 2);
    $events->assertDispatched(CacheMiss::class, static fn(CacheMiss $event): bool => $event->key === 'd', 1);
    $events->assertDispatched(CacheWritten::class, static fn(CacheWritten $event): bool => in_array($event->key, ['k', 'd'], true), 2);
    $events->assertDispatched(CacheHit::class, static fn(CacheHit $event): bool => $event->key === 'k', 1);
})->with('pools');

it('takes the compute callback as a Closure', function (string $class): void {
    expect((string) new ReflectionMethod($class, 'get')->getParameters()[1]->getType())->toBe('Closure');
})->with([Cache::class, MemoryPool::class, FakeCache::class, PsrComponents\Cache\FilesystemPool::class, PsrComponents\Cache\ApcuPool::class]);
