<?php

declare(strict_types=1);

use PsrComponents\Async\Backend;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\PollDriver;
use PsrComponents\Async\Internal\SelectDriver;
use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Tests\Support\Pairs;
use PsrComponents\Async\Tests\Support\ProbeDriver;

it('leaves an adopted stream non-blocking and reports both names', function (): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    expect($listener)->not->toBeFalse();
    $address = (string) stream_socket_get_name($listener, false);
    $client = stream_socket_client("tcp://{$address}");
    $server = stream_socket_accept($listener, 5);
    expect($client)->not->toBeFalse()->and($server)->not->toBeFalse();
    stream_set_blocking($client, true);

    $socket = new StreamOperations()->adopt($client);

    expect(stream_get_meta_data($client)['blocked'])->toBeFalse()
        ->and($socket->remote)->toBe($address)
        ->and($socket->local)->toBe(stream_socket_get_name($server, true))
        ->and($socket->stream)->toBe($client);

    fclose($server);
    fclose($listener);
});

it('names neither end of a Unix socket pair', function (): void {
    [$a] = Pairs::sockets();
    $socket = new StreamOperations()->adopt($a);

    expect($socket->local)->toBe('')->and($socket->remote)->toBe('');
});

it('hands out one operations object for each driver', function (): void {
    foreach ([new SelectDriver(), new PollDriver(), new ProbeDriver()] as $driver) {
        expect($driver->operations())->toBeInstanceOf(StreamOperations::class)->toBe($driver->operations());
    }

    $loop = new Loop(null, null, 100_000_000, backend: Backend::Select);
    expect($loop->operations())->toBeInstanceOf(StreamOperations::class)->toBe($loop->operations());
});
