<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Ext\ExtQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\MaxStreams;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ResetStream;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\StopSending;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Http3\SpyQuic;
use PsrComponents\Http\Client\Tests\Support\Quic\ClientSocket;
use PsrComponents\Http\Client\Tests\Support\Quic\CountingUdp;
use PsrComponents\Http\Client\Tests\Support\Quic\NoAddress;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Client\Tests\Support\Quic\RefusingDatagrams;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;

dataset('implementations', [
    'php' => static fn(string $address, int $port, Tls $tls, array $alpn, ?Closure $applicationError = null): QuicConnection => PhpQuicConnection::connect($address, $address, $port, $tls, $alpn, applicationError: $applicationError),
    ...(extension_loaded('psr_http') ? ['psr_http' => static fn(string $address, int $port, Tls $tls, array $alpn, ?Closure $applicationError = null): QuicConnection => ExtQuicConnection::connect($address, $address, $port, $tls, $alpn, $applicationError)] : []),
]);

it('completes the handshake and agrees on the application protocol', function (Closure $connect): void {
    $result = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        return [$connection->established(), $connection->alpn(), $connection->closed(), \is_resource(ClientSocket::of($connection))];
    });

    expect($result)->toBe([true, 'h3', false, true]);
})->with('implementations');

it('echoes a bidirectional stream and its FIN', function (Closure $connect): void {
    $payload = Pump::bytes(31, 200_000);
    [$id, $received, $server] = Tasks::run(static function () use ($connect, $payload): array {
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
    [$incoming, $data] = Tasks::run(static function () use ($connect): array {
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
    $result = Tasks::run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $udp->act(static fn(TestServer $server, int $now) => $server->read(false, $now));
        $id = (int) $connection->openBidirectional();
        $before = $connection->writable($id);
        $written = $connection->write($id, str_repeat('a', 5_000));
        $blocked = $connection->writable($id);
        Task::sleep(0.05);
        $connection->process();
        $still = $connection->writable($id);
        $udp->act(static fn(TestServer $server, int $now) => $server->read(true, $now));
        Driver::until($connection, static fn(): bool => $connection->writable($id) > 0, Deadline::in(5));

        return [$before, $written, $blocked, $still, $connection->writable($id) > 0];
    });

    expect($result)->toBe([1_000, 1_000, 0, 0, true]);
})->with('implementations');

it('holds no more than 1 MiB of unacknowledged stream data however large the windows the server grants', function (Closure $connect): void {
    $server = new TestServer(new Tls13Server(ipAddress: true), parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxData' => VarInt::MAX, 'initialMaxStreamDataBidiRemote' => VarInt::MAX]), echo: false);
    [$accepted, $full, $drained, $delivered] = Tasks::run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static fn(): bool => $server->complete);
        $server->silent = true;
        $streams = [(int) $connection->openBidirectional(), (int) $connection->openBidirectional()];
        $writable = static fn(): array => array_map(static fn(int $id): int => $connection->writable($id), $streams);
        $piece = str_repeat('u', 65_536);
        $accepted = [0, 0];

        for ($round = 0; $round < 32; ++$round) {
            foreach ($streams as $index => $id) {
                $accepted[$index] += $connection->write($id, $piece);
            }
        }

        $full = $writable();
        $server->silent = false;

        try {
            Driver::until($connection, static fn(): bool => $writable() === [1_048_576, 1_048_576], Deadline::in(10));
        } catch (Failure) {
        }

        return [$accepted, $full, $writable(), array_map(static fn(int $id): int => \strlen($server->streams()->data[$id] ?? ''), $streams)];
    });

    expect($accepted)->toBe([524_288, 524_288])
        ->and($full)->toBe([0, 0])
        ->and($drained)->toBe([1_048_576, 1_048_576])
        ->and($delivered)->toBe([524_288, 524_288]);
})->with('implementations');

it('gives back at once the send buffer a stream holds when it resets that stream', function (Closure $connect): void {
    $server = new TestServer(new Tls13Server(ipAddress: true), parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxData' => VarInt::MAX, 'initialMaxStreamDataBidiRemote' => VarInt::MAX]), echo: false);
    [$full, $afterReset, $accepted, $drained, $delivered] = Tasks::run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static fn(): bool => $server->complete);
        $server->silent = true;
        [$abandoned, $kept] = [(int) $connection->openBidirectional(), (int) $connection->openBidirectional()];
        $piece = str_repeat('u', 65_536);

        for ($round = 0; $round < 8; ++$round) {
            $connection->write($abandoned, $piece);
            $connection->write($kept, $piece);
        }

        $full = $connection->writable($kept);
        $connection->reset($abandoned, 0x10c);
        $afterReset = $connection->writable($kept);
        $accepted = $connection->write($kept, str_repeat('v', 400_000), true);
        $other = (int) $connection->openBidirectional();
        $server->silent = false;

        try {
            Driver::until($connection, static fn(): bool => \strlen($server->streams()->data[$kept] ?? '') === 924_288 && $connection->writable($other) >= 1_000_000, Deadline::in(10));
        } catch (Failure) {
        }

        return [$full, $afterReset, $accepted, $connection->writable($other), \strlen($server->streams()->data[$kept] ?? '')];
    });

    expect($full)->toBe(0)
        ->and($afterReset)->toBeGreaterThanOrEqual(500_000)
        ->and($accepted)->toBe(400_000)
        ->and($drained)->toBeGreaterThanOrEqual(1_000_000)
        ->and($delivered)->toBe(924_288);
})->with('implementations');

it('opens no bidirectional stream beyond the limit the server sets', function (Closure $connect): void {
    $server = UdpServer::testServer(static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamsBidi' => 2]));
    $opened = Tasks::run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        return [$connection->openBidirectional(), $connection->openBidirectional(), $connection->openBidirectional()];
    });

    expect($opened)->toBe([0, 4, null]);
})->with('implementations');

it('resets and stops streams in both directions', function (Closure $connect): void {
    $result = Tasks::run(static function () use ($connect): array {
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

it('ignores a reset that arrives after the whole stream did', function (Closure $connect): void {
    $server = new TestServer(new Tls13Server(ipAddress: true), echo: false);
    $result = Tasks::run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        [$id, $marker] = [(int) $connection->openBidirectional(), (int) $connection->openBidirectional()];
        $connection->write($id, 'ask');
        $connection->write($marker, 'ask');
        $streams = $server->streams();
        Driver::until($connection, static fn(): bool => isset($streams->data[$id], $streams->data[$marker]), Deadline::in(5));
        $seen = '';
        $marked = static function () use ($connection, $marker, &$seen): string {
            return $seen .= $connection->read($marker);
        };
        $udp->act(static function (TestServer $server, int $now) use ($id, $marker): void {
            $server->write($id, 'whole answer', true, $now);
            $server->write($marker, '1', false, $now);
        });
        Driver::until($connection, static fn(): bool => $marked() === '1', Deadline::in(5));
        $udp->act(static function (TestServer $server, int $now) use ($id, $marker): void {
            $server->send('Application', new ResetStream($id, 0x20, 12), $now);
            $server->write($marker, '2', false, $now);
        });
        Driver::until($connection, static fn(): bool => $marked() === '12', Deadline::in(5));

        return [$connection->resetReceived($id), $connection->read($id), $connection->finished($id)];
    });

    expect($result)->toBe([null, 'whole answer', true]);
})->with('implementations');

it('reports the final size of a reset stream, whether or not its bytes arrived, and null for a stream that was not reset', function (Closure $connect): void {
    $server = new TestServer(new Tls13Server(ipAddress: true), echo: false);
    $result = Tasks::run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $ids = array_map(static fn(): int => (int) $connection->openBidirectional(), range(0, 3));

        foreach ($ids as $id) {
            $connection->write($id, 'ask');
        }

        $streams = $server->streams();
        Driver::until($connection, static fn(): bool => \count(array_intersect_key($streams->data, array_flip($ids))) === 4, Deadline::in(5));
        [$sent, $lost, $empty, $open] = $ids;
        $udp->act(static function (TestServer $server, int $now) use ($sent, $lost, $empty): void {
            $server->write($sent, 'partial', false, $now);
            $server->send('Application', new ResetStream($sent, 0x10b, 7), $now);
            $server->send('Application', new ResetStream($lost, 0x10b, 5), $now);
            $server->send('Application', new ResetStream($empty, 0x10b, 0), $now);
        });
        Driver::until($connection, static fn(): bool => $connection->resetReceived($sent) !== null && $connection->resetReceived($lost) !== null && $connection->resetReceived($empty) !== null, Deadline::in(5));

        return array_map($connection->resetFinalSize(...), $ids);
    });

    expect($result)->toBe([7, 5, 0, null]);
})->with('implementations');

it('throws LogicException with the PHP path\'s texts when a call names a stream it cannot use', function (Closure $connect): void {
    $messages = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'last', true);
        $messages = [];

        foreach ([
            'write after FIN' => static fn(): int => $connection->write($id, 'more'),
            'write to a stream the server has not opened' => static fn(): int => $connection->write(3, 'x'),
            'read from our unidirectional stream' => static fn(): string => $connection->read(2),
            'read from a stream not opened yet' => static fn(): string => $connection->read(4),
        ] as $name => $call) {
            try {
                $call();
                $messages[$name] = null;
            } catch (LogicException $caught) {
                $messages[$name] = $caught->getMessage();
            }
        }

        return $messages;
    });

    expect($messages)->toBe([
        'write after FIN' => 'Stream 0 is already finished; write to a new stream.',
        'write to a stream the server has not opened' => 'Stream 3 is not a stream this client can send on; use an ID openBidirectional() or openUnidirectional() returned.',
        'read from our unidirectional stream' => 'Stream 2 is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.',
        'read from a stream not opened yet' => 'Stream 4 is not a stream this client can receive on; use a bidirectional ID openBidirectional() returned or an ID incoming() returned.',
    ]);
})->with('implementations');

