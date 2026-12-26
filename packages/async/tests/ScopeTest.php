<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ScopeClosed;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\ProbeClock;
use PsrComponents\Async\Tests\Support\Records;
use PsrComponents\Async\Tests\Support\Script;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

it('runs the body in the calling task and returns after every task it spawned', function (): void {
    $log = [];
    [$value, $clock] = Virtual::run(static function () use (&$log): string {
        $caller = Fiber::getCurrent();

        return Scope::open(static function (Scope $scope) use (&$log, $caller): string {
            $log[] = Fiber::getCurrent() === $caller ? 'body in caller' : 'body elsewhere';
            $scope->spawn(static function () use (&$log): void {
                Task::sleep(2);
                $log[] = 'slow';
            });
            $scope->spawn(static function () use (&$log): void {
                Task::sleep(1);
                $log[] = 'fast';
            });
            $log[] = 'body returned';

            return 'value';
        });
    });

    expect($value)->toBe('value')->and($log)->toBe(['body in caller', 'body returned', 'fast', 'slow'])
        ->and(Virtual::elapsed($clock))->toBe(2.0)->and($clock->slept())->toBe([2.0, 1.0]);
});

it('awaits a task for its value, more than once', function (): void {
    [$seen] = Virtual::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $task = $scope->spawn(static function (): int {
            Task::sleep(1);

            return 7;
        });

        return [$task->done, $task->await(), $task->await(), $task->done];
    }));

    expect($seen)->toBe([false, 7, 7, true]);
});

it('wakes every task that awaits a task, with its value', function (): void {
    [$seen] = Virtual::run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $task = $scope->spawn(static function (): string {
            Task::sleep(1);

            return 'shared';
        });
        $first = $scope->spawn(static fn(): string => 'first saw ' . $task->await());
        $second = $scope->spawn(static fn(): string => 'second saw ' . $task->await());

        return [$first->await(), $second->await(), $task->await()];
    }));

    expect($seen)->toBe(['first saw shared', 'second saw shared', 'shared']);
});

it('returns the outcome of a finished task to code outside any runtime', function (): void {
    $kept = Scope::open(static fn(Scope $scope): Task => $scope->spawn(static fn(): int => 3));

    expect($kept->done)->toBeTrue()->and($kept->await())->toBe(3);
});

it('awaits a task from outside its runtime on the default loop', function (): void {
    [$seen] = Virtual::scope(static function (Scope $scope): array {
        $task = $scope->spawn(static function (): int {
            Task::sleep(1);

            return 5;
        });
        $fiber = new Fiber(static function () use ($task): string {
            try {
                $task->await();
            } catch (Deadlock) {
                return 'nothing could wake it';
            }

            return 'returned';
        });
        $fiber->start();

        return [$fiber->getReturn(), $task->await()];
    });

    expect($seen)->toBe(['nothing could wake it', 5]);
});

it('refuses to spawn on a scope that has returned', function (): void {
    $kept = null;
    Scope::open(static function (Scope $scope) use (&$kept): void {
        $kept = $scope;
    });

    expect(static fn() => $kept->spawn(static fn(): int => 1))->toThrow(ScopeClosed::class);
});

it('lets any task spawn on an open scope', function (): void {
    [$value] = Virtual::run(static fn(): int => Scope::open(static function (Scope $outer): int {
        $inner = $outer->spawn(static fn(): Task => $outer->spawn(static fn(): int => 9));

        return $inner->await()->await();
    }));

    expect($value)->toBe(9);
});

it('rethrows the first failure unchanged, once everything has finished', function (): void {
    $boom = new DomainException('boom');
    $log = [];
    $clock = new FakeClock('2026-01-01 00:00:00');

    try {
        Virtual::scope(static function (Scope $scope) use ($boom, &$log): void {
            $scope->spawn(static function () use ($boom): never {
                Task::sleep(1);

                throw $boom;
            });
            $scope->spawn(static function () use (&$log): void {
                Task::pass();
                $log[] = 'sibling finished';
            });
        }, clock: $clock);
    } catch (DomainException $caught) {
        expect($caught)->toBe($boom)->and($log)->toBe(['sibling finished']);

        return;
    }

    throw new RuntimeException('The failure was not rethrown.');
});

