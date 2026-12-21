<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;

dataset('implementations', [
    'php' => static fn(string $host, int $port, Tls $tls, array $alpn): QuicConnection => PhpQuicConnection::connect($host, $port, $tls, $alpn),
]);

it('completes the handshake and agrees on the application protocol', function (Closure $connect): void {
    $result = new Loop()->run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        return [$connection->established(), $connection->alpn(), $connection->closed(), \is_resource($connection->socket())];
    });

    expect($result)->toBe([true, 'h3', false, true]);
})->with('implementations');

it('echoes a bidirectional stream and its FIN', function (Closure $connect): void {
    $payload = Pump::bytes(31, 200_000);
    [$id, $received, $server] = new Loop()->run(static function () use ($connect, $payload): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = (int) $connection->openBidirectional();
        $written = $connection->write($id, $payload, true);
        $received = '';
        Driver::until($connection, static function () use ($connection, $id, &$received): bool {
            $received .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(10));

        return [[$id, $written], $received, $udp->server->streams()->data[$id] ?? ''];
    });

    expect($id)->toBe([0, 200_000])
        ->and($received === $payload)->toBeTrue()
        ->and($server === $payload)->toBeTrue();
})->with('implementations');

it('reads a unidirectional stream the server opens', function (Closure $connect): void {
    [$incoming, $data] = new Loop()->run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional('pushed by the server', $now));
        $incoming = [];
        $data = '';
        Driver::until($connection, static function () use ($connection, $id, &$incoming, &$data): bool {
            array_push($incoming, ...$connection->incoming());
            $data .= $connection->read($id);

            return $incoming !== [] && $connection->finished($id);
        }, Deadline::in(5));

        return [$incoming, $data];
    });

    expect($incoming)->toBe([3])
        ->and($data)->toBe('pushed by the server');
})->with('implementations');

it('accepts only what flow control allows and becomes writable once the server reads', function (Closure $connect): void {
    $server = UdpServer::testServer(static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamDataBidiRemote' => 1_000]));
    $result = new Loop()->run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $udp->act(static fn(TestServer $server, int $now) => $server->read(false, $now));
        $id = (int) $connection->openBidirectional();
        $before = $connection->writable($id);
        $written = $connection->write($id, str_repeat('a', 5_000));
        $blocked = $connection->writable($id);
        Loop::running()->sleep(0.05);
        $connection->process();
        $still = $connection->writable($id);
        $udp->act(static fn(TestServer $server, int $now) => $server->read(true, $now));
        Driver::until($connection, static fn(): bool => $connection->writable($id) > 0, Deadline::in(5));

        return [$before, $written, $blocked, $still, $connection->writable($id) > 0];
    });

    expect($result)->toBe([1_000, 1_000, 0, 0, true]);
})->with('implementations');

it('opens no bidirectional stream beyond the limit the server sets', function (Closure $connect): void {
    $server = UdpServer::testServer(static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamsBidi' => 2]));
    $opened = new Loop()->run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        return [$connection->openBidirectional(), $connection->openBidirectional(), $connection->openBidirectional()];
    });

    expect($opened)->toBe([0, 4, null]);
})->with('implementations');

it('resets and stops streams in both directions', function (Closure $connect): void {
    $result = new Loop()->run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $ours = (int) $connection->openBidirectional();
        $connection->write($ours, 'abc');
        $connection->reset($ours, 0x10);
        $connection->stop($ours, 0x11);
        $theirs = (int) $connection->openBidirectional();
        $connection->write($theirs, 'xyz');
        $streams = $udp->server->streams();
        Driver::until($connection, static fn(): bool => $streams->received(ResetStream::class) !== [] && $streams->received(StopSending::class) !== [] && isset($streams->data[$theirs]), Deadline::in(5));
        $udp->act(static function (TestServer $server, int $now) use ($theirs): void {
            $server->resetStream($theirs, 0x20, $now);
            $server->stopStream($theirs, 0x21, $now);
        });
        Driver::until($connection, static fn(): bool => $connection->resetReceived($theirs) !== null && $connection->stopReceived($theirs) !== null, Deadline::in(5));
        $reset = $streams->received(ResetStream::class)[0];
        $stop = $streams->received(StopSending::class)[0];

        return [
            $reset instanceof ResetStream ? [$reset->streamId, $reset->errorCode] : null,
            $stop instanceof StopSending ? [$stop->streamId, $stop->errorCode] : null,
            $connection->resetReceived($theirs),
            $connection->stopReceived($theirs),
            $connection->stopReceived($ours),
        ];
    });

    expect($result)->toBe([[0, 0x10], [0, 0x11], 0x20, 0x21, null]);
})->with('implementations');

