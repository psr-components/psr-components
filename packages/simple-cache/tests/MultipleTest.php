<?php

declare(strict_types=1);

use PsrComponents\Cache\Exceptions\InvalidKey as PoolInvalidKey;
use PsrComponents\Cache\Exceptions\ValueNotSerializable as PoolValueNotSerializable;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
use PsrComponents\SimpleCache\SimpleCache;
use PsrComponents\SimpleCache\Tests\Fixtures\Caches;
use PsrComponents\SimpleCache\Tests\Fixtures\ForeignPool;
use PsrComponents\SimpleCache\Tests\Fixtures\RecordingCache;
use Symfony\Component\Cache\Exception\InvalidArgumentException as SymfonyInvalidArgument;

/**
 * @param iterable<mixed, mixed> $values
 * @return array<array-key, mixed>
 */
function pairsOf(iterable $values): array
{
    $pairs = [];

    foreach ($values as $key => $value) {
        $pairs[] = [$key, $value];
    }

    return $pairs;
}

it('gets many in request order with defaults', function (Closure $make, bool $scrambled): void {
    [$cache, $pool] = $make(Caches::clock());
    $cache->set('b', 2);
    $cache->set('123', 'numeric');

    if ($pool instanceof ForeignPool) {
        $pool->scrambled = $scrambled;
    }

    $result = $cache->getMultiple(['a', 'b', '123', 'a'], 'd');

    expect($result)->toBeInstanceOf(Generator::class)
        ->and(pairsOf($result))->toBe([['a', 'd'], ['b', 2], ['123', 'numeric']]);
})->with(Caches::all())->with(['in order' => [false], 'scrambled' => [true]]);

it('gets nothing for no keys without calling the pool', function (Closure $make): void {
    [$cache, $pool] = $make(Caches::clock());

    expect(pairsOf($cache->getMultiple([])))->toBe([])
        ->and($cache->deleteMultiple([]))->toBeTrue()
        ->and($cache->setMultiple([]))->toBeTrue()
        ->and($pool->calls)->toBe([]);
})->with(Caches::all());

it('sets many and casts integer keys', function (Closure $make, bool $scrambled): void {
    [$cache, $pool] = $make(Caches::clock());

    if ($pool instanceof ForeignPool) {
        $pool->scrambled = $scrambled;
    }

    expect($cache->setMultiple((static function (): Generator {
        yield 1 => 'a';
        yield '2' => 'b';
        yield 'c' => 'old';
        yield 'c' => 'new';
    })(), 10))->toBeTrue()
        ->and($cache->get('1'))->toBe('a')
        ->and($cache->get('2'))->toBe('b')
        ->and($cache->get('c'))->toBe('new');
})->with(Caches::all())->with(['in order' => [false], 'scrambled' => [true]]);

it('expires many by TTL', function (Closure $make): void {
    $clock = Caches::clock();
    [$cache] = $make($clock);
    $cache->setMultiple(['a' => 1, 'b' => 2], new DateInterval('PT10S'));
    $clock->advance(11);

    expect(pairsOf($cache->getMultiple(['a', 'b'])))->toBe([['a', null], ['b', null]]);
})->with(Caches::all());

it('deletes many', function (Closure $make): void {
    [$cache] = $make(Caches::clock());
    $cache->setMultiple(['a' => 1, 'b' => 2, 'c' => 3]);

    expect($cache->deleteMultiple(new ArrayIterator(['a', 'b'])))->toBeTrue()
        ->and($cache->has('a'))->toBeFalse()
        ->and($cache->has('b'))->toBeFalse()
        ->and($cache->has('c'))->toBeTrue();
})->with(Caches::all());

it('deletes many on a TTL in the past', function (Closure $make): void {
    [$cache] = $make(Caches::clock());
    $cache->setMultiple(['a' => 1, 'b' => 2]);

    expect($cache->setMultiple(['a' => 3, 'b' => 4], 0))->toBeTrue()
        ->and($cache->has('a'))->toBeFalse()
        ->and($cache->has('b'))->toBeFalse();
})->with(Caches::all());

