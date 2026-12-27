<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Http3;
use PsrComponents\Http\Client\Internal\Http3\Session as Http3Session;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Pool;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\H2;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\SpyQuic;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Message\Uri;

afterEach(function (): void {
    H3Server::stopAll();
    $peers = &poolPeers();

    foreach ($peers as $peer) {
        if (is_resource($peer)) {
            fclose($peer);
        }
    }

    $peers = [];
});

/** @return list<resource> */
function &poolPeers(): array
{
    static $peers = [];

    return $peers;
}

/** @return array{resource, resource} */
function socketPair(): array
{
    $ends = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('stream_socket_pair() failed');
    $peers = &poolPeers();
    array_push($peers, ...$ends);

    return $ends;
}

/** @return array{Connection, resource} */
function pair(string $origin = 'http://a:80'): array
{
    [$client, $server] = socketPair();
    stream_set_blocking($client, false);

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

    expect(Tasks::run(static fn(): array => [
        $pool->acquire('http://a:80', Deadline::in(1)),
        $pool->acquire('http://a:80', Deadline::in(1)),
        $pool->acquire('http://b:80', Deadline::in(1)),
    ]))->toBe([null, null, null]);
});

it('times out a wait for a slot and holds nothing afterwards', function (): void {
    $pool = new Pool(perOrigin: 1);
    $outcome = Tasks::run(static function () use ($pool): string {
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
    [$connection] = pair();
    $order = Tasks::run(static function () use ($pool, $connection): array {
        $order = [];
        $waiters = [];
        $pool->acquire('http://a:80', Deadline::in(1));

        foreach (['b', 'c'] as $name) {
            $waiters[] = Tasks::spawn(static function () use ($pool, $name, &$order): void {
                $given = $pool->acquire('http://a:80', Deadline::in(1));
                $order[] = $name;
                $pool->release($given ?? throw new LogicException('no connection'));
            });
        }

        Task::pass();
        $pool->release($connection);

        foreach ($waiters as $waiter) {
            $waiter->await();
        }

        return $order;
    });

    expect($order)->toBe(['b', 'c'])
        ->and($pool->take('http://a:80'))->toBe($connection);
});

it('gives a vacated slot to the request waiting for it', function (): void {
    $pool = new Pool(perOrigin: 1);
    $result = Tasks::run(static function () use ($pool): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = Tasks::spawn(static fn() => $pool->acquire('http://a:80', Deadline::in(1)));
        Task::pass();
        $pool->vacate('http://a:80');
        Task::sleep(0.01);

        try {
            $pool->acquire('http://a:80', Deadline::in(0.02));
        } catch (Failure) {
            return [$waiter->done, $waiter->await(), 'full'];
        }

        return [];
    });

    expect($result)->toBe([true, null, 'full']);
});

it('returns a connection handed to a request whose deadline passed', function (): void {
    $pool = new Pool(perOrigin: 1);
    [$connection] = pair();
    $outcome = Tasks::run(static function () use ($pool, $connection): string {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = Tasks::spawn(static function () use ($pool): string {
            try {
                $pool->acquire('http://a:80', Deadline::in(0.02));
            } catch (Failure) {
                return 'timed out';
            }

            return 'served';
        });
        Task::pass();
        usleep(30_000);
        $pool->release($connection);
        Task::sleep(0.01);

        return $waiter->await();
    });

    expect($outcome)->toBe('timed out')
        ->and($pool->take('http://a:80'))->toBe($connection);
});

it('frees a slot handed to a request whose deadline passed', function (): void {
    $pool = new Pool(perOrigin: 1);
    $outcome = Tasks::run(static function () use ($pool): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = Tasks::spawn(static function () use ($pool): string {
            try {
                $pool->acquire('http://a:80', Deadline::in(0.02));
            } catch (Failure) {
                return 'timed out';
            }

            return 'served';
        });
        Task::pass();
        usleep(30_000);
        $pool->vacate('http://a:80');
        Task::sleep(0.01);

        return [$waiter->await(), $pool->acquire('http://a:80', Deadline::in(0.02))];
    });

    expect($outcome)->toBe(['timed out', null]);
});