it('closes with a CONNECTION_CLOSE the server sees', function (Closure $connect): void {
    [$close, $closed, $failure] = new Loop()->run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $connection->close(0x101, 'done here');
        UdpServer::eventually(static fn(): bool => $udp->server->close !== null);
        $connection->close(0x102, 'again');

        try {
            $connection->process();
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $connection->close(0x103);

        return [$udp->server->close, $connection->closed(), $failure?->failure];
    });

    expect($close)->toEqual(new ConnectionClose(true, 0x101, 0, 'done here'))
        ->and($closed)->toBeTrue()
        ->and($failure)->toBe(NetworkFailure::Closed);
})->with('implementations');

it('throws Closed naming the code once the server closes, and the same failure from every call but close() after', function (Closure $connect): void {
    [$failure, $later, $closed, $socket] = new Loop()->run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = (int) $connection->openBidirectional();
        $udp->act(static fn(TestServer $server, int $now) => $server->shutdown(new ConnectionClose(false, TransportError::FlowControlError->value, 0, 'too much data'), $now));

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $calls = [
            $connection->process(...),
            $connection->nextTimer(...),
            $connection->established(...),
            $connection->alpn(...),
            $connection->openBidirectional(...),
            $connection->openUnidirectional(...),
            static fn() => $connection->write($id, 'x'),
            static fn() => $connection->writable($id),
            static fn() => $connection->read($id),
            static fn() => $connection->finished($id),
            $connection->incoming(...),
            static fn() => $connection->resetReceived($id),
            static fn() => $connection->stopReceived($id),
            static fn() => $connection->reset($id, 1),
            static fn() => $connection->stop($id, 1),
        ];
        $later = [];

        foreach ($calls as $call) {
            try {
                $call();
                $later[] = null;
            } catch (Failure $caught) {
                $later[] = $caught;
            }
        }

        $connection->close(0);

        return [$failure, $later, $connection->closed(), \is_resource($connection->socket())];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toStartWith('the server closed the QUIC connection with FLOW_CONTROL_ERROR (0x3): too much data')
        ->and($later)->toHaveCount(15)
        ->and(array_filter($later, static fn(?Failure $caught): bool => $caught !== $failure))->toBe([])
        ->and($closed)->toBeTrue()
        ->and($socket)->toBeTrue();
})->with('implementations');

