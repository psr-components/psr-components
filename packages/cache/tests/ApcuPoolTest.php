<?php

declare(strict_types=1);

use PsrComponents\Cache\Exceptions\ApcuUnavailable;
use PsrComponents\Cache\Internal\ApcuStore;
use PsrComponents\Cache\Internal\Entry;
use PsrComponents\Cache\Tests\Fixtures\ApcuPools;
use PsrComponents\Clock\Testing\FakeClock;

it('keeps its lock token when a second lock() fails', function (): void {
    $store = new ApcuStore('locktoken', 10.0);

    expect($store->lock('k'))->toBeTrue()
        ->and($store->lock('k'))->toBeFalse();

    $store->unlock('k');

    expect($store->lock('k'))->toBeTrue();
    $store->unlock('k');
});

it('keeps namespaces that prefix each other apart', function (): void {
    apcu_store('foreign', 1);
    $pools = ['app' => ApcuPools::make('app'), 'app2' => ApcuPools::make('app2'), '' => ApcuPools::make('')];

    foreach ($pools as $namespace => $pool) {
        $pool->clear();
        $pool->save($pool->getItem('k')->set('from ' . $namespace)->tag('t'));
    }

    $pools['app']->invalidateTags('t');

    expect($pools['app']->hasItem('k'))->toBeFalse()
        ->and($pools['app2']->getItem('k')->get())->toBe('from app2')
        ->and($pools['']->getItem('k')->get())->toBe('from ');

    foreach ($pools as $pool) {
        $pool->clear();
    }

    expect($pools['app2']->hasItem('k'))->toBeFalse()
        ->and($pools['']->hasItem('k'))->toBeFalse()
        ->and(apcu_fetch('foreign'))->toBe(1);

    apcu_delete('foreign');
});

it('clears only its own namespace', function (): void {
    $app = ApcuPools::make('app');
    $app2 = ApcuPools::make('app2');
    $app->save($app->getItem('k')->set(1));
    $app2->save($app2->getItem('k')->set(2));
    $app->clear();

    expect($app->hasItem('k'))->toBeFalse()
        ->and($app2->getItem('k')->get())->toBe(2);

    $app2->clear();
});

it('shares items, tags and locks between pools on one namespace', function (): void {
    $one = ApcuPools::make('shared');
    $two = ApcuPools::make('shared');
    $one->clear();
    $one->save($one->getItem('k')->set('v')->tag('t'));

    expect($two->getItem('k')->get())->toBe('v');

    $two->invalidateTags('t');

    expect($one->hasItem('k'))->toBeFalse();

    $first = new ApcuStore('shared', 10.0);
    $second = new ApcuStore('shared', 10.0);

    expect($first->lock('k'))->toBeTrue()
        ->and($second->lock('k'))->toBeFalse();

    $second->unlock('k');

    expect($second->lock('k'))->toBeFalse();

    $first->unlock('k');

    expect($second->lock('k'))->toBeTrue();

    $second->unlock('k');
    $one->clear();
});

it('lets a second pool compute at once after the first one\'s compute throws', function (): void {
    $clock = new FakeClock('2026-12-18T00:00:00+00:00');
    $one = ApcuPools::make('throws', $clock);
    $two = ApcuPools::make('throws', $clock);
    $one->clear();

    expect(static fn(): mixed => $one->get('k', static fn(): never => throw new RuntimeException('down')))->toThrow(RuntimeException::class, 'down')
        ->and($two->get('k', static fn(): string => 'v'))->toBe('v');

    $clock->assertNothingSlept();
    $one->clear();
});

it('stores with a TTL from the entry\'s expiry', function (): void {
    $store = new ApcuStore('ttl', 10.0);
    $store->clear();
    $store->store([
        'later' => new Entry('v', false, 1030.0, 0.0, []),
        'soon' => new Entry('v', false, 1000.2, 0.0, []),
        'never' => new Entry('v', false, null, 0.0, []),
    ], 1000.0);

    expect(apcu_key_info('psrc:ttl:later')['ttl'] ?? null)->toBe(30)
        ->and(apcu_key_info('psrc:ttl:soon')['ttl'] ?? null)->toBe(1)
        ->and(apcu_key_info('psrc:ttl:never')['ttl'] ?? null)->toBe(0);

    $store->clear();
});

it('reads values it did not write as misses', function (mixed $value): void {
    $store = new ApcuStore('junk', 10.0);
    $store->clear();
    apcu_store('psrc:junk:k', $value);

    expect($store->fetch(['k']))->toBe([]);

    $store->clear();
})->with([
    'a string' => ['junk'],
    'a short array' => [['v']],
    'a bad expiry' => [['v', false, 'soon', 0.0, []]],
    'a bad tag version' => [['v', false, null, 0.0, ['t' => 'x']]],
]);

it('increments only counters that exist', function (): void {
    $store = new ApcuStore('counters', 10.0);
    $store->clear();

    expect($store->increment('n'))->toBeNull()
        ->and($store->add('n', 41))->toBeTrue()
        ->and($store->increment('n'))->toBe(42)
        ->and($store->fetch(['n']))->toBe(['n' => 42])
        ->and($store->scope())->toBe('apcu:counters');

    $store->clear();
});

it('throws ApcuUnavailable when APCu is off', function (): void {
    new ApcuStore('x', 10.0, static fn(): bool => false);
})->throws(ApcuUnavailable::class, 'apc.enable_cli');
