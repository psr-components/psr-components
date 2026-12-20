<?php

declare(strict_types=1);

use PsrComponents\Cache\Internal\MemoryStore;

it('names its scope per instance', function (): void {
    $one = new MemoryStore();

    expect($one->scope())->toStartWith('memory:')
        ->and($one->scope())->toBe($one->scope())
        ->and(new MemoryStore()->scope())->not->toBe($one->scope());
});

it('drops expired entries as it grows', function (): void {
    $store = new MemoryStore();
    $store->add('tag@t', 3);

    foreach (range(1, 100) as $index) {
        $store->store(['old' . $index => ['v', false, 1.0, 0.0, []]], 0.0);
    }

    foreach (range(1, 100) as $index) {
        $store->store(['new' . $index => ['v', false, null, 0.0, []]], 2.0);
    }

    expect($store->fetch(['old1', 'old100']))->toBe([])
        ->and(array_keys($store->fetch(['new1', 'new100', 'tag@t'])))->toBe(['new1', 'new100', 'tag@t']);
});

it('adds only when absent and increments counters', function (): void {
    $store = new MemoryStore();

    expect($store->add('n', 5))->toBeTrue()
        ->and($store->add('n', 9))->toBeFalse()
        ->and($store->increment('n'))->toBe(6)
        ->and($store->fetch(['n']))->toBe(['n' => 6])
        ->and($store->increment('missing'))->toBeNull();

    $store->store(['e' => ['v', false, null, 0.0, []]], 0.0);

    expect($store->increment('e'))->toBeNull();
});

it('locks without waiting', function (): void {
    $store = new MemoryStore();
    $store->unlock('k');

    expect($store->lock('k'))->toBeTrue()
        ->and($store->lock('k'))->toBeTrue();
});

it('moves a read key to the back however it was read', function (): void {
    $store = new MemoryStore(maxItems: 2);
    $store->store(['a' => ['1']], 0.0);
    $store->store(['b' => ['2']], 0.0);
    $store->one('a');
    $store->fetch(['b']);
    $store->one('a');
    $store->store(['c' => ['3']], 0.0);

    expect(array_keys($store->fetch(['a', 'b', 'c'])))->toBe(['a', 'c']);
});

it('keeps counters when full of entries', function (): void {
    $store = new MemoryStore(maxItems: 1);
    $store->add('a', 1);
    $store->add('b', 1);
    $store->store(['x' => ['v', false, null, 0.0, []], 'y' => ['w', false, null, 0.0, []]], 0.0);

    expect(array_keys($store->fetch(['a', 'b', 'x', 'y'])))->toBe(['a', 'b', 'y']);
});

it('skips the move for a numeric key that was the last one written', function (): void {
    $store = new MemoryStore(maxItems: 2);
    $store->store(['b' => ['2']], 0.0);
    $store->store(['123' => ['1']], 0.0);
    $items = new ReflectionProperty(MemoryStore::class, 'items');
    $items->setValue($store, [123 => ['1'], 'b' => ['2']]);
    $store->one('123');

    expect(array_keys($items->getValue($store)))->toBe([123, 'b']);
});
