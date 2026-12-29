<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;
use PsrComponents\Async\Internal\Signalbox;
use PsrComponents\Async\Io;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Signals;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Forks;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

$unheld = !extension_loaded('pcntl') || !extension_loaded('posix');
$why = 'needs pcntl and posix to hold and send signals';
$drivers = [
    'select' => [static fn(): SelectDriver => new SelectDriver()],
    'poll' => [static fn(): PollDriver => new PollDriver()],
];

afterEach(function (): void {
    Extensions::$hidden = [];
});

it('sees within 100 ms a signal that lands after the loop looked and before it waits', function (): void {
    $timeouts = [];
    $driver = new Scripted(new SelectDriver(), [], static function (?int $nanoseconds) use (&$timeouts): void {
        if ($timeouts === []) {
            posix_kill(getmypid(), SIGUSR1);
        }

        $timeouts[] = $nanoseconds;
    });
    $began = hrtime(true);
    $signal = new Loop(null, null, 100_000_000, driver: $driver)->run(static fn(): ?int => new Signals(SIGUSR1)->wait(timeout: 5));

    expect($signal)->toBe(SIGUSR1)
        ->and($timeouts)->not->toContain(null)
        ->and(max($timeouts))->toBeLessThanOrEqual(100_000_000)
        ->and(hrtime(true) - $began)->toBeLessThan(400_000_000);
})->skip($unheld, $why);

it('answers a signal sent while it waits', function (Closure $run): void {
    [$signal, $elapsed] = $run(static function (): array {
        $signals = new Signals(SIGUSR1);

        try {
            return Scope::open(static function (Scope $scope) use ($signals): array {
                $scope->spawn(static function (): void {
                    Task::sleep(0.01);
                    posix_kill(getmypid(), SIGUSR1);
                });
                $began = hrtime(true);

                return [$signals->wait(), hrtime(true) - $began];
            }, timeout: 2);
        } finally {
            $signals->close();
        }
    });

    expect($signal)->toBe(SIGUSR1)->and($elapsed)->toBeLessThan(100_000_000);
})->with(Backends::runners())->skip($unheld, $why);

it('does not call a run whose only task waits for a signal a deadlock', function (Closure $driver): void {
    $timeouts = [];
    $scripted = new Scripted($driver(), [], static function (?int $nanoseconds) use (&$timeouts): void {
        $timeouts[] = $nanoseconds;

        if (count($timeouts) === 1) {
            posix_kill(getmypid(), SIGUSR1);
        } elseif (count($timeouts) > 20) {
            throw new RuntimeException('The signal was not seen within 20 waits.');
        }
    });
    $signal = new Loop(null, null, 100_000_000, driver: $scripted)->run(static function (): ?int {
        $signals = new Signals(SIGUSR1);

        try {
            return $signals->wait();
        } finally {
            $signals->close();
        }
    });

    expect($signal)->toBe(SIGUSR1)->and($timeouts)->toBe([Signalbox::PATIENCE]);
})->with($drivers)->skip($unheld, $why);

it('keeps a signal that arrives with nobody waiting, once per number', function (Closure $run): void {
    $seen = $run(static function (): array {
        $signals = new Signals(SIGUSR1, SIGUSR2);

        try {
            posix_kill(getmypid(), SIGUSR1);
            posix_kill(getmypid(), SIGUSR1);
            posix_kill(getmypid(), SIGUSR2);
            Task::pass();

            return [$signals->wait(timeout: 0), $signals->wait(timeout: 0), $signals->wait(timeout: 0)];
        } finally {
            $signals->close();
        }
    });
    $kept = array_slice($seen, 0, 2);
    sort($kept);

    expect($kept)->toBe([SIGUSR1, SIGUSR2])->and($seen[2])->toBeNull();
})->with(Backends::runners())->skip($unheld, $why);

it('gives a signal to every Signals holding its number', function (Closure $run): void {
    $seen = $run(static function (): array {
        $first = new Signals(SIGUSR1);
        $second = new Signals(SIGUSR1, SIGUSR2);

        try {
            return Scope::open(static function (Scope $scope) use ($first, $second): array {
                $waits = [
                    $scope->spawn(static fn(): ?int => $first->wait()),
                    $scope->spawn(static fn(): ?int => $second->wait()),
                ];
                Task::pass();
                posix_kill(getmypid(), SIGUSR1);

                return array_map(static fn(Task $wait): mixed => $wait->await(), $waits);
            }, timeout: 2);
        } finally {
            $first->close();
            $second->close();
        }
    });

    expect($seen)->toBe([SIGUSR1, SIGUSR1]);
})->with(Backends::runners())->skip($unheld, $why);

