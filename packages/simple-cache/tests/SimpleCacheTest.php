<?php

declare(strict_types=1);

use Psr\SimpleCache\InvalidArgumentException;
use PsrComponents\Cache\Events\CacheHit;
use PsrComponents\Cache\Events\CacheMiss;
use PsrComponents\Cache\Events\CacheWritten;
use PsrComponents\Cache\Exceptions\InvalidKey as PoolInvalidKey;
use PsrComponents\Cache\Exceptions\ValueNotSerializable as PoolValueNotSerializable;
use PsrComponents\Cache\MemoryPool;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
use PsrComponents\SimpleCache\SimpleCache;
use PsrComponents\SimpleCache\Tests\Fixtures\Caches;
use PsrComponents\SimpleCache\Tests\Fixtures\ForeignPool;
use Symfony\Component\Cache\Exception\CacheException as SymfonyCacheException;
use Symfony\Component\Cache\Exception\InvalidArgumentException as SymfonyInvalidArgument;

it('sets, gets, has and deletes', function (Closure $make): void {
    [$cache] = $make(Caches::clock());

    expect($cache->get('k', 'd'))->toBe('d')
        ->and($cache->has('k'))->toBeFalse()
        ->and($cache->set('k', ['v' => 1]))->toBeTrue()
        ->and($cache->get('k', 'd'))->toBe(['v' => 1])
        ->and($cache->has('k'))->toBeTrue()
        ->and($cache->delete('k'))->toBeTrue()
        ->and($cache->get('k', 'd'))->toBe('d')
        ->and($cache->delete('missing'))->toBeTrue();
})->with(Caches::all());

it('treats a cached null or false as a hit', function (Closure $make): void {
    [$cache] = $make(Caches::clock());
    $cache->set('null', null);
    $cache->set('false', false);

    expect($cache->get('null', 'd'))->toBeNull()
        ->and($cache->get('false', 'd'))->toBeFalse()
        ->and($cache->has('null'))->toBeTrue()
        ->and($cache->has('false'))->toBeTrue();
})->with(Caches::all());

it('expires by TTL', function (Closure $make): void {
    $clock = Caches::clock();
    [$cache] = $make($clock);
    $cache->set('seconds', 'v', 10);
    $cache->set('interval', 'v', new DateInterval('PT20S'));
    $clock->advance(11);

    expect($cache->get('seconds', 'd'))->toBe('d')
        ->and($cache->get('interval', 'd'))->toBe('v');

    $clock->advance(10);

    expect($cache->get('interval', 'd'))->toBe('d');
})->with(Caches::all());

it('deletes on a TTL in the past', function (Closure $make, int|DateInterval $ttl): void {
    [$cache] = $make(Caches::clock());
    $cache->set('k', 'old');

    expect($cache->set('k', 'new', $ttl))->toBeTrue()
        ->and($cache->has('k'))->toBeFalse()
        ->and($cache->get('k', 'd'))->toBe('d');
})->with(Caches::all())->with([
    'zero' => [0],
    'negative' => [-1],
    'empty interval' => [new DateInterval('PT0S')],
    'inverted interval' => [(static function (): DateInterval {
        $interval = new DateInterval('PT5S');
        $interval->invert = 1;

        return $interval;
    })()],
]);

it('uses the pool default lifetime for a null TTL', function (Closure $make): void {
    $clock = Caches::clock();
    [$cache] = $make($clock, 30);
    $cache->set('k', 'v');
    $clock->advance(29);

    expect($cache->get('k'))->toBe('v');

    $clock->advance(2);

    expect($cache->get('k', 'd'))->toBe('d');
})->with(Caches::all());

it('rejects invalid keys before calling the pool', function (Closure $make, string $key, string $reason): void {
    [$cache, $pool] = $make(Caches::clock());
    $calls = [
        'get' => static fn(): mixed => $cache->get($key),
        'set' => static fn(): bool => $cache->set($key, 'v'),
        'delete' => static fn(): bool => $cache->delete($key),
        'has' => static fn(): bool => $cache->has($key),
    ];

    foreach ($calls as $call) {
        try {
            $call();
            test()->fail('Expected InvalidKey');
        } catch (InvalidKey $exception) {
            expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
                ->and($exception->key)->toBe($key)
                ->and($exception->reason)->toBe($reason)
                ->and($exception->getPrevious())->toBeNull();
        }
    }

    expect($pool->calls)->toBe([]);
})->with(Caches::all())->with([
    'empty' => ['', 'is empty'],
    'brace' => ['a{b', 'contains the reserved character "{"'],
    'colon' => ['a:b', 'contains the reserved character ":"'],
]);

it('throws ValueNotSerializable for a closure over our pools', function (): void {
    $cache = new SimpleCache(new MemoryPool(clock: Caches::clock()));

    try {
        $cache->set('k', ['f' => static fn(): int => 1]);
        test()->fail('Expected ValueNotSerializable');
    } catch (ValueNotSerializable $exception) {
        expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($exception->key)->toBe('k')
            ->and($exception->type)->toBe('Closure')
            ->and($exception->getPrevious())->toBeInstanceOf(PoolValueNotSerializable::class)
            ->and($exception->getMessage())->toContain('Cannot cache "k": it holds Closure');
    }

    expect($cache->has('k'))->toBeFalse();
});