it('rethrows the failure of the body once its tasks have finished', function (): void {
    $boom = new DomainException('boom');
    $log = [];

    try {
        Virtual::scope(static function (Scope $scope) use ($boom, &$log): never {
            $scope->spawn(static function () use (&$log): void {
                try {
                    Task::sleep(1);
                } finally {
                    $log[] = 'task unwound';
                }
            });
            Task::pass();

            throw $boom;
        });
    } catch (DomainException $caught) {
        expect($caught)->toBe($boom)->and($log)->toBe(['task unwound']);

        return;
    }

    throw new RuntimeException('The failure was not rethrown.');
});

it('rethrows the same throwable from await()', function (): void {
    $boom = new DomainException('boom');
    $seen = null;

    try {
        Scope::open(static function (Scope $scope) use ($boom, &$seen): void {
            $task = $scope->spawn(static fn() => throw $boom);

            try {
                $task->await();
            } catch (DomainException $caught) {
                $seen = $caught;
            }
        });
    } catch (DomainException) {
    }

    expect($seen)->toBe($boom);
});

it('never starts a task once its scope has failed', function (): void {
    $boom = new DomainException('boom');
    $ran = [];
    $tasks = [];
    $caught = null;

    try {
        Virtual::scope(static function (Scope $scope) use ($boom, &$ran, &$tasks): void {
            $scope->spawn(static function () use ($scope, &$ran, &$tasks): void {
                try {
                    Task::pass();
                } finally {
                    $tasks[] = $scope->spawn(static function () use (&$ran): void {
                        $ran[] = 'spawned after the failure';
                    });
                }
            });
            $scope->spawn(static fn() => throw $boom);
            $tasks[] = $scope->spawn(static function () use (&$ran): void {
                $ran[] = 'queued behind the failure';
            });
        });
    } catch (DomainException $caught) {
    }

    expect($caught)->toBe($boom)->and($ran)->toBe([])->and($tasks)->toHaveCount(2);

    foreach ($tasks as $task) {
        expect($task->done)->toBeTrue()->and(static fn() => $task->await())->toThrow(Cancelled::class);
    }
});

it('reports a later throwable to the logger and drops it', function (bool $logs, bool $throws): void {
    $records = new Records(throws: $throws);
    $first = new DomainException('first');
    $second = new LogicException('second');

    try {
        Virtual::scope(static function (Scope $scope) use ($first, $second): void {
            $scope->spawn(static function () use ($first): never {
                Task::pass();

                throw $first;
            });
            $scope->spawn(static function () use ($second): never {
                try {
                    Task::sleep(10);
                } finally {
                    throw $second;
                }
            });
        }, logger: $logs ? $records : null);
    } catch (DomainException $caught) {
        expect($caught)->toBe($first);
    }

    $warnings = array_values(array_filter($records->records, static fn(array $record): bool => $record['level'] === 'warning'));
    expect(count($warnings))->toBe($logs && !$throws ? 1 : 0);

    if ($warnings !== []) {
        expect($warnings[0]['message'])->toBe('A scope dropped {class} while it unwound: {message}')
            ->and($warnings[0]['context'])->toBe(['class' => LogicException::class, 'message' => 'second', 'exception' => $second]);
    }
})->with([[true, false], [false, false], [true, true]]);

it('lets a task keep its own failure from its scope', function (): void {
    $value = Scope::open(static function (Scope $scope): string {
        $scope->spawn(static function (): void {
            try {
                throw new DomainException('mine');
            } catch (DomainException) {
            }
        });

        return 'fine';
    });

    expect($value)->toBe('fine');
});

it('fails the scope of a task whose code suspends its Fiber itself, whatever its finally throws', function (): void {
    $task = null;
    $caught = null;
    $awaited = null;

    try {
        Scope::open(static function (Scope $scope) use (&$task): void {
            $task = $scope->spawn(static function (): void {
                try {
                    Fiber::suspend();
                } finally {
                    throw new LogicException('thrown while the Fiber was destroyed');
                }
            });
        });
    } catch (ForeignSuspension $caught) {
    }

    try {
        $task?->await();
    } catch (ForeignSuspension $awaited) {
    }

    expect($caught)->toBeInstanceOf(ForeignSuspension::class)->and($awaited)->toBe($caught);
});

