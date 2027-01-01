<?php

declare(strict_types=1);

use Psr\Http\Message\UriInterface;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Io;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Resolvers;
use PsrComponents\Http\Client\Internal\Quic\Ext\Engine;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Fixtures\ForgedUri;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Http3\ScriptedQuic;
use PsrComponents\Http\Client\Tests\Support\Quic\CountingUdp;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\SlowResolver;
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
        return Connector::quic(new Uri($server->uri()), $server->tls(), new FakeResolver(), 5, Deadline::in(5), static function (QuicConnection $quic) use (&$dialed): void {
            $dialed[] = [$quic, $quic->established()];
        });
    });
    $connection->close();

    expect(count($dialed))->toBe(1)
        ->and($dialed[0][0])->toBe($connection->quic)
        ->and($dialed[0][1])->toBeFalse();
});

function quicFailed(Closure $connect): Failure
{
    $outcome = Tasks::run(static function () use ($connect): Connection|Failure {
        try {
            return $connect();
        } catch (Failure $caught) {
            return $caught;
        }
    });

    if ($outcome instanceof Connection) {
        $outcome->close();

        throw new RuntimeException('The QUIC dial connected where it should have failed.');
    }

    return $outcome;
}

dataset('quicTransports', [
    'php' => [static fn(string $address, string $host, int $port, Tls $tls, array $alpn, Closure $applicationError): QuicConnection => Engine::connect(null, $address, $host, $port, $tls, $alpn, $applicationError)],
    ...(extension_loaded('psr_http') ? ['psr_http' => [static fn(string $address, string $host, int $port, Tls $tls, array $alpn, Closure $applicationError): QuicConnection => Engine::connect(Engine::API_VERSION, $address, $host, $port, $tls, $alpn, $applicationError)]] : []),
]);

it('asks the resolver once for a name and sends QUIC to the first address it answers', function (Closure $transport): void {
    $server = H3Server::start([]);
    $dns = new FakeResolver();
    $dns->returns('localhost', ['127.0.0.1']);
    $connection = Tasks::run(static fn(): Connection => Connector::quic(new Uri('https://localhost:' . $server->port() . '/'), $server->tls(), $dns, 5, Deadline::in(5), null, $transport));
    $connection->close();

    expect([$dns->resolved(), $connection->protocol, $connection->origin])->toBe([['localhost'], '3', 'https://localhost:' . $server->port()]);
})->with('quicTransports');

it('never asks the resolver when the host of an HTTP/3 request is an IP address', function (Closure $transport): void {
    $server = H3Server::start([]);
    $dns = new FakeResolver();
    $connection = Tasks::run(static fn(): Connection => Connector::quic(new Uri($server->uri()), $server->tls(), $dns, 5, Deadline::in(5), null, $transport));
    $connection->close();

    expect($connection->protocol)->toBe('3');
    $dns->assertNothingAsked();
})->with('quicTransports');

it('sends nothing and fails as Resolve when the resolver refuses the name of an HTTP/3 request, though the system resolves that name, localhost, to the port that listens', function (Closure $transport): void {
    $udp = CountingUdp::start();
    $dns = new FakeResolver();
    $dns->fails('localhost', new NameNotFound('localhost'));
    $failure = quicFailed(static fn(): Connection => Connector::quic(new Uri('https://localhost:' . $udp->port . '/'), new Tls(), $dns, 0.3, Deadline::in(5), null, $transport));

    expect([$failure->failure, $udp->received(), $dns->resolved()])->toBe([NetworkFailure::Resolve, 0, ['localhost']])
        ->and($failure->getMessage())->toContain('localhost');
})->with('quicTransports');

it('refuses a host whose last label is a number before the resolver, over HTTP/3 too, and sends nothing', function (Closure $transport, string $host): void {
    $udp = CountingUdp::start();
    $dns = new FakeResolver();
    $failure = quicFailed(static fn(): Connection => Connector::quic(new Uri("https://{$host}:{$udp->port}/"), new Tls(), $dns, 0.3, Deadline::in(5), null, $transport));

    expect([$failure->failure, $udp->received()])->toBe([NetworkFailure::Resolve, 0]);
    $dns->assertNothingAsked();
})->with('quicTransports')->with(['127.1', '0x7f.0.0.1']);

