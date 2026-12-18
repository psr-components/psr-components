<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\NetworkFailure;

it('waits for the socket to drain when its buffer is full, up to the deadline', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $loop = new Loop();
    $connection = new Connection('http://a:80', $client);
    $started = hrtime(true);

    try {
        $loop->run(static fn() => $connection->write(str_repeat('x', 8 * 1024 * 1024), Deadline::in(0.2)));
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
    $loop = new Loop();
    $connection = new Connection('http://a:80', $client);
    $loop->run(static fn() => $connection->write(str_repeat('x', 8 * 1024 * 1024), Deadline::in(10)));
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

    expect(fn() => new Loop()->run(static fn(): string => $connection->read($deadline)))->toThrow(Failure::class, 'the timeout passed');
    fclose($server);
});
