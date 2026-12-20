<?php

declare(strict_types=1);

use PsrComponents\Cache\Events\CacheWriteFailed;
use PsrComponents\Cache\Events\Operation;
use PsrComponents\Cache\FilesystemPool;
use PsrComponents\Cache\Internal\Entry;
use PsrComponents\Cache\Internal\FileFormat;
use PsrComponents\Cache\Internal\FilesystemStore;
use PsrComponents\Cache\Tests\Fixtures\Filesystems;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

final class WakeupBomb
{
    public static int $woken = 0;

    public function __unserialize(array $data): void
    {
        ++self::$woken;
    }
}

function fsClock(): FakeClock
{
    return new FakeClock('2026-12-18T00:00:00+00:00');
}

it('writes files 0600 in directories 0700, under the documented layout', function (): void {
    $directory = Filesystems::fresh();
    $pool = Filesystems::pool(namespace: 'app', directory: $directory);
    $pool->save($pool->getItem('user.42')->set('Ada'));
    $path = Filesystems::path($directory, 'app', 'user.42');

    expect(fileperms($path) & 0o777)->toBe(0o600)
        ->and(fileperms(dirname($path)) & 0o777)->toBe(0o700)
        ->and(glob(dirname($path) . '/.tmp-*'))->toBe([]);
});

it('rejects expired and tag-stale entries without unserializing them', function (): void {
    $clock = fsClock();
    $pool = Filesystems::pool($clock);
    $pool->save($pool->getItem('expired')->set(new WakeupBomb())->expiresAfter(10));
    $pool->save($pool->getItem('stale')->set(new WakeupBomb())->tag('t'));
    $pool->invalidateTags('t');
    $clock->advance(11);
    WakeupBomb::$woken = 0;

    expect($pool->hasItem('expired'))->toBeFalse()
        ->and($pool->hasItem('stale'))->toBeFalse()
        ->and($pool->getItem('expired')->isHit())->toBeFalse()
        ->and(WakeupBomb::$woken)->toBe(0);
});

it('misses when a file holds another key', function (): void {
    $directory = Filesystems::fresh();
    $pool = Filesystems::pool(directory: $directory);
    $pool->save($pool->getItem('a')->set('from a'));
    $target = Filesystems::path($directory, '', 'b');
    mkdir(dirname($target), 0o700, true);
    copy(Filesystems::path($directory, '', 'a'), $target);

    expect($pool->hasItem('b'))->toBeFalse()
        ->and($pool->getItem('a')->get())->toBe('from a');
});

it('creates lock files 0600', function (): void {
    $directory = Filesystems::fresh();
    $store = new FilesystemStore($directory, '');
    $store->lock('k');
    $store->unlock('k');

    expect(fileperms(Filesystems::path($directory, '', 'k') . '.lock') & 0o777)->toBe(0o600);
});

it('shares directories and files with its group under trustGroup', function (): void {
    $directory = Filesystems::fresh();
    chmod($directory, 0o770);
    $pool = new FilesystemPool(directory: $directory, trustGroup: true, clock: fsClock());
    $pool->save($pool->getItem('k')->set('v')->tag('t'));
    $store = new FilesystemStore($directory, '', true);
    $store->lock('k');
    $store->unlock('k');
    $path = Filesystems::path($directory, '', 'k');

    expect(fileperms($directory . '/' . hash('xxh128', '')) & 0o7777)->toBe(0o2770)
        ->and(fileperms(dirname($path)) & 0o7777)->toBe(0o2770)
        ->and(fileperms($path) & 0o777)->toBe(0o660)
        ->and(fileperms(Filesystems::path($directory, '', 'tag@t')) & 0o777)->toBe(0o660)
        ->and(fileperms($path . '.lock') & 0o777)->toBe(0o660)
        ->and(filegroup(dirname($path)))->toBe(filegroup($directory))
        ->and($pool->getItem('k')->get())->toBe('v');
})->skip(!extension_loaded('posix'), 'trustGroup needs ext-posix');

it('never changes or deletes what a planted symlink points to', function (): void {
    $directory = Filesystems::fresh();
    $outside = Filesystems::fresh();
    file_put_contents($outside . '/victim', 'keep');
    chmod($outside . '/victim', 0o644);
    $store = new FilesystemStore($directory, '');
    $store->store(['k' => new Entry('v', false, null, 0.0, [])], 0.0);
    symlink($outside . '/victim', Filesystems::path($directory, '', 'k') . '.lock');
    symlink($outside, $directory . '/.trash-planted');

    $store->lock('k');
    $store->unlock('k');
    $store->prune(0.0);

    expect(fileperms($outside . '/victim') & 0o777)->toBe(0o644)
        ->and(file_get_contents($outside . '/victim'))->toBe('keep')
        ->and(is_link($directory . '/.trash-planted'))->toBeFalse();
});

