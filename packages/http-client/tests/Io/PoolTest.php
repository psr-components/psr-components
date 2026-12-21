<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Pool;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\SpyQuic;
use PsrComponents\Http\Message\Uri;

afterEach(fn() => H3Server::stopAll());

/** @return array{Connection, resource} */
function pair(string $origin = 'http://a:80'): array
{
    static $peers = [];
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $peers[] = $server;

    return [new Connection($origin, $client), $server];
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

it('keeps at most 64 idle connections across every origin, dropping the oldest', function (): void {
    $pool = new Pool();
    $first = null;

    for ($i = 0; $i < 65; ++$i) {
        [$connection] = pair("http://host{$i}:80");
        $first ??= $connection;
        $pool->release($connection);
    }

    expect($pool->take('http://host0:80'))->toBeNull()
        ->and($pool->take('http://host1:80'))->toBeInstanceOf(Connection::class)
        ->and($pool->take('http://host64:80'))->toBeInstanceOf(Connection::class);
});

it('closes expired connections for every origin when it is used', function (): void {
    $pool = new Pool(idleSeconds: 0.05);
    [$old] = pair('http://old:80');
    $pool->release($old);
    usleep(80_000);
    [$fresh] = pair('http://fresh:80');
    $pool->release($fresh);

    expect($old->reusable)->toBeFalse()
        ->and($pool->take('http://fresh:80'))->toBe($fresh);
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

it('reserves a slot per origin until the limit', function (): void {
    $pool = new Pool(perOrigin: 2);
    $loop = new Loop();

    expect($loop->run(fn(): array => [
        $pool->acquire('http://a:80', Deadline::in(1)),
        $pool->acquire('http://a:80', Deadline::in(1)),
        $pool->acquire('http://b:80', Deadline::in(1)),
    ]))->toBe([null, null, null]);
});

it('times out a wait for a slot and holds nothing afterwards', function (): void {
    $pool = new Pool(perOrigin: 1);
    $loop = new Loop();
    $outcome = $loop->run(function () use ($pool): string {
        $pool->acquire('http://a:80', Deadline::in(1));

        try {
            $pool->acquire('http://a:80', Deadline::in(0.05));
        } catch (Failure $failure) {
            $pool->vacate('http://a:80');

            return $failure->getMessage() . ' / ' . var_export($pool->acquire('http://a:80', Deadline::in(0.05)), true);
        }

        return 'no timeout';
    });

    expect($outcome)->toBe('no connection to http://a:80 became free before the timeout passed / NULL');
});

it('hands released connections to waiting requests in arrival order', function (): void {
    $pool = new Pool(perOrigin: 1);
    $loop = new Loop();
    [$connection] = pair();
    $order = $loop->run(function () use ($pool, $loop, $connection): array {
        $main = Fiber::getCurrent();
        $order = [];
        $pool->acquire('http://a:80', Deadline::in(1));

        foreach (['b', 'c'] as $name) {
            $loop->spawn(function () use ($pool, $loop, $main, $name, &$order): void {
                $given = $pool->acquire('http://a:80', Deadline::in(1));
                $order[] = $name;
                $pool->release($given ?? throw new LogicException('no connection'));

                if (count($order) === 2) {
                    $loop->wake($main);
                }
            });
        }

        $pool->release($connection);
        $loop->park(Deadline::in(1));

        return $order;
    });

    expect($order)->toBe(['b', 'c'])
        ->and($pool->take('http://a:80'))->toBe($connection);
});

it('gives a vacated slot to the request waiting for it', function (): void {
    $pool = new Pool(perOrigin: 1);
    $loop = new Loop();
    $result = $loop->run(function () use ($pool, $loop): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = $loop->spawn(fn() => $pool->acquire('http://a:80', Deadline::in(1)));
        $pool->vacate('http://a:80');
        $loop->sleep(0.01);

        try {
            $pool->acquire('http://a:80', Deadline::in(0.02));
        } catch (Failure) {
            return [$waiter->done, $waiter->result, 'full'];
        }

        return [];
    });

    expect($result)->toBe([true, null, 'full']);
});

it('returns a connection handed to a request whose deadline passed', function (): void {
    $pool = new Pool(perOrigin: 1);
    $loop = new Loop();
    [$connection] = pair();
    $outcome = $loop->run(function () use ($pool, $loop, $connection): string {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = $loop->spawn(function () use ($pool): string {
            try {
                $pool->acquire('http://a:80', Deadline::in(0.02));
            } catch (Failure) {
                return 'timed out';
            }

            return 'served';
        });
        usleep(30_000);
        $pool->release($connection);
        $loop->sleep(0.01);

        return $waiter->result;
    });

    expect($outcome)->toBe('timed out')
        ->and($pool->take('http://a:80'))->toBe($connection);
});

it('frees a slot handed to a request whose deadline passed', function (): void {
    $pool = new Pool(perOrigin: 1);
    $loop = new Loop();
    $outcome = $loop->run(function () use ($pool, $loop): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = $loop->spawn(function () use ($pool): string {
            try {
                $pool->acquire('http://a:80', Deadline::in(0.02));
            } catch (Failure) {
                return 'timed out';
            }

            return 'served';
        });
        usleep(30_000);
        $pool->vacate('http://a:80');
        $loop->sleep(0.01);

        return [$waiter->result, $pool->acquire('http://a:80', Deadline::in(0.02))];
    });

    expect($outcome)->toBe(['timed out', null]);
});

it('gives back what was handed to a waiting request that is stopped', function (): void {
    $pool = new Pool(perOrigin: 1);
    $loop = new Loop();
    [$connection] = pair();
    $taken = $loop->run(function () use ($pool, $loop, $connection): ?Connection {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = $loop->spawn(fn() => $pool->acquire('http://a:80', Deadline::in(1)));
        $pool->release($connection);

        try {
            $waiter->fiber->throw(new RuntimeException('stopped'));
        } catch (RuntimeException) {
        }

        return $pool->take('http://a:80');
    });

    expect($taken)->toBe($connection);
});

it('frees one slot of several', function (): void {
    $pool = new Pool(perOrigin: 2);
    $loop = new Loop();
    $outcome = $loop->run(function () use ($pool): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->vacate('http://a:80');
        $freed = $pool->acquire('http://a:80', Deadline::in(0.02));

        try {
            $pool->acquire('http://a:80', Deadline::in(0.02));
        } catch (Failure) {
            return [$freed, 'full'];
        }

        return [];
    });

    expect($outcome)->toBe([null, 'full']);
});

