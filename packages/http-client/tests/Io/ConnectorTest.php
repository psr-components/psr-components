<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Resolvers;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\ScriptedQuic;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Uri;

afterEach(function (): void {
    TestServer::stopAll();
    H3Server::stopAll();
});

it('lets other tasks run while a connection opens', function (): void {
    $server = TestServer::start([[]]);
    $order = [];
    Tasks::run(static function () use ($server, &$order): void {
        $opening = Tasks::spawn(static function () use ($server, &$order): void {
            Connector::open(new Uri($server->uri()), new Tls(), Resolvers::shared(), 1, Deadline::in(1))->close();
            $order[] = 'connected';
        });
        Task::pass();
        $order[] = 'other';
        $opening->await();
    });

    expect($order)->toBe(['other', 'connected']);
});

it('gives up on a connection that does not open within connectTimeout', function (Closure $run): void {
    $failure = $run(static function (): ?Failure {
        try {
            Connector::open(new Uri('http://192.0.2.1/'), new Tls(), new FakeResolver(), 0.05, Deadline::in(5));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toContain('192.0.2.1')->toContain('0.05');
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it('says why when the socket it opened is numbered beyond what stream_select() can watch', function (): void {
    $server = TestServer::start([[]]);
    $failure = Descriptors::high(static function () use ($server): ?Failure {
        try {
            Tasks::run(static fn() => Connector::open(new Uri($server->uri()), new Tls(), Resolvers::shared(), 1, Deadline::in(1))->close());
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toStartWith('the socket has descriptor 1024 or higher');
})->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit.');

it('finishes a TLS handshake inside a task', function (): void {
    $server = TestServer::start([[]], tls: true);
    $connection = Tasks::run(static fn(): Connection => Connector::open(new Uri($server->uri()), Tls::insecure(), Resolvers::shared(), 1, Deadline::in(1)));
    $connection->close();

    expect($connection->origin)->toBe('https://localhost:' . $server->port())
        ->and($connection->protocol)->toBe('1.1');
});

it('gives up on a TLS handshake that does not finish within connectTimeout', function (): void {
    $server = TestServer::start([[Reply::noHandshake()]], tls: true);
    $failure = Tasks::run(static function () use ($server): ?Failure {
        try {
            Connector::open(new Uri($server->uri()), Tls::insecure(), Resolvers::shared(), 0.2, Deadline::in(5));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toContain('0.2');
});

it('reports a refused connection as Connect, naming the address and the port', function (): void {
    $port = TestServer::closedPort();
    $failure = Tasks::run(static function () use ($port): ?Failure {
        try {
            Connector::open(new Uri('http://127.0.0.1:' . $port . '/'), new Tls(), Resolvers::shared(), 1, Deadline::in(1));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toContain('127.0.0.1')
        ->and($failure?->getMessage())->toContain((string) $port);
});

it('tries the other addresses of a host when the first refuses', function (): void {
    $server = TestServer::start([[]]);
    $dns = new FakeResolver();
    $dns->returns('localhost', ['::1', '127.0.0.1']);
    $connection = Tasks::run(fn() => Connector::open(new Uri('http://localhost:' . $server->port() . '/'), new Tls(), $dns, 1, Deadline::in(1)));

    expect($connection->origin)->toBe('http://localhost:' . $server->port());
    $connection->close();
});

it('hands the QUIC connection to the dialed hook before the handshake', function (): void {
    $server = H3Server::start([]);
    $dialed = [];
    $connection = Tasks::run(static function () use ($server, &$dialed): Connection {
        return Connector::quic(new Uri($server->uri()), $server->tls(), 5, Deadline::in(5), static function (QuicConnection $quic) use (&$dialed): void {
            $dialed[] = [$quic, $quic->established()];
        });
    });
    $connection->close();

    expect(count($dialed))->toBe(1)
        ->and($dialed[0][0])->toBe($connection->quic)
        ->and($dialed[0][1])->toBeFalse();
});

it('reads all that has arrived at once, not 8 KiB at a time', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 60000\r\n\r\n" . str_repeat('x', 60_000))]]);
    $read = Tasks::run(static function () use ($server): string {
        $connection = Connector::open(new Uri($server->uri()), new Tls(), Resolvers::shared(), 1, Deadline::in(1));
        $connection->write("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n", Deadline::in(1));
        Task::sleep(0.2);
        $read = $connection->read(Deadline::in(1));
        $connection->close();

        return $read;
    });

    expect(strlen($read))->toBeGreaterThan(8192);
});

function tornDownWhileWaiting(Closure $work): void
{
    expect(static fn() => Tasks::run(static function () use ($work): void {
        Scope::open(static function (Scope $scope) use ($work): void {
            $scope->spawn($work);
            Task::sleep(0.05);
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class);
}

it('closes the socket of a connection whose task is torn down while it waits for the connection to open', function (): void {
    $before = get_resources('stream');
    tornDownWhileWaiting(static fn(): Connection => Connector::open(new Uri('http://192.0.2.1/'), new Tls(), new FakeResolver(), 5, Deadline::in(5)));
    gc_collect_cycles();

    expect(array_keys(array_diff_key(get_resources('stream'), $before)))->toBe([]);
});

it('closes the socket of a connection whose task is torn down while it waits for the TLS handshake', function (): void {
    $server = TestServer::start([[Reply::noHandshake()]], tls: true);
    $before = get_resources('stream');
    tornDownWhileWaiting(static fn(): Connection => Connector::open(new Uri($server->uri()), Tls::insecure(), Resolvers::shared(), 5, Deadline::in(5)));
    gc_collect_cycles();

    expect(array_keys(array_diff_key(get_resources('stream'), $before)))->toBe([]);
});

it('closes a QUIC connection whose task is torn down during its handshake, sending CONNECTION_CLOSE to the server', function (): void {
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException('no UDP socket');
    stream_set_blocking($peer, false);
    $address = (string) stream_socket_get_name($peer, false);
    $dialed = null;
    $before = 0;
    $thrown = null;

    try {
        Tasks::run(static function () use ($address, $peer, &$dialed, &$before): void {
            Scope::open(static function (Scope $scope) use ($address, $peer, &$dialed, &$before): void {
                $scope->spawn(static function () use ($address, &$dialed): Connection {
                    return Connector::quic(new Uri("https://{$address}/"), new Tls(), 5, Deadline::in(5), static function (QuicConnection $quic) use (&$dialed): void {
                        $dialed = $quic;
                    });
                });
                Task::sleep(0.05);

                while (((string) stream_socket_recvfrom($peer, 65_535)) !== '') {
                    ++$before;
                }

                Fiber::suspend();
            });
        });
    } catch (ForeignSuspension $suspension) {
        $thrown = $suspension;
    }

    $after = 0;

    while (((string) stream_socket_recvfrom($peer, 65_535)) !== '') {
        ++$after;
    }

    fclose($peer);

    expect($thrown)->toBeInstanceOf(ForeignSuspension::class)
        ->and($before)->toBeGreaterThan(0)
        ->and($dialed?->closed())->toBeTrue()
        ->and($after)->toBeGreaterThan(0);
});

it('lets no failure to close a QUIC connection it gives up on escape', function (): void {
    $quic = new ScriptedQuic();
    $quic->closeFails = new Failure(NetworkFailure::Closed, 'the connection is already gone');

    new ReflectionMethod(Connector::class, 'abandon')->invoke(null, $quic);

    expect($quic->closed())->toBeFalse();
});
