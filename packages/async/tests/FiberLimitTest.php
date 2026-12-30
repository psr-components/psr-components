<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\FiberLimit;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Timers;
use PsrComponents\Async\Io;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Clock\Testing\FakeClock;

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

function unstarted(): int
{
    return (int) new ReflectionProperty(Loop::class, 'unstarted')->getValue();
}

function passing(int $count): array
{
    return array_fill(0, $count, static function (): void {
        Task::pass();
    });
}

/** @return array{ready: int, timers: int, watching: int, unstarted: int} */
function leftovers(Runtime $runtime): array
{
    $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);
    $timers = new ReflectionProperty(Loop::class, 'timers')->getValue($loop);
    $driver = new ReflectionProperty(Loop::class, 'driver')->getValue($loop);

    return [
        'ready' => count((array) new ReflectionProperty(Loop::class, 'ready')->getValue($loop)),
        'timers' => $timers instanceof Timers ? $timers->count() : 0,
        'watching' => $driver instanceof Driver ? $driver->watching() : 0,
        'unstarted' => unstarted(),
    ];
}

/** @return array{int, ?FiberLimit} */
function spawnUntilRefused(Scope $scope, Closure $work): array
{
    $spawned = 0;

    try {
        while ($spawned < 1_000) {
            $scope->spawn($work);
            ++$spawned;
        }
    } catch (FiberLimit $limit) {
        return [$spawned, $limit];
    }

    return [$spawned, null];
}

beforeEach(function (): void {
    Loop::drain();
    gc_collect_cycles();
    gc_disable();
    $this->base = alive();
    $this->unstarted = unstarted();
});

afterEach(function (): void {
    foreach ($GLOBALS['psr_async_mappings'] ?? [] as $path) {
        @unlink($path);
    }

    $GLOBALS['psr_async_mappings'] = [];
    gc_enable();
    Loop::probe();
    Loop::drain();

    expect(unstarted())->toBe(0);
});

it('counts no task as waiting to start when no run is under way', function (): void {
    expect($this->unstarted)->toBe(0);
});

it('throws FiberLimit from spawn() at the cap, with the count, and leaves the scope and its tasks alone', function (): void {
    $cap = $this->base + 14;
    Loop::probe(capFile($cap), 1);
    $runtime = new Runtime();
    $finished = 0;

    [$spawned, $limit, $more, $returned] = $runtime->run(static function () use (&$finished): array {
        return Scope::open(static function (Scope $scope) use (&$finished): array {
            $work = static function () use (&$finished): void {
                Task::pass();
                ++$finished;
            };
            [$spawned, $limit] = spawnUntilRefused($scope, $work);
            Task::pass();
            Task::pass();
            [$more] = spawnUntilRefused($scope, $work);

            return [$spawned, $limit, $more, 'the scope went on'];
        });
    });

    expect($spawned)->toBe(13)
        ->and($limit)->toBeInstanceOf(FiberLimit::class)
        ->and($limit?->fibers)->toBe($cap)
        ->and($more)->toBe(13)
        ->and($returned)->toBe('the scope went on')
        ->and($finished)->toBe(26)
        ->and(leftovers($runtime))->toBe(['ready' => 0, 'timers' => 0, 'watching' => 0, 'unstarted' => 0]);
});

it('lets an accept loop drop the connection it cannot serve while every earlier one is served', function (): void {
    Loop::probe(capFile($this->base + 14), 1);
    $runtime = new Runtime();
    $pairs = [];

    for ($number = 0; $number < 20; ++$number) {
        $pairs[] = Pairs::sockets();
    }

    $served = [];
    $dropped = [];
    $runtime->run(static function () use ($pairs, &$served, &$dropped): void {
        Scope::open(static function (Scope $scope) use ($pairs, &$served, &$dropped): void {
            foreach ($pairs as $number => [$connection]) {
                try {
                    $scope->spawn(static function () use ($number, $connection, &$served): void {
                        Io::readable($connection);
                        $served[$number] = fread($connection, 16);
                    });
                } catch (FiberLimit) {
                    fclose($connection);
                    $dropped[] = $number;
                }

                Task::pass();
            }

            foreach ($pairs as $number => [, $peer]) {
                if (!in_array($number, $dropped, true)) {
                    Pairs::send($peer, "hello {$number}");
                }
            }
        });
    });
    ksort($served);

    expect($dropped)->toBe(range(13, 19))
        ->and($served)->toBe(array_map(static fn(int $number): string => "hello {$number}", range(0, 12)))
        ->and(array_map(static fn(array $pair): bool => feof($pair[1]), array_slice($pairs, 13)))->toBe(array_fill(0, 7, true))
        ->and(leftovers($runtime))->toBe(['ready' => 0, 'timers' => 0, 'watching' => 0, 'unstarted' => 0]);
});

