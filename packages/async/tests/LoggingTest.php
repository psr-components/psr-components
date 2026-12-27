<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Io;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Departing;
use PsrComponents\Async\Tests\Support\Dropping;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\ProbeClock;
use PsrComponents\Async\Tests\Support\ProbeDriver;
use PsrComponents\Async\Tests\Support\Records;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;

it('logs its backend once, at debug', function (): void {
    $records = new Records();
    $runtime = new Runtime(logger: $records);
    $runtime->run(static fn(): int => 1);
    $runtime->run(static fn(): int => 2);

    expect($records->records)->toHaveCount(1)->and($records->records[0]['level'])->toBe('debug')
        ->and($records->records[0]['message'])->toBe('The async runtime uses the {backend} backend.')
        ->and($records->records[0]['context'])->toBe(['backend' => strtolower($runtime->backend->name)]);
});

it('logs its backend before the closure runs', function (): void {
    $records = new Records();
    $seen = null;
    new Runtime(logger: $records)->run(static function () use ($records, &$seen): void {
        $seen = count($records->records);
    });

    expect($seen)->toBe(1);
});

it('logs nothing when it never runs', function (): void {
    $records = new Records();
    new Runtime(logger: $records);

    expect($records->records)->toBe([]);
});

it('logs its backend again for another runtime', function (): void {
    $records = new Records();
    new Runtime(logger: $records)->run(static fn(): null => null);
    new Runtime(logger: $records)->run(static fn(): null => null);

    expect($records->records)->toHaveCount(2);
});

it('logs nothing more for a run nested in a task', function (): void {
    $records = new Records();
    $runtime = new Runtime(logger: $records);
    $value = $runtime->run(static function () use ($runtime): int {
        $fiber = new Fiber(static fn(): int => $runtime->run(static fn(): int => 7));
        $fiber->start();

        return $fiber->getReturn();
    });

    expect($value)->toBe(7)->and($records->records)->toHaveCount(1);
});

it('writes its backend before the closure runs outside any task, and from the outermost loop once the task has switched out when its first run is inside one', function (Closure $start, int $before): void {
    $records = new Records();
    $seen = $start($records, static fn(): int => count($records->records));

    expect($seen)->toBe($before)
        ->and(array_column($records->records, 'message'))->toBe(['The async runtime uses the {backend} backend.'])
        ->and($records->fibers)->toBe([null]);
})->with([
    'outside any task' => [static fn(Records $records, Closure $count): int => new Runtime(logger: $records)->run($count), 1],
    'inside a task of another runtime' => [static fn(Records $records, Closure $count): int => new Runtime()->run(
        static fn(): int => new Runtime(logger: $records)->run($count),
    ), 0],
    'two runs deep' => [static fn(Records $records, Closure $count): int => new Runtime()->run(
        static fn(): int => new Runtime()->run(static fn(): int => new Runtime(logger: $records)->run($count)),
    ), 0],
    'in a Fiber a task made' => [static fn(Records $records, Closure $count): int => new Runtime()->run(static function () use ($records, $count): int {
        $fiber = new Fiber(static fn(): int => new Runtime(logger: $records)->run($count));
        $fiber->start();

        return $fiber->getReturn();
    }), 0],
]);

it('writes its backend from the outermost loop once a task spawned there has switched out when its first run is inside that task', function (): void {
    $records = new Records();
    $seen = new Runtime()->run(static fn(): int => Scope::open(static fn(Scope $scope): int => $scope->spawn(static fn(): int => new Runtime(logger: $records)->run(static fn(): int => count($records->records)))->await()));

    expect($seen)->toBe(0)
        ->and(array_column($records->records, 'message'))->toBe(['The async runtime uses the {backend} backend.'])
        ->and($records->fibers)->toBe([null]);
});