it('keeps nothing for a waiting request that is cancelled', function (): void {
    $pool = new Pool(perOrigin: 1);
    [$connection] = pair();
    [$cancelled, $taken] = Tasks::run(static function () use ($pool, $connection): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $cancelled = null;
        $waiter = Tasks::spawn(static function () use ($pool, &$cancelled): void {
            try {
                $pool->acquire('http://a:80', Deadline::in(1));
            } catch (Cancelled $caught) {
                $cancelled = $caught;

                throw $caught;
            }
        });
        Task::pass();
        $waiter->cancel();
        Task::pass();
        $pool->release($connection);

        return [$cancelled, $pool->take('http://a:80')];
    });

    expect($cancelled)->toBeInstanceOf(Cancelled::class)->and($taken)->toBe($connection);
});

it('gives up the place of a waiting request whose task is torn down, so the slot it waited for goes to the next request', function (): void {
    $pool = new Pool(perOrigin: 1);

    expect(static fn() => Tasks::run(static function () use ($pool): void {
        $pool->acquire('http://a:80', Deadline::in(1));
        Scope::open(static function (Scope $scope) use ($pool): void {
            $scope->spawn(static fn(): ?Connection => $pool->acquire('http://a:80', Deadline::in(1)));
            Task::pass();
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class);
    gc_collect_cycles();
    $pool->vacate('http://a:80');

    expect(Tasks::run(static fn(): ?Connection => $pool->acquire('http://a:80', Deadline::in(0.2))))->toBeNull();
});

it('hands a connection to a request that is woken and cancelled in the same turn', function (): void {
    $pool = new Pool(perOrigin: 1);
    [$connection] = pair();
    [$got, $idle] = Tasks::run(static function () use ($pool, $connection): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $got = null;
        $waiter = Tasks::spawn(static function () use ($pool, &$got): void {
            $got = $pool->acquire('http://a:80', Deadline::in(1));
        });
        Task::pass();
        $pool->release($connection);
        $waiter->cancel();
        Task::pass();

        return [$got, $pool->take('http://a:80')];
    });

    expect($got)->toBe($connection)->and($idle)->toBeNull();
});

it('frees one slot of several', function (): void {
    $pool = new Pool(perOrigin: 2);
    $outcome = Tasks::run(static function () use ($pool): array {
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
    [$connection] = pair();
    $given = Tasks::run(static function () use ($pool, $connection): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $waiter = Tasks::spawn(static fn() => $pool->acquire('http://a:80', Deadline::in(1), fresh: true));
        Task::pass();
        $pool->release($connection);
        Task::sleep(0.01);

        return [$waiter->await(), $connection->reusable];
    });

    expect($given)->toBe([null, false]);
});

function h2Pair(string $origin = 'http://a:80'): Connection
{
    [$client] = socketPair();
    stream_set_blocking($client, false);

    return new Connection($origin, $client, '2');
}

it('shares an HTTP/2 connection and closes it once idle past its expiry', function (): void {
    $pool = new Pool(idleSeconds: 0.05, perOrigin: 1, http2: Http2::PriorKnowledge);
    $connection = h2Pair();

    $results = Tasks::run(static function () use ($pool, $connection): array {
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

    $result = Tasks::run(static function () use ($pool, $connection): string {
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->opened($connection);
        $outcome = '';
        Tasks::spawn(static function () use ($pool, &$outcome): void {
            try {
                $outcome = $pool->acquire('http://a:80', Deadline::in(0.1), true) === null ? 'slot' : 'handed';
            } catch (Failure $failure) {
                $outcome = $failure->failure->name;
            }
        });
        Task::sleep(0.01);
        $pool->finished($connection);

        while ($outcome === '') {
            Task::sleep(0.01);
        }

        return $outcome;
    });

    expect($result)->toBe('slot')
        ->and($connection->reusable)->toBeFalse();
});

it('hands a waiting request a stream on a shared connection once it opens, but not one that must avoid it', function (): void {
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    $connection = h2Pair();
    $results = Tasks::run(static function () use ($pool, $connection): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $shared = Tasks::spawn(static fn() => $pool->acquire('http://a:80', Deadline::in(1)));
        $avoiding = Tasks::spawn(static function () use ($pool, $connection): string {
            try {
                $pool->acquire('http://a:80', Deadline::in(0.1), avoid: $connection);
            } catch (Failure $failure) {
                return $failure->failure->name;
            }

            return 'handed';
        });
        Task::pass();
        $pool->opened($connection);

        return [$shared->await(), $avoiding->await()];
    });

    expect($results)->toBe([$connection, 'Timeout']);
});

it('discards a shared connection that allows no streams once its server closes it, and gives its slot to the waiting request', function (): void {
    [$client, $server] = socketPair();
    stream_set_blocking($client, false);
    fwrite($server, H2::settings([3 => 0]));
    $connection = new Connection('http://a:80', $client, '2');
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    [$given, $elapsed] = Tasks::run(static function () use ($pool, $connection, $server): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->opened($connection);
        $pool->finished($connection);
        $started = hrtime(true);
        $waiter = Tasks::spawn(static fn() => $pool->acquire('http://a:80', Deadline::in(2)));
        Task::sleep(0.01);
        fclose($server);

        return [$waiter->await(), (hrtime(true) - $started) / 1e9];
    });

    expect($given)->toBeNull()
        ->and($elapsed)->toBeLessThan(0.5)
        ->and($connection->reusable)->toBeFalse();
});

it('gives one slot, not two, for a stalled shared connection that two waiting requests find closed', function (): void {
    [$client, $server] = socketPair();
    stream_set_blocking($client, false);
    fwrite($server, H2::settings([3 => 0]));
    $connection = new Connection('http://a:80', $client, '2');
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    $outcomes = Tasks::run(static function () use ($pool, $connection, $server): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->opened($connection);
        $pool->finished($connection);
        $waiters = [];

        foreach ([0, 1] as $index) {
            $waiters[] = Tasks::spawn(static function () use ($pool): string {
                try {
                    return var_export($pool->acquire('http://a:80', Deadline::in(0.3)), true);
                } catch (Failure $failure) {
                    return $failure->failure->name;
                }
            });
        }

        Task::sleep(0.01);
        fclose($server);
        $outcomes = array_map(static fn(Task $waiter): mixed => $waiter->await(), $waiters);
        sort($outcomes);

        return $outcomes;
    });

    expect($outcomes)->toBe(['NULL', 'Timeout']);
});

/** @return array{Connection, resource} */
function stalledH2(Pool $pool): array
{
    [$client, $server] = socketPair();
    stream_set_blocking($client, false);
    fwrite($server, H2::settings([3 => 0]));
    $connection = new Connection('http://a:80', $client, '2');
    $pool->acquire('http://a:80', Deadline::in(1));
    $pool->opened($connection);
    $pool->finished($connection);

    return [$connection, $server];
}

function poolOutcome(Pool $pool, float $seconds, bool $fresh = false): string
{
    try {
        $given = $pool->acquire('http://a:80', Deadline::in($seconds), $fresh);
    } catch (Failure $failure) {
        return $failure->failure->name;
    }

    if (!$given instanceof Connection) {
        return 'slot';
    }

    $state = $given->reusable ? 'kept' : 'closed';
    $pool->finished($given);

    return "stream on a {$state} connection";
}

it('lends a stalled shared connection that a waiting request finds raising its limit and going away once, not twice', function (): void {
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    [$outcomes, $after] = Tasks::run(static function () use ($pool): array {
        [, $server] = stalledH2($pool);
        $waiters = [
            Tasks::spawn(static fn(): string => poolOutcome($pool, 0.5)),
            Tasks::spawn(static fn(): string => poolOutcome($pool, 0.5)),
        ];
        Task::sleep(0.01);
        fwrite($server, H2::settings([3 => 1]) . H2::goaway(0));
        $outcomes = array_map(static fn(Task $waiter): mixed => $waiter->await(), $waiters);
        sort($outcomes);

        return [$outcomes, poolOutcome($pool, 0.05, true)];
    });

    expect($outcomes)->toBe(['slot', 'stream on a kept connection'])
        ->and($after)->toBe('Timeout');
});

it('lends a stalled shared connection that a new request finds raising its limit and going away once, not twice', function (): void {
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    [$waited, $asked, $after] = Tasks::run(static function () use ($pool): array {
        [, $server] = stalledH2($pool);
        $waiter = Tasks::spawn(static fn(): string => poolOutcome($pool, 0.5));
        Task::pass();
        fwrite($server, H2::settings([3 => 1]) . H2::goaway(0));
        $asked = poolOutcome($pool, 0.5);

        return [$waiter->await(), $asked, poolOutcome($pool, 0.05, true)];
    });

    expect([$waited, $asked, $after])->toBe(['stream on a kept connection', 'slot', 'Timeout']);
});

it('frees the slot of a shared connection once, however often it is discarded', function (): void {
    $pool = new Pool(perOrigin: 2, http2: Http2::PriorKnowledge);
    $connection = h2Pair();
    $outcomes = Tasks::run(static function () use ($pool, $connection): array {
        $pool->acquire('http://a:80', Deadline::in(1));
        $pool->opened($connection);
        $pool->acquire('http://a:80', Deadline::in(1), true);
        $pool->discard($connection);
        $pool->discard($connection);

        return [poolOutcome($pool, 0.05, true), poolOutcome($pool, 0.05, true)];
    });

    expect($outcomes)->toBe(['slot', 'Timeout']);
});

it('closes an idle connection when a request that needs a fresh one finds its origin full', function (string $protocol): void {
    $pool = new Pool(perOrigin: 1, http2: Http2::PriorKnowledge);
    $connection = $protocol === '2' ? h2Pair() : pair()[0];

    $result = Tasks::run(static function () use ($pool, $connection, $protocol): ?Connection {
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
    [$client, $server] = socketPair();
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
    $origin = 'https://127.0.0.1:' . $server->port();
    [$thrown, $waited, $spy] = Tasks::run(static function () use ($server, $pool, $origin): array {
        $pool->acquire($origin, Deadline::in(1));
        $waiter = Tasks::spawn(static function () use ($pool, $origin): Failure|Connection|null {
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

        Task::sleep(0.01);

        return [$thrown, $waiter->await(), $spy];
    });

    expect($thrown)->toBe($spy->unidirectionalFailure)
        ->and($waited)->toBe($thrown)
        ->and($spy->closes)->toBe([[0x100, '']])
        ->and($spy->closed())->toBeTrue();
});

it("gives an HTTP/3 session its connection's closing condition as its kick", function (): void {
    $server = H3Server::start([]);
    $origin = 'https://127.0.0.1:' . $server->port();
    [$kick, $closing] = Tasks::run(static function () use ($server, $origin): array {
        $pool = new Pool(http3: Http3::Only);
        $pool->acquire($origin, Deadline::in(1));
        $connection = Connector::quic(new Uri($server->uri()), $server->tls(), 5, Deadline::in(5));
        $pool->opened($connection);
        $kick = new ReflectionProperty(Http3Session::class, 'kick')->getValue($connection->session);
        $closing = $connection->closing;
        $connection->close();

        return [$kick, $closing];
    });

    expect($kick)->toBe($closing);
});
