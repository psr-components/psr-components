<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Io;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Binds;
use PsrComponents\Async\Tests\Support\Forger;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\ScriptedOperations;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Async\Tests\Support\Writability;

$forging = Forger::unavailable();

afterEach(function (): void {
    gc_collect_cycles();
});

it('throws ConnectFailed when the system refuses a destination at once', function (Closure $run): void {
    $failed = $run(static function (): ?ConnectFailed {
        try {
            Udp::connect('192.0.2.9', 53);
        } catch (ConnectFailed $failed) {
            return $failed;
        }

        return null;
    });

    expect($failed?->port)->toBe(53)->and($failed?->answers)->toBe(['192.0.2.9' => 'No route to host']);
})->with(Scripted::runners(['192.0.2.9' => Scripted::refuses('No route to host')]));

it('answers false when the buffer stays full for the whole timeout, and sends once there is room', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        stream_set_blocking($far, false);
        $udp = Sockets::datagram($near);
        $datagram = str_repeat('d', 1_200);
        $sent = 0;

        while ($udp->send($datagram, timeout: 0)) {
            ++$sent;
        }

        $began = hrtime(true);
        $late = $udp->send($datagram, timeout: 0.05);
        $waited = hrtime(true) - $began;
        $scope->spawn(static function () use ($far): void {
            $drained = 0;

            while (stream_socket_recvfrom($far, 65_535) !== false) {
                ++$drained;
            }
        });

        return [$sent > 0, $late, $waited >= 50_000_000, $waited < 1_000_000_000, $udp->send($datagram, timeout: 1)];
    }, timeout: 2));

    expect($seen)->toBe([true, false, true, true, true]);
})->with(Binds::runners());

it('paces its tries at a full socket that is reported writable, as macOS reports it, until the timeout or until there is room', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        stream_set_blocking($far, false);
        $udp = Sockets::datagram($near);
        $datagram = str_repeat('d', 1_200);
        $sent = 0;

        while ($udp->send($datagram, timeout: 0)) {
            ++$sent;
        }

        $began = hrtime(true);
        $late = $udp->send($datagram, timeout: 0.25);
        $waited = hrtime(true) - $began;
        $asked = Writability::$asked;
        $scope->spawn(static function () use ($far): void {
            $drained = 0;

            while (stream_socket_recvfrom($far, 65_535) !== false) {
                ++$drained;
            }
        });

        return [$sent > 0, $late, $waited >= 250_000_000, $waited < 1_000_000_000, $asked > 1 && $asked < 16, $udp->send($datagram, timeout: 1)];
    }, timeout: 2));

    expect($seen)->toBe([true, false, true, true, true, true]);
})->with(Writability::always());

it('answers false at the timeout when a full socket is never reported writable, as Linux reports it', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        $udp = Sockets::datagram($near);
        $datagram = str_repeat('d', 1_200);
        $sent = 0;

        while ($udp->send($datagram, timeout: 0)) {
            ++$sent;
        }

        $began = hrtime(true);
        $late = $udp->send($datagram, timeout: 0.05);
        $waited = hrtime(true) - $began;
        $udp->close();
        fclose($far);

        return [$sent > 0, $late, $waited >= 50_000_000, $waited < 1_000_000_000];
    }, timeout: 2));

    expect($seen)->toBe([true, false, true, true]);
})->with(Writability::never());

it('answers false from a send with a timeout of 0 while another send holds the turn', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        $udp = Sockets::datagram($near);
        $datagram = str_repeat('d', 1_200);

        $sent = 0;

        while ($udp->send($datagram, timeout: 0)) {
            ++$sent;
        }

        $waiting = $scope->spawn(static fn(): bool => $udp->send($datagram, timeout: 0.05));
        Task::pass();
        $seen = [$sent > 0, $udp->send($datagram, timeout: 0), $waiting->await()];
        fclose($far);

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([true, false, false]);
})->with(Binds::runners());