it('answers null when the timeout passes, in real time, with virtual time standing still', function (): void {
    $began = hrtime(true);
    [$seen] = Virtual::run(static function (FakeClock $clock): array {
        $signals = new Signals(SIGUSR1);

        try {
            return Scope::open(static function (Scope $scope) use ($signals, $clock): array {
                $scope->spawn(static fn() => Task::sleep(60));

                return [$signals->wait(timeout: 0.03), Virtual::elapsed($clock)];
            });
        } finally {
            $signals->close();
        }
    });

    expect($seen)->toBe([null, 0.0])->and(hrtime(true) - $began)->toBeGreaterThanOrEqual(30_000_000);
})->skip($unheld, $why);

it('never waits longer than 100 ms while one is open', function (Closure $driver): void {
    $longest = static function (bool $open) use ($driver): int {
        $timeouts = [];
        $scripted = new Scripted($driver(), [], static function (?int $nanoseconds) use (&$timeouts): void {
            $timeouts[] = $nanoseconds ?? PHP_INT_MAX;
        });
        $signals = $open ? new Signals(SIGUSR1) : null;

        try {
            new Loop(null, null, 100_000_000, driver: $scripted)->run(static fn() => Task::sleep(0.35));
        } finally {
            $signals?->close();
        }

        return max($timeouts);
    };

    expect($longest(true))->toBeLessThanOrEqual(Signalbox::PATIENCE)->and($longest(false))->toBeGreaterThan(Signalbox::PATIENCE);
})->with($drivers)->skip($unheld, $why);

it('puts back the handler that was there when the last holder closes', function (Closure $end): void {
    $original = static function (): void {};
    pcntl_signal(SIGUSR1, $original);

    try {
        $first = new Signals(SIGUSR1);
        $second = new Signals(SIGUSR1);
        $recorder = pcntl_signal_get_handler(SIGUSR1);
        $end($first);
        $between = pcntl_signal_get_handler(SIGUSR1);
        $end($second);

        expect($recorder)->not->toBe($original)
            ->and($between)->toBe($recorder)
            ->and(pcntl_signal_get_handler(SIGUSR1))->toBe($original)
            ->and(Signalbox::$open)->toBe(0);
    } finally {
        pcntl_signal(SIGUSR1, SIG_DFL);
    }
})->with([
    'closed' => [static function (?Signals &$signals): void {
        $signals?->close();
    }],
    'collected' => [static function (?Signals &$signals): void {
        $signals = null;
    }],
])->skip($unheld, $why);

it('wakes a waiter with null when it is closed, and answers null afterwards', function (Closure $run): void {
    $seen = $run(static function (): array {
        $signals = new Signals(SIGUSR1);

        return Scope::open(static function (Scope $scope) use ($signals): array {
            $wait = $scope->spawn(static fn(): ?int => $signals->wait());
            Task::pass();
            $signals->close();
            $woken = $wait->await();
            $began = hrtime(true);

            return [$woken, $signals->wait(timeout: 5), $signals->wait(), hrtime(true) - $began < 50_000_000];
        }, timeout: 2);
    });

    expect($seen)->toBe([null, null, null, true]);
})->with(Backends::runners())->skip($unheld, $why);

it('answers null at once when a handler of the program\'s own, run while it looks for signals, closes it', function (Closure $run): void {
    $signals = new Signals(SIGUSR1);
    $previous = pcntl_signal_get_handler(SIGUSR2);
    $async = pcntl_async_signals(false);
    pcntl_signal(SIGUSR2, static function () use ($signals): void {
        $signals->close();
    });

    try {
        $seen = $run(static function () use ($signals): array {
            try {
                return Scope::open(static function () use ($signals): array {
                    posix_kill(getmypid(), SIGUSR2);

                    return [$signals->wait(), 'answered'];
                }, timeout: 0.5);
            } catch (TimedOut) {
                return [null, 'still waiting when the scope around it timed out'];
            }
        });
    } finally {
        pcntl_signal(SIGUSR2, $previous);
        pcntl_async_signals($async);
        $signals->close();
    }

    expect($seen)->toBe([null, 'answered'])->and(Signalbox::$open)->toBe(0);
})->with(Backends::runners())->skip($unheld, $why);

it('does not touch pcntl_async_signals()', function (bool $async): void {
    $before = pcntl_async_signals($async);

    try {
        $signals = new Signals(SIGUSR1);

        try {
            posix_kill(getmypid(), SIGUSR1);
            $seen = $signals->wait(timeout: 1);
        } finally {
            $signals->close();
        }

        expect($seen)->toBe(SIGUSR1)->and(pcntl_async_signals())->toBe($async);
    } finally {
        pcntl_async_signals($before);
    }
})->with(['off' => [false], 'on' => [true]])->skip($unheld, $why);