it('warns about a task that runs past the stall without suspending', function (): void {
    $records = new Records();
    $line = __LINE__ + 1;
    new Runtime(logger: $records, stall: 0.04)->run(static function (): void {
        usleep(160_000);
        Task::pass();
        usleep(100);
    });

    $warnings = $records->warnings();
    expect($warnings)->toHaveCount(1)->and($warnings[0]['context']['seconds'])->toBeGreaterThanOrEqual(0.16)
        ->and($warnings[0]['context']['file'])->toBe(__FILE__)->and($warnings[0]['context']['line'])->toBe($line);
});

it('words the stall warning with the keys of its template', function (): void {
    $records = new Records();
    new Runtime(logger: $records, stall: 0.04)->run(static function (): void {
        usleep(160_000);
    });

    $warnings = $records->warnings();
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['message'])->toBe('A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.')
        ->and(array_keys($warnings[0]['context']))->toBe(['seconds', 'file', 'line'])
        ->and($warnings[0]['context']['seconds'])->toBeFloat()
        ->and($warnings[0]['context']['file'])->toBeString()
        ->and($warnings[0]['context']['line'])->toBeInt();
});

it('does not warn about a task under the stall', function (): void {
    $records = new Records();
    new Runtime(logger: $records, stall: 60)->run(static function (): void {
        Task::pass();
        Task::pass();
    });

    expect($records->warnings())->toBe([]);
});

it('warns once for each slice that stalls', function (): void {
    $records = new Records();
    new Runtime(logger: $records, stall: 0.04)->run(static function (): void {
        usleep(160_000);
        Task::pass();
        usleep(160_000);
        Task::pass();
        usleep(100);
    });

    expect($records->warnings())->toHaveCount(2);
});

it('counts a slice that ends in a failure', function (): void {
    $records = new Records();

    try {
        new Runtime(logger: $records, stall: 0.04)->run(static function (): never {
            usleep(160_000);

            throw new DomainException('stalled');
        });
    } catch (DomainException) {
    }

    expect($records->warnings())->toHaveCount(1);
});

it('names the closure of the child that stalled', function (): void {
    $records = new Records();
    $line = 0;
    new Runtime(logger: $records, stall: 0.04)->run(static function () use (&$line): void {
        Scope::open(static function (Scope $scope) use (&$line): void {
            $line = __LINE__ + 1;
            $scope->spawn(static function (): void {
                usleep(160_000);
            });
        });
    });

    $warnings = $records->warnings();
    expect($warnings)->toHaveCount(1)->and($warnings[0]['context']['line'])->toBe($line);
});

it('does not count the time a task spends suspended', function (): void {
    $records = new Records();
    new Runtime(logger: $records, stall: 0.04)->run(static function (): void {
        Task::sleep(0.2);
    });

    expect($records->warnings())->toBe([]);
});

it('measures a stall in real time under a virtual clock', function (): void {
    $records = new Records();
    Virtual::run(static function (FakeClock $clock): void {
        Task::sleep(3_600);
    }, $records);

    expect($records->warnings())->toBe([]);

    $records = new Records();
    $clock = new FakeClock('2026-01-01 00:00:00');
    new Runtime($clock, $records, stall: 0.04)->run(static function (): void {
        usleep(160_000);
    });

    expect($records->warnings())->toHaveCount(1);
});

it('writes its warning from the loop, outside every task', function (): void {
    $fibers = [];
    $logger = new class ($fibers) extends Psr\Log\AbstractLogger {
        /** @param list<mixed> $fibers */
        public function __construct(private array &$fibers) {}

        #[Override]
        public function log(mixed $level, string|Stringable $message, array $context = []): void
        {
            $this->fibers[] = [$level, Fiber::getCurrent()];
        }
    };

    new Runtime(logger: $logger, stall: 0.04)->run(static function (): void {
        usleep(160_000);
    });

    expect($fibers)->toHaveCount(2)->and($fibers[1][0])->toBe('warning')->and($fibers[1][1])->toBeNull();
});

it('finishes the run when its logger throws', function (): void {
    $value = new Runtime(logger: new Records(throws: true), stall: 0.04)->run(static function (): string {
        usleep(160_000);
        Task::pass();

        return 'finished';
    });

    expect($value)->toBe('finished');
});