it('holds no more than the stream window when the reader is slow, and loses nothing', function (Closure $connect): void {
    $payload = Pump::bytes(7, 8 * 1_048_576);
    [$sentBeforeRead, $received] = Tasks::run(static function () use ($connect, $payload): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(ipAddress: true), echo: false));
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'go', true);
        $udp->act(static fn(TestServer $server, int $now) => $server->write($id, $payload, true, $now));

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(1.0));
        } catch (Failure) {
        }

        $sentBeforeRead = $udp->act(static fn(TestServer $server): int => $server->streams()->sentTo[$id] ?? 0);
        $received = '';
        Driver::until($connection, static function () use ($connection, $id, &$received): bool {
            $received .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(20));

        return [$sentBeforeRead, $received];
    });

    expect($sentBeforeRead)->toBeLessThanOrEqual(4_194_304)
        ->and($received === $payload)->toBeTrue();
})->with('implementations');

it('frees a connection that still holds unread data', function (Closure $connect): void {
    $payload = Pump::bytes(72, 1_024);
    $echoed = Tasks::run(static function () use ($connect, $payload): array {
        $udp = UdpServer::start(accept: static fn(): TestServer => UdpServer::testServer());
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $chunks = str_split(Pump::bytes(71, 1_048_576), 65_536);
        $first = (string) array_shift($chunks);
        $id = $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional($first, $now, false));
        $streams = $udp->server->streams();

        $acked = static function () use ($connection, $streams, $id): bool {
            $connection->process();

            return $streams->streams->send($id)?->buffered() === 0;
        };

        foreach ($chunks as $chunk) {
            UdpServer::eventually($acked);
            $udp->act(static fn(TestServer $server, int $now) => $server->write($id, $chunk, false, $now));
        }

        $held = UdpServer::eventually($acked) ? $streams->sentTo[$id] ?? 0 : 0;
        $connection = null;
        $acked = null;
        gc_collect_cycles();

        return [$held, Pump::echo($udp->connect($connect), $payload)];
    });

    expect($echoed[0])->toBe(1_048_576)
        ->and($echoed[1] === $payload)->toBeTrue();
})->with('implementations');

it('keeps no state for finished streams over a long connection', function (Closure $connect): void {
    $server = UdpServer::testServer(static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamsBidi' => 30_000]));
    $payload = Pump::bytes(73, 1_024);
    [$echoed, $grown] = Tasks::run(static function () use ($connect, $server, $payload): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        $churn = static function (int $count) use ($connection, $udp, $payload): int {
            $streams = $udp->server->streams();
            $pending = [];
            $started = 0;
            $echoed = 0;

            while ($echoed < $count) {
                while ($started < $count && \count($pending) < 50 && ($id = $connection->openBidirectional()) !== null) {
                    $pending[$id] = [substr($payload, $connection->write($id, $payload, true)), ''];
                    ++$started;
                }

                Driver::until($connection, static function () use ($connection, $streams, $payload, $count, $started, &$pending, &$echoed): bool {
                    foreach ($pending as $id => [$unsent, $received]) {
                        if ($unsent !== '') {
                            $unsent = substr($unsent, $connection->write($id, $unsent, true));
                        }

                        $received .= $connection->read($id);
                        $pending[$id] = [$unsent, $received];

                        if ($connection->finished($id)) {
                            if ($received !== $payload) {
                                throw new RuntimeException(\sprintf('Stream %d echoed %d bytes that differ from the 1,024 it sent.', $id, \strlen($received)));
                            }

                            unset($pending[$id], $streams->data[$id], $streams->finished[$id], $streams->sentTo[$id]);
                            ++$echoed;
                        }
                    }

                    return $pending === [] || $started < $count && \count($pending) < 50 && $connection->availableBidirectional() > 0;
                }, Deadline::in(30));

                $udp->server->sentAt = \array_slice($udp->server->sentAt, -256, null, true);
                $udp->server->datagramTypes = [];
                $udp->server->ackLatency = [];
                $udp->server->applicationDcids = [];
                $udp->server->acked['Application'] = [];
                $streams->controls = [];
            }

            return $echoed;
        };
        $peak = static fn(): int => getrusage()['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1_024);

        $churn(2_000);
        gc_collect_cycles();
        $before = $peak();
        $echoed = $churn(20_000);
        gc_collect_cycles();

        return [$echoed, $peak() - $before];
    });

    expect($echoed)->toBe(20_000)
        ->and($grown)->toBeLessThan(16 * 1_048_576);
})->with('implementations')->skip(str_contains((string) getenv('LD_PRELOAD'), 'libasan'), 'AddressSanitizer keeps freed memory in quarantine and adds shadow memory, which inflates the resident set size this test bounds');

it('reports a real timer after each call that sends, never one due at once', function (Closure $connect): void {
    $timers = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $streams = $udp->server->streams();
        $timers = [];
        $echoed = (int) $connection->openBidirectional();
        $connection->write($echoed, 'abc');
        $timers['write'] = $connection->nextTimer();
        UdpServer::eventually(static function () use ($connection, $streams, $echoed): bool {
            $connection->process();

            return ($streams->sentTo[$echoed] ?? 0) === 3 && $streams->streams->send($echoed)?->buffered() === 0;
        });
        $read = $connection->read($echoed);
        $timers['read'] = $connection->nextTimer();
        $reset = (int) $connection->openBidirectional();
        $connection->write($reset, 'x');
        $connection->reset($reset, 0x10);
        $timers['reset'] = $connection->nextTimer();
        $stopped = (int) $connection->openBidirectional();
        $connection->write($stopped, 'y');
        $connection->stop($stopped, 0x11);
        $timers['stop'] = $connection->nextTimer();
        $connection->process();
        $timers['process'] = $connection->nextTimer();

        return [$read, $timers];
    });

    expect($timers[0])->toBe('abc')
        ->and(array_filter($timers[1], static fn(?float $timer): bool => $timer !== null && $timer < 0.001))->toBe([]);
})->with('implementations');

it('retains no more receive memory than the connection window however many streams once filled theirs', function (Closure $connect): void {
    $window = 4_194_304;
    $payload = Pump::bytes(91, $window);
    [$intact, $grown] = Tasks::run(static function () use ($connect, $payload, $window): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(ipAddress: true), echo: false, streamPayload: 8_000));
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $streams = $udp->server->streams();
        $fill = static function (int $id) use ($connection, $udp, $streams, $payload, $window): bool {
            $delivered = true;

            foreach (str_split($payload, 262_144) as $index => $chunk) {
                $udp->act(static fn(TestServer $server, int $now) => $server->write($id, $chunk, false, $now));
                $delivered = $delivered && UdpServer::eventually(static function () use ($connection, $streams, $id, $index): bool {
                    $connection->process();

                    return ($streams->sentTo[$id] ?? 0) === ($index + 1) * 262_144 && $streams->streams->send($id)?->buffered() === 0;
                }, 10);
            }

            $received = '';

            while (\strlen($received) < $window && ($bytes = $connection->read($id)) !== '') {
                $received .= $bytes;
            }

            $udp->server->sentAt = \array_slice($udp->server->sentAt, -256, null, true);
            $udp->server->datagramTypes = [];
            $udp->server->ackLatency = [];
            $udp->server->applicationDcids = [];
            $udp->server->acked['Application'] = [];
            $streams->controls = [];

            return $delivered && $received === $payload;
        };
        $peak = static fn(): int => getrusage()['ru_maxrss'] * (PHP_OS_FAMILY === 'Darwin' ? 1 : 1_024);
        $ids = [];

        for ($stream = 0; $stream < 9; ++$stream) {
            $ids[] = $id = (int) $connection->openBidirectional();
            $connection->write($id, 'go');
        }

        $intact = [$fill(array_shift($ids))];
        gc_collect_cycles();
        $before = $peak();

        foreach ($ids as $id) {
            $intact[] = $fill($id);
        }

        gc_collect_cycles();

        return [$intact, $peak() - $before];
    });

    expect($intact)->toBe(array_fill(0, 9, true))
        ->and($grown)->toBeLessThan(8 * 1_048_576);
})->with('implementations')->skip(str_contains((string) getenv('LD_PRELOAD'), 'libasan'), 'AddressSanitizer keeps freed memory in quarantine and adds shadow memory, which inflates the resident set size this test bounds');

it('accepts 24 unidirectional streams the server opens over time, at most 16 at once, and lists each', function (Closure $connect): void {
    [$first, $opened, $listed, $intact] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $streams = $udp->server->streams();
        $sent = [];
        $first = null;
        $listed = [];
        $received = [];
        $done = [];
        Driver::until($connection, static function () use ($connection, $udp, $streams, &$sent, &$first, &$listed, &$received, &$done): bool {
            $udp->act(static function (TestServer $server, int $now) use ($streams, &$sent): void {
                while (\count($sent) < 24 && ($id = $streams->streams->openUnidirectional()) !== null) {
                    $sent[$id] = Pump::bytes($id, 20_000);
                    $server->write($id, $sent[$id], true, $now);
                }
            });
            $first ??= \count($sent);
            array_push($listed, ...$connection->incoming());

            foreach ($listed as $id) {
                if (!isset($done[$id])) {
                    $received[$id] = ($received[$id] ?? '') . $connection->read($id);

                    if ($connection->finished($id)) {
                        $done[$id] = true;
                    }
                }
            }

            return \count($done) === 24;
        }, Deadline::in(20));
        ksort($received);

        return [$first, array_keys($sent), $listed, $received === $sent];
    });

    expect($first)->toBe(16)
        ->and($opened)->toBe(range(3, 95, 4))
        ->and($listed)->toBe(range(3, 95, 4))
        ->and($intact)->toBeTrue();
})->with('implementations');

