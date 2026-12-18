<?php

declare(strict_types=1);

use PsrComponents\Cache\Internal\Entry;
use PsrComponents\Cache\Internal\MemoryStore;

it('names its scope per instance', function (): void {
    $one = new MemoryStore();

    expect($one->scope())->toStartWith('memory:')
        ->and($one->scope())->toBe($one->scope())
        ->and(new MemoryStore()->scope())->not->toBe($one->scope());
});

it('adds only when absent and increments counters', function (): void {
    $store = new MemoryStore();

    expect($store->add('n', 5))->toBeTrue()
        ->and($store->add('n', 9))->toBeFalse()
        ->and($store->increment('n'))->toBe(6)
        ->and($store->fetch(['n']))->toBe(['n' => 6])
        ->and($store->increment('missing'))->toBeNull();

    $store->store(['e' => new Entry('v', false, null, 0.0, [])], 0.0);

    expect($store->increment('e'))->toBeNull();
});

it('locks without waiting', function (): void {
    $store = new MemoryStore();
    $store->unlock('k');

    expect($store->lock('k'))->toBeTrue()
        ->and($store->lock('k'))->toBeTrue();
});

it('evicts counters too when full', function (): void {
    $store = new MemoryStore(maxItems: 1);
    $store->add('a', 1);
    $store->add('b', 1);

    expect($store->fetch(['a', 'b']))->toBe(['b' => 1]);
});