it('gives a request that needs a new connection a slot, not a used connection', function (): void {
    $pool = new Pool(perOrigin: 1);
    $loop = new Loop();
    [$connection] = pair();
    $given = $loop->run(function () use ($pool, $loop, $connection): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = $loop->spawn(fn() => $pool->acquire('http://a:80', Deadline::in(1), fresh: true));
        $pool->release($connection);
        $loop->sleep(0.01);

        return [$waiter->result, $connection->reusable];
    });

    expect($given)->toBe([null, false]);
});

function h2Pair(string $origin = 'http://a:80'): Connection
{
    static $peers = [];
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    $peers[] = $server;

    return new Connection($origin, $client, '2');
}

it('shares an HTTP/2 connection and closes it once idle past its expiry', function (): void {
    $pool = new Pool(idleSeconds: 0.05, perOrigin: 1, http2: Http2::PriorKnowledge);
    $connection = h2Pair();

    $results = new Loop()->run(static function () use ($pool, $connection): array {
        $first = $pool->acquire('http://a:80', Deadline::in(1));
        $pool->opened($connection);
        $shared = $pool->acquire('http://a:80', Deadline::in(1));
        $pool->finished($connection);
        $pool->finished($connection);
        usleep(100_000);

        return [$first, $shared, $pool->acquire('http://a:80', Deadline::in(1))];
    });

    expect($results)->toBe([null, $connection, null])
        ->and($connection->reusable)->toBeFalse();
});

it('closes an idle HTTP/2 connection to make room for a waiting request that needs a fresh one', function (): void {
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    $connection = h2Pair();

    $result = new Loop()->run(static function () use ($pool, $connection): string {
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->opened($connection);
        $outcome = '';
        Loop::running()->spawn(static function () use ($pool, &$outcome): void {
            try {
                $outcome = $pool->acquire('http://a:80', Deadline::in(0.1), true) === null ? 'slot' : 'handed';
            } catch (Failure $failure) {
                $outcome = $failure->failure->name;
            }
        });
        Loop::running()->sleep(0.01);
        $pool->finished($connection);

        while ($outcome === '') {
            Loop::running()->sleep(0.01);
        }

        return $outcome;
    });

    expect($result)->toBe('slot')
        ->and($connection->reusable)->toBeFalse();
});