it('tears down the scopes of a root task that suspends its Fiber itself', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $runtime = new Runtime($clock);
    $log = [];
    $tasks = [];
    $caught = null;

    try {
        $runtime->run(static function () use (&$log, &$tasks): void {
            Scope::open(static function (Scope $scope) use (&$log, &$tasks): void {
                $tasks[] = $scope->spawn(static function () use (&$log): void {
                    try {
                        Task::sleep(5);
                        $log[] = 'started task resumed';
                    } finally {
                        $log[] = 'started task unwound';
                    }
                });
                Task::pass();
                $tasks[] = $scope->spawn(static function () use (&$log): void {
                    $log[] = 'queued task ran';
                });
                Fiber::suspend();
            });
        });
    } catch (ForeignSuspension $caught) {
    }

    $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);
    $state = static fn(string $name): mixed => new ReflectionProperty(Loop::class, $name)->getValue($loop);
    $timers = $state('timers');

    expect($caught)->toBeInstanceOf(ForeignSuspension::class)->and($log)->toBe(['started task unwound'])
        ->and($state('ready'))->toBe([])->and($timers?->count() ?? 0)->toBe(0)->and($tasks)->toHaveCount(2);

    foreach ($tasks as $task) {
        expect($task->done)->toBeTrue()->and(static fn() => $task->await())->toThrow(Cancelled::class);
    }

    expect($runtime->run(static function (): string {
        Task::sleep(10);

        return 'second';
    }))->toBe('second')->and($log)->toBe(['started task unwound'])->and(Virtual::elapsed($clock))->toBe(10.0);
});

it('tears down every scope under a task that suspends its Fiber itself', function (bool $logs): void {
    $records = new Records();
    $log = [];
    $caught = null;
    $doneWhenOpenReturned = null;
    Virtual::run(static function () use (&$log, &$caught, &$doneWhenOpenReturned): void {
        $grandchild = null;
        $last = null;

        try {
            Scope::open(static function (Scope $scope) use (&$log, &$grandchild, &$last): void {
                $scope->spawn(static function () use (&$log, &$grandchild, &$last): void {
                    Scope::open(static function (Scope $inner) use (&$log, &$grandchild, &$last): void {
                        $grandchild = $inner->spawn(static function () use (&$log): void {
                            Scope::open(static function (Scope $innermost) use (&$log): void {
                                $innermost->spawn(static function () use (&$log): void {
                                    try {
                                        Task::sleep(5);
                                        $log[] = 'great-grandchild resumed';
                                    } finally {
                                        $log[] = 'great-grandchild unwound';
                                    }
                                });

                                try {
                                    Task::sleep(5);
                                    $log[] = 'grandchild resumed';
                                } finally {
                                    $log[] = 'grandchild unwound';

                                    throw new LogicException('grandchild finally');
                                }
                            });
                        });
                        Task::pass();
                        Task::pass();
                        $last = $inner->spawn(static function () use (&$log): void {
                            $log[] = 'spawned last ran';
                        });
                        Fiber::suspend();
                    });
                });
                $scope->spawn(static function () use (&$log, &$grandchild): void {
                    Task::pass();

                    try {
                        $grandchild?->await();
                    } catch (Cancelled) {
                        $log[] = 'awaiter saw Cancelled';
                    }
                });
            });
        } catch (ForeignSuspension $caught) {
            $doneWhenOpenReturned = [$grandchild?->done, $last?->done];
        }

        Task::sleep(10);
    }, $logs ? $records : null);

    expect($caught)->toBeInstanceOf(ForeignSuspension::class)->and($doneWhenOpenReturned)->toBe([true, true])
        ->and($log)->toEqualCanonicalizing(['grandchild unwound', 'great-grandchild unwound', 'awaiter saw Cancelled'])
        ->and(array_map(static fn(array $record): array => [$record['level'], $record['context']['message'] ?? null], $records->warnings()))
        ->toBe($logs ? [['warning', 'grandchild finally']] : []);
})->with(['with a logger' => [true], 'without a logger' => [false]]);

it('gives a task made ready during a turn the next turn', function (): void {
    $log = [];
    Scope::open(static function (Scope $scope) use (&$log): void {
        foreach (['a', 'b'] as $name) {
            $scope->spawn(static function () use (&$log, $name): void {
                for ($i = 1; $i <= 3; ++$i) {
                    $log[] = $name . $i;
                    Task::pass();
                }
            });
        }
    });

    expect($log)->toBe(['a1', 'b1', 'a2', 'b2', 'a3', 'b3']);
});

it('resumes every task from the loop, never from inside another', function (): void {
    $depths = [];
    Scope::open(static function (Scope $scope) use (&$depths): void {
        for ($i = 0; $i < 2_000; ++$i) {
            $scope->spawn(static function () use (&$depths): void {
                Task::pass();
                $depths[] = count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
            });
        }
    });

    expect(count($depths))->toBe(2_000)->and(array_unique($depths))->toHaveCount(1);
});

