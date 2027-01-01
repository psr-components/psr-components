<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\Internal\Quic\Php\UdpDatagrams;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Descriptors;
use PsrComponents\Http\Client\Tests\Support\Quic\ClientSocket;
use PsrComponents\Http\Client\Tests\Support\Quic\CountingUdp;
use PsrComponents\Http\Client\Tests\Support\Quic\NoAddress;
use PsrComponents\Http\Client\Tests\Support\Tasks;

/** @return array{resource, int} */
function udpDatagramsPeer(): array
{
    $peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND) ?: throw new RuntimeException($message);
    $name = (string) stream_socket_get_name($peer, false);

    return [$peer, (int) substr($name, (int) strrpos($name, ':') + 1)];
}

function udpDatagramsClosedPort(): int
{
    [$peer, $port] = udpDatagramsPeer();
    fclose($peer);

    return $port;
}

function udpDatagramsOver(Udp $udp): UdpDatagrams
{
    $class = new ReflectionClass(UdpDatagrams::class);
    $datagrams = $class->newInstanceWithoutConstructor();
    $class->getConstructor()?->invoke($datagrams, $udp, '127.0.0.1', 9);

    return $datagrams;
}

it('opens a socket to an IPv6 address it is handed without brackets', function (Closure $path, string $reason, Closure $ready): void {
    $peer = @stream_socket_server('udp://[::1]:0', $code, $message, STREAM_SERVER_BIND);

    if ($peer === false) {
        $this->markTestSkipped('this system has no IPv6 loopback');
    }

    $name = (string) stream_socket_get_name($peer, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    [$received, $remote] = $path(static function () use ($peer, $port, $ready): array {
        $datagrams = UdpDatagrams::open('::1', $port);
        $ready(ClientSocket::udp($datagrams));
        $datagrams->send('ping');
        usleep(20_000);
        $received = (string) stream_socket_recvfrom($peer, 64);
        $remote = stream_socket_get_name(ClientSocket::of($datagrams), true);
        $datagrams->close();

        return [$received, $remote];
    });
    fclose($peer);

    expect([$received, $remote])->toBe(['ping', '[::1]:' . $port]);
})->with(Paths::all());

it('fails as Connect naming the address when the system cannot use an address, a zone no interface has, since it is handed no name', function (Closure $path): void {
    $failure = $path(static function (): ?Failure {
        try {
            UdpDatagrams::open('fe80::1%zz9', 443)->close();
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toContain('fe80::1%zz9');
})->with(Paths::both());

it('refuses a name handed to it as the address before it opens a socket, so nothing reaches localhost on either loopback', function (Closure $path): void {
    $udp = CountingUdp::start();
    $failure = $path(static function () use ($udp): ?Failure {
        try {
            UdpDatagrams::open('localhost', $udp->port)->send('ping');
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    usleep(50_000);

    expect([$failure?->failure, $failure?->getMessage(), $udp->received()])->toBe([NetworkFailure::Connect, NoAddress::handed('localhost'), 0]);
})->with(Paths::both());

it('fails with nothing-answered from a receive that waits, in under 1 s of its 10 s, when the port is closed', function (Closure $path, string $reason, Closure $ready): void {
    $port = udpDatagramsClosedPort();
    [$failure, $elapsed] = $path(static function () use ($port, $ready): array {
        $datagrams = UdpDatagrams::open('127.0.0.1', $port);
        $ready(ClientSocket::udp($datagrams));
        $datagrams->send('ping');
        $started = hrtime(true);

        try {
            $datagrams->receive(10.0);
            $failure = null;
        } catch (Failure $caught) {
            $failure = $caught;
        } finally {
            $datagrams->close();
        }

        return [$failure, (hrtime(true) - $started) / 1e9];
    });

    expect([$failure?->failure, $failure?->getMessage()])->toBe([NetworkFailure::Connect, 'nothing answered on UDP port ' . $port . ' at 127.0.0.1; set http3: Http3::Off if UDP is blocked'])
        ->and($elapsed)->toBeLessThan(1.0);
})->with(Paths::all());

it('fails with nothing-answered from a zero-timeout receive or a later send, whichever meets the report', function (Closure $path, string $reason, Closure $ready): void {
    $port = udpDatagramsClosedPort();
    $failure = $path(static function () use ($port, $ready): ?Failure {
        $datagrams = UdpDatagrams::open('127.0.0.1', $port);
        $ready(ClientSocket::udp($datagrams));
        $until = hrtime(true) + 1_000_000_000;

        try {
            $datagrams->send('ping');

            while (hrtime(true) < $until) {
                usleep(1_000);
                $datagrams->receive();
                $datagrams->send('ping');
            }
        } catch (Failure $caught) {
            return $caught;
        } finally {
            $datagrams->close();
        }

        return null;
    });

    expect($failure?->getMessage())->toBe(Failures::refused($port, '127.0.0.1')->getMessage());
})->with(Paths::all());

it('drops a datagram too long to send and goes on sending', function (Closure $path, string $reason, Closure $ready): void {
    [$peer, $port] = udpDatagramsPeer();
    $path(static function () use ($port, $ready): void {
        $datagrams = UdpDatagrams::open('127.0.0.1', $port);
        $ready(ClientSocket::udp($datagrams));
        $datagrams->send(str_repeat('x', 70_000));
        $datagrams->send('after');
        $datagrams->close();
    });
    $read = [$peer];
    $write = null;
    $except = null;
    $arrived = stream_select($read, $write, $except, 1) === 1 ? stream_socket_recvfrom($peer, 65_535) : null;
    fclose($peer);

    expect($arrived)->toBe('after');
})->with(Paths::all());

it('drops a datagram, without suspending or throwing, while another task holds the write side of its full socket', function (Closure $path): void {
    [$threw, $turns, $arrived] = $path(static fn(): array => Tasks::run(static function (): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        stream_set_blocking($far, false);
        $udp = Sockets::datagram($near);
        $datagrams = udpDatagramsOver($udp);
        $filler = str_repeat('d', 1_200);

        while ($udp->send($filler, timeout: 0)) {
            continue;
        }

        $holder = Tasks::spawn(static fn(): bool => $udp->send($filler, timeout: 5));
        $turns = 0;
        $done = false;
        Tasks::spawn(static function () use (&$turns, &$done): void {
            while (!$done) {
                ++$turns;
                Task::pass();
            }
        });
        Task::pass();
        Task::pass();
        $turns = 0;
        $threw = false;

        try {
            $datagrams->send('lost');
        } catch (Throwable) {
            $threw = true;
        }

        $counted = $turns;
        $done = true;
        $arrived = false;

        foreach ([false, true] as $after) {
            if ($after) {
                $holder->await();
            }

            while (\is_string($datagram = stream_socket_recvfrom($far, 65_535))) {
                $arrived = $arrived || $datagram === 'lost';
            }
        }

        $udp->close();
        fclose($far);

        return [$threw, $counted, $arrived];
    }));

    expect([$threw, $turns, $arrived])->toBe([false, 0, false]);
})->with(Paths::both());

it('returns null from a wait when its kick is woken after 0.05 s, and takes a wait longer than the runtime accepts', function (Closure $path, string $reason, Closure $ready): void {
    [$peer, $port] = udpDatagramsPeer();
    $received = $path(static fn(): mixed => Tasks::run(static function () use ($port, $ready): ?string {
        $datagrams = UdpDatagrams::open('127.0.0.1', $port);
        $ready(ClientSocket::udp($datagrams));
        $kick = new Condition();
        Tasks::spawn(static function () use ($kick): void {
            Task::sleep(0.05);
            $kick->wake();
        });

        try {
            return $datagrams->receive(PHP_FLOAT_MAX, $kick);
        } finally {
            $datagrams->close();
        }
    }));
    fclose($peer);

    expect($received)->toBeNull();
})->with(Paths::all());

it('fails as Closed from send and from receive once its socket is closed, and ends a parked wait with the same failure', function (Closure $path, string $reason, Closure $ready): void {
    [$peer, $port] = udpDatagramsPeer();
    $messages = $path(static fn(): array => Tasks::run(static function () use ($port, $ready): array {
        $datagrams = UdpDatagrams::open('127.0.0.1', $port);
        $ready(ClientSocket::udp($datagrams));
        $ended = 'the wait was still parked';
        $parked = Tasks::spawn(static function () use ($datagrams, &$ended): void {
            try {
                $datagrams->receive(5.0);
                $ended = 'the wait returned';
            } catch (Failure $caught) {
                $ended = $caught->getMessage();
            }
        });
        Task::pass();
        $datagrams->close();
        Task::pass();
        $messages = [$ended];
        $parked->await();

        foreach ([static fn() => $datagrams->send('ping'), static fn() => $datagrams->receive()] as $call) {
            try {
                $call();
                $messages[] = 'no failure';
            } catch (Failure $caught) {
                $messages[] = $caught->getMessage();
            }
        }

        return $messages;
    }));
    fclose($peer);

    expect($messages)->toBe(array_fill(0, 3, Failures::socketClosed()->getMessage()));
})->with(Paths::all());

it('reads without waiting, and fails loudly when it must wait, on a socket numbered beyond what stream_select() can watch on PHP 8.5', function (Closure $path, string $reason, Closure $ready): void {
    [$first, $failure] = $path(static fn(): array => Descriptors::high(static function () use ($ready): array {
        [$peer, $port] = udpDatagramsPeer();
        $datagrams = UdpDatagrams::open('127.0.0.1', $port);
        $ready(ClientSocket::udp($datagrams));

        $first = 'the read threw';

        try {
            $first = $datagrams->receive();
            $datagrams->receive(0.05);

            return [$first, null];
        } catch (Failure $caught) {
            return [$first, $caught];
        } finally {
            $datagrams->close();
            fclose($peer);
        }
    }));

    expect([$first, $failure?->failure, $failure?->getMessage()])->toBe([null, NetworkFailure::Connect, Failures::descriptorLimit()->getMessage()]);
})->with(Paths::all())->skip(PHP_VERSION_ID >= 80_600, 'Io\Poll has no descriptor limit.');

it('waits on a socket numbered 1,024 or higher on PHP 8.6', function (Closure $path, string $reason, Closure $ready): void {
    $received = $path(static fn(): mixed => Descriptors::high(static function () use ($ready): ?string {
        [$peer, $port] = udpDatagramsPeer();
        $datagrams = UdpDatagrams::open('127.0.0.1', $port);
        $ready(ClientSocket::udp($datagrams));

        try {
            return $datagrams->receive(0.05);
        } finally {
            $datagrams->close();
            fclose($peer);
        }
    }));

    expect($received)->toBeNull();
})->with(Paths::all())->skip(PHP_VERSION_ID < 80_600, 'stream_select() cannot watch it.');