it('sends a datagram and answers it', function (string $host, Closure $run): void {
    $probe = @stream_socket_server('udp://' . (str_contains($host, ':') ? "[{$host}]" : $host) . ':0', $code, $message, STREAM_SERVER_BIND);

    if ($probe === false) {
        $this->markTestSkipped("cannot bind {$host}");
    }

    fclose($probe);
    $seen = $run(static function () use ($host): array {
        $a = Udp::bind($host, 0);
        $b = Udp::bind($host, 0);
        $sent = $a->send('ping', $b->local, timeout: 1);
        [$datagram, $from] = $b->receiveFrom(timeout: 1) ?? ['', ''];
        $seen = [$sent, $datagram, $from === $a->local, $b->send('pong', $from, timeout: 1), $a->receive(timeout: 1), $a->remote, $b->remote];
        $a->close();
        $b->close();

        return $seen;
    });

    expect($seen)->toBe([true, 'ping', true, true, 'pong', null, null]);
})->with(['127.0.0.1', '::1'])->with(Binds::runners());

it('talks to one peer when connected', function (Closure $run): void {
    $seen = $run(static function (): array {
        $server = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($server->local, ':'), 1));
        $seen = [$client->remote === $server->local, $client->send('x', timeout: 1)];
        [$datagram, $from] = $server->receiveFrom(timeout: 1) ?? ['', ''];
        array_push($seen, $datagram, $from === $client->local, $server->send('y', $from, timeout: 1), $client->receiveFrom(timeout: 1) === ['y', $server->local]);

        foreach ([static fn(): bool => $client->send('x', $server->local), static fn(): bool => $server->send('x')] as $send) {
            try {
                $send();
                $seen[] = 'sent';
            } catch (InvalidOption $refused) {
                $seen[] = $refused->option;
            }
        }

        $client->close();
        $server->close();

        return $seen;
    });

    expect($seen)->toBe([true, true, 'x', true, true, true, 'to', 'to']);
})->with(Binds::runners());

it('reports as its remote the name the system gives a socket connected to the same address, however the address is written', function (string $address, Closure $run): void {
    $label = str_contains($address, ':') ? "[{$address}]:53" : "{$address}:53";
    $plain = @stream_socket_client('udp://' . $label, $code, $message, 0, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);

    if ($plain === false) {
        $this->markTestSkipped("cannot connect a UDP socket to {$label}: {$message}");
    }

    $named = stream_socket_get_name($plain, true);
    fclose($plain);
    $remote = $run(static function () use ($address): ?string {
        $udp = Udp::connect($address, 53);
        $remote = $udp->remote;
        $udp->close();

        return $remote;
    });

    expect($named)->toBeString()->and($remote)->toBe($named);
})->with([
    'IPv4 loopback' => '127.0.0.1',
    'IPv4 unspecified, which the system connects to a local address' => '0.0.0.0',
    'IPv6 loopback' => '::1',
    'IPv6 loopback written in full' => '0:0:0:0:0:0:0:1',
    'IPv6 unspecified, which the system connects to a local address' => '::',
    'IPv4-mapped, dotted' => '::ffff:127.0.0.1',
    'IPv4-mapped, in upper-case hexadecimal' => '::FFFF:7F00:1',
])->with(Binds::runners());

it('answers null at the timeout and keeps a later datagram for the next receive', function (Closure $run): void {
    $seen = $run(static function (): array {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);
        $began = hrtime(true);
        $none = $b->receive(timeout: 0.02);
        $waited = hrtime(true) - $began;
        $a->send('later', $b->local, timeout: 1);

        return [$none, $waited >= 20_000_000, $waited < 1_000_000_000, $b->receive(timeout: 1)];
    });

    expect($seen)->toBe([null, true, true, 'later']);
})->with(Binds::runners());

it('drains five datagrams already queued with a timeout of 0, then answers null, and never suspends, once a datagram sent after them has arrived', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);

        foreach (['0', '1', '2', '3', '4', '5'] as $datagram) {
            $a->send($datagram, $b->local, timeout: 1);
        }

        $a->send('sent last', $a->local, timeout: 1);
        $seen = [$a->receive(timeout: 1), $b->receive(timeout: 1)];
        $runs = 0;
        $done = false;
        $scope->spawn(static function () use (&$runs, &$done): void {
            while (!$done) {
                ++$runs;
                Task::pass();
            }
        });

        for ($i = 0; $i < 6; ++$i) {
            $seen[] = $b->receive(timeout: 0);
        }

        $seen[] = $runs;
        $done = true;

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe(['sent last', '0', '1', '2', '3', '4', '5', null, 0]);
})->with(Binds::runners());

it('takes a zero-length datagram for what it is', function (Closure $run): void {
    $seen = $run(static function (): array {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);

        return [$a->send('', $b->local, timeout: 1), $b->receive(timeout: 1)];
    });

    expect($seen)->toBe([true, '']);
})->with(Binds::runners());

