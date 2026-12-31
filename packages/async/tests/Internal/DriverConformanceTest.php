<?php

declare(strict_types=1);

use Io\Poll\Context;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;
use PsrComponents\Async\Tests\Support\Forks;
use PsrComponents\Async\Tests\Support\Handled;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\Sockets;

dataset('drivers', [
    'select' => fn(): Driver => new SelectDriver(),
    'poll' => fn(): Driver => new PollDriver(),
    'poll, deciding as it does outside Linux' => function (): Driver {
        if (PHP_VERSION_ID < 80_600) {
            Context::$kqueue = true;
        }

        return new PollDriver('Darwin');
    },
    ...(PHP_VERSION_ID < 80_600 && PHP_OS_FAMILY !== 'Linux' ? ['poll, deciding as it does on Linux' => fn(): Driver => new PollDriver('Linux')] : []),
]);

afterEach(function (): void {
    if (PHP_VERSION_ID < 80_600) {
        Context::$kqueue = false;
    }
});

it('reports nothing while nothing is ready', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $driver->watch($a, false, new stdClass());

    expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(1);
})->with('drivers');

it('returns a readable stream once and stops watching it', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    fwrite($peer, 'x');
    $driver->watch($a, false, $waiter);

    expect($driver->wait(0))->toBe([$waiter])->and($driver->watching())->toBe(0)->and($driver->wait(0))->toBe([]);
})->with('drivers');

it('reads nothing of a stream that is readable when it first watches it', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    fwrite($peer, 'xy');
    $driver->watch($a, false, $waiter);

    expect($driver->wait(0))->toBe([$waiter])->and(fread($a, 8))->toBe('xy');
})->with('drivers');

it('reports a stream left unread again when watched again', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    fwrite($peer, 'x');
    $driver->watch($a, false, $waiter);
    $driver->wait(0);
    $driver->watch($a, false, $waiter);

    expect($driver->wait(0))->toBe([$waiter]);
})->with('drivers');

it('waits out the time when a stream it reported is left unread and no one waits on it', function (Closure $make): void {
    $driver = $make();
    [$a, $aPeer] = Pairs::sockets();
    [$c, $cPeer] = Pairs::sockets();
    $waiter = new stdClass();
    fwrite($aPeer, 'x');
    $driver->watch($a, false, $waiter);
    $driver->wait(0);
    $driver->watch($c, false, new stdClass());
    $start = hrtime(true);

    expect($driver->wait(20_000_000))->toBe([])->and(hrtime(true) - $start)->toBeGreaterThanOrEqual(20_000_000)
        ->and($driver->watching())->toBe(1);
})->with('drivers');

it('returns a writable stream', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, true, $waiter);

    expect($driver->wait(0))->toBe([$waiter]);
})->with('drivers');

it('returns only the direction that is ready', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    [$reader, $writer] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $reader);
    $driver->watch($a, true, $writer);

    expect($driver->wait(0))->toBe([$writer])->and($driver->watching())->toBe(1);

    $driver->unwatch($a, false, $reader);

    expect($driver->watching())->toBe(0)->and($driver->wait(0))->toBe([]);
})->with('drivers');

it('counts bytes PHP has buffered as readable', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    fwrite($peer, 'ab');

    expect(fread($a, 1))->toBe('a');

    $driver->watch($a, false, $waiter);

    expect($driver->wait(0))->toBe([$waiter]);
})->with('drivers');

it('counts bytes PHP and OpenSSL have buffered on a TLS stream as readable', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::tls();
    $waiter = new stdClass();
    Pairs::send($peer, str_repeat('x', 16_384));

    expect(Pairs::receive($a, 1))->toBe('x');

    $driver->watch($a, false, $waiter);

    expect($driver->wait(0))->toBe([$waiter])->and(fread($a, 8_191))->toBe(str_repeat('x', 8_191));

    $driver->watch($a, false, $waiter);

    expect($driver->wait(0))->toBe([$waiter]);
})->with('drivers')->skip(!extension_loaded('openssl'), 'needs ext-openssl to make a TLS connection');

