<?php

declare(strict_types=1);

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedHandleAddException;
use Io\Poll\FailedPollWaitException;
use Io\Poll\Watcher;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Io;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Forks;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Script;
use PsrComponents\Async\Tests\Support\Sockets;
use Time\Duration;

it('serves a reading and a writing waiter on one stream, each when its direction is ready', function (): void {
    $driver = new PollDriver();
    [$a, $peer] = Pairs::sockets();
    [$reader, $writer] = [new stdClass(), new stdClass()];
    Pairs::fill($a);
    $driver->watch($a, false, $reader);
    $driver->watch($a, true, $writer);
    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([$reader])->and($driver->watching())->toBe(1);

    Pairs::drain($peer);

    expect($driver->wait(0))->toBe([$writer])->and($driver->watching())->toBe(0);
});

it('leaves the other direction armed when one waiter on a stream is removed', function (): void {
    $driver = new PollDriver();
    [$a, $peer] = Pairs::sockets();
    [$reader, $writer] = [new stdClass(), new stdClass()];
    Pairs::fill($a);
    $driver->watch($a, false, $reader);
    $driver->watch($a, true, $writer);
    $driver->unwatch($a, false, $reader);
    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(1);

    Pairs::drain($peer);

    expect($driver->wait(0))->toBe([$writer])->and($driver->watching())->toBe(0);
});

it('rebuilds its context when its process id changes, leaving out streams closed since', function (): void {
    $driver = new PollDriver();
    [$a, $aPeer] = Pairs::sockets();
    [$c, $cPeer] = Pairs::sockets();
    [$open, $closed] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $open);
    $driver->watch($c, false, $closed);
    fclose($c);
    $before = (fn(): mixed => $this->context)->call($driver);
    (function (): void {
        $this->process = -1;
    })->call($driver);
    fwrite($aPeer, 'x');

    expect($driver->wait(0))->toBe([$open])
        ->and((fn(): mixed => $this->context)->call($driver))->not->toBe($before)
        ->and((fn(): int => $this->process)->call($driver))->toBe(getmypid());
});

it('lets go of the context it inherited before it makes its own, so a kqueue made in a forked child is not closed under it', function (): void {
    $table = new ReflectionProperty(Context::class, 'descriptors');
    $saved = $table->getValue();
    Context::$kqueue = true;

    try {
        $driver = new PollDriver();
        [$a, $aPeer] = Pairs::sockets();
        [$c, $cPeer] = Pairs::sockets();
        [$inherited, $own] = [new stdClass(), new stdClass()];
        $driver->watch($a, false, $inherited);
        Context::fork();
        (function (): void {
            $this->process = -1;
        })->call($driver);
        $driver->watch($c, false, $own);
        fwrite($aPeer, 'a');
        fwrite($cPeer, 'c');

        expect($driver->wait(0))->toBe([$inherited, $own]);
    } finally {
        unset($driver);
        gc_collect_cycles();
        Context::$kqueue = false;
        $table->setValue(null, $saved);
    }
})->skip(PHP_VERSION_ID >= 80_600, 'needs the stand-in for Io\Poll, which can stand for a kqueue a fork does not inherit');

it('changes nothing when it sheds before any poll driver exists, and a driver made afterwards still works', function (): void {
    $live = new ReflectionProperty(PollDriver::class, 'live');
    $saved = $live->getValue();
    $live->setValue(null, null);

    try {
        PollDriver::shed();

        expect($live->getValue())->toBeNull();

        $driver = new PollDriver();
        [$a, $peer] = Pairs::sockets();
        $waiter = new stdClass();
        $driver->watch($a, false, $waiter);
        fwrite($peer, 'x');

        expect($driver->wait(0))->toBe([$waiter])
            ->and($live->getValue())->toBeInstanceOf(WeakMap::class)
            ->and(isset($live->getValue()[$driver]))->toBeTrue();
    } finally {
        unset($driver);
        $live->setValue(null, $saved);
    }
});