it('gives back the credit of bodies it abandons, past the connection window, and still echoes on a fresh stream', function (Closure $connect, bool $serverResets): void {
    $body = Pump::bytes(55, 3 * 1_048_576);
    $payload = Pump::bytes(56, 262_144);
    [$abandoned, $echoed] = Tasks::run(static function () use ($connect, $serverResets, $body, $payload): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(ipAddress: true), streamPayload: 8_000));
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $streams = $udp->server->streams();
        $abandoned = 0;

        for ($round = 0; $round < 7; ++$round) {
            $id = (int) $connection->openBidirectional();
            $connection->write($id, 'go');
            UdpServer::eventually(static function () use ($connection, $streams, $id): bool {
                $connection->process();

                return ($streams->data[$id] ?? '') === 'go';
            });
            $udp->act(static fn(TestServer $server, int $now) => $server->write($id, $body, false, $now));
            $first = '';
            Driver::until($connection, static function () use ($connection, $id, &$first): bool {
                $first .= $connection->read($id);

                return $first !== '';
            }, Deadline::in(10));
            $delivered = UdpServer::eventually(static function () use ($connection, $streams, $id, $body): bool {
                $connection->process();

                return ($streams->sentTo[$id] ?? 0) === 2 + \strlen($body) && $streams->streams->send($id)?->buffered() === 0;
            }, 10);

            if ($serverResets) {
                $udp->act(static fn(TestServer $server, int $now) => $server->resetStream($id, 0x30, $now));
            } else {
                $connection->stop($id, 0x31);
            }

            Driver::until($connection, static fn(): bool => $connection->resetReceived($id) !== null, Deadline::in(5));
            $connection->read($id);
            $abandoned += $delivered ? \strlen($body) : 0;
            $udp->server->sentAt = \array_slice($udp->server->sentAt, -256, null, true);
            $udp->server->datagramTypes = [];
            $udp->server->ackLatency = [];
            $udp->server->applicationDcids = [];
            $udp->server->acked['Application'] = [];
            $streams->controls = [];
        }

        $id = (int) $connection->openBidirectional();
        $unsent = $payload;
        $echoed = '';
        Driver::until($connection, static function () use ($connection, $id, &$unsent, &$echoed): bool {
            if ($unsent !== '') {
                $unsent = substr($unsent, $connection->write($id, $unsent, true));
            }

            $echoed .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(20));

        return [$abandoned, $echoed];
    });

    expect($abandoned)->toBe(7 * 3 * 1_048_576)
        ->and($echoed === $payload)->toBeTrue();
})->with('implementations')->with(['the client stops them' => [false], 'the server resets them' => [true]]);

it('fails as Closed with the transport error\'s name when the server breaks a limit it was given, and throws that failure from every call after it', function (Closure $connect, Stream $violation, string $start, int $code): void {
    [$failure, $outcomes, $closed, $close] = Tasks::run(static function () use ($connect, $violation): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional('sent before the violation', $now, false));
        $streams = $udp->server->streams();
        UdpServer::eventually(static function () use ($connection, $streams, $id): bool {
            $connection->process();

            return $streams->streams->send($id)?->buffered() === 0;
        });
        $udp->deliver($udp->server->seal([$violation]));

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        UdpServer::eventually(static fn(): bool => $udp->server->close !== null);

        return [$failure, UdpServer::outcomes(UdpServer::calls($connection, $id)), $connection->closed(), $udp->server->close];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toStartWith($start)
        ->and(array_filter($outcomes, static fn(mixed $outcome): bool => $outcome !== $failure))->toBe([])
        ->and($closed)->toBeTrue()
        ->and([$close?->application, $close?->code])->toBe([false, $code]);
})->with('implementations')->with([
    'data past the stream window' => [new Stream(7, 1_048_576, 'x', false), 'the client closed the QUIC connection with FLOW_CONTROL_ERROR (0x3)', 0x3],
    'a 17th unidirectional stream' => [new Stream(67, 0, 'x', false), 'the client closed the QUIC connection with STREAM_LIMIT_ERROR (0x4)', 0x4],
]);