it('finishes the run when its logger throws on every record', function (): void {
    $first = new DomainException('first');
    $second = new LogicException('second');
    $records = new Records(throws: true);

    try {
        new Runtime(logger: $records, stall: 0.04)->run(static function () use ($first, $second): void {
            Scope::open(static function (Scope $scope) use ($first, $second): void {
                $scope->spawn(static function () use ($second): never {
                    try {
                        Task::sleep(10);
                    } finally {
                        throw $second;
                    }
                });
                $scope->spawn(static function () use ($first): never {
                    usleep(160_000);

                    throw $first;
                });
            });
        });
        $caught = null;
    } catch (DomainException $caught) {
    }

    expect($caught)->toBe($first)->and($records->records)->toBe([])->and($records->attempts)->toBe(3);
});

it('gives the seconds of a stall as a float even when the nanoseconds divide exactly', function (): void {
    $records = new Records();
    $loop = new Loop(new SystemClock(), $records, 1);
    $stalled = new ReflectionMethod($loop, 'stalled');
    $stalled->invoke($loop, new Strand($loop, static fn(): null => null), 2_000_000_000);

    expect($records->warnings()[0]['context']['seconds'])->toBeFloat()->toBe(2.0);
});

it('measures no stall in a run nested in a task and reports the outer task once', function (): void {
    $records = new Records();
    $fibers = [];
    $logger = new class ($records, $fibers) extends Psr\Log\AbstractLogger {
        /** @param list<mixed> $fibers */
        public function __construct(private readonly Records $records, private array &$fibers) {}

        #[Override]
        public function log(mixed $level, string|Stringable $message, array $context = []): void
        {
            $this->fibers[] = Fiber::getCurrent();
            $this->records->log($level, $message, $context);
        }
    };
    $runtime = new Runtime(logger: $logger, stall: 0.04);
    $line = __LINE__ + 1;
    $runtime->run(static function () use ($runtime): void {
        $fiber = new Fiber(static fn(): int => $runtime->run(static function (): int {
            usleep(160_000);

            return 1;
        }));
        $fiber->start();
    });

    $warnings = $records->warnings();
    expect($warnings)->toHaveCount(1)->and($warnings[0]['context']['line'])->toBe($line)
        ->and($fibers)->toHaveCount(2)->and($fibers[1])->toBeNull();
});

it('measures no stall in the run of another runtime started inside a task', function (): void {
    $outer = new Records();
    $inner = new Records();
    $runtime = new Runtime(logger: $outer, stall: 0.04);
    $line = __LINE__ + 1;
    $runtime->run(static function () use ($inner): void {
        $fiber = new Fiber(static fn(): int => new Runtime(logger: $inner, stall: 0.04)->run(static function (): int {
            usleep(160_000);

            return 1;
        }));
        $fiber->start();
    });

    expect($outer->warnings())->toHaveCount(1)->and($outer->warnings()[0]['context']['line'])->toBe($line)
        ->and($inner->warnings())->toBe([])->and($inner->records)->toHaveCount(1);
});

it('measures a runtime again when it runs on its own after a run inside a task', function (): void {
    $records = new Records();
    $runtime = new Runtime(logger: $records, stall: 0.04);
    new Runtime()->run(static function () use ($runtime): void {
        $fiber = new Fiber(static fn(): int => $runtime->run(static fn(): int => 1));
        $fiber->start();
    });
    $runtime->run(static function (): void {
        usleep(160_000);
    });

    expect($records->warnings())->toHaveCount(1);
});

it('writes the warning about a dropped throwable from the loop, outside every task', function (): void {
    $records = new Records();
    $first = new DomainException('first');
    $dropped = new LogicException('dropped');

    expect(static fn() => new Runtime(logger: $records)->run(Dropping::scope($first, $dropped)))->toThrow($first)
        ->and($records->warnings())->toBe([[
            'level' => 'warning',
            'message' => 'A scope dropped {class} while it unwound: {message}',
            'context' => ['class' => LogicException::class, 'message' => 'dropped', 'exception' => $dropped],
        ]])
        ->and($records->fibers)->toBe([null, null]);
});

