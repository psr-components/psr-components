<?php

declare(strict_types=1);

use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Waiting;
use PsrComponents\Http\Client\Internal\Abandoned;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\ForeignSuspension;
use PsrComponents\Http\Client\Internal\Io\Loop;

function elapsedSince(int $start): float
{
    return (float) (hrtime(true) - $start) / 1e9;
}

it('runs sleeping fibers side by side', function (): void {
    $loop = new Loop();
    $start = hrtime(true);
    $loop->run(function () use ($loop): void {
        $loop->spawn(fn() => $loop->sleep(0.2));
        $loop->sleep(0.2);
    });

    expect(elapsedSince($start))->toBeGreaterThanOrEqual(0.2)->toBeLessThan(0.35);
});

it('interleaves fibers that pass a turn', function (): void {
    $loop = new Loop();
    $order = [];
    $done = 0;
    $task = function (string $name) use ($loop, &$order, &$done): void {
        for ($i = 1; $i <= 3; ++$i) {
            $order[] = $name . $i;

            if ($i < 3) {
                $loop->pass();
            }
        }

        ++$done;
    };
    $loop->run(function () use ($loop, $task, &$done): void {
        $loop->spawn(fn() => $task('a'));
        $loop->spawn(fn() => $task('b'));

        while ($done < 2) {
            $loop->pass();
        }
    });

    expect($order)->toBe(['a1', 'b1', 'a2', 'b2', 'a3', 'b3']);
});

it('reports the loop that is running and restores the one before', function (): void {
    $outer = new Loop();
    $inner = new Loop();
    $seen = [];
    $outer->run(function () use ($outer, $inner, &$seen): void {
        $seen[] = Loop::active() === $outer;
        $outer->spawn(function () use ($outer, &$seen): void {
            $seen[] = Loop::active() === $outer;
        });
        $inner->run(function () use ($inner, &$seen): void {
            $seen[] = Loop::active() === $inner;
        });
        $seen[] = Loop::active() === $outer;
    });

    expect(Loop::active())->toBeNull()->and($seen)->toBe([true, true, true, true]);
});

it('stops when a spawned fiber suspends without waiting on the loop', function (): void {
    $loop = new Loop();

    expect(fn() => $loop->run(fn() => $loop->spawn(fn() => Fiber::suspend())))
        ->toThrow(ForeignSuspension::class, 'A Fiber suspended without waiting on the loop')
        ->and(Loop::active())->toBeNull();
});

it('stops when the main fiber suspends without waiting on the loop', function (): void {
    $loop = new Loop();

    expect(fn() => $loop->run(fn() => Fiber::suspend()))->toThrow(ForeignSuspension::class);
});

it('stops when a resumed fiber suspends without waiting on the loop', function (): void {
    $loop = new Loop();

    expect(fn() => $loop->run(function () use ($loop): void {
        $loop->pass();
        Fiber::suspend();
    }))->toThrow(ForeignSuspension::class);
});

it('wakes a fiber waiting on a socket no later than the earliest timer', function (): void {
    $loop = new Loop();
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $start = hrtime(true);
    $slept = 0.0;
    $read = false;
    $loop->run(function () use ($loop, $client, $server, $start, &$slept, &$read): void {
        $loop->spawn(function () use ($loop, $client, &$read): void {
            $loop->readable($client, Deadline::in(2));
            $read = true;
        });
        $loop->sleep(0.1);
        $slept = elapsedSince($start);
        fwrite($server, 'x');
        $loop->sleep(0.05);
    });

    expect($slept)->toBeGreaterThanOrEqual(0.1)->toBeLessThan(0.2)->and($read)->toBeTrue();
});

it('times out a socket wait while a timer is pending', function (): void {
    $loop = new Loop();
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    expect(fn() => $loop->run(function () use ($loop, $client, $server): void {
        expect($server)->toBeResource();
        $loop->spawn(fn() => $loop->sleep(0.2));
        $loop->readable($client, Deadline::in(0.05));
    }))->toThrow(Failure::class, 'the timeout passed');
});

it('does not sleep between turns when only ready fibers remain', function (): void {
    $loop = new Loop();
    $start = hrtime(true);
    $loop->run(function () use ($loop): void {
        $loop->spawn(function () use ($loop): void {
            for ($turn = 0; $turn < 2000; ++$turn) {
                $loop->pass();
            }
        });

        for ($turn = 0; $turn < 2000; ++$turn) {
            $loop->pass();
        }
    });

    expect(elapsedSince($start))->toBeLessThan(0.05);
});