it('closes with a CONNECTION_CLOSE the server sees', function (Closure $connect): void {
    [$close, $closed, $failure] = Tasks::run(static function () use ($connect): array {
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

it('throws Closed naming the code once the server closes, and the same failure from every call but the receive side and close() after', function (Closure $connect): void {
    [$failure, $outcomes, $closed, $socket] = Tasks::run(static function () use ($connect): array {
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

        $outcomes = UdpServer::outcomes(UdpServer::calls($connection, $id));
        $connection->close(0);

        return [$failure, $outcomes, $connection->closed(), \is_resource(ClientSocket::of($connection))];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toStartWith('the server closed the QUIC connection with FLOW_CONTROL_ERROR (0x3): too much data')
        ->and(array_keys(array_filter($outcomes, static fn(mixed $outcome): bool => $outcome !== $failure)))->toBe(['finished', 'incoming', 'resetReceived', 'resetFinalSize'])
        ->and([$outcomes['finished'], $outcomes['incoming'], $outcomes['resetReceived'], $outcomes['resetFinalSize']])->toBe([false, [], null, null])
        ->and($closed)->toBeTrue()
        ->and($socket)->toBeFalse();
})->with('implementations');

it('throws the same failure from every call but close() after it closes the connection itself, and keeps what arrived readable after a stateless reset', function (Closure $connect, bool $reset): void {
    [$failure, $outcomes] = Tasks::run(static function () use ($connect, $reset): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = (int) $connection->openBidirectional();
        $udp->act(static fn(TestServer $server, int $now) => $server->write($id, 'buffered', false, $now));
        Task::sleep(0.05);
        $connection->process();

        if ($reset) {
            $udp->deliver(TestServer::statelessReset());
        } else {
            $connection->close(0x101);
        }

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$failure, UdpServer::outcomes(UdpServer::calls($connection, $id))];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toStartWith($reset ? 'the server reset the connection with a QUIC stateless reset' : 'this client closed the QUIC connection with application error 0x101')
        ->and(array_filter($outcomes, static fn(mixed $outcome): bool => $outcome !== $failure))->toBe($reset ? ['read' => 'buffered', 'finished' => false, 'incoming' => [], 'resetReceived' => null, 'resetFinalSize' => null] : []);
})->with('implementations')->with(['our close' => [false], 'a stateless reset' => [true]]);

it('closes its UDP socket when it closes the connection, after sending CONNECTION_CLOSE or after the connection failed', function (Closure $connect, bool $reset): void {
    [$open, $close] = Tasks::run(static function () use ($connect, $reset): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $socket = ClientSocket::of($connection);

        if ($reset) {
            $udp->deliver(TestServer::statelessReset());
            UdpServer::eventually(static function () use ($connection): bool {
                try {
                    $connection->process();
                } catch (Failure) {
                }

                return $connection->closed();
            });
        }

        $connection->close(0x100);
        UdpServer::eventually(static fn(): bool => $reset || $udp->server->close instanceof ConnectionClose);

        return [is_resource($socket), $udp->server->close?->code];
    });

    expect($open)->toBeFalse()
        ->and($close)->toBe($reset ? null : 0x100);
})->with('implementations')->with(['a live connection' => [false], 'a connection the server reset' => [true]]);

it('closes the datagram transport when setting up a connection fails after opening it', function (): void {
    $transport = new class implements Datagrams {
        public bool $closed = false;

        /** @var resource */
        private $socket;

        public function __construct()
        {
            $this->socket = fopen('php://memory', 'r') ?: throw new RuntimeException('no memory stream');
        }

        #[Override]
        public function send(string $datagram): void
        {
            throw new RuntimeException('the send failed');
        }

        #[Override]
        public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
        {
            if ($seconds > 0.0) {
                Ready::readable($this->socket, $seconds, $kick);
            }

            return null;
        }

        #[Override]
        public function close(): void
        {
            $this->closed = true;
        }
    };
    $error = null;

    try {
        PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, 443, Tls::insecure(), ['h3'], static fn(): Datagrams => $transport);
    } catch (RuntimeException $caught) {
        $error = $caught;
    }

    expect($error?->getMessage())->toBe('the send failed')
        ->and($transport->closed)->toBeTrue();
});

it('reads a response the server sends together with its CONNECTION_CLOSE', function (Closure $connect, bool $fin): void {
    $body = Pump::bytes(41, 900);
    [$returned, $received, $outcomes] = Tasks::run(static function () use ($connect, $fin, $body): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $udp->deliver($udp->server->seal([new Stream(3, 0, $body, $fin), new ConnectionClose(true, 0x100, 0, '')]));
        $received = '';

        try {
            Driver::until($connection, $fin ? static function () use ($connection, &$received): bool {
                $received .= $connection->read(3);

                return $connection->finished(3);
            } : static fn(): bool => $connection->finished(3), Deadline::in(5));
            $returned = null;
        } catch (Failure $caught) {
            $returned = $caught;
        }

        $outcomes = UdpServer::outcomes([
            'incoming' => $connection->incoming(...),
            'resetReceived' => static fn() => $connection->resetReceived(3),
            'resetFinalSize' => static fn() => $connection->resetFinalSize(3),
            'read' => static fn() => $connection->read(3),
            'finished' => static fn() => $connection->finished(3),
            'read again' => static fn() => $connection->read(3),
            'unseen stream' => static fn() => $connection->read(7),
            'process' => $connection->process(...),
        ]);

        return [$returned, $received, $outcomes];
    });

    $failure = $outcomes['process'];
    expect($failure)->toBeInstanceOf(Failure::class)
        ->and($failure instanceof Failure ? [$failure->failure, $failure->getMessage()] : null)->toBe([NetworkFailure::Closed, 'the server closed the QUIC connection with application error 0x100: no reason given. Retry the request on a new connection; if the server keeps closing with this code, report it to the server operator.'])
        ->and($outcomes['unseen stream'])->toBe($failure)
        ->and($outcomes['incoming'])->toBe([3])
        ->and($outcomes['resetReceived'])->toBeNull()
        ->and($outcomes['resetFinalSize'])->toBeNull();

    if ($fin) {
        expect($returned)->toBeNull()
            ->and($received === $body)->toBeTrue()
            ->and([$outcomes['read'], $outcomes['finished'], $outcomes['read again']])->toBe(['', true, '']);
    } else {
        expect($returned)->toBe($failure)
            ->and($received)->toBe('')
            ->and($outcomes['read'] === $body)->toBeTrue()
            ->and([$outcomes['finished'], $outcomes['read again']])->toBe([false, $failure]);
    }
})->with('implementations')->with(['with FIN' => [true], 'without FIN' => [false]]);

it('rethrows the connection failure when the done check itself throws after it', function (Closure $connect): void {
    $failure = Tasks::run(static function () use ($connect): Throwable {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $udp->act(static fn(TestServer $server, int $now) => $server->shutdown(new ConnectionClose(true, 0x100, 0, ''), $now));

        try {
            Driver::until($connection, static fn(): bool => $connection->closed() ? throw new RuntimeException('the check broke') : false, Deadline::in(5));
        } catch (Throwable $caught) {
            return $caught;
        }

        return new RuntimeException('Driver::until returned');
    });

    expect($failure)->toBeInstanceOf(Failure::class)
        ->and($failure->getMessage())->toStartWith('the server closed the QUIC connection with application error 0x100');
})->with('implementations');

it('throws Tls when the server presents a certificate it cannot verify', function (Closure $connect): void {
    $failure = Tasks::run(static function () use ($connect): ?Failure {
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

it('sends no reason phrase when it refuses the server certificate', function (Closure $connect): void {
    [$failure, $close] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(trusted: false)));
        $connection = $udp->connect($connect);
        $failure = null;

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        UdpServer::eventually(static fn(): bool => $udp->server->close instanceof ConnectionClose, 2.0);
        $close = $udp->server->close;
        $udp->stop();

        return [$failure, $close];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toContain('did not verify')
        ->and([$close?->application, $close?->code, $close?->reason])->toBe([false, 0x12a, '']);
})->with('implementations');

it('refuses a server whose certificate no trusted authority issued, before any stream opens', function (Closure $connect): void {
    [$failure, $again, $data, $close] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect, new Tls(caFile: Certificates::authority()['defaultCertFile']));

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        try {
            $connection->established();
            $again = null;
        } catch (Failure $caught) {
            $again = $caught;
        }

        UdpServer::eventually(static fn(): bool => $udp->server->close !== null);

        return [$failure, $again, $udp->server->app?->data ?? [], $udp->server->close];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toStartWith('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x12a, TLS alert BadCertificate): the server certificate chain did not verify against the trusted certificate authorities')
        ->and($again)->toBe($failure)
        ->and($data)->toBe([])
        ->and($close?->application)->toBeFalse()
        ->and($close?->code)->toBe(0x12a);
})->with('implementations');

it('refuses a port outside 1 to 65,535 and anything but an IP address as Connect, before it dials', function (Closure $connect, string $host, int $port, NetworkFailure $failure, string $message): void {
    $started = hrtime(true);
    $caught = Tasks::run(static function () use ($connect, $host, $port): ?Throwable {
        try {
            $connection = $connect($host, $port, Tls::insecure(), ['h3']);
            Driver::until($connection, $connection->established(...), Deadline::in(3));
        } catch (Throwable $error) {
            return $error;
        }

        return null;
    });

    expect($caught)->toBeInstanceOf(Failure::class)
        ->and($caught instanceof Failure ? $caught->failure : null)->toBe($failure)
        ->and($caught?->getMessage())->toBe($message)
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0);
})->with('implementations')->with([
    'port 0' => [UdpServer::HOST, 0, NetworkFailure::Connect, 'Unable to connect to udp://127.0.0.1:0 (a port must be between 1 and 65535)'],
    'port 65,536' => [UdpServer::HOST, 65_536, NetworkFailure::Connect, 'Unable to connect to udp://127.0.0.1:65536 (a port must be between 1 and 65535)'],
    'a negative port' => [UdpServer::HOST, -1, NetworkFailure::Connect, 'Unable to connect to udp://127.0.0.1:-1 (a port must be between 1 and 65535)'],
    'an empty address' => ['', 8443, NetworkFailure::Connect, NoAddress::handed('')],
    'empty brackets' => ['[]', 8443, NetworkFailure::Connect, NoAddress::handed('[]')],
    'an address with a null byte' => ["a\x00b", 8443, NetworkFailure::Connect, NoAddress::handed('a\000b')],
    'a name' => ['localhost', 8443, NetworkFailure::Connect, NoAddress::handed('localhost')],
    'an IPv6 address in brackets' => ['[::1]', 8443, NetworkFailure::Connect, NoAddress::handed('[::1]')],
    'an IPv4 address with a zone' => ['127.0.0.1%lo0', 8443, NetworkFailure::Connect, NoAddress::handed('127.0.0.1%lo0')],
    'an IPv6 address with an empty zone' => ['fe80::1%', 8443, NetworkFailure::Connect, NoAddress::handed('fe80::1%')],
]);

it('refuses a name handed to it as the address before it opens a socket, so nothing reaches localhost on either loopback', function (Closure $connect): void {
    $udp = CountingUdp::start();
    $caught = null;

    try {
        $connect('localhost', $udp->port, Tls::insecure(), ['h3']);
    } catch (Failure $failure) {
        $caught = $failure;
    }

    usleep(100_000);

    expect([$caught?->failure, $caught?->getMessage(), $udp->received()])->toBe([NetworkFailure::Connect, NoAddress::handed('localhost'), 0]);
})->with('implementations');

it('throws Connect when nothing listens on the UDP port', function (Closure $connect): void {
    $port = UdpServer::closedPort();
    $failure = Tasks::run(static function () use ($connect, $port): array {
        $connection = $connect(UdpServer::HOST, $port, Tls::insecure(), ['h3']);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $later = array_filter(UdpServer::outcomes(UdpServer::calls($connection, 3)), static fn(mixed $outcome): bool => $outcome !== ($failure ?? null));

        return [$failure ?? null, $later === [], $connection->closed()];
    });

    expect($failure[0]?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure[0]?->getMessage())->toBe(\sprintf('nothing answered on UDP port %d at %s; set http3: Http3::Off if UDP is blocked', $port, UdpServer::HOST))
        ->and(\array_slice($failure, 1))->toBe([true, true]);
})->with('implementations');

it('keeps handshaking after the network reports the server unreachable once the server has answered', function (Closure $connect): void {
    $result = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start(stallHandshake: true);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->answered(...), Deadline::in(5));
        $before = [$connection->answered(), $connection->established()];
        $udp->stop();
        $refused = UdpServer::refuse($connection);
        $udp->restart();
        $udp->act(static fn(TestServer $server, int $now) => $server->send('Handshake', new Ping(), $now));
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        return [...$before, $refused, $connection->established(), $connection->closed()];
    });

    expect($result)->toBe([true, false, true, true, false]);
})->with('implementations');

it('fails as Connect after two retransmission timeouts when the network reports the server unreachable once it has answered and nothing more arrives', function (Closure $connect): void {
    [$failure, $elapsed, $later, $closed] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start(stallHandshake: true);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->answered(...), Deadline::in(5));
        $udp->stop();
        $stopped = hrtime(true);
        $failure = null;

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $elapsed = (hrtime(true) - $stopped) / 1e9;
        $later = array_filter(UdpServer::outcomes(UdpServer::calls($connection, 3)), static fn(mixed $outcome): bool => $outcome !== $failure);

        return [$failure, $elapsed, $later, $connection->closed()];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toBe('the server answered over UDP, then the network reported it unreachable and nothing more arrived from it through two retransmission timeouts, before the QUIC handshake finished; set http3: Http3::Off if UDP is blocked')
        ->and($elapsed)->toBeLessThan(2.0)
        ->and($later)->toBe(['finished' => false, 'incoming' => [], 'resetReceived' => null, 'resetFinalSize' => null])
        ->and($closed)->toBeTrue();
})->with('implementations');

