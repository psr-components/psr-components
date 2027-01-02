<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Listener;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Busy;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Readability;
use PsrComponents\Async\Tests\Support\Tls;
use PsrComponents\Async\Tests\Support\Watched;

it('ends an accept that was waiting when another task closes the listener', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        $listener = Tcp::listen('127.0.0.1', 0);
        Scope::open(static function (Scope $scope) use ($listener, &$seen): void {
            $scope->spawn(static function () use ($listener, &$seen): void {
                try {
                    $listener->accept();
                } catch (SocketClosed) {
                    $seen[] = 'accept';
                }
            });
            Task::pass();
            $listener->close();
        });
        $seen[] = Watched::count();
        expect(static fn() => $listener->accept(timeout: 0))->toThrow(SocketClosed::class);
    });

    expect($seen)->toBe(['accept', 0]);
})->with(Backends::runners());

it('throws ListenFailed when the process is out of descriptors, and accepts again once some are free', function (Closure $run, bool $handled): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : POSIX_RLIMIT_INFINITY;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : POSIX_RLIMIT_INFINITY;
    $files = [];
    $seen = [];

    try {
        $run(static function () use (&$files, &$seen, $hard, $handled): void {
            class_exists(ListenFailed::class);
            class_exists(Handled::class);
            $listener = Tcp::listen('127.0.0.1', 0);
            $first = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
            posix_setrlimit(POSIX_RLIMIT_NOFILE, count((array) scandir('/dev/fd')) + 16, $hard);

            while (($file = @fopen(__FILE__, 'r')) !== false) {
                $files[] = $file;
            }

            $attempt = static function () use (&$files, &$seen, $listener, $first): void {
                try {
                    $listener->accept(timeout: 1);
                } catch (ListenFailed $failed) {
                    $seen[] = [$failed->address === $listener->local, str_contains($failed->getMessage(), 'descriptors')];
                }

                array_map(fclose(...), $files);
                $files = [];
                $second = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
                $seen[] = $listener->accept(timeout: 1) instanceof Connection;
                $first->close();
                $second->close();
                $listener->close();
            };
            $seen[] = $handled ? Handled::warnings($attempt)[1] : $attempt() ?? [];
        });
    } finally {
        array_map(fclose(...), $files);
        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }

    expect($seen)->toBe([[true, true], true, []]);
})->with(Backends::runners())->with(['without an application handler' => [false], 'under an application handler that returns true' => [true]])->skip(!function_exists('posix_setrlimit'), 'cannot lower the descriptor limit');

it('paces its tries when an accept fails with an answer it does not know and the listener stays readable, as when the system keeps a connection it will not hand over: 128 tries in a row, then a pause of 1 ms that doubles before each try after, up to 50 ms', function (Closure $run): void {
    $seen = $run(static function (): array {
        [$near, $far] = Pairs::sockets();
        fwrite($far, 'x');
        $via = new StreamOperations();
        $listener = new Listener($via->adopt($near), $via);
        $asked = Readability::$asked;
        $began = hrtime(true);
        $accepted = $listener->accept(timeout: 2);
        $waited = hrtime(true) - $began;
        $asked = Readability::$asked - $asked;
        $pauses = Readability::$pauses;
        $listener->close();
        fclose($far);

        return [$accepted, $waited >= 2_000_000_000, $waited < 4_000_000_000, array_slice($pauses, 0, 8), \count($pauses) <= 46, \in_array($asked - \count($pauses), [130, 131], true)];
    });

    expect($seen)->toBe([null, true, true, [1, 2, 4, 8, 16, 32, 50, 50], true, true]);
})->with(Readability::asTheSystemSays());