it('throws Tls when the server presents a certificate it cannot verify', function (Closure $connect): void {
    $failure = new Loop()->run(static function () use ($connect): ?Failure {
        $udp = UdpServer::start(new TestServer(new Tls13Server(trusted: false)));
        $connection = $udp->connect($connect);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toContain('CRYPTO_ERROR');
})->with('implementations');

it('throws Connect when nothing listens on the UDP port', function (Closure $connect): void {
    $port = UdpServer::closedPort();
    $failure = new Loop()->run(static function () use ($connect, $port): array {
        $connection = $connect(UdpServer::HOST, $port, Tls::insecure(), ['h3']);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        try {
            $connection->established();
            $later = null;
        } catch (Failure $caught) {
            $later = $caught;
        }

        return [$failure ?? null, $later === ($failure ?? false), $connection->closed()];
    });

    expect($failure[0]?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure[0]?->getMessage())->toBe(\sprintf('nothing answered on UDP port %d; set http3: Http3::Off if UDP is blocked', $port))
        ->and(\array_slice($failure, 1))->toBe([true, true]);
})->with('implementations');

it('throws Closed when the server stops answering after the handshake', function (Closure $connect, bool $sendAgain): void {
    [$failure, $where, $later, $port] = new Loop()->run(static function () use ($connect, $sendAgain): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $id = (int) $connection->openBidirectional();
        $udp->stop();
        $where = 'first write';
        $failure = null;

        try {
            $connection->write($id, 'anyone there?');

            if ($sendAgain) {
                Loop::running()->sleep(0.05);
                $where = 'second write';
                $connection->write($id, 'hello?');
            }

            $where = 'process';
            Driver::until($connection, static fn(): bool => false, Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        try {
            $connection->process();
            $later = null;
        } catch (Failure $caught) {
            $later = $caught;
        }

        return [$failure, $where, $later === $failure, $udp->port];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe(\sprintf('the server stopped answering on UDP port %d; retry the request on a new connection.', $port))
        ->and($where)->toBe($sendAgain ? 'second write' : 'process')
        ->and($later)->toBeTrue();
})->with('implementations')->with(['noticed on receive' => [false], 'noticed on send' => [true]]);

it('throws Resolve when the host name does not resolve', function (Closure $connect): void {
    expect(static fn() => $connect('nonexistent.invalid', 443, Tls::insecure(), ['h3']))
        ->toThrow(static function (Failure $failure): void {
            expect($failure->failure)->toBe(NetworkFailure::Resolve)
                ->and($failure->getMessage())->toContain('nonexistent.invalid');
        });
})->with('implementations');

it('throws Timeout at the deadline when the server never answers', function (Closure $connect): void {
    $server = new TestServer();
    $server->silent = true;
    [$failure, $elapsed] = new Loop()->run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        $started = hrtime(true);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(0.5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$failure, (hrtime(true) - $started) / 1e9];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Timeout)
        ->and($elapsed)->toBeGreaterThanOrEqual(0.5)->toBeLessThan(1.5);
})->with('implementations');

it('never reports a negative time to its next timer', function (Closure $connect): void {
    [$seen, $overdue, $after] = new Loop()->run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        $seen = [];
        Driver::until($connection, static function () use ($connection, &$seen): bool {
            $seen[] = $connection->nextTimer();

            return $connection->established();
        }, Deadline::in(5));
        $udp->server->silent = true;
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'tick');
        $connection->process();
        $next = (float) $connection->nextTimer();
        Loop::running()->sleep($next + 0.02);
        $overdue = $connection->nextTimer();
        $connection->process();

        return [$seen, $overdue, $connection->nextTimer()];
    });

    expect(array_filter($seen, static fn(?float $timer): bool => $timer !== null && $timer < 0.0))->toBe([])
        ->and($overdue)->toBe(0.0)
        ->and($after)->toBeGreaterThan(0.0);
})->with('implementations');

it('reports a refused send as unreachable and drops every other failed send', function (): void {
    $port = UdpServer::closedPort();
    $datagrams = UdpDatagrams::open(UdpServer::HOST, $port);
    $datagrams->send(str_repeat('x', 70_000));
    $datagrams->send('first');
    usleep(50_000);

    expect(static fn() => $datagrams->send('second'))->toThrow(static function (Failure $failure) use ($port): void {
        expect($failure->failure)->toBe(NetworkFailure::Connect)
            ->and($failure->getMessage())->toBe(\sprintf('nothing answered on UDP port %d; set http3: Http3::Off if UDP is blocked', $port));
    });
});

it('sends its first flight through the datagram transport a caller injects', function (): void {
    $transport = new class implements Datagrams {
        /** @var list<string> */
        public array $sent = [];

        /** @var list<string> */
        public array $inbox = ['not a packet', 'nor this', 'nor this one'];

        /** @var resource */
        private $socket;

        public function __construct()
        {
            $this->socket = fopen('php://memory', 'r') ?: throw new RuntimeException('no memory stream');
        }

        #[Override]
        public function socket()
        {
            return $this->socket;
        }

        #[Override]
        public function send(string $datagram): void
        {
            $this->sent[] = $datagram;
        }

        #[Override]
        public function receive(): ?string
        {
            return array_shift($this->inbox);
        }
    };
    $opened = [];
    $connection = PhpQuicConnection::connect('[::1]', 4433, Tls::insecure(), ['h3'], static function (string $host, int $port) use ($transport, &$opened): Datagrams {
        $opened = [$host, $port];

        return $transport;
    });
    $connection->process();

    expect($opened)->toBe(['[::1]', 4433])
        ->and(array_map(strlen(...), $transport->sent))->toBe([1_200])
        ->and($transport->inbox)->toBe([])
        ->and($connection->socket())->toBe($transport->socket())
        ->and($connection->established())->toBeFalse();
});