it('validates every key before any work', function (Closure $make, string $method): void {
    [$cache, $pool] = $make(Caches::clock());
    $runs = 0;
    $keys = static function () use (&$runs): Generator {
        $runs++;

        yield 'ok' => 'ok';
        yield 'a:b' => 'a:b';
    };
    $argument = $method === 'setMultiple' ? $keys() : (static function () use ($keys): Generator {
        foreach ($keys() as $key) {
            yield $key;
        }
    })();

    try {
        $cache->{$method}($argument);
        test()->fail('Expected InvalidKey');
    } catch (InvalidKey $exception) {
        expect($exception->key)->toBe('a:b');
    }

    expect($runs)->toBe(1)
        ->and($pool->calls)->toBe([]);
})->with(Caches::all())->with(['getMultiple', 'setMultiple', 'deleteMultiple']);

it('reports the first bad key in a list', function (array $keys, string $shown): void {
    foreach ([new SimpleCache(), new SimpleCache(new ForeignPool(Caches::clock()))] as $cache) {
        try {
            $cache->getMultiple($keys);
            test()->fail('Expected InvalidKey');
        } catch (InvalidKey $exception) {
            expect($exception->key)->toBe($shown);
        }
    }
})->with([
    'a reserved character before a type' => [['ok', 'a:b', 2], 'a:b'],
    'a type before a reserved character' => [['ok', 2, 'a:b'], '2'],
    'an empty key after a duplicate' => [['ok', 'ok', ''], ''],
    'a reserved character in a duplicate' => [['ok', 'a{', 'a{'], 'a{'],
]);

it('rejects keys that are not strings', function (string $method, mixed $key, string $shown, string $reason): void {
    $cache = new SimpleCache();
    $argument = $method === 'setMultiple' ? (static function () use ($key): Generator {
        yield $key => 'v';
    })() : [$key];

    try {
        $result = $cache->{$method}($argument);
        test()->fail('Expected InvalidKey, got ' . get_debug_type($result));
    } catch (InvalidKey $exception) {
        expect($exception->key)->toBe($shown)
            ->and($exception->reason)->toBe($reason)
            ->and($exception->getMessage())->toEndWith('Use a non-empty string key without any of {}()/\\@:, such as "user.42".');
    }
})->with([
    'int in getMultiple' => ['getMultiple', 2, '2', 'has type int, not string'],
    'int in deleteMultiple' => ['deleteMultiple', 2, '2', 'has type int, not string'],
    'float' => ['setMultiple', 2.5, '2.5', 'has type float, not string'],
    'bool' => ['getMultiple', true, 'true', 'has type bool, not string'],
    'null' => ['deleteMultiple', null, 'NULL', 'has type null, not string'],
    'object' => ['setMultiple', new stdClass(), 'stdClass', 'has type stdClass, not string'],
]);

it('writes nothing when one value cannot be serialized', function (Closure $make, mixed $bad, string $type): void {
    [$cache, $pool] = $make(Caches::clock());

    try {
        $cache->setMultiple(['a' => 1, 'b' => $bad, 'c' => 3]);
        test()->fail('Expected ValueNotSerializable');
    } catch (ValueNotSerializable $exception) {
        expect($exception->key)->toBe('b')
            ->and($exception->type)->toBe($type)
            ->and($exception->getPrevious() instanceof PoolValueNotSerializable)->toBe($pool instanceof RecordingCache)
            ->and($exception->getPrevious() === null)->toBe($pool instanceof ForeignPool && str_starts_with($type, 'resource'));
    }

    expect($pool->calls)->toBe($pool instanceof RecordingCache ? ['putMany'] : [])
        ->and($cache->has('a'))->toBeFalse()
        ->and($cache->has('c'))->toBeFalse();
})->with(Caches::all())->with([
    'closure' => [static fn(): int => 1, 'Closure'],
    'nested closure' => [['x' => [static fn(): int => 1]], 'Closure'],
    'resource' => [STDERR, 'resource (stream)'],
]);

