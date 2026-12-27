<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Semaphore;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\ProbeClock;
use PsrComponents\Async\Tests\Support\ProbeDriver;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

it('wakes the task that has waited longest', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $condition = new Condition();
        $condition->wake();
        foreach (['first', 'second', 'third'] as $name) {
            $scope->spawn(static function () use ($condition, &$log, $name): void {
                $condition->wait();
                $log[] = $name;
            });
        }
        Task::pass();
        $condition->wake();
        Task::pass();
        $log[] = 'after one wake';
        $condition->wakeAll();
    });

    expect($log)->toBe(['first', 'after one wake', 'second', 'third']);
});

it('skips a waiter that was cancelled', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $condition = new Condition();
        $gone = $scope->spawn(static function () use ($condition, &$log): void {
            $condition->wait();
            $log[] = 'gone';
        });
        $scope->spawn(static function () use ($condition, &$log): void {
            $condition->wait();
            $log[] = 'stayed';
        });
        Task::pass();
        $gone->cancel();
        $condition->wake();
    });

    expect($log)->toBe(['stayed']);
});

it('lets at most its permits run at once, in arrival order', function (): void {
    $running = 0;
    $most = 0;
    $semaphore = new Semaphore(2);
    $work = [];
    for ($i = 0; $i < 5; ++$i) {
        $work[] = static function () use ($semaphore, &$running, &$most, $i): int {
            return $semaphore->hold(static function () use (&$running, &$most, $i): int {
                $most = max($most, ++$running);
                Task::sleep(1);
                --$running;

                return $i;
            });
        };
    }
    [$order, $clock] = Virtual::run(static fn(): array => Scope::all($work));

    expect($order)->toBe([0, 1, 2, 3, 4])->and($most)->toBe(2)->and(Virtual::elapsed($clock))->toBe(3.0);
});

it('gives the permit back when the body throws or is cancelled, and none to a cancelled waiter', function (): void {
    [$value] = Virtual::run(static function (): string {
        $semaphore = new Semaphore(1);
        try {
            $semaphore->hold(static fn() => throw new DomainException('x'));
        } catch (DomainException) {
        }

        Scope::open(static function (Scope $scope) use ($semaphore): void {
            $holder = $scope->spawn(static fn() => $semaphore->hold(static fn() => Task::sleep(10)));
            $waiter = $scope->spawn(static fn() => $semaphore->hold(static fn(): string => 'never'));
            Task::pass();
            $waiter->cancel();
            $holder->cancel();
        });

        return $semaphore->hold(static fn(): string => 'free again');
    });

    expect($value)->toBe('free again');
});

it('hands a permit given back to the task that has waited longest', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $semaphore = new Semaphore(1);
        $scope->spawn(static function () use ($semaphore, &$log): void {
            $semaphore->hold(static function () use (&$log): void {
                Task::pass();
                $log[] = 'holder';
            });
            $semaphore->hold(static function () use (&$log): void {
                $log[] = 'holder again';
            });
        });
        $scope->spawn(static function () use ($semaphore, &$log): void {
            $semaphore->hold(static function () use (&$log): void {
                $log[] = 'waiter';
            });
        });
    });

    expect($log)->toBe(['holder', 'waiter', 'holder again']);
});

it('gives back a permit handed to a task that was torn down before it ran', function (Closure $teardown, string $expected): void {
    $semaphore = new Semaphore(1);
    $caught = null;
    $ran = false;
    $clock = new ProbeClock();
    $runtime = new Runtime($clock);
    $armed = false;
    $clock->probe = static function () use (&$armed): void {
        if ($armed && Loop::strand() === null) {
            $armed = false;

            throw new DomainException('clock failed');
        }
    };

    try {
        $runtime->run(static function () use ($semaphore, $teardown, &$armed, &$ran): void {
            Scope::open(static function (Scope $scope) use ($semaphore, $teardown, &$armed, &$ran): void {
                $scope->spawn(static function () use ($semaphore, &$armed): void {
                    $semaphore->hold(static fn() => Task::pass());
                    $armed = true;
                });
                $scope->spawn(static fn(): string => $semaphore->hold(static function () use (&$ran): string {
                    $ran = true;

                    return 'never';
                }));
                $teardown();
            });
        });
    } catch (DomainException|ForeignSuspension $error) {
        $caught = $error::class;
    }

    expect($caught)->toBe($expected)->and($ran)->toBeFalse()
        ->and($runtime->run(static fn(): string => $semaphore->hold(static fn(): string => 'again')))->toBe('again');
})->with([
    'by a foreign suspension' => [static function (): void {
        Task::pass();
        Task::pass();
        Fiber::suspend();
    }, ForeignSuspension::class],
    'by a failed drive' => [static fn() => Task::sleep(5), DomainException::class],
]);

