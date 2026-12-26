<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;

function mappingsFile(string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), 'psr-async-maps-');
    file_put_contents($path, $contents);
    $GLOBALS['psr_async_mappings'][] = $path;

    return $path;
}

function capValue(int $cap): string
{
    return (string) intdiv($cap * 16 + 6, 7);
}

function capFile(int $cap): string
{
    return mappingsFile(capValue($cap));
}

function alive(): int
{
    return (int) new ReflectionProperty(Loop::class, 'alive')->getValue();
}

function passing(int $count): array
{
    return array_fill(0, $count, static function (): void {
        Task::pass();
    });
}

beforeEach(function (): void {
    Loop::drain();
    gc_collect_cycles();
    gc_disable();
    $this->base = alive();
});

afterEach(function (): void {
    foreach ($GLOBALS['psr_async_mappings'] ?? [] as $path) {
        @unlink($path);
    }

    $GLOBALS['psr_async_mappings'] = [];
    gc_enable();
    Loop::probe();
    Loop::drain();
});

it('throws FiberLimit with the live count before creating a Fiber past the cap', function (): void {
    $cap = $this->base + 14;
    Loop::probe(capFile($cap), 1);

    try {
        Scope::all(passing(30));
    } catch (FiberLimit $limit) {
        expect($limit->fibers)->toBe($cap);

        return;
    }

    throw new RuntimeException('FiberLimit was not thrown.');
});

it('unwinds every parked task and stays usable after the cap', function (): void {
    Loop::probe(capFile($this->base + 14), 1);
    $finished = 0;
    $work = array_fill(0, 30, static function () use (&$finished): void {
        try {
            Task::sleep(60);
        } finally {
            ++$finished;
        }
    });

    expect(static fn() => Scope::all($work))->toThrow(FiberLimit::class)
        ->and($finished)->toBe(13)
        ->and(Scope::all(passing(10)))->toHaveCount(10);
});

it('counts only the Fibers alive, not the ones ever created', function (): void {
    Loop::probe(capFile($this->base + 14), 1);

    for ($round = 0; $round < 3; ++$round) {
        expect(Scope::all(passing(10)))->toHaveCount(10);
        Loop::drain();
    }
});

it('counts pooled spare Fibers', function (): void {
    Loop::probe(capFile($this->base + 14), 1);
    Scope::all(passing(10));

    expect(alive())->toBe($this->base + 11)->and(static fn() => Scope::all(passing(20)))->toThrow(FiberLimit::class);
});

it('sets no cap where the mapping limit cannot be read', function (string $contents): void {
    Loop::probe($contents === '' ? sys_get_temp_dir() . '/psr-async-absent-' . bin2hex(random_bytes(4)) : mappingsFile($contents), 1);

    expect(Scope::all(passing(30)))->toHaveCount(30);
})->with(['absent' => [''], 'text' => ['many'], 'zero' => ['0'], 'negative' => ['-5'], 'huge' => ['99999999999999999999'], 'blank' => [" \n"]]);

it('does not read the mapping limit before the threshold', function (): void {
    $path = capFile($this->base + 7);
    Loop::probe($path, $this->base + 8);
    Scope::all(passing(4));
    file_put_contents($path, capValue($this->base + 14));

    expect(Scope::all(passing(12)))->toHaveCount(12);
});

it('reads the mapping limit once', function (): void {
    $cap = $this->base + 14;
    $path = capFile($cap);
    Loop::probe($path, 1);

    expect(static fn() => Scope::all(passing(30)))->toThrow(FiberLimit::class);

    file_put_contents($path, capValue($this->base + 100));
    Loop::drain();

    try {
        Scope::all(passing(30));
    } catch (FiberLimit $limit) {
        expect($limit->fibers)->toBe($cap);

        return;
    }

    throw new RuntimeException('FiberLimit was not thrown.');
});