it('writes the warning, rethrows the first failure and leaves the next run clean when its logger waits', function (Closure $wait): void {
    Loop::drain();
    $records = new Records(before: $wait);
    $first = new DomainException('first');
    $dropped = new LogicException('dropped');

    expect(static fn() => new Runtime(logger: $records)->run(Dropping::scope($first, $dropped)))->toThrow($first)
        ->and(array_column(array_column($records->warnings(), 'context'), 'exception'))->toBe([$dropped])
        ->and(new Runtime()->run(Dropping::unrelated(...)))->toBe(['a' => 'a', 'b' => 'b', 'c' => 'c']);
})->with([
    'inside a shield' => [static function (): void {
        Scope::shield(static function (): void {
            Task::sleep(0.001);
        }, timeout: 1);
    }],
    'with no shield' => [static function (): void {
        Task::sleep(0.001);
    }],
]);

it('calls its logger once, rethrows the first failure and leaves the next run clean when its logger suspends where there is no Fiber', function (string $hook, int $written): void {
    Loop::drain();
    $suspend = static function (): void {
        Fiber::suspend('logger');
    };
    $records = $hook === 'before' ? new Records(before: $suspend) : new Records(after: $suspend);
    $first = new DomainException('first');
    $dropped = new LogicException('dropped');

    expect(static fn() => new Runtime(logger: $records)->run(Dropping::scope($first, $dropped)))->toThrow($first)
        ->and($records->attempts)->toBe(2)
        ->and($records->warnings())->toHaveCount($written)
        ->and(new Runtime()->run(Dropping::unrelated(...)))->toBe(['a' => 'a', 'b' => 'b', 'c' => 'c']);
})->with([
    'after it has written the record' => ['after', 1],
    'before it writes the record, which PHP refuses with a FiberError' => ['before', 0],
]);

it('lets its logger suspend the Fiber the runtime was started in, then writes the warning and rethrows the first failure', function (): void {
    Loop::drain();
    $records = new Records(before: static function (): void {
        Fiber::suspend('logger');
    });
    $first = new DomainException('first');
    $dropped = new LogicException('dropped');
    $fiber = new Fiber(static function () use ($records, $first, $dropped): void {
        new Runtime(logger: $records)->run(Dropping::scope($first, $dropped));
    });

    expect($fiber->start())->toBe('logger')->and($records->warnings())->toBe([])
        ->and(static fn() => $fiber->resume())->toThrow($first)
        ->and(array_column(array_column($records->warnings(), 'context'), 'exception'))->toBe([$dropped])
        ->and($records->fibers)->toBe([spl_object_id($fiber), spl_object_id($fiber)])
        ->and(new Runtime()->run(Dropping::unrelated(...)))->toBe(['a' => 'a', 'b' => 'b', 'c' => 'c']);
});

it('writes the warning of a run started inside a task from the loop that task belongs to', function (Closure $start): void {
    $records = new Records();
    $first = new DomainException('first');
    $dropped = new LogicException('dropped');

    expect(static fn() => $start($records, Dropping::scope($first, $dropped)))->toThrow($first)
        ->and(array_column(array_column($records->warnings(), 'context'), 'exception'))->toBe([$dropped])
        ->and($records->fibers[array_key_last($records->fibers)])->toBeNull();
})->with([
    'the same runtime, in a Fiber the task made' => [static function (Records $records, Closure $main): void {
        $runtime = new Runtime(logger: $records);
        $runtime->run(static function () use ($runtime, $main): void {
            $fiber = new Fiber(static function () use ($runtime, $main): void {
                $runtime->run($main);
            });
            $fiber->start();
        });
    }],
    'another runtime, under one with no logger' => [static function (Records $records, Closure $main): void {
        new Runtime()->run(static function () use ($records, $main): void {
            $inner = new Runtime(logger: $records);
            $inner->run(static fn(): null => null);
            $inner->run($main);
        });
    }],
    'another runtime, two runs deep' => [static function (Records $records, Closure $main): void {
        new Runtime()->run(static function () use ($records, $main): void {
            new Runtime()->run(static function () use ($records, $main): void {
                $inner = new Runtime(logger: $records);
                $inner->run(static fn(): null => null);
                $inner->run($main);
            });
        });
    }],
]);