it('fails as Closed after two retransmission timeouts when the network reports the server unreachable after the handshake and nothing arrives', function (Closure $connect, bool $sendAgain): void {
    [$failure, $where, $later, $elapsed] = Tasks::run(static function () use ($connect, $sendAgain): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $id = (int) $connection->openBidirectional();
        $udp->stop();
        $stopped = hrtime(true);
        $where = 'first write';
        $failure = null;

        try {
            $connection->write($id, 'anyone there?');

            if ($sendAgain) {
                Task::sleep(0.05);
                $where = 'second write';
                $connection->write($id, 'hello?');
            }

            $where = 'process';
            Driver::until($connection, static fn(): bool => false, Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $outcomes = UdpServer::outcomes(UdpServer::calls($connection, $id));
        $answered = array_filter($outcomes, static fn(mixed $outcome): bool => $outcome !== $failure);

        return [$failure, $where, $answered, (hrtime(true) - $stopped) / 1e9];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe('the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.')
        ->and($where)->toBe('process')
        ->and($elapsed)->toBeLessThan(2.0)
        ->and($later)->toBe(['finished' => false, 'incoming' => [], 'resetReceived' => null, 'resetFinalSize' => null]);
})->with('implementations')->with(['noticed on receive' => [false], 'noticed on send' => [true]]);

it('fails as Closed, with no internal error, once its socket is closed from outside', function (Closure $connect, Closure $then, string $message): void {
    [$failure, $outcomes] = Tasks::run(static function () use ($connect, $then): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $id = (int) $connection->openBidirectional();
        ClientSocket::close($connection);
        $failure = null;

        try {
            $then($connection, $id);
            $connection->process();
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $outcomes = UdpServer::outcomes([
            ...UdpServer::calls($connection, $id),
            'socket' => static fn(): bool => \is_resource(ClientSocket::of($connection)),
            'answered' => $connection->answered(...),
            'keepAlive' => static fn() => $connection->keepAlive(true),
            'close' => static fn() => $connection->close(0),
            'closed' => $connection->closed(...),
            'process again' => $connection->process(...),
            'close again' => static fn() => $connection->close(0),
            'closed again' => $connection->closed(...),
        ]);
        $udp->stop();

        return [$failure, $outcomes];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe($message)
        ->and($outcomes['process'])->toBe($failure)
        ->and($outcomes['write'])->toBe($failure)
        ->and($outcomes['process again'])->toBe($failure)
        ->and($outcomes['socket'] === $failure ? false : $outcomes['socket'])->toBeFalse()
        ->and([$outcomes['close'], $outcomes['closed'], $outcomes['close again'], $outcomes['closed again']])->toBe([null, true, null, true]);
})->with('implementations')->with([
    'noticed on receive' => [static fn(QuicConnection $connection, int $id): null => null, 'the UDP socket of this QUIC connection was closed from outside the connection. Open a new connection to send more requests.'],
    'noticed on send' => [static fn(QuicConnection $connection, int $id): int => $connection->write($id, 'anyone there?'), 'the UDP socket of this QUIC connection was closed from outside the connection. Open a new connection to send more requests.'],
    'closed by the caller next' => [static fn(QuicConnection $connection, int $id) => $connection->close(0x101, 'leaving'), 'this client closed the QUIC connection with application error 0x101: leaving. Open a new connection to send more requests.'],
]);

it('keeps its own close as the failure when the server is gone by the time it closes', function (Closure $connect): void {
    $failure = Tasks::run(static function () use ($connect): ?Failure {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $id = (int) $connection->openBidirectional();
        $udp->stop();
        $connection->write($id, 'anyone there?');
        Task::sleep(0.05);
        $connection->close(0x101, 'leaving');

        try {
            $connection->process();
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toStartWith('this client closed the QUIC connection with application error 0x101: leaving');
})->with('implementations');

it('throws Connect naming the address when the system cannot use the address it is handed, a zone no interface has, since it is handed no name to look up', function (Closure $connect): void {
    expect(static fn() => $connect('fe80::1%zz9', 443, Tls::insecure(), ['h3']))
        ->toThrow(static function (Failure $failure): void {
            expect($failure->failure)->toBe(NetworkFailure::Connect)
                ->and($failure->getMessage())->toContain('fe80::1%zz9');
        });
})->with('implementations');

it('throws Timeout at the deadline when the server never answers', function (Closure $connect): void {
    $server = new TestServer();
    $server->silent = true;
    [$failure, $elapsed] = Tasks::run(static function () use ($connect, $server): array {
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

it('keeps a quiet connection open with keep-alive and times it out after the idle timeout in force without it', function (Closure $connect, bool $keepAlive): void {
    $server = UdpServer::testServer(static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['maxIdleTimeout' => 400]));
    [$failure, $after] = Tasks::run(static function () use ($connect, $server, $keepAlive): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $connection->keepAlive($keepAlive);

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(1));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $connection->keepAlive(!$keepAlive);
        $connection->keepAlive($keepAlive);

        return [$failure, [$connection->closed(), $connection->answered()]];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Timeout)
        ->and($failure?->getMessage())->toBe($keepAlive ? "the timeout passed while waiting for the server over QUIC. Raise the client's timeout if the server is slow to answer." : 'the server sent nothing for 0.4 seconds, so the QUIC connection timed out. Retry the request on a new connection.')
        ->and($after)->toBe([!$keepAlive, true]);
})->with('implementations')->with(['with keep-alive' => [true], 'without keep-alive' => [false]]);

it('never reports a negative time to its next timer', function (Closure $connect): void {
    [$seen, $overdue, $after] = Tasks::run(static function () use ($connect): array {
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
        Task::sleep($next + 0.02);
        $overdue = $connection->nextTimer();
        $connection->process();

        return [$seen, $overdue, $connection->nextTimer()];
    });

    expect(array_filter($seen, static fn(?float $timer): bool => $timer !== null && $timer < 0.0))->toBe([])
        ->and($overdue)->toBe(0.0)
        ->and($after)->toBeGreaterThan(0.0);
})->with('implementations');

it('reports a refused send as unreachable and drops every other failed send', function (Closure $path, string $reason): void {
    $port = UdpServer::closedPort();
    $datagrams = $path(static function () use ($port): UdpDatagrams {
        $datagrams = UdpDatagrams::open(UdpServer::HOST, $port);
        $datagrams->send(str_repeat('x', 70_000));
        $datagrams->send('first');

        return $datagrams;
    });
    usleep(50_000);

    expect(static fn() => $datagrams->send('second'))->toThrow(static function (Failure $failure) use ($port): void {
        expect($failure->failure)->toBe(NetworkFailure::Connect)
            ->and($failure->getMessage())->toBe(\sprintf('nothing answered on UDP port %d at %s; set http3: Http3::Off if UDP is blocked', $port, UdpServer::HOST));
    });
})->with(Paths::both());

it('returns what read() took and stays usable when the acknowledgement it sends is refused', function (Closure $path, string $reason): void {
    [$read, $refused, $later] = $path(static fn(): array => Tasks::run(static function (): array {
        $udp = UdpServer::start();
        $transport = null;
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], static function (string $address, int $port) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams(UdpDatagrams::open($address, $port));
        });
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $chunks = str_split(Pump::bytes(51, 600_000), 50_000);
        $first = (string) array_shift($chunks);
        $id = $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional($first, $now, false));
        $streams = $udp->server->streams();

        $acked = static function () use ($connection, $streams, $id): bool {
            $connection->process();

            return $streams->streams->send($id)?->buffered() === 0;
        };

        foreach ($chunks as $chunk) {
            UdpServer::eventually($acked);
            $udp->act(static fn(TestServer $server, int $now) => $server->write($id, $chunk, false, $now));
        }

        UdpServer::eventually($acked);
        $transport instanceof RefusingDatagrams && $transport->refusing = true;
        $read = $connection->read($id);

        $later = UdpServer::outcomes(['read' => static fn() => $connection->read($id), 'process' => $connection->process(...), 'closed' => $connection->closed(...)]);

        return [\strlen($read), $transport instanceof RefusingDatagrams ? $transport->refused : 0, $later];
    }));

    expect($read)->toBe(600_000)
        ->and($refused)->toBeGreaterThan(0)
        ->and($later)->toBe(['read' => '', 'process' => null, 'closed' => false]);
})->with(Paths::both());

it('keeps every response readable and the connection open when reading the last bytes of one triggers a refused send', function (Closure $path, string $reason): void {
    [$bodies, $refused, $outcomes] = $path(static fn(): array => Tasks::run(static function (): array {
        $udp = UdpServer::start();
        $transport = null;
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], static function (string $address, int $port) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams(UdpDatagrams::open($address, $port));
        });
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $ids = $udp->act(static function (TestServer $server, int $now): array {
            $ids = [];

            for ($stream = 0; $stream < 8; ++$stream) {
                $ids[] = $server->openUnidirectional('response ' . $stream, $now);
            }

            $ids[] = $server->openUnidirectional('partial', $now, false);

            return $ids;
        });
        $streams = $udp->server->streams();
        Driver::until($connection, static fn(): bool => \count($streams->sentTo) === 9, Deadline::in(5));
        Task::sleep(0.05);
        $connection->process();
        $bodies = [];

        foreach (\array_slice($ids, 0, 7) as $id) {
            $bodies[] = $connection->read($id);
        }

        $transport instanceof RefusingDatagrams && $transport->refusing = true;
        $bodies[] = $connection->read($ids[7]);

        return [$bodies, $transport instanceof RefusingDatagrams ? $transport->refused : 0, UdpServer::outcomes([
            'finished' => static fn() => $connection->finished($ids[7]),
            'read finished' => static fn() => $connection->read($ids[7]),
            'incoming' => $connection->incoming(...),
            'read partial' => static fn() => $connection->read($ids[8]),
            'read partial again' => static fn() => $connection->read($ids[8]),
            'process' => $connection->process(...),
            'write' => static fn() => $connection->openUnidirectional(),
            'closed' => $connection->closed(...),
        ])];
    }));

    expect($bodies)->toBe(array_map(static fn(int $stream): string => 'response ' . $stream, range(0, 7)))
        ->and($refused)->toBeGreaterThan(0)
        ->and($outcomes)->toBe(['finished' => true, 'read finished' => '', 'incoming' => [3, 7, 11, 15, 19, 23, 27, 31, 35], 'read partial' => 'partial', 'read partial again' => '', 'process' => null, 'write' => 2, 'closed' => false]);
})->with(Paths::both());

it('keeps exchanging data after an ICMP error on send or receive once the handshake is done', function (Closure $path, string $reason, bool $onSend): void {
    [$echoed, $refused, $closed] = $path(static fn(): array => Tasks::run(static function () use ($onSend): array {
        $udp = UdpServer::start();
        $transport = null;
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], static function (string $address, int $port) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams(UdpDatagrams::open($address, $port));
        });
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $refusing = $transport instanceof RefusingDatagrams ? $transport : throw new RuntimeException('no transport');
        $id = (int) $connection->openBidirectional();

        if ($onSend) {
            $refusing->refusing = true;
            $connection->write($id, 'still there?', true);
            $refusing->refusing = false;
        } else {
            $refusing->failingReceives = 1;
            $connection->process();
            $connection->write($id, 'still there?', true);
        }

        $echoed = '';
        Driver::until($connection, static function () use ($connection, $id, &$echoed): bool {
            $echoed .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(5));

        return [$echoed, $refusing->refused + $refusing->failedReceives, $connection->closed()];
    }));

    expect($echoed)->toBe('still there?')
        ->and($refused)->toBe(1)
        ->and($closed)->toBeFalse();
})->with(Paths::both())->with(['on send' => [true], 'on receive' => [false]]);

it('stays open past a retransmission timeout when the server answers after an ICMP error and only then goes quiet', function (Closure $path, string $reason): void {
    [$failure, $closed] = $path(static fn(): array => Tasks::run(static function (): array {
        $udp = UdpServer::start();
        $transport = null;
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], static function (string $address, int $port) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams(UdpDatagrams::open($address, $port));
        });
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $refusing = $transport instanceof RefusingDatagrams ? $transport : throw new RuntimeException('no transport');
        $id = (int) $connection->openBidirectional();
        $refusing->failingReceives = 1;
        $connection->process();
        $connection->write($id, 'still there?', true);
        Driver::until($connection, static function () use ($connection, $id): bool {
            $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(5));
        $udp->act(static function (TestServer $server): void {
            $server->silent = true;
        });
        $next = (int) $connection->openBidirectional();
        $connection->write($next, 'and now?', true);

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(1));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$failure, $connection->closed()];
    }));

    expect($failure?->failure)->toBe(NetworkFailure::Timeout)
        ->and($failure?->getMessage())->toStartWith('the timeout passed while waiting for the server over QUIC')
        ->and($closed)->toBeFalse();
})->with(Paths::both());

