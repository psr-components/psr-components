<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Attempts;
use PsrComponents\Async\Internal\Endpoint;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Socket;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\ScriptedOperations;

it('starts the second attempt 250 ms after a first that does not answer', function (Closure $run): void {
    $seen = $run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $waits = count(Scripted::$waits);
        $began = hrtime(true);
        $connection = Tcp::connect(['192.0.2.1', '127.0.0.1'], (int) $listener->port, timeout: 5);

        return [(hrtime(true) - $began) / 1_000_000, $connection->remote === $listener->local, Scripted::$waits[$waits] ?? null];
    });

    expect($seen[0])->toBeGreaterThanOrEqual(250.0)->toBeLessThan(2_500.0)
        ->and($seen[1])->toBeTrue()
        ->and($seen[2])->toBeGreaterThanOrEqual(200_000_000)->toBeLessThanOrEqual(250_000_000);
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it('tries the next address at once when the one before fails', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $via = new ScriptedOperations(new StreamOperations(), ['192.0.2.2' => Scripted::refuses('refused')]);
        $began = hrtime(true);
        $socket = Attempts::race($via, Scripted::endpoints((int) $listener->port, '192.0.2.2', '127.0.0.1'), null, 5_000_000_000);
        $seen = [(hrtime(true) - $began) / 1_000_000, $socket?->remote === $listener->local, $via->dialled];
        $socket?->close();
        $listener->close();

        return $seen;
    }, timeout: 2));

    expect($seen[0])->toBeLessThan(500.0)
        ->and($seen[1])->toBeTrue()
        ->and($seen[2])->toBe(['192.0.2.2', '127.0.0.1']);
})->with(Backends::runners());

it('tries addresses in the order given', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $via = new ScriptedOperations(new StreamOperations(), ['192.0.2.4' => Scripted::after(0.005, '127.0.0.1'), '192.0.2.1' => Scripted::dead()]);
        $socket = Attempts::race($via, Scripted::endpoints((int) $listener->port, '192.0.2.4', '192.0.2.1'), null, 5_000_000_000);
        $seen = [$socket?->remote === $listener->local, $via->dialled];
        $socket?->close();
        $listener->close();

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([true, ['192.0.2.4']]);
})->with(Backends::runners());

it('lets a later attempt win, and closes the earlier one', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $via = new ScriptedOperations(new StreamOperations(), ['192.0.2.4' => Scripted::after(5, '127.0.0.1')]);
        $began = hrtime(true);
        $socket = Attempts::race($via, Scripted::endpoints((int) $listener->port, '192.0.2.4', '127.0.0.1'), null, 200_000_000);
        $elapsed = (hrtime(true) - $began) / 1_000_000;
        $first = $listener->accept(timeout: 0.1);
        $second = $listener->accept(timeout: 0.1);
        $seen = [$elapsed, $socket?->remote === $listener->local, $first?->remote === $socket?->local, $second];
        $socket?->close();
        $listener->close();

        return $seen;
    }, timeout: 4));

    expect($seen[0])->toBeGreaterThanOrEqual(200.0)->toBeLessThan(2_500.0)
        ->and(array_slice($seen, 1))->toBe([true, true, null]);
})->with(Backends::runners());

it('closes a connection that lands after another has won', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $gate = new Condition();
        $made = [];
        $first = static function () use ($gate, &$made): Socket {
            $gate->wait();
            $socket = Scripted::instant()();

            return $made[] = $socket;
        };
        $second = static function () use ($gate): Socket {
            $gate->wake();

            return Scripted::instant()();
        };
        $via = new ScriptedOperations(new StreamOperations(), ['192.0.2.6' => $first, '192.0.2.7' => $second]);
        $won = Attempts::race($via, Scripted::endpoints(80, '192.0.2.6', '192.0.2.7'), null, 20_000_000);

        return [count($made), ($made[0] ?? null)?->closed, $won?->closed, $won === ($made[0] ?? null)];
    }, timeout: 2));

    expect($seen)->toBe([1, true, false, false]);
})->with(Backends::runners());

