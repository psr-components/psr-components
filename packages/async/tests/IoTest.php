<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\Deadlock;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Strand;
use PsrComponents\Async\Io;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\ProbeClock;
use PsrComponents\Async\Tests\Support\ProbeDriver;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Async\Tests\Support\Watched;
use PsrComponents\Clock\Testing\FakeClock;

it('suspends a task until a read would not block', function (): void {
    [$a, $b] = Pairs::sockets();
    $log = [];
    Scope::open(static function (Scope $scope) use ($a, $b, &$log): void {
        $scope->spawn(static function () use ($a, &$log): void {
            Io::readable($a);
            $log[] = fread($a, 5);
        });
        Task::sleep(0.01);
        $log[] = 'writing';
        fwrite($b, 'hello');
    });

    expect($log)->toBe(['writing', 'hello']);
});

it('suspends a task until a write would not block', function (): void {
    [$a, $b] = Pairs::sockets();
    Pairs::fill($a);
    $log = [];
    Scope::open(static function (Scope $scope) use ($a, $b, &$log): void {
        $scope->spawn(static function () use ($a, &$log): void {
            Io::writable($a);
            $log[] = 'writable';
        });
        Task::pass();
        Task::pass();
        $log[] = 'draining';
        Pairs::drain($b);
    });

    expect($log)->toBe(['draining', 'writable']);
});

it('returns again at once while the stream is still readable', function (): void {
    [$a, $b] = Pairs::sockets();
    fwrite($b, 'x');
    Io::readable($a);
    Io::readable($a);
    Io::writable($a);

    expect(fread($a, 1))->toBe('x');
});

it('wakes every task waiting on one stream', function (): void {
    [$a, $b] = Pairs::sockets();
    $woken = 0;
    Scope::open(static function (Scope $scope) use ($a, $b, &$woken): void {
        for ($i = 0; $i < 3; ++$i) {
            $scope->spawn(static function () use ($a, &$woken): void {
                Io::readable($a);
                ++$woken;
            });
        }
        Task::pass();
        fwrite($b, 'x');
    });

    expect($woken)->toBe(3);
});

it('holds on to no stream once its wait is over', function (): void {
    $closed = Scope::open(static function (Scope $scope): bool {
        $task = $scope->spawn(static function (): mixed {
            [$a, $b] = Pairs::sockets();
            fwrite($b, 'x');
            Io::readable($a);

            return $b;
        });
        $b = $task->await();
        fread($b, 1);

        return feof($b);
    });

    expect($closed)->toBeTrue();
});