it('prunes leftover temporary files and trash', function (): void {
    $directory = Filesystems::fresh();
    $pool = Filesystems::pool(fsClock(), directory: $directory);
    $pool->save($pool->getItem('k')->set('v'));
    $leaf = dirname(Filesystems::path($directory, '', 'k'));
    touch($leaf . '/.tmp-old', time() - 3600);
    touch($leaf . '/.tmp-new');
    mkdir($directory . '/.trash-old/a', 0o700, true);
    touch($directory . '/.trash-old/a/f');

    expect($pool->prune())->toBe(0)
        ->and(file_exists($leaf . '/.tmp-old'))->toBeFalse()
        ->and(file_exists($leaf . '/.tmp-new'))->toBeTrue()
        ->and(file_exists($directory . '/.trash-old'))->toBeFalse()
        ->and($pool->hasItem('k'))->toBeTrue();
});

it('keeps namespaces apart on one directory', function (): void {
    $directory = Filesystems::fresh();
    file_put_contents($directory . '/sentinel', 'keep');
    $pools = ['app' => Filesystems::pool(namespace: 'app', directory: $directory), 'app2' => Filesystems::pool(namespace: 'app2', directory: $directory), '' => Filesystems::pool(directory: $directory)];

    foreach ($pools as $namespace => $pool) {
        $pool->save($pool->getItem('k')->set('from ' . $namespace)->tag('t'));
    }

    $pools['app']->invalidateTags('t');

    expect($pools['app']->hasItem('k'))->toBeFalse()
        ->and($pools['app2']->getItem('k')->get())->toBe('from app2')
        ->and($pools['']->getItem('k')->get())->toBe('from ');

    expect($pools['app2']->clear())->toBeTrue()
        ->and($pools['app2']->hasItem('k'))->toBeFalse()
        ->and($pools['']->getItem('k')->get())->toBe('from ')
        ->and($pools['app']->clear())->toBeTrue()
        ->and(file_get_contents($directory . '/sentinel'))->toBe('keep')
        ->and(glob($directory . '/.trash-*'))->toBe([]);
});

it('shares items, tags and locks between pools on one directory', function (): void {
    $directory = Filesystems::fresh();
    $one = Filesystems::pool(directory: $directory);
    $two = Filesystems::pool(directory: $directory);
    $one->save($one->getItem('k')->set('v')->tag('t'));

    expect($two->getItem('k')->get())->toBe('v');

    $two->invalidateTags('t');

    expect($one->hasItem('k'))->toBeFalse();

    $first = new FilesystemStore($directory, '');
    $second = new FilesystemStore($directory, '');

    expect($first->lock('k'))->toBeTrue()
        ->and($second->lock('k'))->toBeFalse();

    $second->unlock('k');
    $first->unlock('k');

    expect($second->lock('k'))->toBeTrue();

    $second->unlock('k');
});

it('lets a second pool compute at once after the first one\'s compute throws', function (): void {
    $directory = Filesystems::fresh();
    $clock = fsClock();
    $one = Filesystems::pool($clock, directory: $directory);
    $two = Filesystems::pool($clock, directory: $directory);

    expect(static fn(): mixed => $one->get('k', static fn(): never => throw new RuntimeException('down')))->toThrow(RuntimeException::class, 'down')
        ->and($two->get('k', static fn(): string => 'v'))->toBe('v');

    $clock->assertNothingSlept();
});

it('prunes expired entries and orphaned lock files, and counts the entries', function (): void {
    $directory = Filesystems::fresh();
    $clock = fsClock();
    $pool = Filesystems::pool($clock, directory: $directory);
    $pool->save($pool->getItem('a')->set(1)->expiresAfter(10)->tag('t'));
    $pool->save($pool->getItem('b')->set(2)->expiresAfter(10));
    $pool->save($pool->getItem('c')->set(3)->expiresAfter(100));
    $pool->get('d', static fn(): int => 4);
    $held = new FilesystemStore($directory, '');
    $held->lock('e');
    $clock->advance(11);

    expect($pool->prune())->toBe(2)
        ->and(file_exists(Filesystems::path($directory, '', 'a')))->toBeFalse()
        ->and($pool->getItem('c')->get())->toBe(3)
        ->and($pool->getItem('d')->get())->toBe(4)
        ->and(file_exists(Filesystems::path($directory, '', 'd') . '.lock'))->toBeTrue()
        ->and(file_exists(Filesystems::path($directory, '', 'e') . '.lock'))->toBeTrue();

    $pool->deleteItem('d');
    $held->unlock('e');

    expect($pool->prune())->toBe(0)
        ->and(file_exists(Filesystems::path($directory, '', 'd') . '.lock'))->toBeFalse()
        ->and(file_exists(Filesystems::path($directory, '', 'e') . '.lock'))->toBeFalse()
        ->and(new FilesystemPool(directory: Filesystems::fresh())->prune())->toBe(0);
});