it('ends a receive when its condition is woken, also while it waits its turn', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);
        $holding = new Condition();
        $queued = new Condition();
        $first = $scope->spawn(static fn(): ?string => $b->receive(timeout: 1, or: $holding));
        $second = $scope->spawn(static fn(): ?string => $b->receive(timeout: 1, or: $queued));
        Task::pass();
        $began = hrtime(true);
        $queued->wake();
        $holding->wake();
        $seen = [$first->await(), $second->await(), hrtime(true) - $began < 500_000_000];
        $a->send('after', $b->local, timeout: 1);
        $seen[] = $b->receive(timeout: 1);

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([null, null, true, 'after']);
})->with(Binds::runners());

it('ends a receive with no timeout when its condition is woken, and keeps a later datagram for the next receive', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);
        $woken = new Condition();
        $receiving = $scope->spawn(static fn(): ?string => $b->receive(or: $woken));
        Task::pass();
        $woken->wake();
        $seen = [$receiving->await()];
        $a->send('after', $b->local, timeout: 1);
        $seen[] = $b->receive(timeout: 1);

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe([null, 'after']);
})->with(Binds::runners());

it('serves receivers in the order they asked, and loses nothing when one is cancelled', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);
        $receivers = [];

        for ($i = 0; $i < 4; ++$i) {
            $receivers[] = $scope->spawn(static fn(): ?string => $b->receive(timeout: 1));
        }

        Task::pass();
        $receivers[0]->cancel();
        $receivers[2]->cancel();
        $a->send('one', $b->local, timeout: 1);
        $a->send('two', $b->local, timeout: 1);
        $seen = [];

        foreach ($receivers as $receiver) {
            try {
                $seen[] = $receiver->await();
            } catch (Cancelled) {
                $seen[] = 'cancelled';
            }
        }

        $a->send('three', $b->local, timeout: 1);
        $seen[] = $b->receive(timeout: 1);

        return $seen;
    }, timeout: 2));

    expect($seen)->toBe(['cancelled', 'one', 'cancelled', 'two', 'three']);
})->with(Binds::runners());

it('ends a waiting receive with SocketClosed when another task closes the socket', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $udp = Udp::bind('127.0.0.1', 0);
        $ended = static function (Closure $call): string {
            try {
                $call();

                return 'answered';
            } catch (SocketClosed $closed) {
                return $closed::class;
            }
        };
        $holding = $scope->spawn(static fn(): string => $ended(static fn(): ?string => $udp->receive()));
        $queued = $scope->spawn(static fn(): string => $ended(static fn(): ?string => $udp->receive()));
        Task::pass();
        $udp->close();
        $udp->close();

        return [$holding->await(), $queued->await(), $ended(static fn(): ?string => $udp->receive(timeout: 0)), $ended(static fn(): bool => $udp->send('x', '127.0.0.1:9'))];
    }, timeout: 2));

    expect($seen)->toBe(array_fill(0, 4, SocketClosed::class));
})->with(Binds::runners());

it('sends each datagram to the peer its own call named when sends to different peers wait behind one that holds the turn', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $via = Loop::strand()?->loop->operations();

        if (!$via instanceof ScriptedOperations) {
            return [];
        }

        $released = new Condition();
        $holding = false;
        $via->sending = static function (string $datagram) use ($released, &$holding): void {
            if ($datagram === 'holds the turn') {
                $holding = true;
                $released->wait(1);
            }
        };
        $udp = Udp::bind('127.0.0.1', 0);
        $other = Udp::bind('127.0.0.1', 0);
        $first = Udp::bind('127.0.0.1', 0);
        $second = Udp::bind('127.0.0.1', 0);
        $sends = [
            $scope->spawn(static fn(): bool => $udp->send('holds the turn', $other->local, timeout: 1)),
            $scope->spawn(static fn(): bool => $udp->send('for the first', $first->local, timeout: 1)),
            $scope->spawn(static fn(): bool => $udp->send('for the second', $second->local, timeout: 1)),
        ];
        Task::pass();
        $held = $holding;
        $released->wake();

        return [$held, array_map(static fn(Task $send): mixed => $send->await(), $sends), $other->receive(timeout: 1), $first->receive(timeout: 1), $first->receive(timeout: 0), $second->receive(timeout: 1), $second->receive(timeout: 0)];
    }, timeout: 4));

    expect($seen)->toBe([true, [true, true, true], 'holds the turn', 'for the first', null, 'for the second', null]);
})->with(Scripted::runners());