it('reads the datagrams queued behind an ICMP error in the same call once the handshake is done', function (Closure $path, string $reason): void {
    [$read, $closed] = $path(static fn(): array => Tasks::run(static function (): array {
        $udp = UdpServer::start();
        $transport = null;
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], static function (string $address, int $port) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams(UdpDatagrams::open($address, $port));
        });
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $refusing = $transport instanceof RefusingDatagrams ? $transport : throw new RuntimeException('no transport');
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'echo this', true);
        Task::sleep(0.1);
        $refusing->failingReceives = 1;
        $connection->process();

        return [$connection->read($id), $connection->closed()];
    }));

    expect($read)->toBe('echo this')
        ->and($closed)->toBeFalse();
})->with(Paths::both());

it('reads the datagrams that arrived before the network reported the server unreachable in the same call once the handshake is done', function (Closure $connect): void {
    $result = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $streams = $udp->server->streams();
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'echo this', true);
        UdpServer::eventually(static fn(): bool => ($streams->sentTo[$id] ?? 0) === 9 && isset($streams->finished[$id]));
        Task::sleep(0.02);
        $udp->stop();
        $connection->write((int) $connection->openBidirectional(), 'anyone there?');
        Task::sleep(0.05);
        $connection->process();

        return [$connection->read($id), $connection->finished($id), $connection->closed()];
    });

    expect($result)->toBe(['echo this', true, false]);
})->with('implementations');

it('stays open after the network reports the server unreachable once the handshake is done when the server answers again, and past retransmission timeouts once it then goes quiet', function (Closure $connect): void {
    [$open, $echoed, $failure, $closed] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $udp->stop();
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'still there?', true);
        Task::sleep(0.02);
        $again = UdpServer::start($udp->server, port: $udp->port);
        Task::sleep(0.03);
        $connection->process();
        $open = !$connection->closed();
        $echoed = '';
        Driver::until($connection, static function () use ($connection, $id, &$echoed): bool {
            $echoed .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(5));
        $again->act(static function (TestServer $server): void {
            $server->silent = true;
        });
        $connection->write((int) $connection->openBidirectional(), 'and now?', true);

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(1));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$open, $echoed, $failure, $connection->closed()];
    });

    expect($open)->toBeTrue()
        ->and($echoed)->toBe('still there?')
        ->and($failure?->failure)->toBe(NetworkFailure::Timeout)
        ->and($failure?->getMessage())->toStartWith('the timeout passed while waiting for the server over QUIC')
        ->and($closed)->toBeFalse();
})->with('implementations');

it('counts retransmission timeouts toward unreachable through datagrams that are not QUIC packets after the network reports the server unreachable', function (Closure $connect): void {
    [$failure, $elapsed] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $udp->stop();
        $connection->write((int) $connection->openBidirectional(), 'anyone there?');
        Task::sleep(0.02);
        $connection->process();
        $impostor = stream_socket_server('udp://' . UdpServer::HOST . ':' . $udp->port, $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
        $client = (string) stream_socket_get_name(ClientSocket::of($connection), false);
        $started = hrtime(true);
        $sent = 0;

        try {
            Driver::until($connection, static function () use ($impostor, $client, &$sent): bool {
                if (hrtime(true) - $sent >= 10_000_000) {
                    stream_socket_sendto($impostor, 'not a packet', 0, $client);
                    $sent = hrtime(true);
                }

                return false;
            }, Deadline::in(3));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        fclose($impostor);

        return [$failure, (hrtime(true) - $started) / 1e9];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe('the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.')
        ->and($elapsed)->toBeLessThan(2.0);
})->with('implementations');

it('counts retransmission timeouts toward unreachable through copies of a packet it has already processed after the network reports the server unreachable', function (Closure $connect): void {
    [$failure, $elapsed] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $recorded = $udp->server->seal([new Ping()]);
        $udp->deliver($recorded);
        Task::sleep(0.02);
        $connection->process();
        $udp->stop();
        $connection->write((int) $connection->openBidirectional(), 'anyone there?');
        Task::sleep(0.02);
        $connection->process();
        $impostor = stream_socket_server('udp://' . UdpServer::HOST . ':' . $udp->port, $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
        $client = (string) stream_socket_get_name(ClientSocket::of($connection), false);
        $started = hrtime(true);
        $sent = 0;

        try {
            Driver::until($connection, static function () use ($impostor, $client, $recorded, &$sent): bool {
                if (hrtime(true) - $sent >= 10_000_000) {
                    stream_socket_sendto($impostor, $recorded, 0, $client);
                    $sent = hrtime(true);
                }

                return false;
            }, Deadline::in(3));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        fclose($impostor);

        return [$failure, (hrtime(true) - $started) / 1e9];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toBe('the network reported the server unreachable over UDP and nothing arrived from it through two retransmission timeouts, for example because the server stopped. Retry the request on a new connection.')
        ->and($elapsed)->toBeLessThan(2.0);
})->with('implementations');

it('returns what read() took and stays usable when the acknowledgement it sends meets an ICMP error from a closed port', function (Closure $connect): void {
    [$read, $later] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $chunks = str_split(Pump::bytes(51, 600_000), 50_000);
        $first = (string) array_shift($chunks);
        $id = $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional($first, $now, false));
        $streams = $udp->server->streams();

        $acked = static function () use ($connection, $streams, $id): bool {
            $connection->process();

            return $streams->streams->send($id)?->buffered() === 0;
        };

        foreach ($chunks as $chunk) {
            UdpServer::eventually($acked);
            $udp->act(static fn(TestServer $server, int $now) => $server->write($id, $chunk, false, $now));
        }

        UdpServer::eventually($acked);
        $udp->stop();
        $connection->write((int) $connection->openBidirectional(), 'draws an ICMP error');
        Task::sleep(0.05);
        $read = $connection->read($id);

        return [\strlen($read), UdpServer::outcomes(['read' => static fn() => $connection->read($id), 'process' => $connection->process(...), 'closed' => $connection->closed(...)])];
    });

    expect($read)->toBe(600_000)
        ->and($later)->toBe(['read' => '', 'process' => null, 'closed' => false]);
})->with('implementations');

it('keeps every response readable and the connection open when reading them meets an ICMP error from a closed port', function (Closure $connect): void {
    [$bodies, $outcomes] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $ids = $udp->act(static function (TestServer $server, int $now): array {
            $ids = [];

            for ($stream = 0; $stream < 8; ++$stream) {
                $ids[] = $server->openUnidirectional('response ' . $stream, $now);
            }

            $ids[] = $server->openUnidirectional('partial', $now, false);

            return $ids;
        });
        $streams = $udp->server->streams();
        Driver::until($connection, static fn(): bool => \count($streams->sentTo) === 9, Deadline::in(5));
        Task::sleep(0.05);
        $connection->process();
        $udp->stop();
        $connection->write((int) $connection->openBidirectional(), 'draws an ICMP error');
        Task::sleep(0.05);
        $bodies = [];

        foreach (\array_slice($ids, 0, 8) as $id) {
            $bodies[] = $connection->read($id);
        }

        return [$bodies, UdpServer::outcomes([
            'finished' => static fn() => $connection->finished($ids[7]),
            'read finished' => static fn() => $connection->read($ids[7]),
            'incoming' => $connection->incoming(...),
            'read partial' => static fn() => $connection->read($ids[8]),
            'read partial again' => static fn() => $connection->read($ids[8]),
            'process' => $connection->process(...),
            'write' => static fn() => $connection->openUnidirectional(),
            'closed' => $connection->closed(...),
        ])];
    });

    expect($bodies)->toBe(array_map(static fn(int $stream): string => 'response ' . $stream, range(0, 7)))
        ->and($outcomes)->toBe(['finished' => true, 'read finished' => '', 'incoming' => [3, 7, 11, 15, 19, 23, 27, 31, 35], 'read partial' => 'partial', 'read partial again' => '', 'process' => null, 'write' => 2, 'closed' => false]);
})->with('implementations');