it('refuses what is not an open stream and carries on', function (mixed $stream): void {
    [$a, $b] = Pairs::sockets();
    fwrite($b, 'x');

    try {
        Io::readable($stream);
    } catch (InvalidOption $exception) {
        expect($exception->option)->toBe('stream');
        Io::readable($a);

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
})->with([
    'null' => [null],
    'an int' => [42],
    'an object' => [new stdClass()],
    'a closed stream' => [(static function () {
        $stream = fopen('php://memory', 'r');
        fclose($stream);

        return $stream;
    })()],
]);

it('refuses what is not an open stream in a task, and leaves the other tasks waiting', function (): void {
    [$a, $b] = Pairs::sockets();
    $log = [];
    Scope::open(static function (Scope $scope) use ($a, $b, &$log): void {
        $scope->spawn(static function () use ($a, &$log): void {
            Io::readable($a);
            $log[] = 'readable';
        });
        Task::pass();

        try {
            Io::writable(null);
        } catch (InvalidOption $exception) {
            $log[] = $exception->option;
        }

        $log[] = Watched::count();
        fwrite($b, 'x');
    });

    expect($log)->toBe(['stream', 1, 'readable']);
});

it('does not wake a waiter whose stream is closed locally; cancelling does', function (): void {
    [$a, $peer] = Pairs::sockets();
    $log = [];
    Scope::open(static function (Scope $scope) use ($a, &$log): void {
        $task = $scope->spawn(static function () use ($a, &$log): void {
            try {
                Io::readable($a);
                $log[] = 'woken';
            } catch (Cancelled $cancelled) {
                $log[] = 'cancelled';

                throw $cancelled;
            }
        });
        Task::pass();
        fclose($a);
        Task::sleep(0.02);
        $log[] = 'still waiting';
        $task->cancel();
    });

    expect($log)->toBe(['still waiting', 'cancelled'])->and(is_resource($peer))->toBeTrue();
});

it('names a task waiting on a stream closed locally, with nothing else to wake it, as deadlocked', function (): void {
    [$a, $peer] = Pairs::sockets();
    $line = 0;

    try {
        Scope::open(static function (Scope $scope) use ($a, &$line): void {
            $scope->spawn(static function () use ($a, &$line): void {
                $line = __LINE__ + 1;
                Io::readable($a);
            });
            Task::pass();
            fclose($a);
        });
    } catch (Deadlock $deadlock) {
        expect($deadlock->waiting)->toContain(__FILE__ . ':' . $line)->and(Watched::count())->toBe(0);

        return;
    }

    throw new RuntimeException('Deadlock was not thrown.');
});

it('stops watching the stream of a task cancelled while it waits', function (bool $write): void {
    [$a, $peer] = Pairs::sockets();

    if ($write) {
        Pairs::fill($a);
    }

    $seen = Scope::open(static function (Scope $scope) use ($a, $write): array {
        $task = $scope->spawn(static fn() => $write ? Io::writable($a) : Io::readable($a));
        Task::pass();
        $watching = Watched::count();
        $task->cancel();
        Task::pass();

        return [$watching, Watched::count(), $task->done];
    });

    expect($seen)->toBe([1, 0, true]);
})->with(['reading' => [false], 'writing' => [true]]);

it('throws Cancelled at once, and watches nothing, when a cancelled task waits for a stream', function (): void {
    [$a, $peer] = Pairs::sockets();
    $seen = Scope::open(static function (Scope $scope) use ($a): array {
        $task = $scope->spawn(static function () use ($a): string {
            try {
                Task::pass();
            } catch (Cancelled) {
            }

            try {
                Io::readable($a);
            } catch (Cancelled) {
                return 'cancelled again';
            }

            return 'woken';
        });
        Task::pass();
        $task->cancel();

        return [$task->await(), Watched::count()];
    });

    expect($seen)->toBe(['cancelled again', 0]);
});

it('bounds a wait with the scope around it', function (): void {
    [$a, $peer] = Pairs::sockets();

    expect(static fn() => Scope::open(static fn() => Io::readable($a), timeout: 0.02))->toThrow(TimedOut::class)
        ->and(is_resource($peer))->toBeTrue()
        ->and(Watched::count())->toBe(0);
});

it('polls every turn, so a busy task cannot starve a stream', function (): void {
    [$a, $b] = Pairs::sockets();
    $log = [];
    Scope::open(static function (Scope $scope) use ($a, $b, &$log): void {
        $scope->spawn(static function () use ($a, &$log): void {
            Io::readable($a);
            $log[] = 'readable';
        });
        $scope->spawn(static function () use ($b, &$log): void {
            fwrite($b, 'x');
            for ($i = 0; $i < 100; ++$i) {
                Task::pass();
            }
            $log[] = 'busy task finished';
        });
    });

    expect($log)->toBe(['readable', 'busy task finished']);
});

it('holds virtual time still while a task waits on a stream', function (): void {
    [$a, $b] = Pairs::sockets();
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use ($a, $b, &$log): void {
        $scope->spawn(static function () use (&$log): void {
            Task::sleep(3600);
            $log[] = 'slept an hour';
        });
        $scope->spawn(static function () use ($a, &$log): void {
            Io::readable($a);
            $log[] = 'readable';
        });
        Task::pass();
        Task::pass();
        fwrite($b, 'x');
    });

    expect($log)->toBe(['readable', 'slept an hour'])->and(Virtual::elapsed($clock))->toBe(3600.0);
});

it('moves virtual time again once the only watched stream is found closed', function (): void {
    [$a, $peer] = Pairs::sockets();
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use ($a, &$log): void {
        $waiter = $scope->spawn(static function () use ($a, &$log): void {
            try {
                Io::readable($a);
            } catch (Cancelled $cancelled) {
                $log[] = 'cancelled';

                throw $cancelled;
            }
        });
        $scope->spawn(static function () use ($waiter, &$log): void {
            Task::sleep(5);
            $log[] = 'slept';
            $waiter->cancel();
        });
        Task::pass();
        fclose($a);
    });

    expect($log)->toBe(['slept', 'cancelled'])->and(Virtual::elapsed($clock))->toBe(5.0);
});