it('sheds the context and watchers of a driver of another process, keeping its masks, and leaves a driver of this process alone', function (): void {
    [$a, $aPeer] = Pairs::sockets();
    [$b] = Pairs::sockets();
    [$inherited, $own] = [new PollDriver(), new PollDriver()];
    $waiter = new stdClass();
    $inherited->watch($a, false, $waiter);
    $own->watch($b, false, new stdClass());
    $state = fn(): array => [$this->context, $this->watchers, $this->masks];
    $kept = $state->call($own);
    (function (): void {
        $this->process = -1;
    })->call($inherited);

    PollDriver::shed();

    expect($state->call($inherited))->toBe([null, [], [(int) $a => 1]])
        ->and($state->call($own))->toBe($kept)
        ->and($kept[0])->toBeInstanceOf(Context::class);

    fwrite($aPeer, 'x');

    expect($inherited->wait(0))->toBe([$waiter]);
});

it('sheds every inherited context before it makes its own, so a kqueue it makes is not closed when another driver lets go of its own', function (): void {
    $table = new ReflectionProperty(Context::class, 'descriptors');
    $saved = $table->getValue();
    Context::$kqueue = true;

    try {
        [$first, $second] = [new PollDriver(), new PollDriver()];
        [$a, $aPeer] = Pairs::sockets();
        [$b, $bPeer] = Pairs::sockets();
        [$c, $cPeer] = Pairs::sockets();
        [$onA, $onB, $onC] = [new stdClass(), new stdClass(), new stdClass()];
        $first->watch($a, false, $onA);
        $second->watch($b, false, $onB);
        Context::fork();

        foreach ([$first, $second] as $driver) {
            (function (): void {
                $this->process = -1;
            })->call($driver);
        }

        fwrite($aPeer, 'a');
        fwrite($bPeer, 'b');
        fwrite($cPeer, 'c');

        expect($second->wait(0))->toBe([$onB])->and($first->wait(0))->toBe([$onA]);

        $second->watch($c, false, $onC);

        expect($second->wait(0))->toBe([$onC]);
    } finally {
        unset($first, $second, $driver);
        gc_collect_cycles();
        Context::$kqueue = false;
        $table->setValue(null, $saved);
    }
})->skip(PHP_VERSION_ID >= 80_600, 'needs the stand-in for Io\Poll, which can stand for a kqueue a fork does not inherit');

it('forgets the waiters of closed streams once a wait with no limit passes its bound with nothing ready', function (): void {
    $driver = new PollDriver();
    [$a, $aPeer] = Pairs::sockets();
    [$c, $cPeer] = Pairs::sockets();
    [$open, $reader, $writer] = [new stdClass(), new stdClass(), new stdClass()];
    $driver->watch($a, false, $open);
    $driver->watch($c, false, $reader);
    $driver->watch($c, true, $writer);
    fclose($c);
    $start = hrtime(true);

    expect($driver->wait(null))->toBe([])->and(hrtime(true) - $start)->toBeGreaterThanOrEqual(1_000_000_000)
        ->and($driver->watching())->toBe(1);

    $driver->unwatch($c, false, $reader);
    $driver->unwatch($c, true, $writer);
    fwrite($aPeer, 'x');

    expect($driver->watching())->toBe(1)->and($driver->wait(null))->toBe([$open])->and($driver->watching())->toBe(0);
});

it('lets a failure to add a stream of a kind that can be polled reach the caller unchanged, keeping nothing of it', function (): void {
    $driver = new PollDriver();
    [$a, $aPeer] = Pairs::sockets();
    [$b, $bPeer] = Pairs::sockets();
    [$open, $refused, $later] = [new stdClass(), new stdClass(), new stdClass()];
    $epolls = static function (): array {
        $found = [];

        foreach ((array) scandir('/proc/self/fd') as $fd) {
            if (str_contains((string) @readlink("/proc/self/fd/{$fd}"), 'eventpoll')) {
                $found[(string) $fd] = true;
            }
        }

        return $found;
    };
    $standIn = PHP_VERSION_ID < 80_600;
    $before = $standIn ? [] : $epolls();
    $driver->watch($a, false, $open);

    if ($standIn) {
        Context::$maxUserWatches = 1;
        $stream = $b;
    } else {
        $stream = fopen('php://fd/' . array_key_first(array_diff_key($epolls(), $before)), 'r');
    }

    try {
        expect(fn() => $driver->watch($stream, false, $refused))->toThrow(FailedHandleAddException::class, 'Failed to add handle')
            ->and($driver->watching())->toBe(1);
    } finally {
        if ($standIn) {
            Context::$maxUserWatches = PHP_INT_MAX;
        }
    }

    $driver->unwatch($stream, false, $refused);

    if (!$standIn) {
        fclose($stream);
    }

    $driver->watch($b, false, $later);
    fwrite($aPeer, 'x');
    fwrite($bPeer, 'x');

    expect($driver->watching())->toBe(2)->and($driver->wait(0))->toBe([$open, $later]);
})->skip(PHP_VERSION_ID >= 80_600 && !is_dir('/proc/self/fd'), 'needs /proc to find the epoll descriptor to add to itself');