it('keeps exchanging data after an ICMP error from a closed port surfaces on send or on receive once the handshake is done', function (Closure $connect, bool $onSend): void {
    [$echoed, $closed] = Tasks::run(static function () use ($connect, $onSend): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        $udp->stop();
        $connection->write((int) $connection->openBidirectional(), 'draws an ICMP error');
        Task::sleep(0.03);
        UdpServer::start($udp->server, port: $udp->port);
        Task::sleep(0.01);

        if (!$onSend) {
            $connection->process();
        }

        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'still there?', true);
        $echoed = '';
        Driver::until($connection, static function () use ($connection, $id, &$echoed): bool {
            $echoed .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(5));

        return [$echoed, $connection->closed()];
    });

    expect($echoed)->toBe('still there?')
        ->and($closed)->toBeFalse();
})->with('implementations')->with(['on send' => [true], 'on receive' => [false]]);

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
        public function send(string $datagram): void
        {
            $this->sent[] = $datagram;
        }

        #[Override]
        public function close(): void {}

        #[Override]
        public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
        {
            if ($seconds > 0.0) {
                Ready::readable($this->socket, $seconds, $kick);
            }

            return array_shift($this->inbox);
        }
    };
    $opened = [];
    $connection = PhpQuicConnection::connect('::1', '[::1]', 4433, Tls::insecure(), ['h3'], static function (string $address, int $port) use ($transport, &$opened): Datagrams {
        $opened = [$address, $port];

        return $transport;
    });
    $connection->process();

    expect($opened)->toBe(['::1', 4433])
        ->and(array_map(strlen(...), $transport->sent))->toBe([1_200])
        ->and($transport->inbox)->toBe([])
        ->and($connection->established())->toBeFalse();
});

it('gives another task a turn when it waits 0 s', function (Closure $connect): void {
    $turned = Tasks::run(static function () use ($connect): bool {
        $server = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
        $name = (string) stream_socket_get_name($server, false);
        $connection = $connect(UdpServer::HOST, (int) substr($name, (int) strrpos($name, ':') + 1), Tls::insecure(), ['h3']);
        $turned = false;
        Tasks::spawn(static function () use (&$turned): void {
            $turned = true;
        });
        $connection->wait(0.0);
        $result = $turned;
        $connection->close(0);
        fclose($server);

        return $result;
    });

    expect($turned)->toBeTrue();
})->with('implementations');

it('stops a task cancelled after 0.05 s while it loops in Driver::until() with a timer that is always due, within 1 s though its deadline is 5 s away', function (Closure $connect): void {
    [$outcome, $elapsed] = Tasks::run(static function () use ($connect): array {
        $server = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
        $name = (string) stream_socket_get_name($server, false);
        $quic = new SpyQuic($connect(UdpServer::HOST, (int) substr($name, (int) strrpos($name, ':') + 1), Tls::insecure(), ['h3']));
        $quic->timer = static fn(?float $timer): float => 0.0;
        $outcome = null;
        $started = hrtime(true);
        $loop = Tasks::spawn(static function () use ($quic, &$outcome): void {
            try {
                Driver::until($quic, static fn(): bool => false, Deadline::in(5));
            } catch (Throwable $caught) {
                $outcome = $caught;
            }
        });
        Task::sleep(0.05);
        $loop->cancel();
        UdpServer::eventually(static function () use (&$outcome): bool {
            return $outcome !== null;
        });
        $elapsed = (hrtime(true) - $started) / 1e9;
        $quic->close(0);
        fclose($server);

        return [$outcome, $elapsed];
    });

    expect($outcome)->toBeInstanceOf(Cancelled::class)
        ->and($elapsed)->toBeLessThan(1.0);
})->with('implementations');

it('arms its first retransmission 0.3 seconds after its first flight', function (Closure $connect): void {
    $timer = Tasks::run(static function () use ($connect): ?float {
        $server = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
        $name = (string) stream_socket_get_name($server, false);
        $connection = $connect(UdpServer::HOST, (int) substr($name, (int) strrpos($name, ':') + 1), Tls::insecure(), ['h3']);
        $timer = $connection->nextTimer();
        $connection->close(0);
        fclose($server);

        return $timer;
    });

    expect($timer)->toBeGreaterThan(0.1)->toBeLessThanOrEqual(0.3);
})->with('implementations');

it('sends its first flight in datagrams of at least 1,200 bytes and reads past datagrams that are not QUIC packets', function (Closure $connect): void {
    [$sizes, $state] = Tasks::run(static function () use ($connect): array {
        $server = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
        stream_set_blocking($server, false);
        $name = (string) stream_socket_get_name($server, false);
        $connection = $connect(UdpServer::HOST, (int) substr($name, (int) strrpos($name, ':') + 1), Tls::insecure(), ['h3']);
        Task::sleep(0.02);
        $sizes = [];
        $client = '';

        while (\is_string($datagram = stream_socket_recvfrom($server, 65_527, 0, $from))) {
            $sizes[] = \strlen($datagram);
            $client = (string) $from;
        }

        foreach (['not a packet', 'nor this', 'nor this one'] as $garbage) {
            stream_socket_sendto($server, $garbage, 0, $client);
        }

        Task::sleep(0.02);
        $connection->process();
        $read = [ClientSocket::of($connection)];
        $write = null;
        $except = null;
        $state = [$connection->established(), $connection->closed(), $connection->answered(), stream_select($read, $write, $except, 0)];
        $connection->close(0);
        fclose($server);

        return [$sizes, $state];
    });

    expect($sizes)->not->toBeEmpty()
        ->and(min($sizes))->toBeGreaterThanOrEqual(1_200)
        ->and($state)->toBe([false, false, false, 0]);
})->with('implementations');

it('handles a bounded batch of datagrams per process() so a flood cannot hold off the deadline', function (): void {
    $transport = new class implements Datagrams {
        public int $received = 0;

        /** @var resource */
        private $socket;

        /** @var resource */
        private $peer;

        private readonly int $until;

        public function __construct()
        {
            [$this->socket, $this->peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP) ?: throw new RuntimeException('no socket pair');
            fwrite($this->peer, 'readable');
            $this->until = hrtime(true) + 3_000_000_000;
        }

        #[Override]
        public function send(string $datagram): void {}

        #[Override]
        public function close(): void {}

        #[Override]
        public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
        {
            if ($seconds > 0.0) {
                Ready::readable($this->socket, $seconds, $kick);
            }

            ++$this->received;

            return hrtime(true) < $this->until ? 'not a packet' : null;
        }
    };
    [$batch, $failure, $elapsed] = Tasks::run(static function () use ($transport): array {
        $connection = PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, 443, Tls::insecure(), ['h3'], static fn(): Datagrams => $transport);
        $connection->process();
        $batch = $transport->received;
        $started = hrtime(true);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(0.2));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$batch, $failure, (hrtime(true) - $started) / 1e9];
    });

    expect($batch)->toBe(64)
        ->and($failure?->failure)->toBe(NetworkFailure::Timeout)
        ->and($elapsed)->toBeGreaterThanOrEqual(0.2)->toBeLessThan(1.0);
});

it('reads at most 64 datagrams per process() when the server floods it and leaves the rest readable for the next calls', function (Closure $connect): void {
    $readable = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        UdpServer::eventually(static function () use ($connection, $udp): bool {
            $connection->process();

            return $udp->server->handshakeDoneAcked;
        });
        Task::sleep(0.05);
        $connection->process();
        $udp->act(static function (TestServer $server, int $now): void {
            for ($datagram = 0; $datagram < 200; ++$datagram) {
                $server->send('Application', new Ping(), $now);
            }
        });
        $socket = ClientSocket::of($connection);
        $readable = [];

        for ($call = 0; $call < 4; ++$call) {
            $connection->process();
            $read = [$socket];
            $write = null;
            $except = null;
            $readable[] = stream_select($read, $write, $except, 0);
        }

        return $readable;
    });

    expect($readable)->toBe([1, 1, 1, 0]);
})->with('implementations');

it('finishes a stopped stream once the server has sent every byte up to its final size, and on the PHP transport as soon as it knows the final size', function (Closure $connect): void {
    $result = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $streams = $udp->server->streams();
        $streams->answerStop = false;
        $id = $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional('ab', $now, false));
        $incoming = [];
        $arrived = static function (int $count) use ($connection, &$incoming): Closure {
            return static function () use ($connection, $count, &$incoming): bool {
                array_push($incoming, ...$connection->incoming());

                return \count($incoming) === $count;
            };
        };
        Driver::until($connection, $arrived(1), Deadline::in(5));
        $connection->stop($id, 0x11);
        Driver::until($connection, static fn(): bool => $streams->received(StopSending::class) !== [], Deadline::in(5));
        $stopped = $connection->finished($id);
        $udp->deliver($udp->server->seal([new Stream($id, 5, 'f', true)]));
        $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional('after the final size', $now));
        Driver::until($connection, $arrived(2), Deadline::in(5));
        $sized = $connection->finished($id);
        $udp->deliver($udp->server->seal([new Stream($id, 2, 'cde', false)]));
        $udp->act(static fn(TestServer $server, int $now): int => $server->openUnidirectional('after the gap', $now));
        Driver::until($connection, $arrived(3), Deadline::in(5));

        return [$incoming, $stopped, $sized === $connection instanceof PhpQuicConnection, $connection->finished($id), $connection->read($id), $streams->received(ResetStream::class)];
    });

    expect($result)->toBe([[3, 7, 11], false, true, true, '', []]);
})->with('implementations');

it('reports how many bidirectional streams the server lets it open', function (Closure $connect): void {
    $server = UdpServer::testServer(static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['initialMaxStreamsBidi' => 2]));
    $result = Tasks::run(static function () use ($connect, $server): array {
        $udp = UdpServer::start($server);
        $connection = $udp->connect($connect);
        $before = $connection->availableBidirectional();
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $result = [$before, $connection->availableBidirectional()];
        $connection->openBidirectional();
        $result[] = $connection->availableBidirectional();
        $connection->openBidirectional();
        $result[] = $connection->availableBidirectional();
        $result[] = $connection->openBidirectional();
        $udp->act(static fn(TestServer $server, int $now) => $server->send('Application', new MaxStreams(5, true), $now));
        Driver::until($connection, static fn(): bool => $connection->availableBidirectional() > 0, Deadline::in(5));
        $result[] = $connection->availableBidirectional();
        $connection->close(0x100);
        $result[] = UdpServer::outcomes(['available' => $connection->availableBidirectional(...)])['available'] ?? null;

        return $result;
    });

    expect(array_slice($result, 0, 6))->toBe([0, 2, 1, 0, null, 3])
        ->and($result[6])->toBeInstanceOf(Failure::class);
})->with('implementations');