it('caches a self-referencing array', function (Closure $make): void {
    [$cache] = $make(Caches::clock());
    $value = ['x' => 1];
    $value['self'] = &$value;

    expect($cache->setMultiple(['many' => $value]))->toBeTrue()
        ->and($cache->set('one', $value))->toBeTrue();

    foreach (['many', 'one'] as $key) {
        $cached = $cache->get($key);

        expect($cached)->toBeArray()
            ->and($cached['x'])->toBe(1)
            ->and($cached['self']['x'])->toBe(1);
    }
})->with(Caches::all());

it('uses fetchMany and putMany over ours', function (): void {
    [$cache, $pool] = Caches::ours(Caches::clock());
    $cache->setMultiple(['a' => 1, 'b' => 2]);
    iterator_count($cache->getMultiple(['a', 'b']));

    expect($pool->calls)->toBe(['putMany', 'fetchMany']);
});

it('names the keys when a pool rejects one of several without saying which', function (Closure $call): void {
    $pool = new ForeignPool(Caches::clock());
    $pool->failure = $rejection = new SymfonyInvalidArgument('No.');

    try {
        $call(new SimpleCache($pool));
        test()->fail('Expected InvalidKey');
    } catch (InvalidKey $exception) {
        expect($exception->key)->toBe('a, b')
            ->and($exception->reason)->toBe('includes a key the pool rejected: No')
            ->and($exception->getPrevious())->toBe($rejection);
    }
})->with([
    'getMultiple' => [static fn(SimpleCache $cache): iterable => $cache->getMultiple(['a', 'b'])],
    'setMultiple' => [static fn(SimpleCache $cache): bool => $cache->setMultiple(['a' => 1, 'b' => 2])],
    'setMultiple in the past' => [static fn(SimpleCache $cache): bool => $cache->setMultiple(['a' => 1, 'b' => 2], -1)],
    'deleteMultiple' => [static fn(SimpleCache $cache): bool => $cache->deleteMultiple(['a', 'b'])],
]);

it('names the key a Cache pool rejects in getMultiple', function (): void {
    [$cache, $pool] = Caches::ours(Caches::clock());
    $pool->failure = $rejection = new PoolInvalidKey('b', 'is too long');

    try {
        $cache->getMultiple(['a', 'b']);
        test()->fail('Expected InvalidKey');
    } catch (InvalidKey $exception) {
        expect($exception->key)->toBe('b')
            ->and($exception->getPrevious())->toBe($rejection);
    }
});

it('names the one key when a pool rejects it', function (): void {
    $pool = new ForeignPool(Caches::clock());
    $pool->failure = new SymfonyInvalidArgument('No.');

    try {
        new SimpleCache($pool)->deleteMultiple(['a']);
        test()->fail('Expected InvalidKey');
    } catch (InvalidKey $exception) {
        expect($exception->key)->toBe('a')
            ->and($exception->reason)->toBe('was rejected by the pool: No');
    }
});

it('names the key a pool rejects among several', function (Throwable $rejection): void {
    $pool = new ForeignPool(Caches::clock());
    $pool->failure = $rejection;

    try {
        iterator_count(new SimpleCache($pool)->getMultiple(['short', 'long']));
        test()->fail('Expected InvalidKey');
    } catch (InvalidKey $exception) {
        expect($exception->key)->toBe('long')
            ->and($exception->getPrevious())->toBe($rejection);
    }
})->with([
    'named in the message' => [new SymfonyInvalidArgument('Cache key "long" is too long.')],
    'our pool exception' => [new PoolInvalidKey('long', 'is too long')],
]);

it('names the key a pool refused to serialize', function (): void {
    $pool = new ForeignPool(Caches::clock());
    $pool->failure = $refusal = new PoolValueNotSerializable('b', 'Closure');

    try {
        new SimpleCache($pool)->setMultiple(['a' => 1, 'b' => 2]);
        test()->fail('Expected ValueNotSerializable');
    } catch (ValueNotSerializable $exception) {
        expect($exception->key)->toBe('b')
            ->and($exception->getPrevious())->toBe($refusal);
    }
});

it('declares the iterable PSR-16 promises, not the Generator behind it', function (string $class): void {
    expect((string) new ReflectionMethod($class, 'getMultiple')->getReturnType())->toBe('iterable');
})->with([SimpleCache::class, PsrComponents\SimpleCache\Testing\FakeSimpleCache::class]);