it('refuses a datagram the system cannot send whole', function (Closure $run): void {
    $run(static function (): void {
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);

        expect(static fn() => $a->send(str_repeat('x', 70_000), $b->local, timeout: 1))->toThrow(static function (InvalidOption $refused): void {
            expect($refused->option)->toBe('datagram');
        });
    });
})->with(Binds::runners());

it('sends a datagram once more when the system refuses it as too long only because an earlier datagram\'s path, as a forged ICMP message says, is too small', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $client->send('first', timeout: 1);
        $peer->receiveFrom(timeout: 1);
        Forger::tooBig($client->local, $peer->local);
        usleep(20_000);

        return [$client->send('second', timeout: 1), $peer->receiveFrom(timeout: 1)[0] ?? null];
    }));

    expect($seen)->toBe([true, 'second']);
})->with(Paths::all())->with(Backends::runners())->skip($forging !== null, (string) $forging);

it('returns the peer\'s answer to a receive that waits when the send that a forged ICMP message woke it for succeeds on its second try', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $client->send('first', timeout: 1);
        $peer->receiveFrom(timeout: 1);
        $receiving = $scope->spawn(static function () use ($client): string {
            try {
                return $client->receive(timeout: 2) ?? 'null';
            } catch (PeerUnreachable $unreachable) {
                return $unreachable->reason;
            }
        });
        $sending = $scope->spawn(static function () use ($client): bool {
            Task::sleep(0.01);

            return $client->send('second', timeout: 1);
        });
        Task::pass();
        Forger::tooBig($client->local, $peer->local);
        usleep(40_000);
        $seen = [$sending->await()];
        Task::sleep(0.05);
        $peer->send('answer', $client->local, timeout: 1);
        $seen[] = $receiving->await();

        return $seen;
    }, timeout: 4)));

    expect($seen)->toBe([true, 'answer']);
})->with(Paths::inferred())->with(Backends::runners())->skip($forging !== null, (string) $forging);

it('refuses a datagram too long to send from a connected socket, and sends the next one', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $refused = null;

        try {
            $client->send(str_repeat('x', 70_000), timeout: 1);
        } catch (InvalidOption $tooLong) {
            $refused = $tooLong->option;
        }

        return [$refused, $client->send('small', timeout: 1), $peer->receiveFrom(timeout: 1)[0] ?? null];
    }));

    expect($seen)->toBe(['datagram', true, 'small']);
})->with(Paths::all())->with(Backends::runners());

it('answers false in no less than its timeout of 0.05 s and in under 1 s, twenty times that timeout for a late wake, when the buffer of a socket that ext-sockets reads stays full for the whole timeout, and sends once there is room', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, 0);
        stream_set_blocking($far, false);
        $udp = Paths::receivedTwice(Sockets::datagram($near));
        $datagram = str_repeat('d', 1_200);
        $sent = 0;

        while ($udp->send($datagram, timeout: 0)) {
            ++$sent;
        }

        $began = hrtime(true);
        $late = $udp->send($datagram, timeout: 0.05);
        $waited = hrtime(true) - $began;
        $scope->spawn(static function () use ($far): void {
            $drained = 0;

            while (stream_socket_recvfrom($far, 65_535) !== false) {
                ++$drained;
            }
        });

        return [Sockets::imported($udp), $sent > 0, $late, $waited >= 50_000_000, $waited < 1_000_000_000, $udp->send($datagram, timeout: 1)];
    }, timeout: 2));

    expect($seen)->toBe([true, true, false, true, true, true]);
})->with(Binds::runners())->skip(!extension_loaded('sockets'), 'ext-sockets is not loaded');

it('throws PeerUnreachable when the system refuses a send from a bound socket, and sends to another peer afterwards', function (Closure $run): void {
    $seen = $run(static function (): array {
        $udp = Udp::bind('127.0.0.1', 0);
        $peer = Udp::bind('127.0.0.1', 0);
        $failed = null;

        try {
            $udp->send('x', '[::1]:9', timeout: 1);
        } catch (PeerUnreachable $refused) {
            $failed = $refused;
        }

        $after = [$udp->send('y', $peer->local, timeout: 1), $peer->receive(1)];

        return [$failed?->address, $failed?->port, $failed?->reason, $after];
    });

    expect([$seen[0], $seen[1]])->toBe(['::1', 9])->and($seen[2])->not->toBe('')->not->toContain('stream_socket_sendto')->not->toEndWith("\n")->and($seen[3])->toBe([true, 'y']);
})->with(Binds::runners());