it('treats unreadable and foreign files as misses', function (): void {
    $directory = Filesystems::fresh();
    $pool = Filesystems::pool(directory: $directory);
    $pool->save($pool->getItem('k')->set(1));
    file_put_contents(Filesystems::path($directory, '', 'k'), '<?php return 1;');

    expect($pool->hasItem('k'))->toBeFalse();
});

it('adds counters only once and increments only valid ones', function (): void {
    $directory = Filesystems::fresh();
    $store = new FilesystemStore($directory, 'n');

    expect($store->increment('tag@t'))->toBeNull()
        ->and($store->add('tag@t', 41))->toBeTrue()
        ->and($store->add('tag@t', 7))->toBeFalse()
        ->and($store->increment('tag@t'))->toBe(42)
        ->and($store->fetch(['tag@t', 'tag@missing']))->toBe(['tag@t' => 42])
        ->and($store->scope())->toBe('fs:' . $directory . ':n');

    file_put_contents(Filesystems::path($directory, 'n', 'tag@t'), 'junk');

    expect($store->increment('tag@t'))->toBeNull()
        ->and($store->delete(['tag@t', 'never']))->toBeTrue();
});

it('prunes and clears without throwing when a subdirectory cannot be read', function (): void {
    $clock = fsClock();
    $directory = Filesystems::fresh();
    $pool = Filesystems::pool($clock, directory: $directory);
    $pool->save($pool->getItem('k')->set(1)->expiresAfter(1));
    $shard = dirname(Filesystems::path($directory, '', 'k'), 2);
    $clock->advance(2);
    chmod($shard, 0o000);

    try {
        expect($pool->prune())->toBe(0)
            ->and($pool->clear())->toBeTrue()
            ->and($pool->hasItem('k'))->toBeFalse();
    } finally {
        foreach (glob($directory . '/.trash-*/*') ?: [] as $moved) {
            chmod($moved, 0o700);
        }
    }
})->skip(Filesystems::root(), 'root reads everywhere');

it('reports writes it cannot make', function (): void {
    $directory = Filesystems::fresh();
    $events = new FakeEventDispatcher();
    $pool = Filesystems::pool(fsClock(), $events, directory: $directory);
    $pool->save($pool->getItem('k')->set(1));
    $store = new FilesystemStore($directory, '');
    chmod($directory, 0o500);
    $leaf = dirname(Filesystems::path($directory, '', 'k'));
    $root = $directory . '/' . hash('xxh128', '');
    chmod($leaf, 0o500);
    chmod($root, 0o500);

    try {
        expect($pool->save($pool->getItem('k')->set(2)))->toBeFalse()
            ->and($pool->save($pool->getItem('elsewhere')->set(2)))->toBeFalse()
            ->and($pool->deleteItem('k'))->toBeFalse()
            ->and($pool->clear())->toBeFalse()
            ->and($store->add('tag@x', 1))->toBeFalse()
            ->and($store->lock('elsewhere'))->toBeTrue();
        $store->unlock('elsewhere');
    } finally {
        chmod($leaf, 0o700);
        chmod($root, 0o700);
        chmod($directory, 0o700);
    }

    $events->assertDispatched(CacheWriteFailed::class, static fn(CacheWriteFailed $event): bool => $event->operation === Operation::Clear, 1);
})->skip(Filesystems::root(), 'root writes everywhere');

it('clears a namespace it never wrote', function (): void {
    expect(Filesystems::pool()->clear())->toBeTrue();
});

it('reads entries written by FileFormat directly', function (): void {
    $directory = Filesystems::fresh();
    $store = new FilesystemStore($directory, '');
    $store->store(['k' => new Entry('v', false, null, 0.0, [])], 0.0);

    expect(file_get_contents(Filesystems::path($directory, '', 'k')))->toBe(FileFormat::encode(new Entry('v', false, null, 0.0, []), 'k'));
});
