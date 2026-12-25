<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

final class LoopProbeDriver implements Driver
{
    public int $watching = 0;

    /** @var list<object> */
    public array $returns = [];

    /** @var list<?int> */
    public array $timeouts = [];

    #[Override]
    public function watch(mixed $stream, bool $write, object $waiter): void {}

    #[Override]
    public function unwatch(mixed $stream, bool $write, object $waiter): void {}

    #[Override]
    public function watching(): int
    {
        return $this->watching;
    }

    #[Override]
    public function wait(?int $nanoseconds): array
    {
        $this->timeouts[] = $nanoseconds;
        $returns = $this->returns;
        $this->returns = [];
        $this->watching = 0;

        return $returns;
    }
}

function probeLoop(LoopProbeDriver $driver, ?FakeClock $clock = null): Loop
{
    return new Loop($clock ?? new FakeClock('2026-01-01 00:00:00'), null, 100_000_000, $driver);
}

it('returns what the root task returns', function (): void {
    expect(new Runtime()->run(static fn(): int => 42))->toBe(42);
});

it('rethrows what the root task throws, unchanged', function (): void {
    $boom = new DomainException('boom');

    expect(static fn() => new Runtime()->run(static fn() => throw $boom))->toThrow($boom);
});

it('rejects a stall that is not positive', function (float|int $stall): void {
    expect(static fn() => new Runtime(stall: $stall))->toThrow(InvalidOption::class);
})->with([0, -1, NAN, INF]);

it('fails a task whose code suspends its Fiber itself', function (): void {
    $line = __LINE__ + 2;
    try {
        new Runtime()->run(static function (): void {
            Fiber::suspend();
        });
    } catch (ForeignSuspension $exception) {
        expect($exception->taskFile)->toBe(__FILE__)->and($exception->taskLine)->toBe($line);

        return;
    }

    throw new RuntimeException('ForeignSuspension was not thrown.');
});

it('reports that the process is out of Fibers', function (): void {
    Loop::drain();
    ini_set('fiber.stack_size', (string) (1 << 50));

    try {
        expect(static fn() => new Runtime()->run(static fn(): int => 1))->toThrow(FiberLimit::class);
    } finally {
        ini_restore('fiber.stack_size');
    }

    expect(new Runtime()->run(static fn(): int => 1))->toBe(1);
});

it('drives a one-off loop when its loop is already driving further up the stack', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $runtime = new Runtime($clock);
    $value = $runtime->run(static function () use ($runtime): string {
        $fiber = new Fiber(static fn(): string => $runtime->run(static function (): string {
            Task::sleep(2);

            return 'inner';
        }));
        $fiber->start();

        return (string) $fiber->getReturn();
    });

    expect($value)->toBe('inner')->and($clock->slept())->toBe([2.0])->and(Virtual::elapsed($clock))->toBe(2.0);
});

it('throws a LogicException for a root that nothing can wake', function (): void {
    $loop = probeLoop(new LoopProbeDriver());

    expect(static fn() => $loop->run(static fn(): mixed => $loop->park()))->toThrow(LogicException::class);
});

it('resumes a parked task once, with the value it is woken with, and off its queue', function (): void {
    $driver = new LoopProbeDriver();
    $loop = probeLoop($driver);
    $queue = new Queue();
    $seen = $loop->run(static function () use ($loop, $driver, $queue): array {
        $strand = Loop::strand() ?? throw new LogicException('No strand.');
        $driver->watching = 1;
        $driver->returns = [static function () use ($loop, $strand): void {
            $loop->wake($strand, 'first');
            $loop->wake($strand, 'second');
        }];

        return [$loop->park($queue), $queue->isEmpty()];
    });

    expect($seen)->toBe(['first', true])->and($driver->timeouts)->toBe([null]);
});

it('throws into a parked task what it is failed with, off its queue', function (): void {
    $driver = new LoopProbeDriver();
    $loop = probeLoop($driver);
    $queue = new Queue();
    $boom = new DomainException('boom');
    $seen = $loop->run(static function () use ($loop, $driver, $queue, $boom): array {
        $strand = Loop::strand() ?? throw new LogicException('No strand.');
        $driver->watching = 1;
        $driver->returns = [static function () use ($loop, $strand, $boom): void {
            $loop->fail($strand, $boom);
        }];

        try {
            $loop->park($queue);
        } catch (DomainException $caught) {
            return [$caught, $queue->isEmpty()];
        }

        return [];
    });

    expect($seen)->toBe([$boom, true]);
});

it('wakes a task the driver hands back', function (): void {
    $driver = new LoopProbeDriver();
    $loop = probeLoop($driver);
    $value = $loop->run(static function () use ($loop, $driver): string {
        $driver->watching = 1;
        $driver->returns = [Loop::strand() ?? throw new LogicException('No strand.')];

        return var_export($loop->park(), true);
    });

    expect($value)->toBe('NULL');
});

it('polls the driver without blocking while a task is ready', function (): void {
    $driver = new LoopProbeDriver();
    $loop = probeLoop($driver);
    $loop->run(static function () use ($driver): void {
        $driver->watching = 1;
        Task::pass();
    });

    expect($driver->timeouts)->toBe([0]);
});

it('keeps virtual time still while the driver watches', function (): void {
    $driver = new LoopProbeDriver();
    $clock = new FakeClock('2026-01-01 00:00:00');
    probeLoop($driver, $clock)->run(static function () use ($driver): void {
        $driver->watching = 1;
        Task::sleep(5);
    });

    expect($driver->timeouts)->toBe([null])->and(Virtual::elapsed($clock))->toBe(5.0);
});

it('forgets the timer of a sleeper woken early', function (): void {
    $driver = new LoopProbeDriver();
    $clock = new FakeClock('2026-01-01 00:00:00');
    $loop = probeLoop($driver, $clock);
    $loop->run(static function () use ($loop, $driver): void {
        $strand = Loop::strand() ?? throw new LogicException('No strand.');
        $driver->watching = 1;
        $driver->returns = [static function () use ($loop, $strand): void {
            $loop->wake($strand);
        }];
        Task::sleep(10);
        Task::sleep(20);
    });

    expect(Virtual::elapsed($clock))->toBe(20.0);
});

it('owns only the Fiber of the task it is running', function (): void {
    $loop = probeLoop(new LoopProbeDriver());
    $other = probeLoop(new LoopProbeDriver());
    $seen = $loop->run(static function () use ($loop, $other): array {
        $fiber = Fiber::getCurrent() ?? throw new LogicException('No Fiber.');

        return [$loop->owns($fiber), $other->owns($fiber), $loop->owns(new Fiber(static fn() => null))];
    });

    expect($seen)->toBe([true, false, false])->and($loop->owns(new Fiber(static fn() => null)))->toBeFalse();
});