it('serves an accept loop', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    stream_set_blocking($server, false);
    $served = [];

    try {
        Scope::open(static function (Scope $scope) use ($server, &$served): void {
            $scope->spawn(static function () use ($server): void {
                foreach (['one', 'two'] as $name) {
                    $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
                    fwrite($client, $name);
                    fclose($client);
                }
            });
            for ($i = 0; $i < 2; ++$i) {
                Io::readable($server);
                $connection = stream_socket_accept($server, 0);
                $scope->spawn(static function () use ($connection, &$served): void {
                    stream_set_blocking($connection, false);
                    Io::readable($connection);
                    $served[] = fread($connection, 8);
                });
            }
        }, timeout: 5);
    } finally {
        fclose($server);
    }

    expect($served)->toEqualCanonicalizing(['one', 'two']);
});

it('leaves nothing watched when a run is torn down', function (Closure $teardown, string $expected): void {
    [$a, $b] = Pairs::sockets();
    [$c, $d] = Pairs::sockets();
    Pairs::fill($c);
    $clock = new ProbeClock();
    $runtime = new Runtime($clock);
    $armed = false;
    $caught = null;
    $clock->probe = static function () use (&$armed): void {
        if ($armed && Loop::strand() === null) {
            $armed = false;

            throw new DomainException('clock failed');
        }
    };

    try {
        $runtime->run(static function () use ($a, $c, $teardown, &$armed): void {
            Scope::open(static function (Scope $scope) use ($a, $c, $teardown, &$armed): void {
                $scope->spawn(static fn() => Io::readable($a));
                $scope->spawn(static fn() => Io::writable($c));
                Task::pass();
                $armed = true;
                $teardown();
            });
        });
    } catch (DomainException|ForeignSuspension $error) {
        $caught = $error::class;
    }

    $armed = false;
    $watched = Watched::count($runtime);
    fwrite($b, 'x');
    $log = $runtime->run(static fn(): array => Scope::open(static function (Scope $scope) use ($a): array {
        $reader = $scope->spawn(static function () use ($a): string {
            Io::readable($a);

            return (string) fread($a, 1);
        });

        return [$reader->await(), Watched::count()];
    }));

    expect($caught)->toBe($expected)->and($watched)->toBe(0)->and($log)->toBe(['x', 0]);
})->with([
    'by a foreign suspension' => [static fn() => Fiber::suspend(), ForeignSuspension::class],
    'by a failed drive' => [static fn() => Task::sleep(5), DomainException::class],
]);

it('wakes a task the driver hands back without asking the driver to unwatch it', function (): void {
    $driver = new ProbeDriver();
    $loop = $driver->loop();
    [$a, $peer] = Pairs::sockets();
    $loop->run(static function () use ($loop, $driver, $a): void {
        $driver->watching = 1;
        $driver->returns = [Loop::strand() ?? throw new LogicException('No strand.')];
        $loop->ready($a, false);
    });

    expect($driver->timeouts)->toBe([null])->and($driver->unwatched)->toBe(0);
});

it('stops watching the streams of tasks a foreign suspension tears down while the run goes on', function (): void {
    [$a, $b] = Pairs::sockets();
    [$c, $d] = Pairs::sockets();
    Pairs::fill($c);
    $runtime = new Runtime(new FakeClock('2026-01-01 00:00:00'));
    $seen = $runtime->run(static function () use ($a, $c): array {
        $caught = null;

        try {
            Scope::open(static function (Scope $scope) use ($a, $c): void {
                $scope->spawn(static function () use ($a, $c): void {
                    Scope::open(static function (Scope $inner) use ($a, $c): void {
                        $inner->spawn(static fn() => Io::readable($a));
                        $inner->spawn(static fn() => Io::writable($c));
                        Task::pass();
                        Fiber::suspend();
                    });
                });
            });
        } catch (ForeignSuspension $error) {
            $caught = $error::class;
        }

        return [$caught, Watched::count()];
    });

    expect($seen)->toBe([ForeignSuspension::class, 0]);
});

