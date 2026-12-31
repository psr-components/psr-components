<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\ForeignSuspension;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Ready;
use PsrComponents\Http\Client\Internal\Quic\Driver;
use PsrComponents\Http\Client\Internal\Quic\Php\Datagrams;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\ClientSocket;
use PsrComponents\Http\Client\Tests\Support\Quic\RefusingDatagrams;
use PsrComponents\Http\Client\Tests\Support\Quic\UdpServer;
use PsrComponents\Http\Client\Tests\Support\Tasks;
use PsrComponents\Http\Client\Tls;

function phpQuicCountingWaits(Datagrams $inner): object
{
    return new class ($inner) implements Datagrams {
        public int $waits = 0;

        public function __construct(private readonly Datagrams $inner) {}

        #[Override]
        public function send(string $datagram): void
        {
            $this->inner->send($datagram);
        }

        #[Override]
        public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
        {
            if ($seconds > 0.0) {
                ++$this->waits;
            }

            return $this->inner->receive($seconds, $kick);
        }

        #[Override]
        public function close(): void
        {
            $this->inner->close();
        }
    };
}

/** @return array{resource, int} */
function phpQuicSilentPeer(): array
{
    $peer = stream_socket_server('udp://' . UdpServer::HOST . ':0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
    $name = (string) stream_socket_get_name($peer, false);

    return [$peer, (int) substr($name, (int) strrpos($name, ':') + 1)];
}

/** @param Closure(Datagrams): Datagrams $wrap */
function phpQuicConnect(int $port, Closure $wrap, ?Tls $tls = null): PhpQuicConnection
{
    return PhpQuicConnection::connect(UdpServer::HOST, UdpServer::HOST, $port, $tls ?? new Tls(caFile: Certificates::authority()['caFile']), ['h3'], static fn(string $address, int $port): Datagrams => $wrap(UdpDatagrams::open($address, $port)));
}

it('closes its datagram socket when the task opening the connection is torn down while it sends', function (): void {
    $transport = new class implements Datagrams {
        public bool $closed = false;

        #[Override]
        public function send(string $datagram): void
        {
            Task::sleep(5);
        }

        #[Override]
        public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string
        {
            if ($seconds > 0.0) {
                Ready::readable(STDIN, $seconds, $kick);
            }

            return null;
        }

        #[Override]
        public function close(): void
        {
            $this->closed = true;
        }
    };

    expect(static fn() => Tasks::run(static function () use ($transport): void {
        Scope::open(static function (Scope $scope) use ($transport): void {
            $scope->spawn(static fn(): PhpQuicConnection => PhpQuicConnection::connect('127.0.0.1', '127.0.0.1', 443, new Tls(), ['h3'], static fn(): Datagrams => $transport));
            Task::sleep(0.05);
            Fiber::suspend();
        });
    }))->toThrow(ForeignSuspension::class)
        ->and($transport->closed)->toBeTrue();
});

it('keeps the datagram a wait received for the next process(), and returns at once from a second wait while it keeps one', function (): void {
    [$waits, $elapsed, $before, $answered] = Tasks::run(static function (): array {
        $udp = UdpServer::start();
        $transport = null;
        $connection = phpQuicConnect($udp->port, static function (Datagrams $inner) use (&$transport): Datagrams {
            return $transport = phpQuicCountingWaits($inner);
        });
        $connection->process();
        $connection->wait(5.0);
        $started = hrtime(true);
        $connection->wait(5.0);
        $elapsed = (hrtime(true) - $started) / 1e9;
        $before = $connection->answered();
        $connection->process();
        $answered = $connection->answered();
        $connection->close(0);

        return [$transport?->waits, $elapsed, $before, $answered];
    });

    expect([$waits, $elapsed < 1.0, $answered])->toBe([1, true, true])
        ->and($before)->toBeFalse();
});

it('fails the dial at the next process() when a refusal arrives while it waits, before any answer', function (): void {
    [$peer, $port] = phpQuicSilentPeer();
    [$waitThrew, $failure, $failedWaits] = Tasks::run(static function () use ($port): array {
        $transport = null;
        $connection = phpQuicConnect($port, static function (Datagrams $inner) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams($inner);
        }, Tls::insecure());
        $refusing = $transport instanceof RefusingDatagrams ? $transport : throw new RuntimeException('no transport');
        $refusing->failingWaits = 1;
        $waitThrew = false;

        try {
            $connection->wait(5.0);
        } catch (Failure) {
            $waitThrew = true;
        }

        $failure = null;

        try {
            $connection->process();
        } catch (Failure $caught) {
            $failure = $caught;
        }

        $connection->close(0);

        return [$waitThrew, $failure, $refusing->failedWaits];
    });
    fclose($peer);

    expect([$waitThrew, $failure?->failure])->toBe([false, NetworkFailure::Connect])
        ->and($failure?->getMessage())->toBe('nothing answered on UDP port 0; set http3: Http3::Off if UDP is blocked')
        ->and($failedWaits)->toBe(1);
});

