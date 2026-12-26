<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Records;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

it('returns the values under the keys of the input, in its order', function (): void {
    [$values, $clock] = Virtual::run(static fn(): array => Scope::all([
        'slow' => static function (): string {
            Task::sleep(3);

            return 'a';
        },
        'fast' => static function (): string {
            Task::sleep(1);

            return 'b';
        },
    ]));

    expect($values)->toBe(['slow' => 'a', 'fast' => 'b'])->and(Virtual::elapsed($clock))->toBe(3.0);
});

it('runs at most the limit at once and pulls a generator as slots free', function (): void {
    $pulled = 0;
    $pulledWhenStarted = [];
    $running = 0;
    $most = 0;
    $work = (static function () use (&$pulled, &$pulledWhenStarted, &$running, &$most): Generator {
        for ($i = 0; $i < 5; ++$i) {
            ++$pulled;

            yield static function () use (&$pulled, &$pulledWhenStarted, &$running, &$most, $i): int {
                $pulledWhenStarted[] = $pulled;
                $most = max($most, ++$running);
                Task::sleep(1);
                --$running;

                return $i;
            };
        }
    })();
    [$values, $clock] = Virtual::run(static fn(): array => Scope::all($work, limit: 2));

    expect($values)->toBe([0, 1, 2, 3, 4])->and($most)->toBe(2)->and(Virtual::elapsed($clock))->toBe(3.0)
        ->and($pulledWhenStarted)->toBe([2, 2, 4, 4, 5]);
});

it('fails fast and unwinds what it started', function (): void {
    $boom = new DomainException('boom');
    $log = [];
    $caught = null;

    try {
        Virtual::run(static function () use ($boom, &$log): void {
            Scope::all([
                static function () use (&$log): void {
                    try {
                        Task::sleep(10);
                    } finally {
                        $log[] = 'unwound';
                    }
                },
                static function () use ($boom): never {
                    Task::sleep(1);

                    throw $boom;
                },
            ]);
        });
    } catch (DomainException $caught) {
    }

    expect($caught)->toBe($boom)->and($log)->toBe(['unwound']);
});