it('carries what every address answered when all fail', function (Closure $run): void {
    $run(static fn(): mixed => Scope::open(static function (): void {
        $via = new ScriptedOperations(new StreamOperations(), ['192.0.2.2' => Scripted::refuses('a'), '192.0.2.3' => Scripted::refuses('b')]);

        expect(static fn(): ?Socket => Attempts::race($via, Scripted::endpoints(443, '192.0.2.2', '192.0.2.3'), null, 20_000_000))
            ->toThrow(static function (ConnectFailed $failed): void {
                expect($failed->port)->toBe(443)->and($failed->answers)->toBe(['192.0.2.2' => 'a', '192.0.2.3' => 'b']);
            });
    }, timeout: 2));
})->with(Backends::runners());

it('tries a repeated address again', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $via = new ScriptedOperations(new StreamOperations(), ['192.0.2.2' => Scripted::refuses('a')]);

        try {
            Attempts::race($via, Scripted::endpoints(443, '192.0.2.2', '192.0.2.2'), null, 20_000_000);
        } catch (ConnectFailed $failed) {
            return [$via->dialled, $failed->answers];
        }

        return [$via->dialled, null];
    }, timeout: 2));

    expect($seen)->toBe([['192.0.2.2', '192.0.2.2'], ['192.0.2.2' => 'a']]);
})->with(Backends::runners());

it('answers null at the deadline and ends every attempt', function (Closure $run): void {
    $seen = $run(static function (): array {
        $cancelled = 0;
        $via = new ScriptedOperations(new StreamOperations(), [
            '192.0.2.1' => Scripted::noting(Scripted::dead(), $cancelled),
            '192.0.2.5' => Scripted::noting(Scripted::dead(), $cancelled),
        ]);
        $began = hrtime(true);
        $socket = Scope::open(static fn(): Socket|array => Attempts::race($via, Scripted::endpoints(80, '192.0.2.1', '192.0.2.5'), hrtime(true) + 300_000_000, 10_000_000), timeout: 5);
        $elapsed = hrtime(true) - $began;
        $waits = count(Scripted::$waits);

        try {
            Tcp::connect(['192.0.2.1', '192.0.2.5'], 80, timeout: 0.05);
            $timedOut = null;
        } catch (TimedOut $error) {
            $timedOut = [$error->operation, $error->seconds, $error->answers];
        }

        return [$socket, $cancelled, $via->dialled, $elapsed, $timedOut, Scripted::$waits[$waits] ?? null];
    });

    expect(array_slice($seen, 0, 3))->toBe([['192.0.2.1' => null, '192.0.2.5' => null], 2, ['192.0.2.1', '192.0.2.5']])
        ->and($seen[3])->toBeGreaterThanOrEqual(300_000_000)->toBeLessThan(3_000_000_000)
        ->and($seen[4])->toBe(['connect', 0.05, ['192.0.2.1' => null]])
        ->and($seen[5])->toBeGreaterThan(0)->toBeLessThanOrEqual(50_000_000);
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead(), '192.0.2.5' => Scripted::dead()]));

it('carries the answer of each address tried when a connect of 0.1 s times out, null for one still connecting, and leaves out one the 250 ms stagger never reached', function (Closure $run): void {
    $seen = $run(static function (): array {
        try {
            Tcp::connect(['192.0.2.2', '192.0.2.1', '192.0.2.5'], 80, timeout: 0.1);
        } catch (TimedOut $error) {
            return [$error->operation, $error->answers];
        }

        return ['connected'];
    });

    expect($seen)->toBe(['connect', ['192.0.2.2' => 'Connection refused', '192.0.2.1' => null]]);
})->with(Scripted::runners(['192.0.2.2' => Scripted::refuses('Connection refused'), '192.0.2.1' => Scripted::dead(), '192.0.2.5' => Scripted::dead()]));

it('with timeout: 0, carries every address, null for each still connecting', function (Closure $run): void {
    $seen = $run(static function (): array {
        try {
            Tcp::connect(['192.0.2.1', '192.0.2.5'], 80, timeout: 0);
        } catch (TimedOut $error) {
            return [$error->operation, $error->answers];
        }

        return ['connected'];
    });

    expect($seen)->toBe(['connect', ['192.0.2.1' => null, '192.0.2.5' => null]]);
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead(), '192.0.2.5' => Scripted::dead()]));