it('touches nothing inherited when it unwatches in a new process, and rebuilds its context at the next wait', function (): void {
    $driver = new PollDriver();
    [$a, $peer] = Pairs::sockets();
    [$c, $cPeer] = Pairs::sockets();
    [$waiter, $other] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $waiter);
    $inherited = (fn(): array => [$this->context, $this->watchers[(int) $a]])->call($driver);
    (function (): void {
        $this->process = -1;
    })->call($driver);
    $driver->unwatch($a, false, $waiter);

    expect($inherited[1])->toBeInstanceOf(Watcher::class)
        ->and($inherited[1] instanceof Watcher && $inherited[1]->isActive())->toBeTrue()
        ->and((fn(): mixed => $this->context)->call($driver))->toBe($inherited[0])
        ->and($driver->watching())->toBe(0);

    $driver->watch($c, false, $other);
    fwrite($peer, 'x');
    fwrite($cPeer, 'x');

    expect($driver->wait(0))->toBe([$other])
        ->and($inherited[1] instanceof Watcher && $inherited[1]->isActive())->toBeTrue()
        ->and((fn(): mixed => $this->context)->call($driver))->not->toBe($inherited[0])
        ->and((fn(): int => $this->process)->call($driver))->toBe(getmypid())
        ->and((fn(): array => array_keys($this->watchers))->call($driver))->toBe([(int) $c]);
});

it('rebuilds its context at the next wait in a new process when a watch there changed nothing that is armed', function (): void {
    $driver = new PollDriver();
    [$a, $peer] = Pairs::sockets();
    [$first, $second] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $first);
    $inherited = (fn(): array => [$this->context, $this->watchers[(int) $a]])->call($driver);
    (function (): void {
        $this->process = -1;
    })->call($driver);
    $driver->watch($a, false, $second);

    expect((fn(): mixed => $this->context)->call($driver))->toBe($inherited[0]);

    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([$first, $second])
        ->and($inherited[1] instanceof Watcher && $inherited[1]->isActive())->toBeTrue()
        ->and((fn(): mixed => $this->context)->call($driver))->not->toBe($inherited[0])
        ->and((fn(): int => $this->process)->call($driver))->toBe(getmypid());
});

it('keeps a stream armed after it is reported until the loop next asks what it watches with no new waiter on it', function (): void {
    $driver = new PollDriver();
    [$a, $aPeer] = Pairs::sockets();
    [$first, $second] = [new stdClass(), new stdClass()];
    $armed = fn(): array => [array_keys($this->streams), $this->masks];
    $driver->watch($a, false, $first);
    fwrite($aPeer, 'x');

    expect($driver->wait(0))->toBe([$first])->and($armed->call($driver))->toBe([[(int) $a], [(int) $a => 1]]);

    $driver->watch($a, false, $second);

    expect($driver->watching())->toBe(1)->and($armed->call($driver))->toBe([[(int) $a], [(int) $a => 1]])
        ->and($driver->wait(0))->toBe([$second])
        ->and($driver->watching())->toBe(0)
        ->and($armed->call($driver))->toBe([[], []]);
});

it('lets go of a file it cannot poll once no one waits on it', function (): void {
    $driver = new PollDriver();
    $file = fopen(__FILE__, 'r');
    $waiter = new stdClass();

    expect($file)->toBeResource();

    $driver->watch($file, false, $waiter);
    $driver->unwatch($file, false, $waiter);

    expect($driver->watching())->toBe(0)->and((fn(): array => [$this->streams, $this->unpolled])->call($driver))->toBe([[], []]);
});