it('tries again at once while fewer than 129 tries in a row take nothing from a listener that is readable each time, pauses from the 129th, and starts over after one look that finds it not readable', function (Closure $run, array $script, array $pauses): void {
    $seen = $run(static fn(): array => Scope::open(static function () use ($script, $pauses): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $asked = Readability::$asked;
        Readability::$script = $script;
        $nothing = $listener->accept(timeout: 0.1 + 0.1 * \count($pauses));
        $seen = [$nothing, \count(Readability::$script), Readability::$asked - $asked, Readability::$pauses];
        $raw = Tls::dial((int) $listener->port);
        $seen[] = $listener->accept(timeout: 1) instanceof Connection;
        $listener->close();
        fclose($raw);

        return $seen;
    }, timeout: 3));

    expect($seen)->toBe([null, 0, \count($script) + 3, $pauses, true]);
})->with(Readability::asTheSystemSays())->with([
    '128 tries in a row' => [array_fill(0, 129, true), []],
    '130 tries in a row' => [array_fill(0, 131, true), [1, 2]],
    '130 tries in a row, a look that finds nothing, and 130 more' => [[...array_fill(0, 131, true), false, ...array_fill(0, 131, true)], [1, 2, 1, 2]],
]);

it('answers null when its timeout passes, without trying 128 times first, an accept that takes nothing from a listener that stays readable while another task keeps every turn of the loop busy', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$near, $far] = Pairs::sockets();
        fwrite($far, 'x');
        $via = new StreamOperations();
        $listener = new Listener($via->adopt($near), $via);
        $busy = new Busy($scope, 20_000_000);
        $asked = Readability::$asked;
        $began = hrtime(true);
        $accepted = $listener->accept(timeout: 0.01);
        $waited = hrtime(true) - $began;
        $asked = Readability::$asked - $asked;
        $busy->stop();
        $listener->close();
        fclose($far);

        return [$accepted, $waited >= 10_000_000, $waited < 1_000_000_000, $asked < 64];
    }, timeout: 5));

    expect($seen)->toBe([null, true, true, true]);
})->with(Readability::asTheSystemSays());

it('stops within a turn of the loop an accept that is trying again without a pause: with Cancelled when its task is cancelled, with SocketClosed when another task closes the listener', function (Closure $run, bool $close, string $expected): void {
    $seen = [];

    foreach ([3, 4, 5, 6, 7] as $turns) {
        $seen[] = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($turns, $close): array {
            [$near, $far] = Pairs::sockets();
            fwrite($far, 'x');
            $via = new StreamOperations();
            $listener = new Listener($via->adopt($near), $via);
            $asked = Readability::$asked;
            $accepting = $scope->spawn(static function () use ($listener): string {
                try {
                    $listener->accept(timeout: 1);

                    return 'accepted or timed out';
                } catch (Throwable $thrown) {
                    return $thrown::class;
                }
            });

            for ($turn = 0; $turn < $turns; ++$turn) {
                Task::sleep(0);
            }

            $tried = Readability::$asked - $asked;

            if ($close) {
                $listener->close();
            } else {
                $accepting->cancel();
            }

            $ended = $accepting->await();
            $asked = Readability::$asked - $asked;
            $listener->close();
            fclose($far);

            return [$ended, $tried >= 2, $tried < 128, $asked - $tried <= 1];
        }, timeout: 3));
    }

    expect($seen)->toBe(array_fill(0, 5, [$expected, true, true, true]));
})->with(Readability::asTheSystemSays())->with([
    'cancelled' => [false, Cancelled::class],
    'closed by another task' => [true, SocketClosed::class],
]);

it('ends with SocketClosed, however many turns pass before another task closes the listener, an accept that took nothing and looked again', function (Closure $run): void {
    $seen = [];

    foreach ([0, 1, 2, 3, 4] as $turns) {
        $seen[] = $run(static fn(): string => Scope::open(static function (Scope $scope) use ($turns): string {
            $listener = Tcp::listen('127.0.0.1', 0);
            $scope->spawn(static function () use ($listener, $turns): void {
                for ($turn = 0; $turn < $turns; ++$turn) {
                    Task::sleep(0);
                }

                $listener->close();
            });

            try {
                $listener->accept(timeout: 1);

                return 'accepted or timed out';
            } catch (Throwable $thrown) {
                return $thrown::class;
            }
        }, timeout: 3));
    }

    expect($seen)->toBe(array_fill(0, 5, SocketClosed::class));
})->with(Readability::onceBeforeAnythingIsThere());

it('skips a connection that is gone when it is taken, and waits for the next without a pause', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $scope->spawn(static function () use ($listener): void {
            Task::sleep(0.02);
            Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        });
        $began = hrtime(true);
        $accepted = $listener->accept(timeout: 1);
        $waited = hrtime(true) - $began;
        $asked = Readability::$asked;
        $listener->close();

        return [$accepted instanceof Connection, $waited >= 20_000_000, $waited < 500_000_000, $asked];
    }, timeout: 2));

    expect($seen)->toBe([true, true, true, 3]);
})->with(Readability::onceBeforeAnythingIsThere());