it('fails a port outside 1 to 65535 as Connect, naming the port and the range, before the resolver, over HTTP/3 too', function (Closure $transport, UriInterface $uri, int $port): void {
    $dns = new FakeResolver();
    $dns->returns('ok.test', ['127.0.0.1']);
    $failure = quicFailed(static fn(): Connection => Connector::quic($uri, new Tls(), $dns, 1, Deadline::in(5), null, $transport));

    expect($failure->failure)->toBe(NetworkFailure::Connect)
        ->and($failure->getMessage())->toContain("port {$port}")->toContain('between 1 and 65535')->toContain('ok.test');
    $dns->assertNothingAsked();
})->with('quicTransports')->with(static fn(): array => [
    'port 0, which the suite\'s Uri takes' => [new Uri('https://ok.test:0/'), 0],
    'port 65536' => [new ForgedUri(new Uri('https://ok.test/'), 'ok.test', 65_536), 65_536],
]);

it('uses the first address alone over HTTP/3: a first address that never answers fails as Connect within a connectTimeout of 0.3 s though the second would answer', function (Closure $transport): void {
    $server = H3Server::start([]);
    $silent = @stream_socket_server('udp://[::1]:' . $server->port(), $code, $message, STREAM_SERVER_BIND);

    if ($silent === false) {
        $this->markTestSkipped('this system has no IPv6 loopback, or its UDP port is taken there');
    }

    $dns = new FakeResolver();
    $dns->returns('localhost', ['::1', '127.0.0.1']);
    $failure = quicFailed(static fn(): Connection => Connector::quic(new Uri('https://localhost:' . $server->port() . '/'), $server->tls(), $dns, 0.3, Deadline::in(5), null, $transport));
    stream_set_blocking($silent, false);
    $heard = is_string(@stream_socket_recvfrom($silent, 65_535));
    fclose($silent);

    expect([$failure->failure, $heard, $server->connections()])->toBe([NetworkFailure::Connect, true, 0])
        ->and($failure->getMessage())->toContain('(::1)')->toContain('0.3 seconds');
})->with('quicTransports');

it('validates the certificate against the host, not the address it connected to', function (Closure $transport): void {
    $server = H3Server::start([]);
    $dns = new FakeResolver();
    $dns->returns('other.test', ['127.0.0.1']);
    $failure = quicFailed(static fn(): Connection => Connector::quic(new Uri('https://other.test:' . $server->port() . '/'), $server->tls(), $dns, 5, Deadline::in(5), null, $transport));

    expect([$failure->failure, $dns->resolved()])->toBe([NetworkFailure::Tls, ['other.test']]);
})->with('quicTransports');

it('counts the lookup against connectTimeout over HTTP/3: a resolver that takes 5 s fails as Resolve within a connectTimeout of 0.1 s, and sends nothing', function (Closure $transport): void {
    $udp = CountingUdp::start();
    $dns = new SlowResolver(5);
    $started = hrtime(true);
    $failure = quicFailed(static fn(): Connection => Connector::quic(new Uri('https://localhost:' . $udp->port . '/'), new Tls(), $dns, 0.1, Deadline::in(5), null, $transport));
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect([$failure->failure, $elapsed >= 0.1, $elapsed < 1.0, $dns->calls, $udp->received()])->toBe([NetworkFailure::Resolve, true, true, 1, 0])
        ->and($failure->getMessage())->toContain('Raise connectTimeout');
})->with('quicTransports');