it('returns a stream whose peer has closed', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    fclose($peer);
    $driver->watch($a, false, $waiter);

    expect($driver->wait(0))->toBe([$waiter]);
})->with('drivers');

it('refuses a stream that is already closed', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    fclose($a);

    expect(fn() => $driver->watch($a, false, new stdClass()))->toThrow(function (InvalidOption $error): void {
        expect($error->option)->toBe('stream')
            ->and($error->reason)->toBe('must be an open stream resource, not resource (closed); pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()');
    });
})->with('drivers');

it('refuses what is not a stream and goes on working', function (Closure $make, Closure $value, string $type): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();

    expect(fn() => $driver->watch($value(), false, new stdClass()))->toThrow(function (InvalidOption $error) use ($type): void {
        expect($error->option)->toBe('stream')
            ->and($error->reason)->toBe("must be an open stream resource, not {$type}; pass a socket, a pipe or a file that is still open, such as one from stream_socket_client() or fopen()");
    });

    $driver->watch($a, true, $waiter);

    expect($driver->watching())->toBe(1)->and($driver->wait(0))->toBe([$waiter]);
})->with('drivers')->with([
    'null' => [fn(): mixed => null, 'null'],
    'an int' => [fn(): mixed => 42, 'int'],
    'an object' => [fn(): mixed => new stdClass(), 'stdClass'],
    'a stream context' => [fn(): mixed => stream_context_create(), 'resource (stream-context)'],
]);

it('refuses a stream it cannot watch for readiness and goes on working', function (Closure $make, Closure $open, bool $write): void {
    $driver = $make();
    $stream = $open();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();

    expect($stream)->toBeResource();

    foreach ([1, 2] as $attempt) {
        expect(fn() => $driver->watch($stream, $write, new stdClass()))->toThrow(function (InvalidOption $error): void {
            expect($error->option)->toBe('stream')
                ->and($error->reason)->toBe('cannot be watched for readiness, since it has no descriptor the operating system can poll; pass a socket, a pipe or a file');
        });
    }

    $driver->watch($a, true, $waiter);

    expect($driver->watching())->toBe(1)->and($driver->wait(0))->toBe([$waiter]);
})->with('drivers')->with([
    'php://memory for reading' => [fn(): mixed => fopen('php://memory', 'r+'), false],
    'php://memory for writing' => [fn(): mixed => fopen('php://memory', 'r+'), true],
    'a directory handle' => [fn(): mixed => opendir(__DIR__), false],
]);

it('reports a file ready for reading and writing at once, as select() does', function (Closure $make, Closure $open): void {
    $driver = $make();
    $file = $open();
    [$reader, $writer] = [new stdClass(), new stdClass()];

    expect($file)->toBeResource();

    $driver->watch($file, false, $reader);
    $driver->watch($file, true, $writer);

    expect($driver->wait(null))->toBe([$reader, $writer])->and($driver->watching())->toBe(0)->and($driver->wait(0))->toBe([]);

    $driver->watch($file, true, $writer);

    expect($driver->wait(0))->toBe([$writer]);
})->with('drivers')->with([
    'a regular file' => [fn(): mixed => fopen(__FILE__, 'r')],
    'php://temp' => [fn(): mixed => fopen('php://temp', 'r+')],
    'a regular file at its end' => [function (): mixed {
        $file = fopen(__FILE__, 'r');

        if ($file !== false) {
            fseek($file, 0, SEEK_END);
        }

        return $file;
    }],
    'an empty temporary file' => [fn(): mixed => tmpfile()],
]);