it('throws DescriptorLimit from the first accept that has to wait on stream_select, and not from one that does not', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $files = [];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $files[] = fopen(__FILE__, 'r');
        }

        new Loop(null, null, 100_000_000, backend: Backend::Select)->run(static function (): void {
            $listener = Tcp::listen('127.0.0.1', 0);
            $client = stream_socket_client('tcp://' . $listener->local);

            expect($client)->not->toBeFalse()
                ->and($listener->accept(timeout: 0))->toBeInstanceOf(Connection::class)
                ->and($listener->accept(timeout: 0))->toBeNull()
                ->and(static fn() => $listener->accept(timeout: 0.01))->toThrow(static function (DescriptorLimit $error): void {
                    expect($error->limit)->toBe(1_024);
                });

            $listener->close();
        });
    } finally {
        array_map(fclose(...), array_filter($files, is_resource(...)));
        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('serves accepts in the order they asked', function (Closure $run): void {
    $seen = $run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $remotes = [];
        $locals = Scope::open(static function (Scope $scope) use ($listener, &$remotes): array {
            for ($rank = 1; $rank <= 3; ++$rank) {
                $scope->spawn(static function () use ($listener, $rank, &$remotes): void {
                    $remotes[$rank] = $listener->accept(timeout: 1)?->remote;
                });
            }

            Task::pass();
            $clients = [];

            for ($rank = 1; $rank <= 3; ++$rank) {
                $clients[$rank] = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
                Task::pass();
            }

            return array_map(static fn(Connection $client): string => $client->local, $clients);
        }, timeout: 2);
        ksort($remotes);
        $listener->close();

        return [$remotes, $locals];
    });

    expect($seen[0])->toBe($seen[1]);
})->with(Backends::runners());

it('returns null when the timeout passes, and the connection that comes later to the next accept', function (Closure $run): void {
    $run(static function (): void {
        $listener = Tcp::listen('127.0.0.1', 0);
        $began = hrtime(true);
        $accepted = $listener->accept(timeout: 0.02);
        $elapsed = hrtime(true) - $began;
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);

        expect($accepted)->toBeNull()
            ->and($elapsed)->toBeGreaterThanOrEqual(20_000_000)->toBeLessThan(1_000_000_000)
            ->and($listener->accept(timeout: 1)?->remote)->toBe($client->local);

        $listener->close();
    });
})->with(Backends::runners());

it('answers null, without taking a connection, when its timeout passes while another accept holds the turn', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        $listener = Tcp::listen('127.0.0.1', 0);
        Scope::open(static function (Scope $scope) use ($listener, &$seen): void {
            $first = $scope->spawn(static fn(): ?Connection => $listener->accept(timeout: 1));
            Task::pass();
            $seen[] = $listener->accept(timeout: 0);
            $seen[] = $listener->accept(timeout: 0.02);
            $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
            $seen[] = $first->await()?->remote === $client->local;
        });
        $listener->close();
    });

    expect($seen)->toBe([null, null, true]);
})->with(Backends::runners());

it('loses no connection when an accept is cancelled', function (Closure $run): void {
    $seen = [];
    $run(static function () use (&$seen): void {
        $listener = Tcp::listen('127.0.0.1', 0);
        Scope::open(static function (Scope $scope) use ($listener, &$seen): void {
            $accept = $scope->spawn(static fn(): ?Connection => $listener->accept());
            Task::pass();
            $accept->cancel();

            try {
                $accept->await();
            } catch (Cancelled) {
                $seen[] = 'cancelled';
            }

            $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
            $seen[] = $listener->accept(timeout: 1)?->remote === $client->local;
        });
        $listener->close();
    });

    expect($seen)->toBe(['cancelled', true]);
})->with(Backends::runners());

it('names the client in the connection it accepts, and the port the system chose', function (Closure $run): void {
    $run(static function (): void {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1);

        expect($listener->port)->toBeGreaterThan(0)
            ->and($listener->local)->toBe('127.0.0.1:' . $listener->port)
            ->and($server?->remote)->toBe($client->local)
            ->and($server?->local)->toBe($client->remote)
            ->and($client->remote)->toBe($listener->local);

        $listener->close();
    });
})->with(Backends::runners());