it('lets a waiter cancelled after a permit reached it run its body, then gives the permit back', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $semaphore = new Semaphore(1);
        $scope->spawn(static fn() => $semaphore->hold(static fn() => Task::pass()));
        $waiter = $scope->spawn(static function () use ($semaphore, &$log): string {
            return $semaphore->hold(static function () use (&$log): string {
                $log[] = 'waiter body';

                return 'waiter done';
            });
        });
        Task::pass();
        Task::pass();
        $waiter->cancel();
        Task::pass();
        $log[] = $waiter->await();
        $log[] = $semaphore->hold(static fn(): string => 'free');
    });

    expect($log)->toBe(['waiter body', 'waiter done', 'free']);
});

it('gives the permit back when the budget passes a cancelled task', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $semaphore = new Semaphore(1);
        $condition = new Condition();
        $busy = $scope->spawn(static function () use ($semaphore, $condition, &$log): void {
            $condition->wait();

            try {
                for ($i = 0; $i < Loop::BUDGET; ++$i) {
                    $semaphore->hold(static function () use (&$log): void {
                        $log[] = 'held';
                    });
                }
            } catch (Cancelled) {
                $log[] = 'cancelled';
            }
        });
        Task::pass();
        $condition->wake();
        $busy->cancel();
        Task::pass();
        $log[] = $semaphore->hold(static fn(): string => 'free');
    });

    expect(array_count_values($log))->toBe(['held' => Loop::BUDGET - 1, 'cancelled' => 1, 'free' => 1])
        ->and(array_slice($log, -2))->toBe(['cancelled', 'free']);
});

it('takes a waiter torn down while queued off the queue, and keeps the order of later waiters', function (): void {
    $semaphore = new Semaphore(1);
    $condition = new Condition();
    $runtime = new Runtime(new FakeClock('2026-01-01 00:00:00'));

    try {
        $runtime->run(static function () use ($semaphore, $condition): void {
            Scope::open(static function (Scope $scope) use ($semaphore, $condition): void {
                $scope->spawn(static fn() => $semaphore->hold(static fn() => Task::sleep(5)));
                $scope->spawn(static fn() => $semaphore->hold(static fn(): string => 'never'));
                $scope->spawn($condition->wait(...));
                $scope->spawn($condition->wait(...));
                Task::pass();
                Fiber::suspend();
            });
        });
    } catch (ForeignSuspension) {
    }

    $log = [];
    $runtime->run(static function () use ($semaphore, $condition, &$log): void {
        Scope::open(static function (Scope $scope) use ($semaphore, $condition, &$log): void {
            foreach (['first', 'second', 'third'] as $name) {
                $scope->spawn(static function () use ($semaphore, &$log, $name): void {
                    $semaphore->hold(static function () use (&$log, $name): void {
                        Task::pass();
                        $log[] = $name;
                    });
                });
            }
            $scope->spawn(static function () use ($condition, &$log): void {
                $condition->wait();
                $log[] = 'woken';
            });
            Task::pass();
            $condition->wake();
        });
    });

    expect($log)->toBe(['first', 'woken', 'second', 'third']);
});