it('calls a callback once, from the loop with no task running, when its stream is ready', function (): void {
    [$a, $b] = Pairs::sockets();
    fwrite($b, 'x');
    $calls = [];
    Scope::open(static function () use ($a, &$calls): void {
        $strand = Loop::strand() ?? throw new LogicException('No strand.');
        $strand->loop->callback($a, false, static function () use (&$calls): void {
            $calls[] = [Loop::strand(), Fiber::getCurrent()];
        });
        Task::pass();
        Task::pass();
    });

    expect($calls)->toBe([[null, null]]);
});

it('keeps what a callback gave a task it woke when the same poll finds the task\'s own stream ready', function (Closure $run): void {
    [$a, $b] = Pairs::sockets();
    [$c, $d] = Pairs::sockets();
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($a, $b, $c, $d): array {
        $loop = (Loop::strand() ?? throw new LogicException('No strand.'))->loop;
        $waiting = null;
        $loop->callback($a, false, static function () use ($loop, &$waiting): void {
            if ($waiting instanceof Strand) {
                $loop->wake($waiting, 'woken by the callback');
            }
        });
        $task = $scope->spawn(static function () use ($loop, $c, &$waiting): bool {
            $waiting = Loop::strand();

            return $loop->ready($c, false);
        });
        Task::pass();
        fwrite($b, 'x');
        fwrite($d, 'y');

        return [$task->await(), fread($c, 1)];
    }));

    expect($seen)->toBe([false, 'y']);
})->with(Backends::runners());

it('leaves no callback of a finished run watched, and never calls it in the next run', function (): void {
    [$a, $b] = Pairs::sockets();
    $runtime = new Runtime();
    $calls = 0;
    $runtime->run(static function () use ($a, &$calls): void {
        $strand = Loop::strand() ?? throw new LogicException('No strand.');
        $strand->loop->callback($a, false, static function () use (&$calls): void {
            ++$calls;
        });
    });
    $between = Watched::count($runtime);
    fwrite($b, 'x');
    $runtime->run(static function (): void {
        for ($i = 0; $i < 3; ++$i) {
            Task::pass();
        }
    });

    expect($between)->toBe(0)->and($calls)->toBe(0)->and(Watched::count($runtime))->toBe(0);
});

it('builds no driver for a run that never waits on a stream or sleeps', function (): void {
    $runtime = new Runtime();
    $runtime->run(static function (): void {
        Task::pass();
    });
    $loop = new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime);

    expect(new ReflectionProperty(Loop::class, 'driver')->getValue($loop))->toBeNull();
});

it('ends the run with what a callback throws, unwinding every task and keeping no watch', function (): void {
    [$a, $b] = Pairs::sockets();
    $clock = new FakeClock('2026-01-01 00:00:00');
    $runtime = new Runtime($clock);
    $boom = new DomainException('callback failed');
    $log = [];

    expect(static function () use ($runtime, $a, $boom, &$log): void {
        $runtime->run(static function () use ($a, $boom, &$log): void {
            Scope::open(static function (Scope $scope) use ($a, $boom, &$log): void {
                $scope->spawn(static function () use (&$log): void {
                    try {
                        Task::sleep(1);
                    } finally {
                        $log[] = 'unwound';
                    }
                });
                Task::pass();
                $strand = Loop::strand() ?? throw new LogicException('No strand.');
                $strand->loop->callback($a, false, static function () use (&$log): void {
                    $log[] = 'stale callback called';
                });
                $strand->loop->callback($a, true, static fn(): never => throw $boom);
                Task::sleep(1);
            });
        });
    })->toThrow($boom);

    fwrite($b, 'x');

    expect($log)->toBe(['unwound'])->and(Watched::count($runtime))->toBe(0)
        ->and($runtime->run(static function () use ($a): string {
            Io::readable($a);

            return (string) fread($a, 1);
        }))->toBe('x')->and(Virtual::elapsed($clock))->toBe(0.0);
});