it('is told by a later send that a connected peer is not there, and sends again after it', function (Closure $run): void {
    $seen = $run(static function (): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $first = $client->send('x', timeout: 1);
        $until = hrtime(true) + 1_000_000_000;
        $failed = null;

        while ($failed === null && hrtime(true) < $until) {
            try {
                $client->send('x', timeout: 1);
                Task::sleep(0.001);
            } catch (PeerUnreachable $refused) {
                $failed = $refused;
            }
        }

        return [$first, $failed?->address, $failed?->port === $port, $failed?->reason, $client->send('x', timeout: 1)];
    });

    expect($seen)->toBe([true, '127.0.0.1', true, 'Connection refused', true]);
})->with(Binds::runners());

it('throws SocketClosed from a receive with no timeout whose datagram arrives as a task woken before it closes the socket', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        [$near, $far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $a = Udp::bind('127.0.0.1', 0);
        $b = Udp::bind('127.0.0.1', 0);
        $closer = $scope->spawn(static function () use ($near, $b): bool {
            $woken = Io::readable($near);
            $b->close();

            return $woken;
        });
        $receiving = $scope->spawn(static function () use ($b): string {
            try {
                return (string) $b->receive();
            } catch (SocketClosed $closed) {
                return $closed::class;
            }
        });
        Task::pass();
        fwrite($far, 'x');
        $a->send('arrived', $b->local, timeout: 1);
        usleep(20_000);

        return [$closer->await(), $receiving->await()];
    }, timeout: 2));

    expect($seen)->toBe([true, SocketClosed::class]);
})->with(Binds::runners());

it('keys a refused send on a connected socket it did not connect itself by the address the system reports for the peer, without the port', function (Closure $run): void {
    $seen = $run(static function (): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $stream = stream_socket_client("udp://127.0.0.1:{$port}");
        expect($stream)->not->toBeFalse();
        $client = Sockets::datagram($stream);
        $until = hrtime(true) + 1_000_000_000;
        $failed = null;

        while ($failed === null && hrtime(true) < $until) {
            try {
                $client->send('x', timeout: 1);
                Task::sleep(0.001);
            } catch (PeerUnreachable $refused) {
                $failed = $refused;
            }
        }

        return [$client->remote === "127.0.0.1:{$port}", $failed?->port === $port, $failed === null ? null : [$failed->address]];
    });

    expect($seen)->toBe([true, true, ['127.0.0.1']]);
})->with(Binds::runners());

it('refuses a zone the machine does not have', function (Closure $run): void {
    $run(static function (): void {
        expect(static fn() => Udp::connect('fe80::1%nozone9', 53))->toThrow(static function (ConnectFailed $failed): void {
            expect($failed->port)->toBe(53)->and(array_keys($failed->answers))->toBe(['fe80::1%nozone9']);
        });
    });
})->with(Binds::runners());

it('accepts an address with a zone', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $probe = @stream_socket_server('udp://[fe80::1%lo0]:0', $code, $message, STREAM_SERVER_BIND);

    if ($probe === false) {
        $this->markTestSkipped('no link-local address on lo0');
    }

    fclose($probe);
    $seen = $path(static fn(): array => $run(static function () use ($ready): array {
        $server = Udp::bind('fe80::1%lo0', 0);
        $port = (int) substr((string) strrchr($server->local, ':'), 1);
        $client = $ready(Udp::connect('fe80::1%lo0', $port));
        $client->send('zoned', timeout: 1);
        [$datagram, $from] = $server->receiveFrom(timeout: 1) ?? ['', ''];
        $server->send('direct', '[fe80::1%lo0]:' . substr((string) strrchr($client->local, ':'), 1), timeout: 1);

        [$direct, $sender] = $client->receiveFrom(timeout: 1) ?? ['', '%'];

        return [$datagram, str_contains($from, '%'), str_starts_with($server->local, '[fe80::1]:'), $direct, str_contains($sender, '%')];
    }));

    expect($seen)->toBe(['zoned', false, true, 'direct', false]);
})->with(Paths::all())->with(Binds::runners());