it('writes the warning as soon as the task that dropped the throwable has switched out, not when the run ends', function (): void {
    $records = new Records();
    $first = new DomainException('first');
    $scope = Dropping::scope($first, new LogicException('dropped'));

    expect(new Runtime(logger: $records)->run(static function () use ($records, $scope): int {
        try {
            $scope();
        } catch (DomainException) {
        }

        return count($records->warnings());
    }))->toBe(1)->and($records->fibers)->toBe([null, null]);
});

it('writes the warning of a run started inside a task as soon as that task has switched out', function (): void {
    $records = new Records();
    $first = new DomainException('first');
    $scope = Dropping::scope($first, new LogicException('dropped'));

    expect(new Runtime()->run(static function () use ($records, $scope): array {
        try {
            new Runtime(logger: $records)->run($scope);
        } catch (DomainException) {
        }

        $before = count($records->warnings());
        Task::sleep(0.001);

        return [$before, count($records->warnings())];
    }))->toBe([0, 1])->and($records->fibers[array_key_last($records->fibers)])->toBeNull();
});

it('lets go of the loop it ran inside once its run has returned', function (): void {
    $clock = new ProbeClock();
    $kept = WeakReference::create($clock);
    $inner = new Runtime(logger: new Records());
    $outer = new Runtime($clock);
    $outer->run(static fn(): null => $inner->run(static fn(): null => null));
    unset($outer, $clock);
    gc_collect_cycles();

    expect($kept->get())->toBeNull()->and($inner->run(static fn(): string => 'again'))->toBe('again');
});

it('names the spawner, timed over its whole run, and then the eager task whose first leg alone stalled', function (): void {
    $records = new Records();
    $child = 0;
    $spawner = __LINE__ + 1;
    new Runtime(logger: $records, stall: 0.04)->run(static function () use (&$child): void {
        Scope::open(static function (Scope $scope) use (&$child): void {
            $child = __LINE__ + 1;
            $scope->spawn(static function (): void {
                usleep(160_000);
                Task::pass();
            }, eager: true);
        });
    });

    $warnings = $records->warnings();
    expect(array_map(static fn(array $warning): mixed => $warning['context']['line'], $warnings))->toBe([$spawner, $child])
        ->and($warnings[1]['context']['seconds'])->toBeGreaterThanOrEqual(0.16)
        ->and($warnings[0]['context']['seconds'])->toBeGreaterThanOrEqual($warnings[1]['context']['seconds'])
        ->and(array_column($warnings, 'message'))->toBe(array_fill(0, 2, 'A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.'))
        ->and($records->fibers)->toBe([null, null, null]);
});

it('writes the records of nested eager tasks whose first legs stall innermost first, after the spawner\'s', function (): void {
    $records = new Records();
    $lines = new ArrayObject();
    $spawner = __LINE__ + 1;
    new Runtime(logger: $records, stall: 0.04)->run(static function () use ($lines): void {
        Scope::open(static function (Scope $scope) use ($lines): void {
            $lines['child'] = __LINE__ + 1;
            $scope->spawn(static function () use ($scope, $lines): void {
                $lines['grandchild'] = __LINE__ + 1;
                $scope->spawn(static function (): void {
                    usleep(100_000);
                    Task::pass();
                }, eager: true);
                usleep(100_000);
                Task::pass();
            }, eager: true);
        });
    });

    $warnings = $records->warnings();
    expect(array_map(static fn(array $warning): mixed => $warning['context']['line'], $warnings))->toBe([$spawner, $lines['grandchild'], $lines['child']])
        ->and($warnings[1]['context']['seconds'])->toBeGreaterThanOrEqual(0.1)
        ->and($warnings[2]['context']['seconds'])->toBeGreaterThanOrEqual(0.2)
        ->and($warnings[0]['context']['seconds'])->toBeGreaterThanOrEqual($warnings[2]['context']['seconds']);
});