it('watches a pipe until there is something to read, though PHP calls it a file', function (Closure $make): void {
    $driver = $make();
    $process = proc_open([PHP_BINARY, '-r', 'fgets(STDIN); echo "x";'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
    $waiter = new stdClass();

    expect($process)->toBeResource()->and(stream_get_meta_data($pipes[1])['stream_type'])->toBe('STDIO');

    try {
        $driver->watch($pipes[1], false, $waiter);

        expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(1);

        fwrite($pipes[0], "\n");

        expect($driver->wait(5_000_000_000))->toBe([$waiter])->and(fread($pipes[1], 1))->toBe('x');
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($process);
    }
})->with('drivers')->skip(PHP_OS_FAMILY === 'Windows', 'needs pipes that can be polled');

it('reports /dev/null readable and writable, as select() does', function (Closure $make, string $mode, bool $write): void {
    $driver = $make();
    $null = fopen('/dev/null', $mode);
    $waiter = new stdClass();

    expect($null)->toBeResource();

    $driver->watch($null, $write, $waiter);

    expect($driver->wait(null))->toBe([$waiter])->and($driver->watching())->toBe(0);
})->with('drivers')->with([
    'opened for reading' => ['r', false],
    'opened for writing' => ['w', true],
])->skip(PHP_OS_FAMILY === 'Windows', 'needs /dev/null');

it('passes over a file closed while it is watched', function (Closure $make): void {
    $driver = $make();
    $file = fopen(__FILE__, 'r');
    [$a, $peer] = Pairs::sockets();
    [$closed, $open] = [new stdClass(), new stdClass()];

    expect($file)->toBeResource();

    $driver->watch($file, false, $closed);
    $driver->watch($a, true, $open);
    fclose($file);

    expect($driver->wait(0))->toBe([$open])->and($driver->watching())->toBe(0);

    $driver->unwatch($file, false, $closed);

    expect($driver->watching())->toBe(0);
})->with('drivers');

it('watches a persistent stream', function (Closure $make): void {
    $driver = $make();
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    $address = $listener === false ? false : stream_socket_get_name($listener, false);
    $client = $address === false ? false : stream_socket_client("tcp://{$address}", flags: STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT);
    $waiter = new stdClass();

    expect($client)->toBeResource()->and(get_resource_type($client))->toBe('persistent stream');

    $driver->watch($client, true, $waiter);

    expect($driver->wait(0))->toBe([$waiter]);

    fclose($client);
})->with('drivers');

it('passes over a stream closed during a wait', function (Closure $make): void {
    $driver = $make();
    [$a, $aPeer] = Pairs::sockets();
    [$c, $cPeer] = Pairs::sockets();
    [$aWaiter, $cWaiter] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $aWaiter);
    $driver->watch($c, false, $cWaiter);
    fclose($a);
    fwrite($cPeer, 'x');

    expect($driver->wait(0))->toBe([$cWaiter]);

    $driver->unwatch($a, false, $aWaiter);

    expect($driver->watching())->toBe(0);
})->with('drivers');

it('waits out the time when every stream it watches was closed', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    fclose($a);
    $start = hrtime(true);

    expect($driver->wait(20_000_000))->toBe([])->and(hrtime(true) - $start)->toBeGreaterThanOrEqual(20_000_000);

    $driver->unwatch($a, false, $waiter);

    expect($driver->watching())->toBe(0);
})->with('drivers');

it('returns two waiters on one stream in the order they were armed', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    [$first, $second] = [new stdClass(), new stdClass()];
    $driver->watch($a, false, $first);
    $driver->watch($a, false, $second);
    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([$first, $second]);
})->with('drivers');

it('returns waiters on several streams and directions in the order they were armed', function (Closure $make): void {
    $driver = $make();
    [$a, $aPeer] = Pairs::sockets();
    [$b, $bPeer] = Pairs::sockets();
    $waiters = [new stdClass(), new stdClass(), new stdClass(), new stdClass()];
    fwrite($aPeer, 'x');
    fwrite($bPeer, 'x');
    $driver->watch($b, true, $waiters[0]);
    $driver->watch($a, false, $waiters[1]);
    $driver->watch($b, false, $waiters[2]);
    $driver->watch($a, true, $waiters[3]);

    expect($driver->wait(0))->toBe($waiters)->and($driver->watching())->toBe(0);
})->with('drivers');

it('forgets a waiter that is unwatched and ignores one it does not hold', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    [$first, $second, $writer] = [new stdClass(), new stdClass(), new stdClass()];
    $driver->watch($a, false, $first);
    $driver->watch($a, false, $second);
    $driver->watch($a, true, $writer);
    $driver->unwatch($a, true, $writer);
    $driver->unwatch($a, false, $first);
    $driver->unwatch($a, false, $first);
    $driver->unwatch($a, true, $second);
    $driver->unwatch($peer, false, $second);

    expect($driver->watching())->toBe(1)->and($driver->wait(0))->toBe([]);

    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([$second]);
})->with('drivers');