it('keeps one key for an address listed twice when the time runs out, in its first place, with the answer of its later attempt', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $tries = 0;
        $twice = static function (Strand $strand, Endpoint $to, ?int $until) use (&$tries): ?Socket {
            return ++$tries === 1 ? Scripted::refuses('refused')($strand, $to) : Scripted::dead()($strand, $to, $until);
        };
        $via = new ScriptedOperations(new StreamOperations(), ['192.0.2.2' => $twice, '192.0.2.1' => Scripted::dead()]);
        $outcome = Attempts::race($via, Scripted::endpoints(80, '192.0.2.2', '192.0.2.1', '192.0.2.2'), hrtime(true) + 300_000_000, 10_000_000);

        return [$outcome, $via->dialled];
    }, timeout: 5));

    expect($seen)->toBe([['192.0.2.2' => null, '192.0.2.1' => null], ['192.0.2.2', '192.0.2.1', '192.0.2.2']]);
})->with(Backends::runners());

it('ends every attempt when it is cancelled', function (Closure $run): void {
    $seen = $run(static function (): array {
        $cancelled = 0;
        gc_collect_cycles();
        $open = count(get_resources('stream'));
        $via = new ScriptedOperations(new StreamOperations(), [
            '192.0.2.1' => Scripted::noting(Scripted::dead(), $cancelled),
            '192.0.2.5' => Scripted::noting(Scripted::dead(), $cancelled),
        ]);
        $outcome = Scope::open(static function (Scope $scope) use ($via): string {
            $race = $scope->spawn(static fn(): ?Socket => Attempts::race($via, Scripted::endpoints(80, '192.0.2.1', '192.0.2.5'), null, 20_000_000));
            for ($waits = 0; count($via->dialled) < 2 && $waits < 200; ++$waits) {
                Task::sleep(0.005);
            }

            $race->cancel();

            try {
                $race->await();
            } catch (Cancelled) {
                return 'cancelled';
            }

            return 'finished';
        }, timeout: 2);

        return [$outcome, $cancelled, $via->dialled, count(get_resources('stream')) === $open];
    });

    expect($seen)->toBe(['cancelled', 2, ['192.0.2.1', '192.0.2.5'], true]);
})->with(Backends::runners());

it('closes the winner at once, not when it is collected, when the race is cancelled after an attempt has won', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        $race = null;
        $via = new ScriptedOperations(new StreamOperations(), [
            '192.0.2.6' => static function () use ($near, &$race): Socket {
                $race?->cancel();

                return new StreamOperations()->adopt($near);
            },
            '192.0.2.1' => Scripted::dead(),
        ]);
        unset($near);
        gc_disable();

        try {
            $outcome = Scope::open(static function (Scope $scope) use ($via, &$race): string {
                $race = $scope->spawn(static fn(): ?Socket => Attempts::race($via, Scripted::endpoints(80, '192.0.2.6', '192.0.2.1'), null, 20_000_000));

                try {
                    $race->await();
                } catch (Cancelled) {
                    return 'cancelled';
                }

                return 'finished';
            }, timeout: 2);
            stream_set_blocking($far, false);

            return [$outcome, $via->dialled, fread($far, 1), feof($far)];
        } finally {
            gc_enable();
        }
    });

    expect($seen)->toBe(['cancelled', ['192.0.2.6'], '', true]);
})->with(Backends::runners());

