<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\ProbeClock;
use PsrComponents\Async\Tests\Support\ProbeDriver;
use PsrComponents\Async\Tests\Support\Records;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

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

it('throws Deadlock for a root that nothing can wake', function (): void {
    $loop = new ProbeDriver()->loop();

    expect(static fn() => $loop->run(static fn(): mixed => $loop->park()))->toThrow(Deadlock::class);
});

it('resumes a parked task once, with the value it is woken with, and off its queue', function (): void {
    $driver = new ProbeDriver();
    $loop = $driver->loop();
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
    $driver = new ProbeDriver();
    $loop = $driver->loop();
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

it('wakes a task the driver hands back with true', function (): void {
    $driver = new ProbeDriver();
    $loop = $driver->loop();
    $value = $loop->run(static function () use ($loop, $driver): string {
        $driver->watching = 1;
        $driver->returns = [Loop::strand() ?? throw new LogicException('No strand.')];

        return var_export($loop->park(), true);
    });

    expect($value)->toBe('true');
});

it('polls the driver without blocking while a task is ready', function (): void {
    $driver = new ProbeDriver();
    $loop = $driver->loop();
    $loop->run(static function () use ($driver): void {
        $driver->watching = 1;
        Task::pass();
    });

    expect($driver->timeouts)->toBe([0]);
});

it('keeps virtual time still while the driver watches', function (): void {
    $driver = new ProbeDriver();
    $clock = new FakeClock('2026-01-01 00:00:00');
    $driver->loop($clock)->run(static function () use ($driver): void {
        $driver->watching = 1;
        Task::sleep(5);
    });

    expect($driver->timeouts)->toBe([null])->and(Virtual::elapsed($clock))->toBe(5.0);
});

it('forgets the timer of a sleeper woken early', function (): void {
    $driver = new ProbeDriver();
    $clock = new FakeClock('2026-01-01 00:00:00');
    $loop = $driver->loop($clock);

    expect(static fn() => $loop->run(static function () use ($loop, $driver): void {
        $strand = Loop::strand() ?? throw new LogicException('No strand.');
        $driver->watching = 1;
        $driver->returns = [static function () use ($loop, $strand): void {
            $loop->wake($strand);
        }];
        Task::sleep(10);
        $loop->park();
    }))->toThrow(Deadlock::class);

    expect(Virtual::elapsed($clock))->toBe(0.0);
});

it('owns only the Fiber of the task it is running', function (): void {
    $loop = new ProbeDriver()->loop();
    $other = new ProbeDriver()->loop();
    $seen = $loop->run(static function () use ($loop, $other): array {
        $fiber = Fiber::getCurrent() ?? throw new LogicException('No Fiber.');

        return [$loop->owns($fiber), $other->owns($fiber), $loop->owns(new Fiber(static fn() => null))];
    });

    expect($seen)->toBe([true, false, false])->and($loop->owns(new Fiber(static fn() => null)))->toBeFalse();
});

it('discards a run whose drive failed, so the next run on the loop starts clean', function (): void {
    $clock = new ProbeClock();
    $runtime = new Runtime($clock);
    $boom = new DomainException('clock failed');
    $resumed = false;
    $clock->probe = static function () use ($clock, $boom): void {
        if (Loop::strand() === null) {
            $clock->probe = null;

            throw $boom;
        }
    };

    expect(static function () use ($runtime, &$resumed): void {
        $runtime->run(static function () use (&$resumed): void {
            Task::sleep(1);
            $resumed = true;
        });
    })->toThrow($boom);

    $value = $runtime->run(static function (): string {
        Task::sleep(2);

        return 'second';
    });

    expect($value)->toBe('second')->and($resumed)->toBeFalse()->and(Virtual::elapsed($clock->clock))->toBe(2.0);
});

it('tears down a run whose Fiber is destroyed while its loop is suspended, so the next run starts clean', function (): void {
    Loop::drain();
    gc_collect_cycles();
    $alive = new ReflectionProperty(Loop::class, 'alive');
    $unstarted = new ReflectionProperty(Loop::class, 'unstarted');
    $base = $alive->getValue();
    $log = [];
    $runtime = new Runtime(logger: new Records(before: static function (): void {
        Fiber::suspend('logger');
    }), stall: 0.001);
    $host = new Fiber(static function () use ($runtime, &$log): void {
        $runtime->run(static function () use (&$log): void {
            Scope::open(static function (Scope $scope) use (&$log): void {
                $scope->spawn(static function () use (&$log): void {
                    try {
                        Task::sleep(5);
                    } finally {
                        $log[] = 'parked task unwound';
                    }
                });
                Task::pass();

                for ($number = 0; $number < 4; ++$number) {
                    $scope->spawn(static function () use (&$log): void {
                        $log[] = 'late task ran';
                    });
                }

                usleep(5_000);

                try {
                    Task::pass();
                } finally {
                    $log[] = 'root unwound';
                }
            });
        });
    });

    expect($host->start())->toBe('logger')->and($unstarted->getValue())->toBe(4);

    unset($host);

    expect($log)->toBe(['parked task unwound', 'root unwound'])
        ->and($unstarted->getValue())->toBe(0)
        ->and($alive->getValue())->toBe($base)
        ->and($runtime->run(static fn(): array => Scope::all([static fn(): int => 1, static fn(): int => 2])))->toBe([1, 2])
        ->and($log)->toBe(['parked task unwound', 'root unwound']);
});

it('leaves the root of a failed outside call off its queue and unwakeable', function (): void {
    $queue = new Queue();
    $root = null;
    $resumed = false;

    expect(static function () use ($queue, &$root, &$resumed): void {
        Loop::outside(static function () use ($queue, &$root, &$resumed): void {
            $root = Loop::strand() ?? throw new LogicException('No strand.');
            $root->loop->park($queue);
            $resumed = true;
        });
    })->toThrow(Deadlock::class);

    $strand = $root ?? throw new LogicException('No root.');
    $strand->loop->wake($strand);

    expect($queue->isEmpty())->toBeTrue()->and(Loop::outside(static function (): string {
        Task::pass();

        return 'next';
    }))->toBe('next')->and($resumed)->toBeFalse();
});

it('hides the running task from the frame of a loop it drives', function (): void {
    $clock = new ProbeClock();
    $seen = [];
    [$outer] = Virtual::run(static function () use ($clock, &$seen): mixed {
        $outer = Loop::strand();
        $runtime = new Runtime($clock);
        $clock->probe = static function () use (&$seen): void {
            $seen[] = Loop::strand();
        };
        $runtime->run(static fn() => Task::sleep(1));

        return $outer;
    });

    expect($outer)->not->toBeNull()->and($seen)->not->toContain($outer)->and($seen)->toContain(null);
});

it('says whether the caller is a task', function (): void {
    $inside = [];
    $outside = Runtime::running();
    new Runtime()->run(static function () use (&$inside): void {
        $inside['root task'] = Runtime::running();
        Scope::open(static function (Scope $scope) use (&$inside): void {
            $scope->spawn(static function () use (&$inside): void {
                $inside['spawned task'] = Runtime::running();
            });
        });
        $inside['nested run'] = new Runtime()->run(static fn(): bool => Runtime::running());
        $fiber = new Fiber(static fn(): bool => Runtime::running());
        $fiber->start();
        $inside['Fiber of another scheduler, started in a task'] = $fiber->getReturn();
    });
    $inside['default runtime'] = Scope::open(static fn(): bool => Runtime::running());

    expect($outside)->toBeFalse()
        ->and($inside)->toBe([
            'root task' => true,
            'spawned task' => true,
            'nested run' => true,
            'Fiber of another scheduler, started in a task' => false,
            'default runtime' => true,
        ])
        ->and(Runtime::running())->toBeFalse();
});

it('is true in a task whatever the clock and the backend', function (Closure $run): void {
    expect($run(static fn(): bool => Runtime::running()))->toBeTrue();
})->with([
    'virtual clock' => [static fn(Closure $main): mixed => Virtual::run($main)[0]],
    ...Backends::runners(),
]);
