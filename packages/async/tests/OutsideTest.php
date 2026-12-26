<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Io;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Clock\Waiting;

it('runs a suspending call made outside a runtime to completion', function (): void {
    $start = hrtime(true);
    Task::sleep(0.02);
    Task::pass();

    expect(hrtime(true) - $start)->toBeGreaterThanOrEqual(20_000_000);
});

it('runs run() called inside its own task on the same loop', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $runtime = new Runtime($clock);
    $inner = $runtime->run(static fn(): string => $runtime->run(static function (): string {
        Task::sleep(5);

        return 'inner';
    }));

    expect($inner)->toBe('inner')->and($clock->slept())->toBe([5.0]);
});

it('drives a different runtime to completion inside a task', function (): void {
    [$value, $clock] = Virtual::run(static fn(): string => new Runtime()->run(static function (): string {
        Task::sleep(0);

        return 'inner';
    }));

    expect($value)->toBe('inner')->and($clock->slept())->toBe([]);
});

it('treats a Fiber the task started itself as outside', function (): void {
    [$value] = Virtual::run(static function (): string {
        $fiber = new Fiber(static function (): string {
            Task::sleep(0);

            return 'done';
        });
        $fiber->start();

        return (string) $fiber->getReturn();
    });

    expect($value)->toBe('done');
});

it('drives a one-off loop when the default loop is already driving', function (): void {
    $value = Loop::outside(static function (): string {
        $fiber = new Fiber(static function (): string {
            Task::pass();

            return 'nested';
        });
        $fiber->start();

        return (string) $fiber->getReturn();
    });

    expect($value)->toBe('nested');
});

it('is the Scheduler for Waiting::wait() while it runs, and not after', function (): void {
    $start = hrtime(true);
    $waited = new Runtime()->run(static fn(): bool => Waiting::wait(new SystemClock(), 0.02));
    $after = new Fiber(static fn(): bool => Waiting::wait(new SystemClock(), 1));
    $after->start();

    expect($waited)->toBeTrue()->and(hrtime(true) - $start)->toBeGreaterThanOrEqual(20_000_000)
        ->and($after->getReturn())->toBeFalse();
});

it('keeps the contract of Waiting::wait() on a virtual clock', function (): void {
    [$waited, $clock] = Virtual::run(static fn(FakeClock $clock): bool => Waiting::wait($clock, 2));

    expect($waited)->toBeTrue()->and($clock->slept())->toBe([2.0])->and(Virtual::elapsed($clock))->toBe(2.0);
});

it('leaves nothing of an outside call that failed for the next one', function (): void {
    $boom = new DomainException('boom');

    expect(static fn() => Loop::outside(static function () use ($boom): never {
        Task::sleep(0.001);

        throw $boom;
    }))->toThrow($boom);

    $default = new ReflectionProperty(Loop::class, 'default')->getValue();
    $state = static fn(string $name): mixed => new ReflectionProperty(Loop::class, $name)->getValue($default);
    $timers = $state('timers');

    expect($default)->toBeInstanceOf(Loop::class)->and($state('driving'))->toBeFalse()->and($state('ready'))->toBe([])
        ->and($timers?->count() ?? 0)->toBe(0)->and(Loop::strand())->toBeNull()
        ->and(Loop::outside(static function (): string {
            Task::pass();

            return 'next';
        }))->toBe('next');
});

it('bounds a stream wait made outside any task with its timeout', function (): void {
    [$idle, $peer] = Pairs::sockets();
    [$ready, $writer] = Pairs::sockets();
    fwrite($writer, 'x');

    expect(Io::readable($idle, 0.01))->toBeFalse()->and(Io::readable($ready, 0))->toBeTrue()->and(is_resource($peer))->toBeTrue();
});