it('does not wait for the stagger with a timeout of 0', function (Closure $run): void {
    $seen = $run(static fn(): mixed => Scope::open(static function (Scope $scope): array {
        $runs = 0;
        $done = false;
        $scope->spawn(static function () use (&$runs, &$done): void {
            while (!$done) {
                ++$runs;
                Task::pass();
            }
        });

        try {
            Tcp::connect(['192.0.2.1', '192.0.2.5'], 80, timeout: 0);
            $seen = ['connected'];
        } catch (TimedOut $timedOut) {
            $seen = [$timedOut->operation, $timedOut->seconds];
        }

        $operations = Loop::strand()?->loop->operations();
        $seen[] = $operations instanceof ScriptedOperations ? $operations->dialled : null;
        $seen[] = $runs;
        $done = true;

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe(['connect', 0.0, ['192.0.2.1', '192.0.2.5'], 0]);
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead(), '192.0.2.5' => Scripted::dead()]));

it('answers the first connection made at once with a timeout of 0, or every refusal', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $via = new ScriptedOperations(new StreamOperations(), [
            '192.0.2.1' => Scripted::dead(),
            '192.0.2.2' => Scripted::refuses('a'),
            '192.0.2.3' => Scripted::refuses('b'),
            '192.0.2.6' => Scripted::instant(),
        ]);
        $socket = Attempts::race($via, Scripted::endpoints(80, '192.0.2.2', '192.0.2.6', '192.0.2.1'), 0);
        $seen = [$socket instanceof Socket, $via->dialled];

        try {
            Attempts::race($via, Scripted::endpoints(80, '192.0.2.2', '192.0.2.3'), 0);
        } catch (ConnectFailed $failed) {
            $seen[] = $failed->answers;
        }

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([true, ['192.0.2.2', '192.0.2.6'], ['192.0.2.2' => 'a', '192.0.2.3' => 'b']]);
})->with(Backends::runners());

it('races the two families for real', function (Closure $run): void {
    $probe = @stream_socket_server('tcp://[::1]:0');

    if ($probe === false) {
        $this->markTestSkipped('cannot listen on ::1');
    }

    fclose($probe);
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $began = hrtime(true);
        $socket = Attempts::race(new StreamOperations(), Scripted::endpoints((int) $listener->port, '::1', '127.0.0.1'), null, 5_000_000_000);
        $seen = [(hrtime(true) - $began) / 1_000_000, $socket?->remote === $listener->local];
        $socket?->close();
        $listener->close();

        return $seen;
    }, timeout: 2));

    expect($seen[0])->toBeLessThan(500.0)->and($seen[1])->toBeTrue();
})->with(Backends::runners());

it('refuses an empty list and a list with a host name in it, before any attempt', function (array $addresses, Closure $run): void {
    $seen = $run(static function () use ($addresses): array {
        try {
            Tcp::connect($addresses, 80, timeout: 1);
            $seen = ['connected'];
        } catch (InvalidOption $error) {
            $seen = [$error->option];
        }

        $operations = Loop::strand()?->loop->operations();
        $seen[] = $operations instanceof ScriptedOperations ? $operations->dialled : null;

        return $seen;
    });

    expect($seen)->toBe(['address', []]);
})->with([
    'an empty list' => [[]],
    'a host name' => [['127.0.0.1', 'localhost']],
    'a member that is an int' => [['127.0.0.1', 1]],
    'a member that is null' => [['127.0.0.1', null]],
    'a member that is a list' => [['127.0.0.1', ['::1']]],
])->with(Scripted::runners());

it('connects through a keyed or gapped list as through the same addresses in order, with no warning', function (array $addresses, Closure $run): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $seen = $run(static fn(): array => Scope::open(static function () use ($addresses): array {
            $listener = Tcp::listen('127.0.0.1', 0);
            $client = Tcp::connect($addresses, (int) $listener->port, timeout: 1);
            $operations = Loop::strand()?->loop->operations();
            $seen = [$client->remote === $listener->local, $operations instanceof ScriptedOperations ? $operations->dialled : null];
            $client->close();
            $listener->close();

            return $seen;
        }, timeout: 2));
    } finally {
        restore_error_handler();
    }

    expect($seen)->toBe([true, array_values($addresses)])->and($warnings)->toBe([]);
})->with([
    'string keys' => [['first' => '192.0.2.2', 'second' => '127.0.0.1']],
    'a gap left by array_unique' => [array_unique(['192.0.2.2', '192.0.2.2', '127.0.0.1'])],
    'one address under key 1' => [[1 => '127.0.0.1']],
])->with(Scripted::runners(['192.0.2.2' => Scripted::refuses('refused')]));