it('names only the spawner when it stalls after an eager task whose first leg did not', function (): void {
    $records = new Records();
    $spawner = __LINE__ + 1;
    new Runtime(logger: $records, stall: 0.04)->run(static function (): void {
        Scope::open(static function (Scope $scope): void {
            $scope->spawn(static function (): void {
                Task::pass();
            }, eager: true);
            usleep(160_000);
        });
    });

    $warnings = $records->warnings();
    expect($warnings)->toHaveCount(1)->and($warnings[0]['context']['line'])->toBe($spawner);
});

it('does not count the time its logger takes to write a dropped throwable as a stall', function (): void {
    $records = new Records(before: static function (): void {
        usleep(160_000);
    });
    $first = new DomainException('first');

    expect(static fn() => new Runtime(logger: $records, stall: 0.04)->run(Dropping::scope($first, new LogicException('dropped'))))->toThrow($first)
        ->and(array_column($records->warnings(), 'message'))->toBe(['A scope dropped {class} while it unwound: {message}']);
});

it('writes what a run that is torn down dropped before run() rethrows, from the loop', function (): void {
    $records = new Records();
    $failure = new DomainException('The clock failed.');
    $dropped = new LogicException('dropped');
    $clock = new ProbeClock();
    $reads = 0;
    $clock->probe = static function () use ($clock, $failure, &$reads): void {
        if (Loop::strand() === null && ++$reads === 2) {
            $clock->probe = null;

            throw $failure;
        }
    };

    expect(static fn() => new Runtime($clock, $records)->run(static function () use ($dropped): void {
        try {
            Task::sleep(1);
        } finally {
            throw $dropped;
        }
    }))->toThrow($failure)
        ->and(array_column(array_column($records->warnings(), 'context'), 'exception'))->toBe([$dropped])
        ->and($records->fibers)->toBe([null, null]);
});

it('resets a run before it writes what the run dropped, so the runtime still measures stalls once its logger has suspended the Fiber the run was in and that Fiber is destroyed', function (): void {
    Loop::drain();
    $records = new Records(before: static function (): void {
        if (Fiber::getCurrent() instanceof Fiber) {
            Fiber::suspend('logger');
        }
    });
    $clock = new ProbeClock();
    $reads = 0;
    $clock->probe = static function () use ($clock, &$reads): void {
        if (Loop::strand() === null && ++$reads === 2) {
            $clock->probe = null;

            throw new DomainException('The clock failed.');
        }
    };
    $runtime = new Runtime($clock, $records, stall: 0.04);
    $host = new Fiber(static function () use ($runtime): void {
        $runtime->run(static function (): void {
            try {
                Task::sleep(1);
            } finally {
                throw new LogicException('dropped');
            }
        });
    });

    expect($host->start())->toBe('logger')->and($records->warnings())->toBe([]);

    unset($host);
    gc_collect_cycles();
    $line = __LINE__ + 1;
    $runtime->run(static function (): void {
        usleep(160_000);
    });

    $warnings = $records->warnings();
    expect($warnings)->toHaveCount(1)
        ->and($warnings[0]['message'])->toBe('A task ran for {seconds} seconds without suspending; its closure is defined at {file}:{line}.')
        ->and($warnings[0]['context']['line'])->toBe($line)
        ->and(new Runtime()->run(Dropping::unrelated(...)))->toBe(['a' => 'a', 'b' => 'b', 'c' => 'c']);
});

