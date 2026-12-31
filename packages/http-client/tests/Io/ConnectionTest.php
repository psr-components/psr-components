<?php

declare(strict_types=1);

use PsrComponents\Async\Net\Connection as NetConnection;
use PsrComponents\Async\Task;
use PsrComponents\Async\Testing\Loopback;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Http\Client\Internal\Http2\Session;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Http3\ScriptedQuic;
use PsrComponents\Http\Client\Tests\Support\Loopbacks;
use PsrComponents\Http\Client\Tests\Support\Tasks;

/** @return array{Connection, NetConnection} */
function loopbackConnection(string $protocol = '1.1', int $buffer = 65_536): array
{
    [$near, $far] = Loopback::pair($buffer);

    return [new Connection('http://a:80', $near, $protocol), $far];
}

function readAll(NetConnection $peer, int $bytes): string
{
    $read = '';

    while (strlen($read) < $bytes && ($data = $peer->read(65_536, 5)) !== '' && $data !== null) {
        $read .= $data;
    }

    return $read;
}

it('waits for the socket to drain when its buffer is full, up to the deadline', function (): void {
    [$connection, $peer] = loopbackConnection();
    $started = hrtime(true);

    try {
        Tasks::run(static fn() => $connection->write(str_repeat('x', 8 * 1024 * 1024), Deadline::in(0.2)));
        $this->fail('The write should have timed out.');
    } catch (Failure $failure) {
        expect($failure->failure)->toBe(NetworkFailure::Timeout)
            ->and($connection->wrote)->toBeTrue()
            ->and($connection->reusable)->toBeFalse()
            ->and((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(0.19);
    }

    $peer->close();
});

it('finishes the write once the peer drains a full buffer', function (): void {
    [$connection, $peer] = loopbackConnection();
    $read = Tasks::run(static function () use ($connection, $peer): int {
        $reader = Tasks::spawn(static function () use ($peer): int {
            Task::sleep(0.1);

            return strlen(readAll($peer, 8 * 1024 * 1024));
        });
        $connection->write(str_repeat('x', 8 * 1024 * 1024), Deadline::in(10));

        return $reader->await();
    });
    $connection->close();

    expect($read)->toBe(8 * 1024 * 1024);
});

it('fails a read at the timeout even while data keeps arriving', function (): void {
    [$connection, $peer] = loopbackConnection();
    $peer->write(str_repeat('x', 1_000));
    $deadline = Deadline::in(0);
    usleep(1_000);

    expect(fn() => Tasks::run(static fn(): string => $connection->read($deadline)))->toThrow(Failure::class, 'the timeout passed');
});

it('waits for data to arrive and returns it', function (): void {
    [$connection, $peer] = loopbackConnection();
    $read = Tasks::run(static function () use ($connection, $peer): string {
        Tasks::spawn(static function () use ($peer): void {
            Task::sleep(0.02);
            $peer->write('late');
        });

        return $connection->read(Deadline::in(5));
    });

    expect($read)->toBe('late');
});

it('fails a read at once when a shared connection is closed under it', function (): void {
    [$connection, $peer] = loopbackConnection('2');
    [$failure, $elapsed] = Tasks::run(static function () use ($connection): array {
        Tasks::spawn(static function () use ($connection): void {
            Task::sleep(0.05);
            $connection->close();
        });
        $started = hrtime(true);

        try {
            $connection->read(Deadline::in(5));
        } catch (Failure $caught) {
            return [$caught, (hrtime(true) - $started) / 1e9];
        }

        return [null, 0.0];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe('the connection was closed while the request waited on it')
        ->and($elapsed)->toBeLessThan(1.0)
        ->and($peer->read(timeout: 0))->toBe('');
});

it('fails a read as Closed when the connection is already closed', function (): void {
    [$connection, $peer] = loopbackConnection('2');
    $connection->close();

    expect(fn() => $connection->read(Deadline::in(5)))->toThrow(Failure::class, 'the connection was closed while the request waited on it')
        ->and($peer->read(timeout: 0))->toBe('');
});

it('fails a read as Closed, the connection no longer reusable, when the server resets it', function (): void {
    [$connection, $peer] = loopbackConnection();
    $connection->write('unread', Deadline::in(1));
    $peer->close();

    expect(fn() => $connection->read(Deadline::in(1)))->toThrow(Failure::class, 'the server reset the connection before the response was complete')
        ->and($connection->reusable)->toBeFalse();
});

it('reads the end of the stream as an empty string and leaves the connection unusable', function (): void {
    [$connection, $peer] = loopbackConnection();
    $peer->close();

    expect([$connection->read(Deadline::in(1)), $connection->reusable])->toBe(['', false]);
});

it('fails a write as Closed when the server has gone, and when the connection is closed', function (): void {
    [$gone, $peer] = loopbackConnection();
    $peer->close();
    [$closed] = loopbackConnection();
    $closed->close();
    $failures = [];

    foreach ([$gone, $closed] as $connection) {
        try {
            $connection->write('GET / HTTP/1.1', Deadline::in(1));
        } catch (Failure $failure) {
            $failures[] = [$failure->failure, $failure->getMessage(), $connection->reusable, $connection->wrote];
        }
    }

    expect($failures)->toBe([
        [NetworkFailure::Closed, 'the server closed the connection while the request was being sent', false, false],
        [NetworkFailure::Closed, 'the connection was closed while the request was being sent', false, false],
    ]);
});

it('counts a request as sent once any of its bytes may have left: when the peer took part of it, on a secure connection when bytes were handed and none counted, and not on a plain connection lost before its first byte', function (bool $secure, bool $takesPart, bool $sent): void {
    [$near, $peer] = Loopbacks::pair(1_024, $secure);
    $connection = new Connection($secure ? 'https://a:443' : 'http://a:80', $near);
    $failure = Tasks::run(static function () use ($connection, $peer, $takesPart): ?Failure {
        if (!$takesPart) {
            $peer->close();
        } else {
            Tasks::spawn(static function () use ($peer): void {
                $peer->read(512, 5);
                $peer->close();
            });
        }

        try {
            $connection->write(str_repeat('h', 8_192), Deadline::in(5));
        } catch (Failure $failure) {
            return $failure;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($connection->wrote)->toBe($sent)
        ->and($connection->reusable)->toBeFalse();
})->with([
    'plain, the peer takes part and is lost' => [false, true, true],
    'plain, lost before its first byte' => [false, false, false],
    'secure, the peer takes part and is lost' => [true, true, true],
    'secure, lost with bytes handed and none counted' => [true, false, true],
]);

/** @return resource */
function filledFile(int $bytes)
{
    $file = tmpfile();

    if ($file === false) {
        throw new RuntimeException('no temporary file');
    }

    for ($left = $bytes; $left > 0; $left -= 1_048_576) {
        fwrite($file, str_repeat('r', min($left, 1_048_576)));
    }

    rewind($file);

    return $file;
}

function readThrough(Connection $connection, int $most = PHP_INT_MAX): int
{
    $read = 0;

    while ($read < $most && ($data = $connection->read(Deadline::in(5))) !== '') {
        $read += strlen($data);
    }

    return $read;
}

it('lets other tasks run once for each 2 MiB it reads without waiting, and not at all below that', function (int $bytes, int $passes): void {
    $connection = new Connection('http://a:80', Sockets::adopt(filledFile($bytes)));

    expect(Tasks::counted(static fn(): int => readThrough($connection)))->toBe([$bytes, $passes]);
})->with([
    '1 MiB' => [1_048_576, 0],
    '2 MiB' => [2_097_152, 0],
    '8 MiB' => [8_388_608, 3],
]);

it('lets other tasks run once for each 2 MiB it writes without waiting, and not at all below that', function (int $bytes, int $passes): void {
    $file = tmpfile();
    $connection = new Connection('http://a:80', Sockets::adopt($file));

    expect(Tasks::counted(static function () use ($connection, $bytes): int {
        for ($left = $bytes; $left > 0; $left -= 65_536) {
            $connection->write(str_repeat('w', min($left, 65_536)), Deadline::in(5));
        }

        return $bytes;
    }))->toBe([$bytes, $passes])
        ->and(fstat($file)['size'] ?? 0)->toBe($bytes);
})->with([
    '64 KiB' => [65_536, 0],
    '1 MiB' => [1_048_576, 0],
    '8 MiB' => [8_388_608, 3],
]);

it('starts counting again for each request it carries', function (): void {
    $connection = new Connection('http://a:80', Sockets::adopt(filledFile(3_145_728)));
    $other = new Connection('http://a:80', Sockets::adopt(filledFile(3_145_728)));

    expect(Tasks::counted(static function () use ($connection): int {
        readThrough($connection, 1_572_864);
        $connection->idle();

        return readThrough($connection);
    })[1])->toBe(0)
        ->and(Tasks::counted(static function () use ($other): int {
            readThrough($other, 1_572_864);

            return readThrough($other);
        })[1])->toBe(1);
});

it('fails a read as Closed when another task closes the connection while the reader lets it run', function (): void {
    $connection = new Connection('http://a:80', Sockets::adopt(filledFile(4_194_304)));

    $failure = Tasks::run(static function () use ($connection): ?Failure {
        Tasks::spawn(static fn() => $connection->close());

        try {
            readThrough($connection);
        } catch (Failure $failure) {
            return $failure;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe('the connection was closed while the request waited on it');
});

it('fails a write as Closed when another task closes the connection while the writer lets it run', function (): void {
    $connection = new Connection('http://a:80', Sockets::adopt(tmpfile()));

    $failure = Tasks::run(static function () use ($connection): ?Failure {
        Tasks::spawn(static fn() => $connection->close());

        try {
            for ($i = 0; $i < 64; ++$i) {
                $connection->write(str_repeat('w', 65_536), Deadline::in(5));
            }
        } catch (Failure $failure) {
            return $failure;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe('the connection was closed while the request was being sent');
});

it('fails a check for waiting bytes as Closed when the connection is already closed', function (): void {
    [$connection, $peer] = loopbackConnection('2');
    $session = new Session($connection);
    $connection->close();

    expect(fn() => $connection->available())->toThrow(Failure::class, 'the connection was closed while the request waited on it')
        ->and(fn() => $session->alive())->toThrow(Failure::class, 'the connection was closed while the request waited on it')
        ->and($peer->read(timeout: 0))->toBe('');
});

it('reports an idle connection alive, and one the server closed or that sent a stray byte dead', function (?string $spoil, bool $alive): void {
    [$connection, $peer] = loopbackConnection();

    match ($spoil) {
        null => null,
        'close' => $peer->close(),
        default => $peer->write($spoil),
    };

    expect($connection->alive())->toBe($alive);
})->with(['idle' => [null, true], 'closed' => ['close', false], 'stray byte' => ['x', false]]);

it('reports a connection the server reset, or one closed here, dead', function (bool $reset): void {
    [$connection, $peer] = loopbackConnection();

    if ($reset) {
        $connection->write('unread', Deadline::in(1));
        $peer->close();
    } else {
        $connection->close();
    }

    expect($connection->alive())->toBeFalse();
})->with(['reset by the server' => true, 'closed here' => false]);

it('answers available() with an empty string when nothing has arrived, the bytes when they have, and null at the end', function (): void {
    [$connection, $peer] = loopbackConnection('2');
    $nothing = $connection->available();
    $peer->write('hello');
    $bytes = $connection->available();
    $peer->close();
    $end = $connection->available();

    expect([$nothing, $bytes, $end, $connection->reusable])->toBe(['', 'hello', null, false]);
});

it('answers available() with null, the end, when the server reset the connection', function (): void {
    [$connection, $peer] = loopbackConnection('2');
    $connection->write('unread', Deadline::in(1));
    $peer->close();

    expect([$connection->available(), $connection->reusable])->toBe([null, false]);
});

it('throws Timeout before reading when the deadline has already passed, and leaves what arrived for the next read', function (): void {
    [$connection, $peer] = loopbackConnection();
    $peer->write('waiting');
    $failure = null;

    try {
        $connection->read(Deadline::in(0.0));
    } catch (Failure $caught) {
        $failure = $caught;
    }

    expect([$failure?->failure, $connection->read(Deadline::in(1))])->toBe([NetworkFailure::Timeout, 'waiting']);
});

it('drains what the connection takes without waiting and leaves the rest', function (): void {
    [$connection, $peer] = loopbackConnection(buffer: 1024);
    $bytes = str_repeat('d', 4096);
    $connection->drain($bytes);

    expect(strlen($bytes))->toBe(3072)
        ->and($connection->wrote)->toBeTrue()
        ->and(strlen((string) $peer->read(timeout: 0)))->toBe(1024);
});

it('waits in writeSome() until the connection takes a byte, and at a deadline of 0.05 s throws Timeout and leaves the connection working', function (): void {
    [$connection, $peer] = loopbackConnection(buffer: 1);
    [$failure, $tail] = Tasks::run(static function () use ($connection, $peer): array {
        $bytes = 'xy';
        $connection->writeSome($bytes, Deadline::in(1));
        $failure = null;

        try {
            $connection->writeSome($bytes, Deadline::in(0.05));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        Tasks::spawn(static function () use ($peer): void {
            Task::sleep(0.02);
            $peer->read();
        });
        $connection->writeSome($bytes, Deadline::in(1));

        return [$failure, [$bytes, $peer->read()]];
    });

    expect([$failure?->failure, $connection->reusable, $tail])->toBe([NetworkFailure::Timeout, true, ['', 'y']]);
});

it('fails writeSome() and drain() as Closed when the server has gone', function (): void {
    [$connection, $peer] = loopbackConnection('2');
    $peer->close();
    $failures = [];

    foreach (['writeSome', 'drain'] as $method) {
        $bytes = 'frame';

        try {
            $method === 'drain' ? $connection->drain($bytes) : $connection->writeSome($bytes, Deadline::in(1));
        } catch (Failure $failure) {
            $failures[] = [$failure->failure, $failure->getMessage(), $bytes];
        }
    }

    expect($failures)->toBe([
        [NetworkFailure::Closed, 'the server closed the connection while the request was being sent', 'frame'],
        [NetworkFailure::Closed, 'the server closed the connection while the request was being sent', 'frame'],
    ])->and($connection->reusable)->toBeFalse();
});

it('refuses to read or write an HTTP/3 connection as a byte stream, since its session moves its bytes through QUIC', function (Closure $use): void {
    $connection = new Connection('https://example.test', new ScriptedQuic(), '3');

    expect(static fn() => $use($connection))->toThrow(LogicException::class, 'An HTTP/3 connection carries no TCP stream');
})->with([
    'read' => [static fn(Connection $connection): string => $connection->read(Deadline::in(1))],
    'write' => [static fn(Connection $connection): null => $connection->write('x', Deadline::in(1))],
    'available' => [static fn(Connection $connection): ?string => $connection->available()],
]);

it('fails writeSome() as Closed when another task closes the connection while it waits, and drain() once it is closed', function (): void {
    [$connection, $peer] = loopbackConnection('2', 1);
    $failures = Tasks::run(static function () use ($connection): array {
        $failures = [];
        Tasks::spawn(static function () use ($connection): void {
            Task::sleep(0.05);
            $connection->close();
        });

        $bytes = 'xframe';
        $connection->drain($bytes);

        foreach (['writeSome', 'drain'] as $method) {
            try {
                $method === 'drain' ? $connection->drain($bytes) : $connection->writeSome($bytes, Deadline::in(5));
            } catch (Failure $failure) {
                $failures[] = [$failure->failure, $failure->getMessage(), $bytes];
            }
        }

        return $failures;
    });
    $peer->close();

    expect($failures)->toBe([
        [NetworkFailure::Closed, 'the connection was closed while the request was being sent', 'frame'],
        [NetworkFailure::Closed, 'the connection was closed while the request was being sent', 'frame'],
    ]);
});