it('cancels and joins what a group had spawned and throws FiberLimit to its caller, who can carry on', function (Closure $group): void {
    $cap = $this->base + 14;
    Loop::probe(capFile($cap), 1);
    $runtime = new Runtime(new FakeClock('2026-01-01 00:00:00'));
    $finished = 0;
    $work = (static function () use (&$finished): Generator {
        for ($number = 0; $number < 100; ++$number) {
            yield static function () use (&$finished): void {
                try {
                    Task::sleep(60);
                } finally {
                    ++$finished;
                }
            };
            Task::pass();
        }
    })();

    [$limit, $unwound, $after] = $runtime->run(static function () use ($group, $work, &$finished): array {
        try {
            $group($work);
        } catch (FiberLimit $limit) {
            return [$limit, $finished, Scope::all(passing(10))];
        }

        return [null, $finished, []];
    });

    expect($limit)->toBeInstanceOf(FiberLimit::class)
        ->and($limit?->fibers)->toBe($cap)
        ->and($unwound)->toBe(13)
        ->and($after)->toHaveCount(10)
        ->and(leftovers($runtime))->toBe(['ready' => 0, 'timers' => 0, 'watching' => 0, 'unstarted' => 0]);
})->with([
    'Scope::all()' => [static fn(iterable $work): mixed => Scope::all($work)],
    'Scope::race()' => [static fn(iterable $work): mixed => Scope::race($work)],
]);

it('throws FiberLimit from a group whose tasks never started, and counts none of them afterwards', function (Closure $group): void {
    Loop::probe(capFile($this->base + 14), 1);
    $ran = 0;
    $work = array_fill(0, 30, static function () use (&$ran): void {
        ++$ran;
    });

    expect(static fn() => $group($work))->toThrow(FiberLimit::class)
        ->and($ran)->toBe(0)
        ->and(unstarted())->toBe(0)
        ->and(Scope::all(passing(13)))->toHaveCount(13);
})->with([
    'Scope::all()' => [static fn(iterable $work): mixed => Scope::all($work)],
    'Scope::race()' => [static fn(iterable $work): mixed => Scope::race($work)],
]);

it('throws FiberLimit from run() when the root task cannot start', function (): void {
    $cap = $this->base + 14;
    Loop::probe(capFile($cap), 1);

    [$limit, $ran, $later] = new Runtime()->run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $ran = false;
        $limit = null;

        for ($number = 0; $number < 13; ++$number) {
            $scope->spawn(static function (): void {
                Task::pass();
            });
        }

        try {
            new Runtime()->run(static function () use (&$ran): void {
                $ran = true;
            });
        } catch (FiberLimit $limit) {
        }

        Task::pass();
        Task::pass();

        return [$limit, $ran, new Runtime()->run(static fn(): string => 'room again')];
    }));

    expect($limit)->toBeInstanceOf(FiberLimit::class)
        ->and($limit?->fibers)->toBe($cap)
        ->and($ran)->toBeFalse()
        ->and($later)->toBe('room again');
});

it('counts a task only until it has finished', function (): void {
    Loop::probe(capFile($this->base + 14), 1);

    for ($round = 0; $round < 3; ++$round) {
        expect(Scope::all(passing(13)))->toHaveCount(13)->and(unstarted())->toBe(0);
    }

    Loop::drain();

    expect(Scope::all(passing(13)))->toHaveCount(13)->and(static fn() => Scope::all(passing(14)))->toThrow(FiberLimit::class);
});

it('counts the Fibers it keeps for reuse as alive, and as room for the tasks that will take them', function (): void {
    $cap = $this->base + 14;
    Loop::probe(capFile($cap), 1);
    Scope::all(passing(10));

    expect(alive())->toBe($this->base + 11);

    [$spawned, $limit] = new Runtime()->run(static fn(): array => Scope::open(static fn(Scope $scope): array => spawnUntilRefused($scope, static function (): void {
        Task::pass();
    })));

    expect($spawned)->toBe(13)->and($limit?->fibers)->toBe($cap)->and(alive())->toBe($cap);
});