it('runs the destructor of an object only a finished task held from the loop, so one that waits or suspends cannot spoil a Fiber', function (Closure $act): void {
    Loop::drain();
    $seen = new ArrayObject();
    $fiber = new Fiber(static fn(): string => new Runtime()->run(static fn(): string => Scope::open(static function (Scope $scope) use ($act, $seen): string {
        $held = new Departing(static function () use ($act, $seen): void {
            $seen['fiber'] = spl_object_id(Fiber::getCurrent() ?? $seen);
            $act();
            $seen['finished'] = true;
        });
        $scope->spawn(static function () use ($held, $seen): void {
            $seen['task'] = spl_object_id(Fiber::getCurrent() ?? $seen);
            Task::pass();
        });
        unset($held);
        Task::pass();
        Task::pass();
        Task::pass();

        return 'returned';
    })));
    $fiber->start();

    while ($fiber->isSuspended()) {
        $fiber->resume();
    }

    expect($fiber->getReturn())->toBe('returned')->and($seen['finished'] ?? false)->toBeTrue()
        ->and($seen['task'])->not->toBe(spl_object_id($fiber))->and($seen['fiber'])->toBe(spl_object_id($fiber))
        ->and(new Runtime()->run(Dropping::unrelated(...)))->toBe(['a' => 'a', 'b' => 'b', 'c' => 'c']);
})->with([
    'waits' => [static function (): void {
        Task::sleep(0.001);
    }],
    'waits inside a shield' => [static function (): void {
        Scope::shield(static function (): void {
            Task::sleep(0.001);
        }, timeout: 1);
    }],
    'suspends its Fiber' => [static function (): void {
        Fiber::suspend();
    }],
]);

it('tears down the Fiber of a finished task left suspended inside the runtime, and never reuses it', function (Closure $before, Closure $suspend): void {
    $before();
    Loop::drain();
    gc_collect_cycles();
    $alive = new ReflectionProperty(Loop::class, 'alive');
    $spare = new ReflectionProperty(Loop::class, 'spare');
    $base = $alive->getValue();
    $clock = new FakeClock('2026-01-01 00:00:00');
    $driver = new ProbeDriver();
    $driver->unwatching = static function () use ($driver, $suspend): void {
        $driver->unwatching = null;
        $suspend();
    };
    $loop = $driver->loop($clock);
    [$a, $peer] = Pairs::sockets();
    $seen = new ArrayObject();

    expect(static fn() => $loop->run(static function () use ($a, $seen): void {
        Scope::open(static function (Scope $scope) use ($a, $seen): void {
            $scope->spawn(static function () use ($a, $seen): void {
                try {
                    Io::readable($a);
                } finally {
                    $seen['unwound'] = true;
                }
            });
            $scope->spawn(static fn() => throw new DomainException('first'));
        });
    }))->toThrow(Deadlock::class)
        ->and($seen['unwound'] ?? false)->toBeTrue()
        ->and($driver->unwatched)->toBe(1)
        ->and(Virtual::elapsed($clock))->toBe(0.0)
        ->and($alive->getValue())->toBe($base)
        ->and($spare->getValue())->toBe([])
        ->and(is_resource($peer))->toBeTrue()
        ->and(new Runtime()->run(Dropping::unrelated(...)))->toBe(['a' => 'a', 'b' => 'b', 'c' => 'c']);
})->with([
    'on a fresh pool' => [static function (): void {}],
    'after a task being torn down threw from a finally block' => [static function (): void {
        try {
            new Runtime()->run(static function (): void {
                Scope::open(static function (Scope $scope): void {
                    $scope->spawn(static function (): void {
                        try {
                            Task::sleep(5);
                        } finally {
                            throw new LogicException('finally');
                        }
                    });
                    Task::pass();
                    Fiber::suspend();
                });
            });
        } catch (ForeignSuspension) {
        }
    }],
])->with([
    'by suspending its Fiber' => [static function (): void {
        Fiber::suspend();
    }],
    'by sleeping' => [static function (): void {
        Task::sleep(5);
    }],
]);