it('refuses no signals, a repeated signal, and a signal no process may catch, holding nothing', function (array $named): void {
    $signals = array_map(static fn(int|string $signal): int => is_int($signal) ? $signal : (int) constant($signal), $named);
    $open = Signalbox::$open;
    $handler = pcntl_signal_get_handler(SIGUSR1);

    expect(static fn(): Signals => new Signals(...$signals))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('signals');
    });
    expect(Signalbox::$open)->toBe($open)->and(pcntl_signal_get_handler(SIGUSR1))->toBe($handler);
})->with([
    'none' => [[]],
    'repeated' => [['SIGUSR1', 'SIGUSR2', 'SIGUSR1']],
    'SIGKILL' => [['SIGUSR1', 'SIGKILL']],
    'SIGSTOP' => [['SIGUSR1', 'SIGSTOP']],
    'zero' => [['SIGUSR1', 0]],
    'out of range' => [['SIGUSR1', 999]],
    'past the standard signals' => [['SIGUSR1', 32]],
])->skip($unheld, $why);

it('says which extension is missing', function (): void {
    Extensions::$hidden = ['pcntl'];

    expect(static fn(): Signals => new Signals(10))->toThrow(static function (MissingExtension $error): void {
        expect($error->extension)->toBe('pcntl');
    });
});

it('works outside a runtime', function (): void {
    $signals = new Signals(SIGUSR1);
    $parent = getmypid();
    $pid = -1;

    try {
        $pid = pcntl_fork();

        if ($pid === 0) {
            usleep(10_000);
            posix_kill($parent, SIGUSR1);
            posix_kill(posix_getpid(), SIGKILL);
        }

        $seen = $signals->wait(timeout: 2);
    } finally {
        if ($pid > 0) {
            Forks::reap($pid);
        }

        $signals->close();
    }

    expect($seen)->toBe(SIGUSR1);
})->skip($unheld || !function_exists('pcntl_fork'), 'needs pcntl and posix to fork and send a signal');

it('hands no warning to an application handler when a signal interrupts the wait of the driver', function (Closure $run, Closure $handler): void {
    $signals = new Signals(SIGUSR1);
    [$near, $far] = Pairs::sockets();
    $seen = [];
    $parent = getmypid();
    $pid = -1;
    set_error_handler($handler($seen));

    try {
        $pid = pcntl_fork();

        if ($pid === 0) {
            usleep(50_000);
            posix_kill($parent, SIGUSR1);
            posix_kill(posix_getpid(), SIGKILL);
        }

        $signal = $run(static fn(): ?int => Scope::open(static function (Scope $scope) use ($signals, $near): ?int {
            $scope->spawn(static fn(): bool => Io::readable($near, 2));
            $signal = $signals->wait(timeout: 2);
            $scope->cancel();

            return $signal;
        }, timeout: 3));
    } finally {
        restore_error_handler();

        if ($pid > 0) {
            Forks::reap($pid);
        }

        $signals->close();
    }

    expect($signal)->toBe(SIGUSR1)->and($seen)->toBe([]);
})->with(Backends::runners())->with([
    'a handler that returns true' => [static fn(array &$seen): Closure => static function (int $level, string $message) use (&$seen): bool {
        $seen[] = $message;

        return true;
    }],
    'a handler that throws' => [static fn(array &$seen): Closure => static function (int $level, string $message) use (&$seen): never {
        $seen[] = $message;

        throw new ErrorException($message, 0, $level);
    }],
])->skip($unheld || !function_exists('pcntl_fork'), 'needs pcntl and posix to fork and send a signal');

it('changes nothing in the wait of the driver while no Signals is open', function (Closure $driver): void {
    $mine = static fn(): bool => false;
    $timeouts = [];
    $handlers = [];
    $scripted = new Scripted($driver(), [], static function (?int $nanoseconds) use (&$timeouts, &$handlers): void {
        $timeouts[] = $nanoseconds;
        $handlers[] = set_error_handler(null);
        restore_error_handler();
    });
    set_error_handler($mine);

    try {
        new Loop(null, null, 100_000_000, driver: $scripted)->run(static fn() => Task::sleep(0.15));
    } finally {
        restore_error_handler();
    }

    expect(Signalbox::$open)->toBe(0)
        ->and($timeouts)->not->toBe([])->not->toContain(null)
        ->and(max($timeouts))->toBeGreaterThan(Signalbox::PATIENCE)
        ->and(array_unique(array_map(static fn(mixed $handler): bool => $handler === $mine, $handlers)))->toBe([true]);
})->with($drivers)->skip($unheld, $why);