it('leaves out of a context it rebuilds in a new process a stream it kept armed with no one waiting', function (): void {
    $driver = new PollDriver();
    [$a, $aPeer] = Pairs::sockets();
    [$c, $cPeer] = Pairs::sockets();
    [$served, $other] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $served);
    fwrite($aPeer, 'x');

    expect($driver->wait(0))->toBe([$served]);

    $inherited = (fn(): array => [$this->context, $this->watchers[(int) $a]])->call($driver);
    (function (): void {
        $this->process = -1;
    })->call($driver);
    $driver->watch($c, false, $other);
    fwrite($cPeer, 'x');

    expect($driver->wait(0))->toBe([$other])
        ->and($inherited[1] instanceof Watcher && $inherited[1]->isActive())->toBeTrue()
        ->and((fn(): mixed => $this->context)->call($driver))->not->toBe($inherited[0])
        ->and((fn(): array => array_keys($this->streams))->call($driver))->toBe([(int) $c]);
});

it('narrows a stream left armed for both directions to the one still waited on', function (): void {
    $driver = new PollDriver();
    [$a, $aPeer] = Pairs::sockets();
    [$reader, $writer] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $reader);
    $driver->watch($a, true, $writer);
    $driver->unwatch($a, true, $writer);

    expect($driver->watching())->toBe(1)->and((fn(): array => $this->masks)->call($driver))->toBe([(int) $a => 1]);

    fwrite($aPeer, 'x');

    expect($driver->wait(0))->toBe([$reader]);
});

it('lets go at shutdown of the context of every driver built in another process, and only of those', function (): void {
    [$a, $peer] = Pairs::sockets();
    [$inherited, $own] = [new PollDriver(), new PollDriver()];
    $inherited->watch($a, false, new stdClass());
    $own->watch($a, true, new stdClass());
    $release = static function (): void {
        self::release();
    };
    $state = fn(): array => [$this->context, $this->watchers];
    Closure::bind($release, null, PollDriver::class)();
    $kept = $state->call($inherited);
    (function (): void {
        $this->process = -1;
    })->call($inherited);
    Closure::bind($release, null, PollDriver::class)();

    expect($kept[0])->toBeInstanceOf(Context::class)
        ->and($state->call($inherited))->toBe([null, []])
        ->and($state->call($own)[0])->toBeInstanceOf(Context::class)
        ->and($state->call($own)[1])->toHaveCount(1);
});

it('lets go at shutdown of what it armed in another process, so a wait there registers the stream again', function (): void {
    $driver = new PollDriver();
    [$a, $peer] = Pairs::sockets();
    [$before, $after] = [new stdClass(), new stdClass()];
    fwrite($peer, 'x');
    $driver->watch($a, false, $before);

    expect($driver->wait(0))->toBe([$before])->and((fn(): array => [$this->masks, $this->lingering])->call($driver))->toBe([[(int) $a => 1], [(int) $a => true]]);

    (function (): void {
        $this->process = -1;
    })->call($driver);
    Closure::bind(static function (): void {
        self::release();
    }, null, PollDriver::class)();

    expect((fn(): array => [$this->context, $this->watchers, $this->masks, $this->lingering])->call($driver))->toBe([null, [], [], []]);

    $driver->watch($a, false, $after);

    expect($driver->wait(0))->toBe([$after])->and($driver->watching())->toBe(0)
        ->and((fn(): int => $this->process)->call($driver))->toBe(getmypid());
});

it('reports nothing, and fails nothing, when a stream it armed fires with no one waiting on it', function (): void {
    $driver = new PollDriver();
    [$a, $peer] = Pairs::sockets();
    [$gone, $later] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $gone);
    (function () use ($a): void {
        unset($this->waiters[(int) $a]);
        $this->watching = 0;
    })->call($driver);
    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(0);

    $driver->watch($a, false, $later);

    expect($driver->wait(0))->toBe([$later]);
});

it('leaves nothing behind for the drivers it has freed, however many there were', function (): void {
    $use = static function (int $drivers): int {
        gc_collect_cycles();
        $before = memory_get_usage();

        for ($i = 0; $i < $drivers; ++$i) {
            $driver = new PollDriver();
            [$a, $peer] = Pairs::sockets();
            $waiter = new stdClass();
            $driver->watch($a, false, $waiter);
            $driver->unwatch($a, false, $waiter);
            fclose($a);
            fclose($peer);
            unset($driver);
        }

        gc_collect_cycles();

        return memory_get_usage() - $before;
    };
    $use(100);

    expect($use(4_000) - $use(400))->toBeLessThan(65_536);
});