it('returns true when the stream is ready and false when the timeout passes first', function (Closure $run): void {
    [$a, $b] = Pairs::sockets();
    $result = $run(static function () use ($a, $b): array {
        $started = hrtime(true);
        $idle = Io::readable($a, 0.05);
        $waited = (hrtime(true) - $started) / 1e9;
        fwrite($b, 'x');

        return [$idle, $waited >= 0.05, $waited < 0.5, Io::readable($a, 5), Io::writable($a, 5), Io::readable($a)];
    });

    expect($result)->toBe([false, true, true, true, true, true]);
})->with(Backends::runners());

it('returns false when the condition given as or: is woken first', function (Closure $run): void {
    [$a, $b] = Pairs::sockets();
    $result = $run(static function () use ($a, $b): array {
        $kick = new Condition();

        return Scope::open(static function (Scope $scope) use ($a, $b, $kick): array {
            $scope->spawn(static function () use ($kick): void {
                Task::sleep(0.01);
                $kick->wake();
            });
            $started = hrtime(true);
            $kicked = Io::readable($a, 5, $kick);
            $waited = (hrtime(true) - $started) / 1e9;
            fwrite($b, 'x');

            return [$kicked, $waited < 0.5, Io::readable($a, 5, $kick), Io::readable($a, or: $kick)];
        });
    });

    expect($result)->toBe([false, true, true, true]);
})->with(Backends::runners());

it('returns true when the stream is ready as its timeout falls due', function (): void {
    [$ready, $writer] = Pairs::sockets();
    [$idle, $peer] = Pairs::sockets();
    fwrite($writer, 'x');

    expect([Io::readable($ready, 0), Io::writable($ready, 0), Io::readable($idle, 0)])->toBe([true, true, false])
        ->and(Watched::count())->toBe(0)
        ->and(is_resource($peer))->toBeTrue();
});

it('returns true under a virtual clock when the stream is ready as its timeout falls due', function (): void {
    [$ready, $writer] = Pairs::sockets();
    [$idle, $peer] = Pairs::sockets();
    fwrite($writer, 'x');
    [$result, $clock] = Virtual::run(static fn(): array => [Io::readable($ready, 0), Io::writable($ready, 0), Io::readable($idle, 0)]);

    expect($result)->toBe([true, true, false])->and(Virtual::elapsed($clock))->toBe(0.0)->and(is_resource($peer))->toBeTrue();
});

it('rejects a timeout that is not a number of seconds from 0 to 9,223,372,036, and watches nothing', function (float|int $timeout): void {
    [$a, $peer] = Pairs::sockets();

    expect(static fn() => Io::readable($a, $timeout))->toThrow(InvalidOption::class, 'timeout')
        ->and(static fn() => Io::writable($a, $timeout))->toThrow(InvalidOption::class, 'timeout')
        ->and(Watched::count())->toBe(0);
})->with([-1, NAN, INF, 9_223_372_037]);

it('accepts the longest timeout, 9,223,372,036 seconds, without overflow', function (Closure $run): void {
    [$a, $b] = Pairs::sockets();
    $result = $run(static fn(): array => Scope::open(static function (Scope $scope) use ($a, $b): array {
        $scope->spawn(static function () use ($b): void {
            Task::sleep(0.01);
            fwrite($b, 'x');
        });

        return [Io::readable($a, 9_223_372_036), Io::writable($a, 9_223_372_036.0)];
    }));

    expect($result)->toBe([true, true]);
})->with(Backends::runners());