it('rejects a timeout it cannot keep', function (float|int $timeout): void {
    try {
        Scope::open(static fn(): int => 1, $timeout);
    } catch (InvalidOption $exception) {
        expect($exception->option)->toBe('timeout');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
})->with([-1, NAN, INF]);

it('lets the failure that ended a run win over finally blocks that throw while it is discarded', function (bool $logs): void {
    $clock = new ProbeClock();
    $records = new Records();
    $runtime = new Runtime($clock, $logs ? $records : null);
    $boom = new DomainException('clock failed');
    $reads = 0;
    $log = [];
    $kept = [];
    $clock->probe = static function () use ($clock, $boom, &$reads): void {
        if (Loop::strand() === null && ++$reads === 2) {
            $clock->probe = null;

            throw $boom;
        }
    };

    expect(static function () use ($runtime, &$log, &$kept): void {
        $runtime->run(static function () use (&$log, &$kept): void {
            Scope::open(static function (Scope $scope) use (&$log, &$kept): void {
                $kept[] = $scope;
                $kept[] = $scope->spawn(static function () use (&$log): void {
                    try {
                        Task::sleep(1);
                        $log[] = 'child resumed';
                    } finally {
                        $log[] = 'child unwound';

                        throw new LogicException('child finally');
                    }
                });

                try {
                    Task::sleep(1);
                    $log[] = 'root resumed';
                } finally {
                    $log[] = 'root unwound';

                    throw new LogicException('root finally');
                }
            });
        });
    })->toThrow($boom);

    [$scope, $task] = $kept;

    expect($log)->toEqualCanonicalizing(['child unwound', 'root unwound'])
        ->and($task->done)->toBeTrue()
        ->and(static fn() => $task->await())->toThrow(Cancelled::class)
        ->and(static fn() => $scope->spawn(static fn(): int => 1))->toThrow(ScopeClosed::class)
        ->and($runtime->run(static function (): string {
            Task::sleep(2);

            return 'second';
        }))->toBe('second')
        ->and(Virtual::elapsed($clock->clock))->toBe(2.0)
        ->and($log)->toHaveCount(2)
        ->and(array_map(static fn(array $record): array => [$record['level'], $record['context']['message'] ?? null], $records->warnings()))
        ->toEqualCanonicalizing($logs ? [['warning', 'root finally'], ['warning', 'child finally']] : []);
})->with(['with a logger' => [true], 'without a logger' => [false]]);

it('ends quietly when a task calls exit() while others are parked', function (): void {
    $script = <<<'PHP'
        Scope::open(static function (Scope $scope): void {
            for ($i = 0; $i < 3; ++$i) {
                $scope->spawn(static function () use ($i): void {
                    try {
                        Task::sleep(60);
                    } finally {
                        echo "finally {$i}\n";
                    }
                });
            }
            Task::pass();
            exit(3);
        });
        PHP;
    [$status, $stdout, $stderr] = Script::run($script);

    expect($status)->toBe(3)->and($stderr)->toBe('')
        ->and(explode("\n", trim($stdout)))->toEqualCanonicalizing(['finally 0', 'finally 1', 'finally 2']);
});

it('unwinds the tasks under a torn-down task before the task itself', function (): void {
    $log = [];
    $caught = null;

    try {
        new Runtime(new FakeClock('2026-01-01 00:00:00'))->run(static function () use (&$log): void {
            Scope::open(static function (Scope $scope) use (&$log): void {
                $scope->spawn(static function () use (&$log): void {
                    Scope::open(static function (Scope $inner) use (&$log): void {
                        $inner->spawn(static function () use (&$log): void {
                            try {
                                Task::sleep(5);
                            } finally {
                                $log[] = 'grandchild unwound';
                            }
                        });

                        try {
                            Task::sleep(5);
                        } finally {
                            $log[] = 'child unwound';
                        }
                    });
                });
                Task::pass();
                Task::pass();

                try {
                    Fiber::suspend();
                } finally {
                    $log[] = 'root unwound';
                }
            });
        });
    } catch (ForeignSuspension $caught) {
    }

    expect($caught)->toBeInstanceOf(ForeignSuspension::class)->and($log)->toBe(['grandchild unwound', 'child unwound', 'root unwound']);
});