it('rejects fewer than one permit', function (int $permits): void {
    try {
        new Semaphore($permits);
    } catch (InvalidOption $invalid) {
        expect($invalid->option)->toBe('permits');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
})->with([0, -1]);

it('holds a permit outside a runtime', function (): void {
    expect(new Semaphore(1)->hold(static fn(): string => 'held'))->toBe('held');
});

it('passes once after an unbroken run of operations that did not suspend', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $semaphore = new Semaphore(1);
        $scope->spawn(static function () use ($semaphore, &$log): void {
            for ($i = 0; $i < Loop::BUDGET + 1; ++$i) {
                $semaphore->hold(static function () use (&$log): void {
                    $log[] = 'held';
                });
            }
        });
        $scope->spawn(static function () use (&$log): void {
            $log[] = 'other';
        });
    });

    expect(array_keys($log, 'other', true))->toBe([Loop::BUDGET - 1])->and(count($log))->toBe(Loop::BUDGET + 2);
});

it('starts the budget again each time a task is resumed', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $semaphore = new Semaphore(1);
        $scope->spawn(static function () use ($semaphore, &$log): void {
            for ($i = 0; $i < Loop::BUDGET - 1; ++$i) {
                $semaphore->hold(static fn(): null => null);
            }
            Task::pass();
            for ($i = 0; $i < Loop::BUDGET - 1; ++$i) {
                $semaphore->hold(static fn(): null => null);
            }
            $log[] = 'busy';
        });
        $scope->spawn(static function () use (&$log): void {
            Task::pass();
            $log[] = 'other';
        });
    });

    expect($log)->toBe(['busy', 'other']);
});

it('names where every task waits when none can be woken', function (): void {
    $log = [];
    $condition = new Condition();
    $line = __LINE__ + 3;
    $wait = static function () use ($condition, &$log): void {
        try {
            $condition->wait();
        } finally {
            $log[] = 'unwound';
        }
    };

    try {
        Scope::open(static function (Scope $scope) use ($wait): void {
            $scope->spawn($wait);
            $scope->spawn($wait);
        });
    } catch (Deadlock $deadlock) {
        expect($deadlock->waiting)->toContain(__FILE__ . ':' . $line)->and(count($deadlock->waiting))->toBe(3)
            ->and($log)->toBe(['unwound', 'unwound']);

        return;
    }

    throw new RuntimeException('Deadlock was not thrown.');
});

it('deadlocks at once outside a runtime', function (): void {
    expect(static fn() => new Condition()->wait())->toThrow(Deadlock::class);
});

it('names the innermost frame of a task with no frame of its own', function (): void {
    $line = __LINE__ + 5;

    try {
        Virtual::run(static function (): void {
            $condition = new Condition();
            Scope::open(static fn(Scope $scope): Task => $scope->spawn($condition->wait(...)));
        });
    } catch (Deadlock $deadlock) {
        $source = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        expect($deadlock->waiting)->toHaveCount(2)->and($deadlock->waiting[0])->toBe(__FILE__ . ':' . $line)
            ->and($deadlock->waiting[1])->toStartWith(realpath($source) . DIRECTORY_SEPARATOR . 'Internal' . DIRECTORY_SEPARATOR . 'Loop.php:');

        return;
    }

    throw new RuntimeException('Deadlock was not thrown.');
});

it('throws Deadlock in place of what the root ended with', function (Closure $after): void {
    expect(static fn() => Virtual::run(static function () use ($after): mixed {
        try {
            new Condition()->wait();
        } catch (Cancelled) {
        }

        return $after();
    }))->toThrow(Deadlock::class);
})->with([
    'a value' => [static fn(): string => 'value'],
    'a throwable' => [static fn(): never => throw new DomainException('after')],
]);

it('tears the run down when a task waits again while a deadlock unwinds, and still throws the first Deadlock', function (): void {
    $driver = new ProbeDriver();
    $loop = $driver->loop();
    $log = [];

    try {
        $loop->run(static function () use ($loop, &$log): void {
            try {
                $loop->park();
            } catch (Cancelled) {
                $log[] = 'cancelled';
            }

            try {
                $loop->join(Loop::strand() ?? throw new LogicException('No strand.'));
                $log[] = 'resumed';
            } finally {
                $log[] = 'torn down';
            }
        });
    } catch (Deadlock $deadlock) {
        expect($deadlock->waiting)->toHaveCount(1)->and($log)->toBe(['cancelled', 'torn down'])
            ->and($loop->run(static fn(): string => 'next'))->toBe('next');

        return;
    }

    throw new RuntimeException('Deadlock was not thrown.');
});

