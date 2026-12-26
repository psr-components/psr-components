<?php

declare(strict_types=1);

use Io\Poll\Context;
use Io\Poll\FailedHandleAddException;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Io;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Pairs;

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
    $driver->watch($b, false, $later);
    fwrite($aPeer, 'x');
    fwrite($bPeer, 'x');

    expect($driver->watching())->toBe(2)->and($driver->wait(0))->toBe([$open, $later]);
})->skip(PHP_VERSION_ID >= 80_600 && !is_dir('/proc/self/fd'), 'needs /proc to find the epoll descriptor to add to itself');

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
            fwrite($d, 'c');
            Io::readable($c);
            fwrite($report, (string) fread($c, 1));
            posix_kill(posix_getpid(), SIGKILL);
        }

        Io::readable($reported);
        $child = (string) fread($reported, 1);
        pcntl_waitpid($pid, $status);
        fwrite($b, 'p');

        return [$pid > 0, $child, $parent->await(), pcntl_wifsignaled($status)];
    }));

    expect($seen)->toBe([true, 'c', 'p', true]);
})->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');