it('names an application error code the server closes with', function (Closure $connect, ?Closure $namer, string $expected): void {
    $failure = Tasks::run(static function () use ($connect, $namer): ?Failure {
        $udp = UdpServer::start();
        $connection = $connect(UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], $namer);
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $udp->act(static fn(TestServer $server, int $now) => $server->shutdown(new ConnectionClose(true, 0x10b, 0, 'nope'), $now));

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(5));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->getMessage())->toStartWith('the server closed the QUIC connection with ' . $expected . ': nope');
})->with('implementations')->with([
    'with a namer' => [static fn(int $code): string => $code === 0x10b ? 'H3_REQUEST_REJECTED (0x10b)' : 'other', 'H3_REQUEST_REJECTED (0x10b)'],
    'without a namer' => [null, 'application error 0x10b'],
]);

it('names an application error code this client closes with', function (Closure $connect): void {
    $failure = Tasks::run(static function () use ($connect): ?Failure {
        $udp = UdpServer::start();
        $connection = $connect(UdpServer::HOST, $udp->port, new Tls(caFile: Certificates::authority()['caFile']), ['h3'], static fn(int $code): string => 'NAMED (0x' . dechex($code) . ')');
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $connection->close(0x101, 'leaving');

        try {
            $connection->process();
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->getMessage())->toStartWith('this client closed the QUIC connection with NAMED (0x101): leaving');
})->with('implementations');

it('tells the user to fall back to TCP when the server selects no application protocol, before it checks the certificate', function (Closure $connect, string $authority): void {
    [$failure, $again, $close, $complete] = Tasks::run(static function () use ($connect, $authority): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(ipAddress: true, alpn: null)));
        $connection = $udp->connect($connect, new Tls(caFile: Certificates::authority()[$authority]), ['h3', 'h3-29']);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        try {
            $again = $connection->established() ? 'established' : 'not established';
        } catch (Failure $caught) {
            $again = $caught;
        }

        UdpServer::eventually(static fn(): bool => $udp->server->close !== null);

        return [$failure, $again, $udp->server->close, $udp->server->complete];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toBe('the TLS handshake over QUIC failed with CRYPTO_ERROR (0x178, TLS alert NoApplicationProtocol): the server selected no application protocol; the client offered h3, h3-29. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.')
        ->and($again)->toBe($failure)
        ->and([$close?->application, $close?->code])->toBe([false, 0x178])
        ->and($complete)->toBeFalse();
})->with('implementations')->with([
    'a trusted chain' => ['caFile'],
    'a chain no trusted authority issued' => ['defaultCertFile'],
]);

it('fails as Connect when the server answers with a Version Negotiation that lacks version 1', function (Closure $connect): void {
    [$failure, $after] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start(new TestServer(versions: [0x0a0a0a0a, 0xff00001d]));
        $connection = $udp->connect($connect);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$failure, [$connection->answered(), $connection->closed()]];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toBe('the server does not speak QUIC version 1; connect to it over TCP instead.')
        ->and($after)->toBe([true, true]);
})->with('implementations');

it('ignores a Version Negotiation whose connection IDs are not this connection\'s, and fails as Connect on one that names them', function (Closure $connect, Closure $forge): void {
    [$ignored, $failure, $after] = Tasks::run(static function () use ($connect, $forge): array {
        $server = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND);
        $name = (string) stream_socket_get_name($server, false);
        $connection = $connect(UdpServer::HOST, (int) substr($name, (int) strrpos($name, ':') + 1), Tls::insecure(), ['h3']);
        $read = [$server];
        $none = [];
        stream_select($read, $none, $none, 2);
        $initial = (string) stream_socket_recvfrom($server, 65_535, 0, $peer);
        $dcid = substr($initial, 6, \ord($initial[5]));
        $scid = substr($initial, 7 + \ord($initial[5]), \ord($initial[6 + \ord($initial[5])]));
        $negotiation = static fn(string $destination, string $source): string => \chr(0xc0) . "\0\0\0\0" . \chr(\strlen($destination)) . $destination . \chr(\strlen($source)) . $source . pack('N2', 0x0a0a0a0a, 0xff00001d);

        stream_socket_sendto($server, $negotiation(...$forge($dcid, $scid)), 0, (string) $peer);
        $until = microtime(true) + 0.2;

        while (microtime(true) < $until) {
            $connection->process();
            Task::sleep(0.01);
        }

        $ignored = [$connection->answered(), $connection->closed()];
        stream_socket_sendto($server, $negotiation($scid, $dcid), 0, (string) $peer);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(2));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $after = [$connection->answered(), $connection->closed()];
        fclose($server);

        return [$ignored, $failure, $after];
    });

    expect($ignored)->toBe([false, false])
        ->and($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toBe('the server does not speak QUIC version 1; connect to it over TCP instead.')
        ->and($after)->toBe([true, true]);
})->with('implementations')->with([
    'another Destination Connection ID' => [static fn(string $dcid, string $scid): array => [str_repeat("\x5a", \strlen($scid)), $dcid]],
    'an empty Destination Connection ID' => [static fn(string $dcid, string $scid): array => ['', $dcid]],
    'the connection IDs swapped' => [static fn(string $dcid, string $scid): array => [$dcid, $scid]],
]);

it('fails as Connect on a Version Negotiation that names this connection\'s Source Connection ID whatever Source Connection ID it carries', function (Closure $connect): void {
    [$failure, $after] = Tasks::run(static function () use ($connect): array {
        $server = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND);
        $name = (string) stream_socket_get_name($server, false);
        $connection = $connect(UdpServer::HOST, (int) substr($name, (int) strrpos($name, ':') + 1), Tls::insecure(), ['h3']);
        $read = [$server];
        $none = [];
        stream_select($read, $none, $none, 2);
        $initial = (string) stream_socket_recvfrom($server, 65_535, 0, $peer);
        $scid = substr($initial, 7 + \ord($initial[5]), \ord($initial[6 + \ord($initial[5])]));
        stream_socket_sendto($server, \chr(0xc0) . "\0\0\0\0" . \chr(\strlen($scid)) . $scid . \chr(4) . 'else' . pack('N2', 0x0a0a0a0a, 0xff00001d), 0, (string) $peer);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(2));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $after = [$connection->answered(), $connection->closed()];
        fclose($server);

        return [$failure, $after];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toBe('the server does not speak QUIC version 1; connect to it over TCP instead.')
        ->and($after)->toBe([true, true]);
})->with('implementations');

it('fails as Tls when the server selects an application protocol the client did not offer', function (Closure $connect): void {
    [$row, $failure, $close] = Tasks::run(static function () use ($connect): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(ipAddress: true, alpn: 'h2')));
        $connection = $udp->connect($connect);

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        }

        UdpServer::eventually(static fn(): bool => $udp->server->close !== null);

        return [$connection instanceof ExtQuicConnection ? 'psr_http' : 'php', $failure, $udp->server->close];
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toStartWith('the TLS handshake over QUIC failed with CRYPTO_ERROR')
        ->and([$failure?->getMessage(), $close?->application, $close?->code])->toBe([
            'php' => ['the TLS handshake over QUIC failed with CRYPTO_ERROR (0x178, TLS alert NoApplicationProtocol): the server selected an application protocol the client did not offer; the client offered h3. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.', false, 0x178],
            'psr_http' => ['the TLS handshake over QUIC failed with CRYPTO_ERROR (0x132, TLS alert DecodeError): OpenSSL could not complete the TLS handshake (error:0A00006E:SSL routines::bad extension)', false, 0x132],
        ][$row]);
})->with('implementations');

it('says how long it waited when the deadline passes over QUIC', function (Closure $connect): void {
    $failure = Tasks::run(static function () use ($connect): ?Failure {
        $udp = UdpServer::start();
        $connection = $udp->connect($connect);
        Driver::until($connection, $connection->established(...), Deadline::in(5));

        try {
            Driver::until($connection, static fn(): bool => false, Deadline::in(0.2));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Timeout)
        ->and($failure?->getMessage())->toBe("the timeout passed while waiting for the server over QUIC. Raise the client's timeout if the server is slow to answer.");
})->with('implementations');

it('reports an answer only once a datagram from the server opens, and keeps it after the connection fails without throwing', function (Closure $connect, bool $trusted): void {
    $result = Tasks::run(static function () use ($connect, $trusted): array {
        $udp = UdpServer::start(new TestServer(new Tls13Server(trusted: $trusted, ipAddress: true)));
        $connection = $udp->connect($connect);
        $before = $connection->answered();
        Driver::until($connection, $connection->answered(...), Deadline::in(5));
        $answered = $connection->answered();

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
        } catch (Failure) {
        }

        $connection->close(0x100);

        return [$before, $answered, $connection->answered(), $connection->closed()];
    });

    expect($result)->toBe([false, true, true, true]);
})->with('implementations')->with(['a trusted certificate' => [true], 'a certificate it rejects' => [false]]);

it('reports no answer from a UDP port nothing listens on, also after the connection failed', function (Closure $connect): void {
    $port = UdpServer::closedPort();
    $result = Tasks::run(static function () use ($connect, $port): array {
        $connection = $connect(UdpServer::HOST, $port, Tls::insecure(), ['h3']);
        $failure = null;

        try {
            Driver::until($connection, $connection->established(...), Deadline::in(5));
        } catch (Failure $caught) {
            $failure = $caught->failure;
        }

        $answered = $connection->answered();
        $connection->close(0x100);

        return [$failure, $answered, $connection->answered()];
    });

    expect($result)->toBe([NetworkFailure::Connect, false, false]);
})->with('implementations');