it('leaves nothing of a deadlocked run for the next one', function (): void {
    expect(static fn() => Loop::outside(static fn() => new Condition()->wait()))->toThrow(Deadlock::class);

    $default = new ReflectionProperty(Loop::class, 'default')->getValue();
    $state = static fn(string $name): mixed => new ReflectionProperty(Loop::class, $name)->getValue($default);
    $timers = $state('timers');

    expect($state('driving'))->toBeFalse()->and($state('ready'))->toBe([])->and($timers?->count() ?? 0)->toBe(0)
        ->and($state('deadlock'))->toBeNull()->and(Loop::outside(static function (): string {
            Task::pass();

            return 'next';
        }))->toBe('next');
});

it('is not deadlocked while a scope deadline is pending', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');

    expect(static fn() => Virtual::scope(static fn() => new Condition()->wait(), clock: $clock, timeout: 5))->toThrow(TimedOut::class)
        ->and(Virtual::elapsed($clock))->toBe(5.0);
});

it('runs again on the same runtime after a deadlock', function (): void {
    $runtime = new Runtime(new FakeClock('2026-01-01 00:00:00'));

    expect(static fn() => $runtime->run(static fn() => new Condition()->wait()))->toThrow(Deadlock::class)
        ->and($runtime->run(static function (): string {
            Task::sleep(1);

            return 'again';
        }))->toBe('again');
});

it('returns true when woken and false when its timeout passes first', function (Closure $run): void {
    $result = $run(static function (): array {
        $condition = new Condition();
        $started = hrtime(true);
        $alone = $condition->wait(0.05);
        $waited = (hrtime(true) - $started) / 1e9;
        $woken = Scope::open(static function (Scope $scope) use ($condition): array {
            $scope->spawn(static function () use ($condition): void {
                Task::sleep(0.01);
                $condition->wake();
                Task::sleep(0.01);
                $condition->wake();
            });

            return [$condition->wait(5), $condition->wait()];
        });

        return [$alone, $waited >= 0.05, $waited < 0.5, ...$woken];
    });

    expect($result)->toBe([false, true, true, true, true]);
})->with(Backends::runners());

it('rejects a timeout that is not a number of seconds from 0 to 9,223,372,036', function (float|int $timeout): void {
    expect(static fn() => new Condition()->wait($timeout))->toThrow(InvalidOption::class, 'timeout');
})->with([-1, -0.001, NAN, INF, 9_223_372_037]);

it('accepts the longest timeout, 9,223,372,036 seconds, without overflow', function (Closure $run): void {
    $woken = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $condition = new Condition();
        $scope->spawn(static function () use ($condition): void {
            Task::sleep(0.01);
            $condition->wake();
            Task::sleep(0.01);
            $condition->wake();
        });

        return [$condition->wait(9_223_372_036), $condition->wait(9_223_372_036.0)];
    }));

    expect($woken)->toBe([true, true]);
})->with([
    'virtual clock' => [static fn(Closure $main): mixed => Virtual::run($main)[0]],
    ...Backends::runners(),
]);

it('lets a wake that arrives in the same turn win over a timeout of zero', function (): void {
    $results = [];
    Scope::open(static function (Scope $scope) use (&$results): void {
        $condition = new Condition();
        $scope->spawn(static function () use ($condition, &$results): void {
            $results['woken in the same turn'] = $condition->wait(0);
        });
        $scope->spawn($condition->wake(...));
    });
    $results['alone'] = new Condition()->wait(0);

    expect($results)->toBe(['woken in the same turn' => true, 'alone' => false]);
});