it('does not end an established connection on a refusal that arrives while it waits, and answers its next request', function (): void {
    [$waitThrew, $closed, $answered, $failedWaits] = Tasks::run(static function (): array {
        $udp = UdpServer::start();
        $transport = null;
        $connection = phpQuicConnect($udp->port, static function (Datagrams $inner) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams($inner);
        });
        Driver::until($connection, $connection->established(...), Deadline::in(5));
        $refusing = $transport instanceof RefusingDatagrams ? $transport : throw new RuntimeException('no transport');
        $refusing->failingWaits = 1;
        $waitThrew = false;

        try {
            $connection->wait(5.0);
        } catch (Failure) {
            $waitThrew = true;
        }

        $closed = $connection->closed();
        $id = (int) $connection->openBidirectional();
        $connection->write($id, 'still there?', true);
        $echoed = '';
        Driver::until($connection, static function () use ($connection, $id, &$echoed): bool {
            $echoed .= $connection->read($id);

            return $connection->finished($id);
        }, Deadline::in(5));
        $connection->close(0);

        return [$waitThrew, $closed, $echoed === 'still there?', $refusing->failedWaits];
    });

    expect([$waitThrew, $closed, $answered])->toBe([false, false, true])
        ->and($failedWaits)->toBe(1);
});

it('returns from a wait of 5 s in under 1 s when its kick is woken after 0.05 s, keeping nothing', function (): void {
    [$peer, $port] = phpQuicSilentPeer();
    [$elapsed, $waits] = Tasks::run(static function () use ($port): array {
        $transport = null;
        $connection = phpQuicConnect($port, static function (Datagrams $inner) use (&$transport): Datagrams {
            return $transport = phpQuicCountingWaits($inner);
        }, Tls::insecure());
        $kick = new Condition();
        Tasks::spawn(static function () use ($kick): void {
            Task::sleep(0.05);
            $kick->wake();
        });
        $started = hrtime(true);
        $connection->wait(5.0, $kick);
        $elapsed = (hrtime(true) - $started) / 1e9;
        $connection->wait(0.01);
        $waits = $transport?->waits;
        $connection->close(0);

        return [$elapsed, $waits];
    });
    fclose($peer);

    expect($elapsed)->toBeGreaterThanOrEqual(0.05)->toBeLessThan(1.0)
        ->and($waits)->toBe(2);
});

it('returns from a wait of 0.5 s when another task closes the connection after 0.05 s, while the wait is suspended, and fails at its next process()', function (): void {
    [$peer, $port] = phpQuicSilentPeer();
    [$thrown, $elapsed, $closed, $failure] = Tasks::run(static function () use ($port): array {
        $connection = phpQuicConnect($port, static fn(Datagrams $inner): Datagrams => $inner, Tls::insecure());
        Tasks::spawn(static function () use ($connection): void {
            Task::sleep(0.05);
            $connection->close(0x100);
        });
        $thrown = null;
        $started = hrtime(true);

        try {
            $connection->wait(0.5);
        } catch (Throwable $caught) {
            $thrown = $caught;
        }

        $elapsed = (hrtime(true) - $started) / 1e9;
        $failure = null;

        try {
            $connection->process();
        } catch (Failure $caught) {
            $failure = $caught;
        }

        return [$thrown, $elapsed, $connection->closed(), $failure];
    });
    fclose($peer);

    expect($thrown === null ? null : $thrown::class . ': ' . $thrown->getMessage())->toBeNull()
        ->and($elapsed)->toBeGreaterThanOrEqual(0.05)
        ->and($closed)->toBeTrue()
        ->and($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toStartWith('this client closed the QUIC connection with application error 0x100');
});

it('keeps the failure another task\'s process() gave it while a wait was suspended, when that wait then ends with a failure of its own', function (): void {
    [$peer, $port] = phpQuicSilentPeer();
    [$waitThrew, $messages] = Tasks::run(static function () use ($port): array {
        $transport = null;
        $connection = phpQuicConnect($port, static function (Datagrams $inner) use (&$transport): Datagrams {
            return $transport = new RefusingDatagrams($inner);
        }, Tls::insecure());
        $refusing = $transport instanceof RefusingDatagrams ? $transport : throw new RuntimeException('no transport');
        $waitThrew = false;
        $waiter = Tasks::spawn(static function () use ($connection, &$waitThrew): void {
            try {
                $connection->wait(5.0);
            } catch (Failure) {
                $waitThrew = true;
            }
        });
        Task::pass();
        $refusing->failingReceives = 1;
        $messages = [];

        foreach (['process', 'close the socket', 'process again', 'nextTimer'] as $step) {
            try {
                match ($step) {
                    'process', 'process again' => $connection->process(),
                    'close the socket' => ClientSocket::close($connection),
                    'nextTimer' => $connection->nextTimer(),
                };

                if ($step === 'close the socket') {
                    $waiter->await();

                    continue;
                }

                $messages[$step] = 'no failure';
            } catch (Failure $caught) {
                $messages[$step] = $caught->getMessage();
            }
        }

        $connection->close(0);

        return [$waitThrew, $messages];
    });
    fclose($peer);

    expect($waitThrew)->toBeFalse()
        ->and($messages)->toBe(array_fill_keys(['process', 'process again', 'nextTimer'], 'nothing answered on UDP port 0; set http3: Http3::Off if UDP is blocked'));
});