it('fails fast while it waits for a free slot', function (): void {
    $boom = new DomainException('boom');
    $log = [];
    $pulled = 0;
    $clock = new FakeClock('2026-01-01 00:00:00');
    $work = (static function () use ($boom, &$log, &$pulled): Generator {
        ++$pulled;

        yield static function () use (&$log): void {
            try {
                Task::sleep(10);
            } finally {
                $log[] = 'unwound';
            }
        };
        ++$pulled;

        yield static function () use ($boom): never {
            Task::sleep(1);

            throw $boom;
        };
        ++$pulled;

        yield static fn(): int => 3;
    })();

    expect(static fn() => new Runtime($clock)->run(static fn(): array => Scope::all($work, limit: 2)))->toThrow($boom)
        ->and($log)->toBe(['unwound'])->and($pulled)->toBe(2)->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('races: the first to finish wins and the rest are cancelled', function (): void {
    $log = [];
    [$value, $clock] = Virtual::run(static function () use (&$log): string {
        return Scope::race([
            static function () use (&$log): string {
                try {
                    Task::sleep(5);

                    return 'slow';
                } finally {
                    $log[] = 'slow unwound';
                }
            },
            static function (): string {
                Task::sleep(1);

                return 'fast';
            },
        ]);
    });

    expect($value)->toBe('fast')->and($log)->toBe(['slow unwound'])->and(Virtual::elapsed($clock))->toBe(1.0);
});

it('never runs the rest of a race once one has won', function (): void {
    $ran = [];
    $value = Scope::race([
        static fn(): string => 'first',
        static function () use (&$ran): string {
            $ran[] = 'second';

            return 'second';
        },
    ]);

    expect($value)->toBe('first')->and($ran)->toBe([]);
});

it('stops pulling a race once one has won', function (): void {
    $log = [];
    $work = (static function () use (&$log): Generator {
        yield static fn(): string => 'first';

        try {
            Task::sleep(5);
        } finally {
            $log[] = 'generator unwound';
        }

        yield static fn(): string => 'never pulled';
    })();
    [$value, $clock] = Virtual::run(static fn(): string => Scope::race($work));

    expect($value)->toBe('first')->and($log)->toBe(['generator unwound'])->and(Virtual::elapsed($clock))->toBe(0.0);
});

it('throws TimedOut from all() and race() when the timeout of the scope around them passes', function (Closure $group): void {
    $log = [];
    $work = [
        static function () use (&$log): void {
            try {
                Task::sleep(5);
            } finally {
                $log[] = 'unwound';
            }
        },
    ];
    [$timedOut, $clock] = Virtual::run(static function () use ($group, $work): bool {
        try {
            Scope::open(static fn(): mixed => $group($work), timeout: 1);
        } catch (TimedOut) {
            return true;
        }

        return false;
    });

    expect($timedOut)->toBeTrue()->and($log)->toBe(['unwound'])->and(Virtual::elapsed($clock))->toBe(1.0);
})->with([
    'all' => [static fn(array $work): array => Scope::all($work)],
    'race' => [static fn(array $work): mixed => Scope::race($work)],
]);

it('throws Cancelled from all() and race() in a task cancelled while they wait', function (Closure $group): void {
    $log = [];
    Virtual::scope(static function (Scope $scope) use ($group, &$log): void {
        $task = $scope->spawn(static function () use ($group, &$log): void {
            try {
                $group([static fn() => Task::sleep(5)]);
            } catch (Cancelled $cancelled) {
                $log[] = 'cancelled';

                throw $cancelled;
            }
        });
        Task::sleep(1);
        $task->cancel();
    });

    expect($log)->toBe(['cancelled']);
})->with([
    'all' => [static fn(array $work): array => Scope::all($work)],
    'all with a limit' => [static fn(array $work): array => Scope::all($work, limit: 1)],
    'race' => [static fn(array $work): mixed => Scope::race($work)],
    'race while it pulls' => [static fn(array $work): mixed => Scope::race((static function () use ($work): Generator {
        Task::sleep(5);

        yield from $work;
    })())],
]);

it('unwinds what it started when the work is not usable', function (Closure $tail, string $thrown): void {
    $log = [];
    $work = (static function () use (&$log, $tail): Generator {
        yield static function () use (&$log): void {
            try {
                Task::sleep(5);
            } finally {
                $log[] = 'first unwound';
            }
        };

        yield static fn() => Task::sleep(1);

        yield from $tail();
    })();
    $clock = new FakeClock('2026-01-01 00:00:00');
    $caught = null;

    try {
        new Runtime($clock)->run(static fn(): array => Scope::all($work, limit: 2));
    } catch (Throwable $caught) {
    }

    expect($caught)->toBeInstanceOf($thrown)->and($log)->toBe(['first unwound'])->and(Virtual::elapsed($clock))->toBe(1.0);

    if ($caught instanceof InvalidOption) {
        expect($caught->option)->toBe('work')->and($caught->getMessage())->toContain('position 2');
    }
})->with([
    'an item that is not a closure' => [static function (): Generator {
        yield 'strlen';
    }, InvalidOption::class],
    'a key that is not an int or a string' => [static function (): Generator {
        yield new stdClass() => static fn(): int => 1;
    }, InvalidOption::class],
    'a generator that throws' => [static function (): Generator {
        yield from [];

        throw new DomainException('generator failed');
    }, DomainException::class],
]);

it('rejects an item a race cannot use', function (): void {
    try {
        Scope::race([static fn(): int => 1, 'strlen']);
    } catch (InvalidOption $exception) {
        expect($exception->option)->toBe('work')->and($exception->getMessage())->toContain('position 1');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
});

it('races work under any keys', function (): void {
    $work = (static function (): Generator {
        yield new stdClass() => static function (): string {
            Task::sleep(2);

            return 'object key';
        };

        yield 1.5 => static function (): string {
            Task::sleep(1);

            return 'float key';
        };
    })();
    [$value] = Virtual::run(static fn(): string => Scope::race($work));

    expect($value)->toBe('float key');
});

it('keeps the first finisher of a race final when a loser throws while it unwinds', function (bool $winnerFails, bool $logs): void {
    $records = new Records();
    $boom = new DomainException('winner failed');
    $loser = new LogicException('loser finally');
    $outcome = null;

    try {
        [$outcome] = Virtual::run(static fn(): string => Scope::race([
            static function () use ($loser): string {
                try {
                    Task::sleep(5);
                } finally {
                    throw $loser;
                }
            },
            static function () use ($boom, $winnerFails): string {
                Task::sleep(1);

                if ($winnerFails) {
                    throw $boom;
                }

                return 'winner';
            },
        ]), $logs ? $records : null);
    } catch (DomainException $outcome) {
    }

    expect($outcome)->toBe($winnerFails ? $boom : 'winner')
        ->and(array_map(static fn(array $record): array => [$record['level'], $record['message'], $record['context']['exception'] ?? null], $records->warnings()))
        ->toBe($logs ? [['warning', 'A scope dropped {class} while it unwound: {message}', $loser]] : []);
})->with([
    'a value wins, with a logger' => [false, true],
    'a value wins, without a logger' => [false, false],
    'a failure wins, with a logger' => [true, true],
    'a failure wins, without a logger' => [true, false],
]);

it('returns an empty array for no work', function (): void {
    expect(Scope::all([]))->toBe([]);
});

it('returns a list for a list', function (): void {
    expect(Scope::all([static fn(): int => 1, static fn(): int => 2, static fn(): int => 3]))->toBe([1, 2, 3]);
});

it('keeps the last value of a repeated key, where the key first appeared', function (): void {
    $work = (static function (): Generator {
        yield 'a' => static fn(): int => 1;

        yield 'b' => static fn(): int => 2;

        yield 'a' => static fn(): int => 3;
    })();

    expect(Scope::all($work))->toBe(['a' => 3, 'b' => 2]);
});

it('runs all() and race() with no runtime', function (): void {
    expect(Scope::all(['x' => static fn(): int => 1]))->toBe(['x' => 1])
        ->and(Scope::race([static fn(): string => 'won']))->toBe('won');
});

it('rejects a limit below 1', function (int $limit): void {
    try {
        Scope::all([static fn(): int => 1], limit: $limit);
    } catch (InvalidOption $exception) {
        expect($exception->option)->toBe('limit');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
})->with([0, -1]);

it('rejects a race of nothing', function (): void {
    try {
        Scope::race([]);
    } catch (InvalidOption $exception) {
        expect($exception->option)->toBe('work');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
});

it('rethrows the failure that finishes a race first', function (): void {
    $boom = new DomainException('boom');

    expect(static fn() => Virtual::run(static fn(): mixed => Scope::race([
        static function (): string {
            Task::sleep(2);

            return 'slow';
        },
        static function () use ($boom): never {
            Task::sleep(1);

            throw $boom;
        },
    ])))->toThrow($boom);
});