it('returns a ready stream when given a limit beyond what select() takes', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    fwrite($peer, 'x');
    $driver->watch($a, false, $waiter);

    expect($driver->wait(PHP_INT_MAX))->toBe([$waiter]);
})->with('drivers');

it('sleeps for the time given when it watches nothing', function (Closure $make): void {
    $driver = $make();
    $start = hrtime(true);

    expect($driver->wait(20_000_000))->toBe([])->and(hrtime(true) - $start)->toBeGreaterThanOrEqual(20_000_000);
})->with('drivers');

it('returns at once when it watches nothing and is given no limit', function (Closure $make): void {
    $driver = $make();
    $start = hrtime(true);

    expect($driver->wait(null))->toBe([])->and(hrtime(true) - $start)->toBeLessThan(1_000_000_000);
})->with('drivers');

it('waits out the time when nothing becomes ready', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $driver->watch($a, false, new stdClass());
    $start = hrtime(true);

    expect($driver->wait(20_000_000))->toBe([])->and(hrtime(true) - $start)->toBeGreaterThanOrEqual(20_000_000)
        ->and($driver->watching())->toBe(1);
})->with('drivers');

it('waits with no limit until a stream is ready', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    fwrite($peer, 'x');
    $driver->watch($a, false, $waiter);

    expect($driver->wait(null))->toBe([$waiter]);
})->with('drivers');

it('returns nothing, and warns of nothing, when a signal interrupts a wait', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $signalled = false;
    $async = pcntl_async_signals(true);
    pcntl_signal(SIGALRM, function () use (&$signalled): void {
        $signalled = true;
    });

    try {
        pcntl_alarm(1);
        $driver->watch($a, false, new stdClass());

        expect($driver->wait(3_000_000_000))->toBe([])->and($signalled)->toBeTrue();
    } finally {
        pcntl_alarm(0);
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_async_signals($async);
    }
})->with('drivers')->skip(!extension_loaded('pcntl'), 'needs pcntl to send a signal');

it('does not return a waiter that was unwatched before its stream turned ready', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    $driver->wait(0);
    $driver->unwatch($a, false, $waiter);
    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([])->and($driver->watching())->toBe(0);
})->with('drivers');

it('returns once a waiter that was unwatched and watched again on the same stream', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    $waiter = new stdClass();

    for ($i = 0; $i < 3; ++$i) {
        $driver->watch($a, false, $waiter);
        $driver->wait(0);
        $driver->unwatch($a, false, $waiter);
    }

    $driver->watch($a, false, $waiter);
    fwrite($peer, 'x');

    expect($driver->wait(0))->toBe([$waiter])->and($driver->watching())->toBe(0)->and($driver->wait(0))->toBe([]);
})->with('drivers');

it('answers a stream watched as blocked each time bytes arrive after it is drained', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();

    for ($round = 1; $round <= 3; ++$round) {
        $waiter = new stdClass();
        Pairs::drain($a);
        $driver->watch($a, false, $waiter, true);

        expect($driver->wait(0))->toBe([]);

        fwrite($peer, str_repeat('x', $round));

        expect($driver->wait(1_000_000_000))->toBe([$waiter])->and($driver->watching())->toBe(0)->and(fread($a, 16))->toBe(str_repeat('x', $round));
    }
})->with('drivers');

it('answers each direction of a stream watched as blocked by its own event', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    [$reader, $writer] = [new stdClass(), new stdClass()];
    Pairs::fill($a);
    Pairs::drain($a);
    $driver->watch($a, false, $reader, true);
    $driver->watch($a, true, $writer, true);

    expect($driver->wait(0))->toBe([]);

    fwrite($peer, 'x');

    expect($driver->wait(1_000_000_000))->toBe([$reader])->and($driver->watching())->toBe(1);

    Pairs::drain($peer);

    expect($driver->wait(1_000_000_000))->toBe([$writer])->and($driver->watching())->toBe(0);
})->with('drivers');