it('refuses a host name, a port out of range and a limit out of range', function (Closure $run): void {
    $seen = $run(static function (): array {
        $udp = Udp::bind('127.0.0.1', 0);
        $seen = [];

        foreach ([
            static fn(): Udp => Udp::connect('localhost', 53),
            static fn(): Udp => Udp::bind('localhost', 0),
            static fn(): Udp => Udp::connect('127.0.0.1', 0),
            static fn(): Udp => Udp::bind('127.0.0.1', 65_536),
            static fn(): bool => $udp->send('x', ''),
            static fn(): bool => $udp->send('x', 'localhost:53'),
            static fn(): bool => $udp->send('x', '127.0.0.1:0'),
            static fn(): ?string => $udp->receive(0),
            static fn(): ?array => $udp->receiveFrom(65_536),
        ] as $call) {
            try {
                $call();
                $seen[] = 'accepted';
            } catch (InvalidOption $refused) {
                $seen[] = $refused->option;
            }
        }

        return $seen;
    });

    expect($seen)->toBe(['address', 'host', 'port', 'port', 'to', 'to', 'to', 'limit', 'limit']);
})->with(Binds::runners());

it('refuses a port another socket holds, for its address and for the wildcard, and keeps its own port from another socket', function (string $host, string $wildcard, Closure $run, bool $alone): void {
    if (!$alone) {
        $this->markTestSkipped('PHP 8.5 sets SO_REUSEADDR on every UDP socket a stream binds, so only ext-sockets binds one that no other socket can share');
    }

    $label = static fn(string $address, int $port): string => str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}";

    [$seen, $port] = $run(static function () use ($host, $wildcard, $label): array {
        $raw = stream_socket_server('udp://' . $label($host, 0), $code, $message, STREAM_SERVER_BIND);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($raw, false), ':'), 1);
        $seen = [];

        foreach ([$host, $wildcard] as $address) {
            try {
                Udp::bind($address, $port)->close();
                $seen[] = 'bound';
            } catch (ListenFailed $failed) {
                $seen[] = $failed->address;
            }
        }

        fclose($raw);
        $ours = Udp::bind($host, 0);
        $seen[] = @stream_socket_server('udp://' . $ours->local, $code, $message, STREAM_SERVER_BIND) === false ? 'refused' : 'bound';
        $seen[] = $ours->send('self', $ours->local, timeout: 1);
        $seen[] = $ours->receive(timeout: 1);
        $ours->close();

        return [$seen, $port];
    });

    expect($seen)->toBe([$label($host, $port), $label($wildcard, $port), 'refused', true, 'self']);
})->with(['IPv4' => ['127.0.0.1', '0.0.0.0'], 'IPv6' => ['::1', '::']])->with(Binds::exclusive());

it('lets another socket share its port on PHP 8.5 when ext-sockets is not loaded, the hole the documentation names', function (Closure $run): void {
    Extensions::$hidden = ['sockets'];

    try {
        $seen = $run(static function (): array {
            $ours = Udp::bind('127.0.0.1', 0);
            $raw = @stream_socket_server('udp://' . $ours->local, $code, $message, STREAM_SERVER_BIND);
            $seen = [$raw === false ? 'refused' : 'bound'];
            $ours->close();
            $raw = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($raw, false), ':'), 1);

            foreach (['127.0.0.1', '0.0.0.0'] as $address) {
                try {
                    Udp::bind($address, $port)->close();
                    $seen[] = 'bound';
                } catch (ListenFailed) {
                    $seen[] = 'refused';
                }
            }

            fclose($raw);

            return $seen;
        });
    } finally {
        Extensions::$hidden = [];
    }

    expect($seen)->toBe(PHP_OS_FAMILY === 'Linux' ? ['bound', 'bound', 'bound'] : ['refused', 'refused', 'bound']);
})->with(Binds::runners())->skip(PHP_VERSION_ID >= 80_600, 'PHP 8.6 binds a UDP socket without SO_REUSEADDR when its context asks');

it('shares a port when every socket bound to it asks to', function (Closure $run): void {
    $seen = $run(static function (): array {
        $first = Udp::bind('127.0.0.1', 0, reusePort: true);
        $second = Udp::bind('127.0.0.1', (int) substr((string) strrchr($first->local, ':'), 1), reusePort: true);
        $seen = [$second->local === $first->local];
        $first->close();
        $second->close();

        return $seen;
    });

    expect($seen)->toBe([true]);
})->with(Binds::runners());