it('lets a failed wait reach the caller unchanged unless a signal interrupted it', function (): void {
    $driver = new PollDriver();
    [$a, $peer] = Pairs::sockets();
    $driver->watch($a, false, new stdClass());

    try {
        Context::$waitFailure = FailedPollWaitException::ERROR_INVALID;

        expect(fn() => $driver->wait(0))->toThrow(function (FailedPollWaitException $failure): void {
            expect($failure->getMessage())->toBe('Poll wait failed')->and($failure->getCode())->toBe(FailedPollWaitException::ERROR_INVALID);
        });

        Context::$waitFailure = FailedPollWaitException::ERROR_INTERRUPTED;

        expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(1);
    } finally {
        Context::$waitFailure = null;
    }
})->skip(PHP_VERSION_ID >= 80_600, 'needs the stand-in to fail a wait');

it('fails a wait a signal interrupts with the code Io\Poll names ERROR_INTERRUPTED', function (): void {
    [$a, $peer] = Pairs::sockets();
    $context = new Context();
    $context->add(new StreamPollHandle($a), [Event::Read]);
    $async = pcntl_async_signals(true);
    pcntl_signal(SIGALRM, static function (): void {});

    try {
        pcntl_alarm(1);

        expect(fn() => $context->wait(Duration::fromNanoseconds(3_000_000_000)))->toThrow(function (FailedPollWaitException $failure): void {
            expect($failure->getCode())->toBe(FailedPollWaitException::ERROR_INTERRUPTED);
        });
    } finally {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_async_signals($async);
    }
})->skip(!extension_loaded('pcntl'), 'needs pcntl to send a signal');