it('answers at once a waiter that is not blocked on a readable stream a blocked waiter registered', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    [$blocked, $looking] = [new stdClass(), new stdClass()];
    Pairs::drain($a);
    $driver->watch($a, false, $blocked, true);
    fwrite($peer, 'x');

    expect($driver->wait(1_000_000_000))->toBe([$blocked]);

    $driver->watch($a, false, $looking);

    expect($driver->wait(0))->toBe([$looking])->and($driver->watching())->toBe(0);
})->with('drivers');

it('watches nothing once a stream a blocked waiter registered is closed', function (Closure $make): void {
    $driver = $make();
    [$a, $peer] = Pairs::sockets();
    [$c, $cPeer] = Pairs::sockets();
    [$answered, $left, $other] = [new stdClass(), new stdClass(), new stdClass()];
    Pairs::drain($a);
    $driver->watch($a, false, $answered, true);
    fwrite($peer, 'x');

    expect($driver->wait(1_000_000_000))->toBe([$answered]);

    Pairs::drain($a);
    $driver->watch($a, false, $left, true);
    fclose($a);
    $driver->unwatch($a, false, $left);

    expect($driver->watching())->toBe(0);

    $driver->watch($c, true, $other, true);

    expect($driver->wait(0))->toBe([$other])->and($driver->watching())->toBe(0);
})->with('drivers');

it('answers in a forked child a stream it watches as blocked', function (Closure $make): void {
    $driver = $make();
    [$a, $b] = Pairs::sockets();
    [$report, $reported] = Pairs::sockets();
    $waiter = new stdClass();
    Pairs::drain($a);
    $driver->watch($a, false, $waiter, true);
    $pid = pcntl_fork();

    if ($pid === 0) {
        try {
            $driver->watch($a, false, new stdClass(), true);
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

    expect($child)->toBe('2')->and($driver->wait(1_000_000_000))->toBe([$waiter])->and(pcntl_wifsignaled($status))->toBeTrue();
})->with('drivers')->skip(!function_exists('pcntl_fork'), 'needs pcntl to fork');

it('answers that a socket with a datagram waiting is readable now, and that an idle one is not', function (Closure $make): void {
    $driver = $make();
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $client = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
    stream_socket_sendto($peer, 'x', 0, (string) stream_socket_get_name($client, false));
    Sockets::arrived($client, 'x');
    $seen = [$driver->readable($client)];
    stream_socket_recvfrom($client, 8);
    $seen[] = $driver->readable($client);

    expect($seen)->toBe([true, false]);
})->with('drivers');

it('answers that a connected datagram socket whose peer refused is readable now', function (Closure $make): void {
    $driver = $make();
    $closed = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($closed, false), ':'), 1);
    fclose($closed);
    $client = stream_socket_client('udp://127.0.0.1:' . $port);
    stream_socket_sendto($client, 'x');
    usleep(20_000);

    expect($driver->readable($client))->toBeTrue();
})->with('drivers');

it('answers without returning, waking or forgetting a waiter, on the stream it asks about or another', function (Closure $make): void {
    $driver = $make();
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $a = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
    $b = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
    $waiter = new stdClass();
    $driver->watch($a, false, $waiter);
    stream_socket_sendto($peer, 'x', 0, (string) stream_socket_get_name($a, false));
    Sockets::arrived($a, 'x');

    expect([$driver->readable($a), $driver->readable($b), $driver->watching(), $driver->wait(0), $driver->watching()])->toBe([true, false, 1, [$waiter], 0]);
})->with('drivers');

it('keeps nothing of a stream it was asked about: the stream is closed and a wait warns of nothing', function (Closure $make): void {
    $driver = $make();
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $client = stream_socket_client('udp://' . stream_socket_get_name($peer, false));
    $driver->readable($client);
    fclose($client);
    [$waited, $warnings] = Handled::warnings(static fn(): array => $driver->wait(0));

    expect([$driver->watching(), $waited, $warnings])->toBe([0, [], []]);
})->with('drivers');