it('lets a second listener bind the same port with reusePort', function (Closure $run): void {
    $run(static function (): void {
        $first = Tcp::listen('127.0.0.1', 0, reusePort: true);
        $second = Tcp::listen('127.0.0.1', (int) $first->port, reusePort: true);

        expect($second->port)->toBe($first->port);

        $first->close();
        $second->close();
    });
})->with(Backends::runners());

it('throws ListenFailed naming the address when a port is taken and reusePort is not asked for', function (Closure $run): void {
    $run(static function (): void {
        $first = Tcp::listen('127.0.0.1', 0);

        expect(static fn() => Tcp::listen('127.0.0.1', (int) $first->port))->toThrow(static function (ListenFailed $failed) use ($first): void {
            expect($failed->address)->toBe('127.0.0.1:' . $first->port);
        });

        $first->close();
    });
})->with(Backends::runners());

it('accepts IPv6 only on an IPv6 listener', function (bool $stranger, Closure $run): void {
    $probe = @stream_socket_server('tcp://[::1]:0');

    if ($probe === false) {
        $this->markTestSkipped('cannot listen on ::1');
    }

    fclose($probe);
    $run(static function () use ($stranger): void {
        $listener = Tcp::listen('::1', 0);
        $holder = $stranger ? @stream_socket_server('tcp://127.0.0.1:' . $listener->port) : false;

        try {
            Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1)->close();
        } catch (PsrComponents\Async\Exceptions\ConnectFailed) {
        }

        expect($listener->accept(timeout: 0.05))->toBeNull()
            ->and($listener->local)->toBe('[::1]:' . $listener->port);

        $listener->close();

        if (is_resource($holder)) {
            fclose($holder);
        }
    });
})->with(['with nothing else on its port' => [false], 'with another socket on 127.0.0.1 at its port' => [true]])->with(Backends::runners());

it('never gives a listener on :: a connection made to 127.0.0.1 at its port', function (bool $held, Closure $run): void {
    $probe = @stream_socket_server('tcp://[::]:0');

    if ($probe === false) {
        $this->markTestSkipped('cannot listen on ::');
    }

    fclose($probe);
    $seen = $run(static function () use ($held): array {
        $listener = Tcp::listen('::', 0);
        $holder = $held ? @stream_socket_server('tcp://127.0.0.1:' . $listener->port) : false;

        for ($tries = 1; $held && $holder === false && $tries < 10; ++$tries) {
            $listener->close();
            $listener = Tcp::listen('::', 0);
            $holder = @stream_socket_server('tcp://127.0.0.1:' . $listener->port);
        }

        $taken = false;

        try {
            $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
            $outcome = 'connected';
            $taken = is_resource($holder) ? @stream_socket_accept($holder, 1.0) : false;
            $client->close();
        } catch (PsrComponents\Async\Exceptions\ConnectFailed) {
            $outcome = 'refused';
        }

        $reached = $listener->accept(timeout: 0.05);
        $reached?->close();
        $seen = [is_resource($holder), $outcome, is_resource($taken), $reached === null, $listener->local === '[::]:' . $listener->port];
        $listener->close();

        foreach ([$taken, $holder] as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $seen;
    });

    expect(array_slice($seen, 3))->toBe([true, true]);

    if ($held) {
        expect(array_slice($seen, 0, 3))->toBe([true, 'connected', true]);
    }
})->with([
    'with nothing of the test\'s on its port' => [false],
    'with the test holding 127.0.0.1 at its port, which takes the connection' => [true],
])->with(Backends::runners());

it('refuses a backlog below 1', function (): void {
    expect(static fn() => Tcp::listen('127.0.0.1', 0, backlog: 0))->toThrow(static function (PsrComponents\Async\Exceptions\InvalidOption $error): void {
        expect($error->option)->toBe('backlog');
    });
});

it('works outside a runtime', function (): void {
    $listener = Tcp::listen('127.0.0.1', 0);
    $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
    $server = $listener->accept(timeout: 1);
    $client->write('outside');

    expect($server?->read())->toBe('outside');

    $listener->close();
});