it('throws ListenFailed with the system\'s reason for an address the machine does not have, and leaves no descriptor open after the one macOS opens at a process\'s first refused bind', function (bool $reusePort, Closure $run): void {
    [$first, $second, $left] = $run(static function () use ($reusePort): array {
        $bind = static function () use ($reusePort): array {
            try {
                Udp::bind('192.0.2.1', 0, reusePort: $reusePort)->close();

                return ['bound', ''];
            } catch (ListenFailed $failed) {
                return [$failed->address, $failed->getMessage()];
            }
        };
        $first = $bind();
        $open = count((array) scandir('/dev/fd'));

        return [$first, $bind(), count((array) scandir('/dev/fd')) - $open];
    });
    $reason = extension_loaded('sockets') ? socket_strerror(SOCKET_EADDRNOTAVAIL) : '';

    expect($first[0])->toBe('192.0.2.1:0')
        ->and($first[1])->toMatch('/\(\w[^()]*\)/')->toContain("({$reason}")->not->toContain('the address is in use or cannot be bound')
        ->and($second)->toBe($first)
        ->and($left)->toBe(0);
})->with(['keeping its port to itself' => [false], 'sharing its port' => [true]])->with(Binds::runners());

it('works outside a runtime', function (): void {
    $server = Udp::bind('127.0.0.1', 0);
    $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($server->local, ':'), 1));

    expect($client->send('outside', timeout: 1))->toBeTrue()
        ->and($server->receiveFrom(timeout: 1))->toBe(['outside', $client->local])
        ->and($server->send('back', $client->local, timeout: 1))->toBeTrue()
        ->and($client->receive(timeout: 1))->toBe('back');

    $client->close();
    $server->close();
});

it('answers null from a receive and a receiveFrom with a zero timeout while another task waits to receive, and from a receiveFrom whose timeout passes behind it', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $udp = Udp::bind('127.0.0.1', 0);
        $sender = Udp::bind('127.0.0.1', 0);
        $holding = $scope->spawn(static fn(): ?string => $udp->receive(timeout: 2));
        Task::pass();
        $seen = [$udp->receive(timeout: 0), $udp->receiveFrom(timeout: 0), $udp->receiveFrom(timeout: 0.02)];
        $sender->send('late', $udp->local);
        $seen[] = $holding->await();
        $udp->close();
        $sender->close();

        return $seen;
    }, timeout: 4));

    expect($seen)->toBe([null, null, null, 'late']);
})->with(Binds::runners());

it('answers false from a send with a zero timeout and from a send whose timeout passes while another send holds the turn, and throws SocketClosed from a send with a zero timeout on a closed socket', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $via = Loop::strand()?->loop->operations();

        if (!$via instanceof ScriptedOperations) {
            return [];
        }

        $released = new Condition();
        $via->sending = static function (string $datagram) use ($released): void {
            if ($datagram === 'holds the turn') {
                $released->wait(1);
            }
        };
        $udp = Udp::bind('127.0.0.1', 0);
        $other = Udp::bind('127.0.0.1', 0);
        $holding = $scope->spawn(static fn(): bool => $udp->send('holds the turn', $other->local, timeout: 2));
        Task::pass();
        $seen = [$udp->send('now', $other->local, timeout: 0), $udp->send('soon', $other->local, timeout: 0.02)];
        $released->wake();
        $seen[] = $holding->await();
        $udp->close();

        try {
            $udp->send('closed', $other->local, timeout: 0);
            $seen[] = 'sent';
        } catch (SocketClosed $closed) {
            $seen[] = $closed::class;
        }

        $other->close();

        return $seen;
    }, timeout: 4));

    expect($seen)->toBe([false, false, true, SocketClosed::class]);
})->with(Scripted::runners());

it('gives another task a turn once a task sending datagrams with a timeout has spent its budget', function (Closure $run): void {
    $seen = $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $udp = Udp::bind('127.0.0.1', 0);
        $other = Udp::bind('127.0.0.1', 0);
        $sent = 0;
        $at = null;
        $scope->spawn(static function () use (&$sent, &$at): void {
            $at = $sent;
        });

        while ($sent < Loop::BUDGET * 2) {
            $udp->send('x', $other->local, timeout: 1);
            ++$sent;
        }

        $udp->close();
        $other->close();

        return [$at, $sent];
    }, timeout: 4));

    expect($seen)->toBe([Loop::BUDGET - 1, Loop::BUDGET * 2]);
})->with(Binds::runners());