function spares(): int
{
    return count((array) new ReflectionProperty(Loop::class, 'spare')->getValue());
}

it('makes no new Fiber for a second burst of 500 tasks after a first has ended', function (): void {
    $burst = 500;
    $fibers = 1 + $burst;

    Scope::all(passing($burst));
    $kept = [alive(), spares()];

    Scope::all(passing($burst));

    expect($kept)->toBe([$this->base + $fibers, $fibers])
        ->and(alive())->toBe($this->base + $fibers)
        ->and(spares())->toBe($fibers);
});

it('keeps no more than 512 finished Fibers for reuse', function (): void {
    Scope::all(passing(600));

    expect(spares())->toBe(Loop::SPARE)->and(Loop::SPARE)->toBe(512)->and(alive())->toBe($this->base + 512);
});

it('stops counting a task that is torn down before it starts', function (): void {
    Loop::probe(capFile($this->base + 14), 1);
    $ran = 0;

    expect(static fn() => new Runtime()->run(static function () use (&$ran): void {
        Scope::open(static function (Scope $scope) use (&$ran): void {
            for ($number = 0; $number < 5; ++$number) {
                $scope->spawn(static function () use (&$ran): void {
                    ++$ran;
                });
            }

            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class)
        ->and($ran)->toBe(0)
        ->and(unstarted())->toBe(0)
        ->and(Scope::all(passing(13)))->toHaveCount(13);
});

it('counts a started task once when it is torn down after it was woken', function (): void {
    Loop::probe(capFile($this->base + 14), 1);
    $condition = new Condition();
    $woken = false;

    expect(static fn() => new Runtime()->run(static function () use ($condition, &$woken): void {
        Scope::open(static function (Scope $scope) use ($condition, &$woken): void {
            $scope->spawn(static function () use ($condition, &$woken): void {
                $condition->wait();
                $woken = true;
            });
            Task::pass();
            $condition->wakeAll();
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class)
        ->and($woken)->toBeFalse()
        ->and(unstarted())->toBe(0)
        ->and(static fn() => Scope::all(passing(14)))->toThrow(FiberLimit::class)
        ->and(Scope::all(passing(13)))->toHaveCount(13);
});

it('stops counting a task that a task being torn down runs in place', function (): void {
    Loop::probe(capFile($this->base + 14), 1);
    $seen = new ArrayObject();

    expect(static fn() => new Runtime()->run(static function () use ($seen): void {
        try {
            Fiber::suspend();
        } finally {
            Scope::open(static function (Scope $scope) use ($seen): void {
                $tasks = [];

                for ($number = 0; $number < 3; ++$number) {
                    $tasks[] = $scope->spawn(static function () use ($seen): void {
                        $seen['ran'] = true;
                    });
                }

                $seen['spawned'] = unstarted();
                $seen['tasks'] = $tasks;
            });
            $seen['joined'] = unstarted();
        }
    }))->toThrow(ForeignSuspension::class)
        ->and($seen['ran'] ?? false)->toBeFalse()
        ->and(array_map(static fn(Task $task): bool => $task->done, $seen['tasks']))->toBe([true, true, true])
        ->and([$seen['spawned'], $seen['joined']])->toBe([3, 0])
        ->and(unstarted())->toBe(0)
        ->and(Scope::all(passing(13)))->toHaveCount(13);
});

it('still fails the task, and its scope, with FiberLimit when PHP itself cannot allocate the stack of its Fiber', function (): void {
    $base = $this->base;
    $ran = 0;

    $limit = new Runtime()->run(static function () use (&$ran): ?FiberLimit {
        ini_set('fiber.stack_size', (string) (1 << 50));

        try {
            Scope::open(static function (Scope $scope) use (&$ran): void {
                for ($number = 0; $number < 3; ++$number) {
                    $scope->spawn(static function () use (&$ran): void {
                        ++$ran;
                    });
                }
            });
        } catch (FiberLimit $limit) {
            return $limit;
        } finally {
            ini_restore('fiber.stack_size');
        }

        return null;
    });

    expect($limit)->toBeInstanceOf(FiberLimit::class)
        ->and($limit?->fibers)->toBe($base + 3)
        ->and($ran)->toBe(0)
        ->and(unstarted())->toBe(0)
        ->and(alive())->toBe($base + 1);
});

it('starts an eager task on a Fiber inside spawn(), counting it as alive and not as waiting to start', function (): void {
    $base = $this->base;
    $seen = new Runtime()->run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $before = [alive(), unstarted()];
        $scope->spawn(static function (): void {
            Task::pass();
        }, eager: true);

        return [$before, [alive(), unstarted()]];
    }));

    expect($seen)->toBe([[$base + 1, 0], [$base + 2, 0]]);
});

it('gives the Fiber of an eager task that finished in its first leg to the next task, so the cap is never reached', function (): void {
    Loop::probe(capFile($this->base + 3), 1);
    $spawned = new Runtime()->run(static fn(): int => Scope::open(static function (Scope $scope): int {
        for ($spawned = 0; $spawned < 50; ++$spawned) {
            $scope->spawn(static fn(): int => 1, eager: true);
        }

        return $spawned;
    }));

    expect($spawned)->toBe(50)->and(alive())->toBe($this->base + 2);
});

it('throws FiberLimit from an eager spawn() at the cap before the task starts, and leaves the counts as they were', function (): void {
    $cap = $this->base + 14;
    Loop::probe(capFile($cap), 1);

    [$spawned, $limit, $before, $after] = new Runtime()->run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $ran = 0;
        $spawned = 0;
        $limit = null;
        $before = [];

        try {
            while ($spawned < 1_000) {
                $before = [alive(), unstarted(), $ran];
                $scope->spawn(static function () use (&$ran): void {
                    ++$ran;
                    Task::pass();
                }, eager: true);
                ++$spawned;
            }
        } catch (FiberLimit $limit) {
        }

        return [$spawned, $limit, $before, [alive(), unstarted(), $ran]];
    }));

    expect($spawned)->toBe(13)
        ->and($limit?->fibers)->toBe($cap)
        ->and($after)->toBe($before)
        ->and($before)->toBe([$cap, 0, 13]);
});

it('starts a task spawned eagerly by a task being torn down lazily, and runs it in place', function (): void {
    Loop::probe(capFile($this->base + 14), 1);
    $seen = new ArrayObject();

    expect(static fn() => new Runtime()->run(static function () use ($seen): void {
        try {
            Fiber::suspend();
        } finally {
            Scope::open(static function (Scope $scope) use ($seen): void {
                $tasks = [];

                for ($number = 0; $number < 3; ++$number) {
                    $tasks[] = $scope->spawn(static function () use ($seen): void {
                        $seen['ran'] = true;
                    }, eager: true);
                }

                $seen['spawned'] = unstarted();
                $seen['tasks'] = $tasks;
            });
            $seen['joined'] = unstarted();
        }
    }))->toThrow(ForeignSuspension::class)
        ->and($seen['ran'] ?? false)->toBeFalse()
        ->and(array_map(static fn(Task $task): bool => $task->done, $seen['tasks']))->toBe([true, true, true])
        ->and([$seen['spawned'], $seen['joined']])->toBe([3, 0])
        ->and(unstarted())->toBe(0)
        ->and(Scope::all(passing(13)))->toHaveCount(13);
});

it('leaves nothing ready, timed, watched or waiting to start when a run with eager tasks alive ends', function (Closure $end, ?string $thrown): void {
    $runtime = new Runtime();
    [$reader, $writer] = Pairs::sockets();
    $caught = null;

    try {
        $runtime->run(static function () use ($end, $reader, $writer): void {
            Scope::open(static function (Scope $scope) use ($end, $reader, $writer): void {
                $scope->spawn(static function (): void {
                    Task::sleep(0.05);
                }, eager: true);
                $scope->spawn(static function () use ($reader): void {
                    Io::readable($reader, 1);
                }, eager: true);
                $scope->spawn(static function (): void {
                    Task::pass();
                    Task::pass();
                }, eager: true);
                $end($writer);
            });
        });
    } catch (Throwable $caught) {
    }

    expect($caught === null ? null : $caught::class)->toBe($thrown)
        ->and(leftovers($runtime))->toBe(['ready' => 0, 'timers' => 0, 'watching' => 0, 'unstarted' => 0]);
})->with([
    'return' => [static function (mixed $writer): void {
        fwrite($writer, 'x');
    }, null],
    'exception' => [static function (): never {
        throw new DomainException('the body broke');
    }, DomainException::class],
    'teardown' => [static function (): void {
        Fiber::suspend();
    }, ForeignSuspension::class],
]);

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