it('keeps the parent watching a stream a forked child unwatches before anything else', function (): void {
    $driver = new PollDriver();
    [$a, $b] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    $pid = pcntl_fork();

    if ($pid === 0) {
        try {
            $driver->unwatch($a, false, $waiter);
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    $status = Forks::reap($pid);
    fwrite($b, 'x');

    expect($driver->wait(0))->toBe([$waiter])->and(pcntl_wifsignaled($status))->toBeTrue();
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('keeps the parent watching a stream a forked child still watches when it exits', function (): void {
    $script = <<<'PHP'
        use PsrComponents\Async\Internal\PollDriver;

        final class Holder
        {
            public static ?PollDriver $driver = null;
        }

        [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($a, false);
        $driver = Holder::$driver = new PollDriver();
        $waiter = new stdClass();
        $driver->watch($a, false, $waiter);
        $pid = pcntl_fork();

        if ($pid === 0) {
            exit(0);
        }

        pcntl_waitpid($pid, $status);
        fwrite($b, 'x');
        Holder::$driver = null;
        echo 'parent ', (int) ($driver->wait(0) === [$waiter]), ' after exit ', pcntl_wexitstatus($status), "\n";
        PHP;
    [$status, $stdout, $stderr] = Script::run($script);

    expect([$status, $stdout, $stderr])->toBe([0, "parent 1 after exit 0\n", '']);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('keeps the parent watching a stream a forked child watches again and waits on', function (): void {
    $driver = new PollDriver();
    [$a, $b] = Pairs::sockets();
    [$report, $reported] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    $pid = pcntl_fork();

    if ($pid === 0) {
        try {
            $driver->watch($a, false, new stdClass());
            fwrite($b, 'c');
            fwrite($report, (string) count($driver->wait(5_000_000_000)));
        } catch (Throwable $failure) {
            Forks::tell($report, $failure);
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    $child = Forks::hear($reported);
    $status = Forks::reap($pid);

    expect($child)->toBe('2')->and($driver->wait(0))->toBe([$waiter])->and(pcntl_wifsignaled($status))->toBeTrue();
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('lets a forked child wait again, at its shutdown, on a stream that was armed before the fork', function (): void {
    $script = <<<'PHP'
        use PsrComponents\Async\Internal\PollDriver;

        [$a, $b] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($a, false);
        $driver = new PollDriver();
        fwrite($b, 'x');
        $driver->watch($a, false, new stdClass());
        echo 'armed ', count($driver->wait(0)), "\n";
        $pid = pcntl_fork();

        if ($pid === 0) {
            register_shutdown_function(static function () use ($driver, $a): void {
                $driver->watch($a, false, new stdClass());
                echo 'child ', count($driver->wait(2_000_000_000)), "\n";
            });

            exit(0);
        }

        pcntl_waitpid($pid, $status);
        $again = new stdClass();
        $driver->watch($a, false, $again);
        echo 'parent ', (int) ($driver->wait(0) === [$again]), ' after exit ', pcntl_wexitstatus($status), "\n";
        PHP;
    [$status, $stdout, $stderr] = Script::run($script);

    expect([$status, $stdout, $stderr])->toBe([0, "armed 1\nchild 1\nparent 1 after exit 0\n", '']);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('finishes a parent task parked on a stream when the run of a forked child fails before it waits on anything', function (): void {
    [$a, $b] = Pairs::sockets();
    $pid = -1;

    try {
        $seen = new Runtime()->run(static function () use ($a, $b, &$pid): string {
            return Scope::open(static function (Scope $scope) use ($a, $b, &$pid): string {
                $parent = $scope->spawn(static function () use ($a): string {
                    Io::readable($a);

                    return (string) fread($a, 1);
                });
                Task::pass();
                $pid = pcntl_fork();

                if ($pid === 0) {
                    throw new RuntimeException('The child failed.');
                }

                Forks::reap($pid);
                fwrite($b, 'p');

                return $parent->await();
            }, timeout: 5);
        });
    } finally {
        if ($pid === 0) {
            posix_kill(posix_getpid(), SIGKILL);
        }
    }

    expect($seen)->toBe('p');
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('serves a child forked inside a run and its parent, each on its own', function (): void {
    [$a, $b] = Pairs::sockets();
    [$c, $d] = Pairs::sockets();
    [$report, $reported] = Pairs::sockets();
    $seen = new Runtime()->run(static fn(): array => Scope::open(static function (Scope $scope) use ($a, $b, $c, $d, $report, $reported): array {
        $parent = $scope->spawn(static function () use ($a): string {
            Io::readable($a);

            return (string) fread($a, 1);
        });
        Task::pass();
        $pid = pcntl_fork();

        if ($pid === 0) {
            try {
                fwrite($d, 'c');
                Io::readable($c);
                fwrite($report, (string) fread($c, 1));
            } catch (Throwable $failure) {
                Forks::tell($report, $failure);
            } finally {
                posix_kill(posix_getpid(), SIGKILL);
            }
        }

        try {
            Scope::open(static function () use ($reported): void {
                Io::readable($reported);
            }, timeout: Forks::SECONDS);
            $child = (string) fread($reported, 1_024);
        } catch (TimedOut) {
            $child = 'no report from the child within ' . Forks::SECONDS . ' seconds';
        }

        $status = Forks::reap($pid);
        fwrite($b, 'p');

        return [$pid > 0, $child, $parent->await(), pcntl_wifsignaled($status)];
    }));

    expect($seen)->toBe([true, 'c', 'p', true]);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('answers for a stream numbered 1,024 or higher', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $streams = [];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $streams[] = fopen(__FILE__, 'r');
        }

        $peer = $streams[] = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
        $client = $streams[] = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
        $driver = new PollDriver();
        $seen = [$driver->readable($client)];
        stream_socket_sendto($peer, 'x', 0, (string) stream_socket_get_name($client, false));
        usleep(20_000);
        $seen[] = $driver->readable($client);

        expect($seen)->toBe([false, true]);
    } finally {
        foreach ($streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(PHP_VERSION_ID < 80_600 || !function_exists('posix_setrlimit'), 'needs Io\Poll of PHP 8.6, which has no descriptor limit, and a descriptor limit it can raise to 1,200');

it('asks with a context of its own when stream_select() cannot answer, which it lets go of with the context of another process and makes again in this one', function (): void {
    $driver = new PollDriver();
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $client = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
    stream_socket_sendto($peer, 'x', 0, (string) stream_socket_get_name($client, false));
    Sockets::arrived($client, 'x');
    $asking = fn(): ?Context => $this->asking;
    $ask = fn(mixed $stream): bool => $this->ask($stream);
    $inherited = static function () use ($driver): void {
        (function (): void {
            $this->process = -1;
        })->call($driver);
    };
    $seen = [$ask->call($driver, $client)];
    $first = $asking->call($driver);
    $inherited();
    PollDriver::shed();
    $seen[] = $asking->call($driver);
    $seen[] = $ask->call($driver, $client);
    $second = $asking->call($driver);
    $inherited();
    Closure::bind(static function (): void {
        self::release();
    }, null, PollDriver::class)();
    $seen[] = $asking->call($driver);

    expect($seen)->toBe([true, null, true, null])
        ->and($first)->toBeInstanceOf(Context::class)
        ->and($second)->toBeInstanceOf(Context::class)->not->toBe($first);
});

it('answers a question stream_select() can answer without making a context of Io\\Poll', function (): void {
    $driver = new PollDriver();
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $client = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
    $seen = [$driver->readable($client)];
    stream_socket_sendto($peer, 'x', 0, (string) stream_socket_get_name($client, false));
    Sockets::arrived($client, 'x');
    $seen[] = $driver->readable($client);

    expect($seen)->toBe([false, true])->and((fn(): array => [$this->context, $this->asking])->call($driver))->toBe([null, null]);
});

it('answers whether the wait that woke a reader saw an error, on Linux, also after another task watched the stream, unwatched it and asked whether it is readable', function (?bool $error, bool $flagged): void {
    $driver = new PollDriver('Linux');
    [$a, $peer] = Pairs::sockets();
    [$other] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    fwrite($peer, 'x');

    try {
        if ($error !== null) {
            Context::$errors[(int) $a] = $error;
        }

        $seen = [$driver->wait(0), $driver->flagged($a)];
        $second = new stdClass();
        $driver->watch($a, false, $second);
        $driver->watch($a, true, $second);
        $driver->unwatch($a, false, $second);
        $driver->unwatch($a, true, $second);
        $seen[] = $driver->readable($a);
        $driver->watch($other, false, new stdClass());
        $seen[] = $driver->flagged($a);
    } finally {
        Context::$errors = [];
    }

    expect($seen)->toBe([[$waiter], $flagged, true, $flagged]);
})->with(['an error' => [true, true], 'no error' => [false, false], 'no entry' => [null, true]])->skip(PHP_VERSION_ID >= 80_600, 'needs the stand-in for Io\Poll, which can flag an error');

it('cannot tell once it has settled a stream no one waits on', function (): void {
    $driver = new PollDriver('Linux');
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    fwrite($peer, 'x');

    try {
        Context::$errors[(int) $a] = true;
        $seen = [$driver->wait(0), $driver->flagged($a), $driver->watching(), $driver->flagged($a)];
    } finally {
        Context::$errors = [];
    }

    expect($seen)->toBe([[$waiter], true, 0, null]);
})->skip(PHP_VERSION_ID >= 80_600, 'needs the stand-in for Io\Poll, which can flag an error');

it('cannot tell off Linux', function (?bool $error): void {
    $driver = new PollDriver('Darwin');
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    fwrite($peer, 'x');

    try {
        if ($error !== null) {
            Context::$errors[(int) $a] = $error;
        }

        $seen = [$driver->wait(0), $driver->flagged($a)];
    } finally {
        Context::$errors = [];
    }

    expect($seen)->toBe([[$waiter], null]);
})->with(['an error' => [true], 'no error' => [false], 'no entry' => [null]])->skip(PHP_VERSION_ID >= 80_600, 'needs the stand-in for Io\Poll, which can flag an error');

it('answers from the kernel, on Linux, that a connected UDP socket whose earlier datagram found a closed port has an error, and that one with a datagram has none, also after another task watched the stream, unwatched it and asked whether it is readable', function (): void {
    $closed = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $address = (string) stream_socket_get_name($closed, false);
    fclose($closed);
    $refused = stream_socket_client("udp://{$address}");
    fwrite($refused, 'x');
    usleep(20_000);
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $client = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
    stream_socket_sendto($peer, 'x', 0, (string) stream_socket_get_name($client, false));
    Sockets::arrived($client, 'x');
    $driver = new PollDriver();
    $seen = [];

    foreach (['refused' => $refused, 'with a datagram' => $client] as $name => $stream) {
        $waiter = new stdClass();
        $driver->watch($stream, false, $waiter);
        $woken = $driver->wait(1_000_000_000) === [$waiter];
        $first = $driver->flagged($stream);
        $second = new stdClass();
        $driver->watch($stream, false, $second);
        $driver->watch($stream, true, $second);
        $driver->unwatch($stream, false, $second);
        $driver->unwatch($stream, true, $second);
        $driver->readable($stream);
        $seen[$name] = [$woken, $first, $driver->flagged($stream)];
    }

    expect($seen)->toBe(['refused' => [true, true, true], 'with a datagram' => [true, false, false]]);
})->skip(PHP_VERSION_ID < 80_600 || PHP_OS_FAMILY !== 'Linux', 'needs Io\Poll of PHP 8.6 on Linux, where the kernel tells an error from a datagram');