it('closes an idle connection when a request that needs a fresh one finds its origin full', function (string $protocol): void {
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    $connection = $protocol === '2' ? h2Pair() : pair()[0];

    $result = new Loop()->run(static function () use ($pool, $connection, $protocol): ?Connection {
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->opened($connection);
        $protocol === '2' ? $pool->finished($connection) : $pool->release($connection);

        return $pool->acquire('http://a:80', Deadline::in(0.1), true);
    });

    expect($result)->toBeNull()
        ->and($connection->reusable)->toBeFalse();
})->with(['HTTP/2' => '2', 'HTTP/1.1' => '1.1']);

it('does not hand a request the HTTP/2 connection it must avoid', function (): void {
    $pool = new Pool(perOrigin: 2, http2: Http2::PriorKnowledge);
    $connection = h2Pair();
    $pool->acquire('http://a:80', Deadline::in(1));
    $pool->opened($connection);

    expect($pool->acquire('http://a:80', Deadline::in(1), avoid: $connection))->toBeNull()
        ->and($pool->acquire('http://a:80', Deadline::in(1)))->toBe($connection);
});

it('keeps at most 64 idle connections, HTTP/2 ones included', function (): void {
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    $connections = [];

    for ($i = 0; $i <= 64; ++$i) {
        $connection = h2Pair('http://h' . $i . ':80');
        $pool->acquire($connection->origin, Deadline::in(1));
        $pool->opened($connection);
        $pool->finished($connection);
        $connections[] = $connection;
    }

    expect($connections[0]->reusable)->toBeFalse()
        ->and(count(array_filter($connections, static fn(Connection $connection): bool => $connection->reusable)))->toBe(64);
});

it('counts only idle connections toward the 64 it keeps', function (): void {
    $pool = new Pool(http2: Http2::PriorKnowledge);
    $busy = h2Pair('http://busy:80');
    $pool->acquire($busy->origin, Deadline::in(1));
    $pool->opened($busy);
    $idle = [];

    for ($i = 0; $i < 64; ++$i) {
        [$connection] = pair("http://host{$i}:80");
        $pool->release($connection);
        $idle[] = $connection;
    }

    expect(count(array_filter($idle, static fn(Connection $connection): bool => $connection->reusable)))->toBe(64)
        ->and($busy->reusable)->toBeTrue()
        ->and($pool->take('http://host0:80'))->toBe($idle[0]);
});

it('reads the settings a server sent before an HTTP/2 connection is handed out', function (): void {
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    stream_set_blocking($client, false);
    fwrite($server, H2::settings([3 => 1]));
    $connection = new Connection('http://a:80', $client, '2');
    $pool = new Pool(http2: Http2::PriorKnowledge);
    $pool->acquire('http://a:80', Deadline::in(1));
    $pool->opened($connection);

    expect($connection->session?->limit())->toBe(1);
    fclose($server);
});

it('closes a new HTTP/3 connection whose session cannot be set up, and gives its failure to the requests waiting for it', function (): void {
    $server = H3Server::start([]);
    $pool = new Pool(http3: Http3::Only);
    $loop = new Loop();
    $origin = 'https://127.0.0.1:' . $server->port();
    [$thrown, $waited, $spy] = $loop->run(function () use ($server, $pool, $loop, $origin): array {
        $pool->acquire($origin, Deadline::in(1));
        $waiter = $loop->spawn(function () use ($pool, $origin): Failure|Connection|null {
            try {
                return $pool->acquire($origin, Deadline::in(1));
            } catch (Failure $failure) {
                return $failure;
            }
        });
        $quic = Connector::quic(new Uri($server->uri()), $server->tls(), 5, Deadline::in(5))->quic ?? throw new LogicException('no QUIC connection');
        $spy = new SpyQuic($quic);
        $spy->unidirectionalFailure = new Failure(NetworkFailure::Closed, 'the server closed the QUIC connection');
        $thrown = null;

        try {
            $pool->opened(new Connection($origin, $quic->socket(), '3', $spy));
        } catch (Failure $failure) {
            $thrown = $failure;
            $pool->failed($origin, $failure);
        }

        $loop->sleep(0.01);

        return [$thrown, $waiter->result, $spy];
    });

    expect($thrown)->toBe($spy->unidirectionalFailure)
        ->and($waited)->toBe($thrown)
        ->and($spy->closes)->toBe([[0x100, '']])
        ->and($spy->closed())->toBeTrue();
});
