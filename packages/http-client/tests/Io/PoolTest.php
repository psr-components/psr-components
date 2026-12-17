<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Pool;

/** @return array{Connection, resource} */
function pair(string $origin = 'http://a:80'): array
{
    static $peers = [];
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $peers[] = $server;

    return [new Connection($origin, $client, new Loop()), $server];
}

it('hands back the most recently released connection for an origin', function (): void {
    $pool = new Pool();
    [$first] = pair();
    [$second] = pair();
    $pool->release($first);
    $pool->release($second);

    expect($pool->take('http://a:80'))->toBe($second)
        ->and($pool->take('http://a:80'))->toBe($first)
        ->and($pool->take('http://a:80'))->toBeNull()
        ->and($pool->take('http://b:80'))->toBeNull();
});

it('closes connections it cannot keep', function (): void {
    $pool = new Pool();
    [$connection] = pair();
    $connection->reusable = false;
    $pool->release($connection);

    expect($pool->take('http://a:80'))->toBeNull();
});

it('keeps at most eight idle connections per origin', function (): void {
    $pool = new Pool();
    $connections = [];

    for ($i = 0; $i < 9; ++$i) {
        [$connections[$i]] = pair();
        $pool->release($connections[$i]);
    }

    $taken = [];

    while (($connection = $pool->take('http://a:80')) !== null) {
        $taken[] = $connection;
    }

    expect($taken)->toHaveCount(8)->not->toContain($connections[0]);
});

it('discards connections idle too long', function (): void {
    $pool = new Pool(idleSeconds: 0.05);
    [$connection] = pair();
    $pool->release($connection);
    usleep(80_000);

    expect($pool->take('http://a:80'))->toBeNull();
});

it('discards connections the server closed or wrote to unasked', function (string $spoil): void {
    $pool = new Pool();
    [$connection, $server] = pair();
    $pool->release($connection);
    $spoil === 'close' ? stream_socket_shutdown($server, STREAM_SHUT_RDWR) : fwrite($server, 'HTTP/1.1 408 Request Timeout');
    usleep(10_000);

    expect($pool->take('http://a:80'))->toBeNull();
})->with([
    'closed' => ['close'],
    'unexpected bytes' => ['write'],
]);

it('keeps a quiet, open connection', function (): void {
    $pool = new Pool();
    [$connection, $server] = pair();
    $pool->release($connection);

    expect($pool->take('http://a:80'))->toBe($connection)
        ->and(is_resource($server))->toBeTrue();
});
