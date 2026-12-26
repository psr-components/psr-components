<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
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