it('returns false for a closure over a foreign pool that refuses it', function (): void {
    $cache = new SimpleCache(new ForeignPool(Caches::clock()));

    expect($cache->set('k', static fn(): int => 1))->toBeFalse()
        ->and($cache->has('k'))->toBeFalse();
});

it('reads ours through fetch without building an item', function (): void {
    [$cache, $pool] = Caches::ours(Caches::clock());
    $cache->get('k');

    expect($pool->calls)->toBe(['fetch']);
});

it('writes ours through put without reading first', function (): void {
    [$cache, $pool] = Caches::ours(Caches::clock());
    $cache->set('k', 'v', 10);

    expect($pool->calls)->toBe(['put']);
});

it('deletes through put over ours on a TTL in seconds in the past', function (): void {
    [$cache, $pool] = Caches::ours(Caches::clock());
    $cache->set('k', 'v');
    $pool->calls = [];

    expect($cache->set('k', static fn(): int => 1, 0))->toBeTrue()
        ->and($pool->calls)->toBe(['put'])
        ->and($cache->has('k'))->toBeFalse();
});

it('dispatches no hit or miss for a write over ours', function (): void {
    $events = new FakeEventDispatcher();
    $cache = new SimpleCache(new MemoryPool(clock: Caches::clock(), dispatcher: $events));
    $cache->set('k', 'v');
    $cache->setMultiple(['a' => 1, 'b' => 2]);

    $events->assertDispatched(CacheWritten::class, null, 3);
    $events->assertNotDispatched(CacheHit::class);
    $events->assertNotDispatched(CacheMiss::class);
});

it('reads a foreign pool through its items', function (): void {
    [$cache, $pool] = Caches::foreign(Caches::clock());
    $cache->get('k');

    expect($pool->calls)->toBe(['getItem']);
});

it('defaults to a bounded MemoryPool', function (): void {
    $cache = new SimpleCache();

    foreach (range(0, 1000) as $index) {
        $cache->set('k' . $index, $index);
    }

    expect($cache->get('k0', 'gone'))->toBe('gone')
        ->and($cache->get('k1000'))->toBe(1000);
});

it('clears', function (Closure $make): void {
    [$cache] = $make(Caches::clock());
    $cache->set('a', 1);
    $cache->set('b', 2);

    expect($cache->clear())->toBeTrue()
        ->and($cache->has('a'))->toBeFalse()
        ->and($cache->has('b'))->toBeFalse();
})->with(Caches::all());

it('turns a foreign pool rejecting a key into InvalidKey', function (Closure $call): void {
    $pool = new ForeignPool(Caches::clock());
    $pool->failure = $rejection = new SymfonyInvalidArgument('Cache key "k" is too long.');

    try {
        $call(new SimpleCache($pool));
        test()->fail('Expected InvalidKey');
    } catch (InvalidKey $exception) {
        expect($exception->key)->toBe('k')
            ->and($exception->reason)->toBe('was rejected by the pool: Cache key "k" is too long')
            ->and($exception->getMessage())->toBe('Cache key "k" was rejected by the pool: Cache key "k" is too long. Use a key this pool accepts.')
            ->and($exception->getPrevious())->toBe($rejection);
    }
})->with([
    'get' => [static fn(SimpleCache $cache): mixed => $cache->get('k')],
    'set' => [static fn(SimpleCache $cache): bool => $cache->set('k', 'v')],
    'set in the past' => [static fn(SimpleCache $cache): bool => $cache->set('k', 'v', 0)],
    'delete' => [static fn(SimpleCache $cache): bool => $cache->delete('k')],
    'has' => [static fn(SimpleCache $cache): bool => $cache->has('k')],
]);

it('wraps an invalid key from our pool', function (): void {
    $rejection = new PoolInvalidKey('k', 'is reserved');
    $pool = new ForeignPool(Caches::clock());
    $pool->failure = $rejection;

    try {
        new SimpleCache($pool)->get('k');
        test()->fail('Expected InvalidKey');
    } catch (InvalidKey $exception) {
        expect($exception->getPrevious())->toBe($rejection)
            ->and($exception->reason)->toStartWith('was rejected by the pool: Cache key "k" is reserved');
    }
});

it('lets other exceptions from a foreign pool through', function (): void {
    $pool = new ForeignPool(Caches::clock());
    $pool->failure = $failure = new SymfonyCacheException('Connection refused.');

    expect(static fn(): mixed => new SimpleCache($pool)->get('k'))->toThrow($failure)
        ->and(static fn(): bool => new SimpleCache($pool)->clear())->toThrow($failure);
});

it('escapes control characters in messages', function (): void {
    expect(new InvalidKey("a\nb", "is \n bad")->getMessage())
        ->toBe('Cache key "a\\nb" is \\n bad. Use a non-empty string key without any of {}()/\\@:, such as "user.42".')
        ->and(new ValueNotSerializable("a\0b", 'Closure')->getMessage())
        ->toBe('Cannot cache "a\\000b": it holds Closure, which cannot be serialized. Cache plain data instead, such as an array or a value object without closures or resources.');
});