it('does not spend a wake on a waiter whose timeout has passed', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        $condition = new Condition();
        $scope->spawn(static function () use ($condition, &$log): void {
            $log[] = $condition->wait(0.01) ? 'first woken' : 'first timed out';
        });
        $scope->spawn(static function () use ($condition, &$log): void {
            $log[] = $condition->wait(5) ? 'second woken' : 'second timed out';
        });
        Task::sleep(0.05);
        $condition->wake();
    });

    expect($log)->toBe(['first timed out', 'second woken']);
});

it('throws Cancelled, and leaves a scope timeout to the scope, while it waits with a timeout', function (): void {
    $caught = null;
    Scope::open(static function (Scope $scope) use (&$caught): void {
        $task = $scope->spawn(static function () use (&$caught): void {
            try {
                new Condition()->wait(5);
            } catch (Cancelled $cancelled) {
                $caught = $cancelled;

                throw $cancelled;
            }
        });
        Task::pass();
        $task->cancel();
    });

    expect($caught)->toBeInstanceOf(Cancelled::class)
        ->and(static fn() => Scope::open(static fn(): bool => new Condition()->wait(5), timeout: 0.02))->toThrow(TimedOut::class);
});

it('bounds a wait in real time and lets virtual time jump meanwhile', function (): void {
    $log = [];
    $started = hrtime(true);
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $scope->spawn(static function () use (&$log): void {
            Task::sleep(3600);
            $log[] = 'slept an hour';
        });
        $log[] = new Condition()->wait(0.05) ? 'woken' : 'timed out';
    });
    $real = (hrtime(true) - $started) / 1e9;

    expect($log)->toBe(['slept an hour', 'timed out'])
        ->and(Virtual::elapsed($clock))->toBe(3600.0)
        ->and($real)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(0.5);
});

it('never polls without a limit while a real bound is armed under a virtual clock', function (): void {
    $probe = new ProbeDriver();
    $woken = $probe->loop()->run(static fn(): bool => new Condition()->wait(0.01));

    expect($woken)->toBeFalse()
        ->and($probe->timeouts[0])->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(10_000_000)
        ->and(in_array(null, $probe->timeouts, true))->toBeFalse();
});

it('keeps a timeout under a virtual clock when a sleeping task at the same place in the other timer heap is cancelled', function (): void {
    $log = [];
    $started = hrtime(true);
    [, $clock] = Virtual::scope(static function (Scope $scope) use (&$log): void {
        $sleeper = $scope->spawn(static function (): void {
            Task::sleep(3600);
        });
        $scope->spawn(static function () use (&$log): void {
            $log[] = new Condition()->wait(0.05) ? 'woken' : 'timed out';
        });
        Task::pass();
        $sleeper->cancel();
    });
    $real = (hrtime(true) - $started) / 1e9;

    expect($log)->toBe(['timed out'])
        ->and(Virtual::elapsed($clock))->toBe(0.0)
        ->and($real)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(0.5);
});

it('clears a sleep and a timed wait from their own timer heaps when a run is torn down under a virtual clock', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $runtime = new Runtime($clock);
    $caught = null;

    try {
        $runtime->run(static function (): void {
            Scope::open(static function (Scope $scope): void {
                $scope->spawn(static function (): void {
                    Task::sleep(5);
                });
                $scope->spawn(static function (): void {
                    new Condition()->wait(5);
                });
                Task::pass();
                Fiber::suspend();
            });
        });
    } catch (ForeignSuspension $caught) {
    }

    $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);
    $count = static fn(string $name): int => new ReflectionProperty(Loop::class, $name)->getValue($loop)?->count() ?? 0;

    expect($caught)->toBeInstanceOf(ForeignSuspension::class)
        ->and([$count('timers'), $count('bounds')])->toBe([0, 0])
        ->and($runtime->run(static function (): string {
            Task::sleep(10);

            return 'second';
        }))->toBe('second')
        ->and(Virtual::elapsed($clock))->toBe(10.0);
});

it('keeps its queue of waiters from being replaced from outside the class', function (): void {
    $condition = new Condition();
    $queue = $condition->waiters;

    expect(static fn(): Queue => $condition->waiters = new Queue())->toThrow(Error::class, 'Cannot modify readonly property PsrComponents\Async\Condition::$waiters')
        ->and($condition->waiters)->toBe($queue);
});
