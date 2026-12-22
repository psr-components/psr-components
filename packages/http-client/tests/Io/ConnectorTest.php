<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Poller;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Client\Tls;
use PsrComponents\Http\Message\Uri;

afterEach(function (): void {
    TestServer::stopAll();
    H3Server::stopAll();
});

it('lets other fibers run while a connection opens', function (): void {
    $server = TestServer::start([[]]);
    $loop = new Loop();
    $order = [];
    $loop->run(function () use ($loop, $server, &$order): void {
        $loop->spawn(function () use ($server, &$order): void {
            Connector::open(new Uri($server->uri()), new Tls(), 1, Deadline::in(1))->close();
            $order[] = 'connected';
        });
        $order[] = 'other';
        $loop->sleep(0.05);
    });

    expect($order)->toBe(['other', 'connected']);
});

it('gives up on a connection that does not open within connectTimeout', function (): void {
    $server = TestServer::start([[]]);
    $loop = new Loop(new class implements Poller {
        #[Override]
        public function wait(array $read, array $write, ?float $seconds): array
        {
            usleep((int) ceil(($seconds ?? 0.0) * 1e6));

            return [[], []];
        }
    });

    try {
        $loop->run(fn() => Connector::open(new Uri($server->uri()), new Tls(), 0.05, Deadline::in(1)));
        $failure = null;
    } catch (Failure $caught) {
        $failure = $caught;
    }

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toBe('the connection did not open within 0.05 seconds');
});

it('reports a refused connection in the words of the system', function (): void {
    $loop = new Loop();

    expect(fn() => $loop->run(fn() => Connector::open(new Uri('http://127.0.0.1:' . TestServer::closedPort() . '/'), new Tls(), 1, Deadline::in(1))))
        ->toThrow(Failure::class, 'Connection refused');
});

it('tries the other addresses of a host when the first refuses', function (): void {
    $server = TestServer::start([[]]);
    $loop = new Loop();
    $connection = $loop->run(fn() => Connector::open(new Uri('http://localhost:' . $server->port() . '/'), new Tls(), 1, Deadline::in(1)));

    expect($connection->origin)->toBe('http://localhost:' . $server->port());
});

it('hands each socket it dials to the dialed hook, the one it gives up on and the one it keeps', function (): void {
    $server = TestServer::start([[]]);
    $loop = new Loop();
    $sockets = [];
    $connection = $loop->run(static function () use ($server, &$sockets): Connection {
        return Connector::open(new Uri('http://localhost:' . $server->port() . '/'), new Tls(), 1, Deadline::in(1), dialed: static function ($socket) use (&$sockets): void {
            $sockets[] = $socket;
        });
    });
    $open = array_map(is_resource(...), $sockets);
    $connection->close();

    expect($open)->not->toBe([])
        ->and(array_pop($open))->toBeTrue()
        ->and(array_filter($open))->toBe([])
        ->and(is_resource(end($sockets)))->toBeFalse();
});

it('hands the QUIC connection to the dialed hook before the handshake', function (): void {
    $server = H3Server::start([]);
    $loop = new Loop();
    $dialed = [];
    $connection = $loop->run(static function () use ($server, &$dialed): Connection {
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
    $read = new Loop()->run(static function () use ($server): string {
        $connection = Connector::open(new Uri($server->uri()), new Tls(), 1, Deadline::in(1));
        $connection->write("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n", Deadline::in(1));
        Loop::running()->sleep(0.2);
        $read = $connection->read(Deadline::in(1));
        $connection->close();

        return $read;
    });

    expect(strlen($read))->toBeGreaterThan(8192);
});

it('turns off Nagle so small frames go out at once', function (): void {
    $server = TestServer::start([[]]);
    $connection = new Loop()->run(static fn(): Connection => Connector::open(new Uri($server->uri()), new Tls(), 1, Deadline::in(1)));
    $socket = socket_import_stream(new ReflectionProperty(Connection::class, 'socket')->getValue($connection));

    expect($socket instanceof Socket ? socket_get_option($socket, SOL_TCP, TCP_NODELAY) : null)->toBeGreaterThan(0);
    $connection->close();
})->skip(!extension_loaded('sockets'), 'needs ext-sockets');
