<?php

declare(strict_types=1);

use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Http2\Session;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Tasks;

it('waits for the socket to drain when its buffer is full, up to the deadline', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $connection = new Connection('http://a:80', $client);
    $started = hrtime(true);

    try {
        Tasks::run(static fn() => $connection->write(str_repeat('x', 8 * 1024 * 1024), Deadline::in(0.2)));
        $this->fail('The write should have timed out.');
    } catch (Failure $failure) {
        expect($failure->failure)->toBe(NetworkFailure::Timeout)
            ->and($connection->wrote)->toBeTrue()
            ->and((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(0.19);
    }

    fclose($server);
});

it('finishes the write once the peer drains a full buffer', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $reader = proc_open([PHP_BINARY, '-r', 'usleep(100000); $n = 0; while ($n < 8388608 && !feof(STDIN)) { $n += strlen((string) fread(STDIN, 65536)); } echo $n;'], [0 => $server, 1 => ['pipe', 'w']], $pipes);
    fclose($server);
    $connection = new Connection('http://a:80', $client);
    Tasks::run(static fn() => $connection->write(str_repeat('x', 8 * 1024 * 1024), Deadline::in(10)));
    $connection->close();

    expect(stream_get_contents($pipes[1]))->toBe((string) (8 * 1024 * 1024));
    proc_close($reader);
});

it('fails a read at the timeout even while data keeps arriving', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    fwrite($server, str_repeat('x', 1_000));
    $connection = new Connection('http://a:80', $client);
    $deadline = Deadline::in(0);
    usleep(1_000);

    expect(fn() => Tasks::run(static fn(): string => $connection->read($deadline)))->toThrow(Failure::class, 'the timeout passed');
    fclose($server);
});

it('waits for data to arrive and returns it', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $connection = new Connection('http://a:80', $client);
    $read = Tasks::run(static function () use ($connection, $server): string {
        Tasks::spawn(static function () use ($server): void {
            Task::sleep(0.02);
            fwrite($server, 'late');
        });

        return $connection->read(Deadline::in(5));
    });

    expect($read)->toBe('late');
    fclose($server);
});

it('fails a read at once when a shared connection is closed under it', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $connection = new Connection('http://example.test:80', $client, '2');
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
        ->and(is_resource($server))->toBeTrue();
});

it('fails a read as Closed, not with a TypeError, when the connection is already closed', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $connection = new Connection('http://example.test:80', $client, '2');
    $connection->close();

    expect(fn() => $connection->read(Deadline::in(5)))->toThrow(Failure::class, 'the connection was closed while the request waited on it')
        ->and(is_resource($server))->toBeTrue();
});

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
    $connection = new Connection('http://a:80', filledFile($bytes));

    expect(Tasks::counted(static fn(): int => readThrough($connection)))->toBe([$bytes, $passes]);
})->with([
    '1 MiB' => [1_048_576, 0],
    '2 MiB' => [2_097_152, 0],
    '8 MiB' => [8_388_608, 3],
]);

it('lets other tasks run once for each 2 MiB it writes without waiting, and not at all below that', function (int $bytes, int $passes): void {
    $file = tmpfile();
    $connection = new Connection('http://a:80', $file);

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
    $connection = new Connection('http://a:80', filledFile(3_145_728));
    $other = new Connection('http://a:80', filledFile(3_145_728));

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
    $connection = new Connection('http://a:80', filledFile(4_194_304));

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
    $connection = new Connection('http://a:80', tmpfile());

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

it('fails a check for waiting bytes as Closed, not with a TypeError, when the connection is already closed', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $connection = new Connection('http://example.test:80', $client, '2');
    $session = new Session($connection);
    $connection->close();

    expect(fn() => $connection->available())->toThrow(Failure::class, 'the connection was closed while the request waited on it')
        ->and(fn() => $session->alive())->toThrow(Failure::class, 'the connection was closed while the request waited on it')
        ->and(is_resource($server))->toBeTrue();
});