it('wakes a parked fiber', function (): void {
    $loop = new Loop();
    $woken = $loop->run(function () use ($loop): bool {
        $main = Fiber::getCurrent();
        $loop->spawn(function () use ($loop, $main): void {
            $loop->sleep(0.01);
            $loop->wake($main);
            $loop->wake($main);
        });

        return $loop->park(Deadline::in(1));
    });

    expect($woken)->toBeTrue();
});

it('resumes a parked fiber when its deadline passes', function (): void {
    $loop = new Loop();
    $start = hrtime(true);

    expect($loop->run(fn(): bool => $loop->park(Deadline::in(0.05))))->toBeFalse()
        ->and(elapsedSince($start))->toBeGreaterThanOrEqual(0.05);
});

it('ignores a wake for a fiber that is not parked', function (): void {
    $loop = new Loop();
    $fiber = new Fiber(fn() => null);
    $loop->wake($fiber);

    expect($loop->run(fn(): int => 1))->toBe(1);
});

it('refuses to wait forever on a parked fiber nothing can wake', function (): void {
    $loop = new Loop();

    expect(fn() => $loop->run(fn(): bool => $loop->park()))
        ->toThrow(LogicException::class, 'nothing left to wake it');
});

it('waits on the loop only inside a fiber it runs', function (Closure $wait): void {
    expect(fn() => $wait(new Loop()))->toThrow(LogicException::class, 'runs only inside Loop::run()');
})->with([
    'sleep' => [fn(Loop $loop) => $loop->sleep(0.01)],
    'pass' => [fn(Loop $loop) => $loop->pass()],
    'park' => [fn(Loop $loop) => $loop->park()],
]);

it('abandons the fibers still waiting when a run fails', function (): void {
    $loop = new Loop();
    $caught = null;
    $failed = null;

    try {
        $loop->run(function () use ($loop, &$caught): void {
            $loop->spawn(function () use ($loop, &$caught): void {
                try {
                    $loop->sleep(1);
                } catch (Throwable $error) {
                    $caught = $error;
                }
            });
            $loop->pass();

            throw new RuntimeException('the run failed');
        });
    } catch (RuntimeException $error) {
        $failed = $error->getMessage();
    }

    expect($failed)->toBe('the run failed')->and($caught)->toBeInstanceOf(Abandoned::class);
});

it('gives up on a fiber that keeps waiting after it is abandoned', function (): void {
    $loop = new Loop();
    $abandoned = 0;
    $start = hrtime(true);
    $failed = null;

    try {
        $loop->run(function () use ($loop, &$abandoned): void {
            $loop->spawn(function () use ($loop, &$abandoned): void {
                while (true) {
                    try {
                        $loop->sleep(1);
                    } catch (Abandoned) {
                        ++$abandoned;
                    }
                }
            });

            throw new RuntimeException('the run failed');
        });
    } catch (RuntimeException $error) {
        $failed = $error->getMessage();
    }

    expect($failed)->toBe('the run failed')
        ->and($abandoned)->toBe(8)
        ->and(elapsedSince($start))->toBeLessThan(0.5);
});

it('owns the fibers it runs and spawns', function (): void {
    $loop = new Loop();
    $outsider = new Fiber(static fn(): null => null);
    $owned = [];
    $loop->run(function () use ($loop, &$owned): void {
        $owned[] = $loop->owns(Fiber::getCurrent() ?? throw new LogicException('no fiber'));
        $spawned = $loop->spawn(static fn(): null => null);
        $owned[] = $loop->owns($spawned);
    });

    expect($owned)->toBe([true, true])
        ->and($loop->owns($outsider))->toBeFalse();
});

it('lets Waiting::wait suspend one fiber of a batch', function (): void {
    $loop = new Loop();
    $start = hrtime(true);
    $events = [];
    $loop->run(function () use ($loop, $start, &$events): void {
        $waiter = $loop->spawn(function () use ($start, &$events): void {
            $events[] = ['waited', Waiting::wait(new SystemClock(), 0.05), elapsedSince($start)];
        });
        $loop->spawn(function () use ($start, &$events): void {
            $events[] = ['other', true, elapsedSince($start)];
        });

        while (!$waiter->isTerminated()) {
            $loop->pass();
        }
    });

    expect(array_column($events, 0))->toBe(['other', 'waited'])
        ->and($events[1][1])->toBeTrue()
        ->and($events[1][2])->toBeGreaterThanOrEqual(0.05);
});