it('does not see a wake of its condition that came before the wait began', function (): void {
    [$a, $peer] = Pairs::sockets();
    $kick = new Condition();
    $kick->wake();
    $started = hrtime(true);

    expect(Io::readable($a, 0.02, $kick))->toBeFalse()
        ->and((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(0.02);
});

it('ends one wait for each wake when two waits share a condition', function (): void {
    [$a, $aPeer] = Pairs::sockets();
    [$b, $bPeer] = Pairs::sockets();
    $log = [];
    Scope::open(static function (Scope $scope) use ($a, $b, $bPeer, &$log): void {
        $kick = new Condition();
        $scope->spawn(static function () use ($a, $kick, &$log): void {
            $log[] = Io::readable($a, 5, $kick) ? 'first ready' : 'first kicked';
        });
        $scope->spawn(static function () use ($b, $kick, &$log): void {
            $log[] = Io::readable($b, 5, $kick) ? 'second ready' : 'second kicked';
        });
        Task::sleep(0.01);
        $kick->wake();
        Task::sleep(0.01);
        fwrite($bPeer, 'x');
    });

    expect($log)->toBe(['first kicked', 'second ready'])->and(Watched::count())->toBe(0);
});

it('holds virtual time still while a task waits on a stream with a timeout', function (): void {
    [$a, $peer] = Pairs::sockets();
    $log = [];
    [, $clock] = Virtual::scope(static function (Scope $scope) use ($a, &$log): void {
        $scope->spawn(static function () use (&$log): void {
            Task::sleep(3600);
            $log[] = 'slept an hour';
        });
        $log[] = Io::readable($a, 0.05) ? 'readable' : 'timed out';
    });

    expect($log)->toBe(['timed out', 'slept an hour'])->and(Virtual::elapsed($clock))->toBe(3600.0);
});

it('polls no longer than the real bound while virtual time stands still', function (): void {
    [$a, $peer] = Pairs::sockets();
    $probe = new ProbeDriver();
    $probe->watching = 1;
    $ready = $probe->loop()->run(static fn(): bool => Io::readable($a, 0.01));

    expect($ready)->toBeFalse()
        ->and($probe->timeouts[0])->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(10_000_000)
        ->and(in_array(null, $probe->timeouts, true))->toBeFalse();
});

it('throws Cancelled from a wait with a timeout and a condition, and stops watching', function (): void {
    [$a, $peer] = Pairs::sockets();
    $caught = null;
    Scope::open(static function (Scope $scope) use ($a, &$caught): void {
        $task = $scope->spawn(static function () use ($a, &$caught): void {
            try {
                Io::readable($a, 5, new Condition());
            } catch (Cancelled $cancelled) {
                $caught = $cancelled;

                throw $cancelled;
            }
        });
        Task::pass();
        $task->cancel();
    });

    expect($caught)->toBeInstanceOf(Cancelled::class)->and(Watched::count())->toBe(0);
});

dataset('held bytes', [
    'in PHP\'s buffer' => [static function (): array {
        [$a, $peer] = Pairs::sockets();
        fwrite($peer, str_repeat('y', 1_000));

        fread($a, 100);

        return [$a, $peer, 900, 900];
    }],
    'inside OpenSSL, with PHP\'s buffer empty' => [static function (): array {
        [$a, $peer] = Pairs::tls();
        Pairs::send($peer, str_repeat('x', 16_384));

        Pairs::receive($a, 8_192);

        return [$a, $peer, 0, 8_192];
    }],
]);

it('returns true at once from a wait with a timeout while bytes are held above an empty kernel', function (Closure $run, Closure $hold): void {
    [$stream, $peer, $buffered, $held] = $hold();
    $result = $run(static function () use ($stream): array {
        $held = [stream_get_meta_data($stream)['unread_bytes'], Pairs::inKernel($stream)];
        $started = hrtime(true);
        $ready = Io::readable($stream, 5);
        $waited = (hrtime(true) - $started) / 1e9;

        return [...$held, $ready, $waited < 1];
    });

    expect($result)->toBe([$buffered, false, true, true])->and(strlen((string) fread($stream, 65_536)))->toBe($held);
})->with(Backends::runners())->with('held bytes')->skip(!extension_loaded('openssl'), 'needs ext-openssl to make a TLS connection');

it('resumes a task parked on held bytes in the loop\'s next poll, not at its timeout', function (Closure $run, Closure $hold): void {
    [$stream, $peer, $buffered, $held] = $hold();
    $result = $run(static function () use ($stream): array {
        $turns = 0;
        $done = false;
        $held = [stream_get_meta_data($stream)['unread_bytes'], Pairs::inKernel($stream)];

        return Scope::open(static function (Scope $scope) use ($stream, $held, &$turns, &$done): array {
            $scope->spawn(static function () use (&$turns, &$done): void {
                while (!$done) {
                    ++$turns;
                    Task::pass();
                }
            });
            $ready = Io::readable($stream, 5);
            $done = true;

            return [...$held, $ready, $turns];
        });
    });

    expect($result)->toBe([$buffered, false, true, 1])->and(strlen((string) fread($stream, 65_536)))->toBe($held);
})->with(Backends::runners())->with('held bytes')->skip(!extension_loaded('openssl'), 'needs ext-openssl to make a TLS connection');