it('fails at once without sending a datagram or asking the resolver when its deadline has already passed, over HTTP/3', function (Closure $transport): void {
    $udp = CountingUdp::start();
    $dns = new FakeResolver();
    $dns->returns('localhost', ['127.0.0.1']);
    $byAddress = quicFailed(static fn(): Connection => Connector::quic(new Uri('https://127.0.0.1:' . $udp->port . '/'), new Tls(), $dns, 5, Deadline::in(0.0), null, $transport));
    $byName = quicFailed(static fn(): Connection => Connector::quic(new Uri('https://localhost:' . $udp->port . '/'), new Tls(), $dns, 5, Deadline::in(0.0), null, $transport));

    expect([$byAddress->failure, $byName->failure, $udp->received()])->toBe([NetworkFailure::Connect, NetworkFailure::Resolve, 0]);
    $dns->assertNothingAsked();
})->with('quicTransports');

it('sends QUIC to an IPv6 address with its zone and fails as Connect naming it when nothing answers, without asking the resolver', function (Closure $transport, string $zoned): void {
    $dns = new FakeResolver();
    $failure = quicFailed(static fn(): Connection => Connector::quic(new ForgedUri(new Uri('https://127.0.0.1:' . UdpServer::closedPort() . '/'), "[{$zoned}]"), Tls::insecure(), $dns, 0.5, Deadline::in(5), null, $transport));

    expect([$failure->failure, str_contains($failure->getMessage(), $zoned)])->toBe([NetworkFailure::Connect, true]);
    $dns->assertNothingAsked();
})->with('quicTransports')->with([
    'a zone this system has' => ['fe80::1%' . (PHP_OS_FAMILY === 'Darwin' ? 'lo0' : 'lo')],
    'a zone no interface has' => ['fe80::1%zz9'],
]);

it('hands the transport a zoned IPv6 host without its zone, so it sends no server name and checks the certificate against the address, while it sends to the zoned address: through a handshake where a socket can be bound to the zone, and as far as a dial that fails as Connect where none can', function (Closure $transport): void {
    $zoned = 'fe80::1%' . (PHP_OS_FAMILY === 'Darwin' ? 'lo0' : 'lo');
    $served = UdpServer::bindable("[{$zoned}]");
    $given = [];
    $recording = static function (string $address, string $host, int $port, Tls $tls, array $alpn, Closure $applicationError) use ($transport, &$given): QuicConnection {
        $given[] = [$address, $host];

        return $transport($address, $host, $port, $tls, $alpn, $applicationError);
    };
    $outcome = Tasks::run(static function () use ($zoned, $served, $recording): Connection|Failure {
        $udp = $served ? UdpServer::start(host: "[{$zoned}]") : null;

        try {
            return Connector::quic(new ForgedUri(new Uri('https://127.0.0.1:' . ($udp instanceof UdpServer ? $udp->port : UdpServer::closedPort()) . '/'), "[{$zoned}]"), new Tls(caFile: Certificates::authority()['caFile']), new FakeResolver(), $served ? 5 : 0.5, Deadline::in(5), null, $recording);
        } catch (Failure $failure) {
            return $failure;
        } finally {
            $udp?->stop();
        }
    });

    if ($outcome instanceof Connection) {
        $outcome->close();
    }

    expect([$outcome instanceof Connection ? $outcome->protocol : ($served ? $outcome->getMessage() : $outcome->failure), $given])->toBe([$served ? '3' : NetworkFailure::Connect, [[$zoned, 'fe80::1']]]);
})->with('quicTransports');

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
                    return Connector::quic(new Uri("https://{$address}/"), new Tls(), new FakeResolver(), 5, Deadline::in(5), static function (QuicConnection $quic) use (&$dialed): void {
                        $dialed = $quic;
                    });
                });
                while (Io::readable($peer, $before === 0 ? 5 : 0.1)) {
                    while (((string) stream_socket_recvfrom($peer, 65_535)) !== '') {
                        ++$before;
                    }
                }

                Fiber::suspend();
            });
        });
    } catch (ForeignSuspension $suspension) {
        $thrown = $suspension;
    }

    $after = 0;

    if (Io::readable($peer, 2)) {
        while (((string) stream_socket_recvfrom($peer, 65_535)) !== '') {
            ++$after;
        }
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
