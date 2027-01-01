<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Binds;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Async\Tests\Support\Readability;

afterEach(function (): void {
    gc_collect_cycles();
});

it('throws PeerUnreachable from a receive that waits, in under 1 s of its timeout of 10 s, when nothing listens on the peer\'s port', function (Closure $path, string $reason, Closure $run): void {
    [$sent, $caught, $elapsed, $port] = $path(static fn(): array => $run(static function (): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $sent = $client->send('x', timeout: 1);
        $began = hrtime(true);
        $caught = null;

        try {
            $client->receive(timeout: 10);
        } catch (PeerUnreachable $unreachable) {
            $caught = $unreachable;
        }

        return [$sent, $caught, (hrtime(true) - $began) / 1_000_000_000, $port];
    }));

    expect([$sent, $caught?->address, $caught?->port, $caught?->reason])->toBe([true, '127.0.0.1', $port, $reason])->and($elapsed)->toBeLessThan(1.0);
})->with(Paths::both())->with(Backends::runners());

it('throws PeerUnreachable from a receive with no timeout and from receiveFrom()', function (Closure $path, string $reason, Closure $run): void {
    $thrown = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $thrown = [];

        foreach ([static fn(Udp $client): ?string => $client->receive(), static fn(Udp $client): ?array => $client->receiveFrom()] as $receive) {
            $client = Udp::connect('127.0.0.1', $port);
            $client->send('x', timeout: 1);

            try {
                $receive($client);
                $thrown[] = 'returned';
            } catch (PeerUnreachable $unreachable) {
                $thrown[] = $unreachable::class;
            }
        }

        return $thrown;
    }, timeout: 2)));

    expect($thrown)->toBe([PeerUnreachable::class, PeerUnreachable::class]);
})->with(Paths::both())->with(Backends::runners());

it('throws PeerUnreachable from a zero-timeout receive without suspending', function (Closure $path, string $reason, Closure $run): void {
    [$caught, $turns] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $client->send('x', timeout: 1);
        $turns = 0;
        $done = false;
        $scope->spawn(static function () use (&$turns, &$done): void {
            while (!$done) {
                ++$turns;
                Task::pass();
            }
        });
        $caught = null;
        $until = hrtime(true) + 1_000_000_000;

        while ($caught === null && hrtime(true) < $until) {
            try {
                $client->receive(timeout: 0);
                usleep(1_000);
            } catch (PeerUnreachable $unreachable) {
                $caught = $unreachable;
            }
        }

        $seen = [$caught === null ? null : $caught::class, $turns];
        $done = true;

        return $seen;
    }, timeout: 2)));

    expect([$caught, $turns])->toBe([PeerUnreachable::class, 0]);
})->with(Paths::both())->with(Backends::runners());

it('reports once, then reads null, and sends and receives once something listens', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function (): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $client->send('x', timeout: 1);

        try {
            $client->receive(timeout: 1);
        } catch (PeerUnreachable) {
        }

        $seen = [$client->receive(timeout: 0)];
        $server = Udp::bind('127.0.0.1', $port);
        $seen[] = $client->send('ping', timeout: 1);
        [, $from] = $server->receiveFrom(timeout: 1) ?? ['', ''];
        $server->send('back', $from, timeout: 1);
        $seen[] = $client->receive(timeout: 1);
        $server->close();
        $client->close();

        return $seen;
    }));

    expect($seen)->toBe([null, true, 'back']);
})->with(Paths::both())->with(Backends::runners());

it('reads null from an idle connected socket at timeout 0 and after its timeout of 0.05 s, never a report', function (Closure $path, string $reason, Closure $run): void {
    [$seen, $waited] = $path(static fn(): array => $run(static function (): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $seen = [$client->receive(timeout: 0)];
        $began = hrtime(true);
        $seen[] = $client->receive(timeout: 0.05);

        return [$seen, (hrtime(true) - $began) / 1_000_000_000];
    }));

    expect($seen)->toBe([null, null])->and($waited)->toBeGreaterThanOrEqual(0.05);
})->with(Paths::both())->with(Backends::runners());

it('reads a datagram and then null when silence follows it', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function (): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $peer->send('x', $client->local, timeout: 1);

        return [$client->receive(timeout: 1), $client->receive(timeout: 0), $client->receive(timeout: 0.05)];
    }));

    expect($seen)->toBe(['x', null, null]);
})->with(Paths::both())->with(Backends::runners());

it('takes a zero-length datagram for a datagram, waiting and at timeout 0', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function (): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));

        foreach (['', 'a', '', 'b'] as $datagram) {
            $peer->send($datagram, $client->local, timeout: 1);
        }

        return [$client->receive(timeout: 1), $client->receive(timeout: 1), $client->receive(timeout: 0), $client->receive(timeout: 0)];
    }));

    expect($seen)->toBe(['', 'a', '', 'b']);
})->with(Paths::both())->with(Backends::runners());

it('reports the sender of a datagram on a connected socket as the peer\'s own local address', function (Closure $path, string $reason, Closure $run, string $host): void {
    [$received, $local] = $path(static fn(): array => $run(static function () use ($host): array {
        $server = Udp::bind($host, 0);
        $client = Udp::connect($host, (int) substr((string) strrchr($server->local, ':'), 1));
        $server->send('x', $client->local, timeout: 1);

        return [$client->receiveFrom(timeout: 1), $server->local];
    }));

    expect($received)->toBe(['x', $local]);
})->with(Paths::both())->with(Backends::runners())->with(['IPv4' => ['127.0.0.1'], 'IPv6' => ['::1']]);

it('cuts a datagram longer than limit to limit with no sign and loses the rest', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function (): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $peer->send('abcdefgh', $client->local, timeout: 1);
        $peer->send('next', $client->local, timeout: 1);

        return [$client->receive(4, timeout: 1), $client->receive(timeout: 1)];
    }));

    expect($seen)->toBe(['abcd', 'next']);
})->with(Paths::both())->with(Backends::runners());

it('asks the driver nothing for a zero-timeout receive when ext-sockets reads the socket, and once when it does not', function (Closure $path, string $reason, Closure $run): void {
    [$seen, $asked] = $path(static fn(): array => $run(static function (): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $before = Readability::$questions;
        $seen = $client->receive(timeout: 0);

        return [$seen, Readability::$questions - $before];
    }));

    expect($seen)->toBeNull()->and($asked)->toBe($reason === Paths::UNKNOWN ? 1 : 0);
})->with(Paths::both())->with(Readability::asTheSystemSays());

it('waits on when a socket is reported readable with nothing to read, and returns the datagram that arrives, with ext-sockets', function (Closure $run): void {
    $seen = $run(static fn(): ?string => Scope::open(static function (Scope $scope): ?string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $scope->spawn(static function () use ($peer, $client): void {
            Task::sleep(0.05);
            $peer->send('late', $client->local, timeout: 1);
        });

        return $client->receive(timeout: 1);
    }, timeout: 2));

    expect($seen)->toBe('late');
})->with(Readability::onceBeforeAnythingIsThere())->skip(!extension_loaded('sockets'), 'ext-sockets is not loaded');

it('leaves a socket opened after close() alone when the closed one is destroyed', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($peer->local, ':'), 1);
        $first = Udp::connect('127.0.0.1', $port);
        $first->close();
        $second = Udp::connect('127.0.0.1', $port);
        unset($first);
        gc_collect_cycles();
        $scope->spawn(static function () use ($peer): void {
            [$datagram, $from] = $peer->receiveFrom(timeout: 1) ?? ['', ''];
            $peer->send($datagram, $from, timeout: 1);
        });

        return [$second->send('ping', timeout: 1), $second->receive(timeout: 1)];
    }, timeout: 2)));

    expect($seen)->toBe([true, 'ping']);
})->with(Paths::both())->with(Backends::runners());

it('leaves no descriptor open when a connected socket is dropped without close()', function (Closure $path, string $reason, Closure $run): void {
    [$before, $after] = $path(static fn(): array => $run(static function (): array {
        $descriptors = static fn(): int => is_array($open = scandir('/dev/fd')) ? count($open) : 0;
        $peer = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($peer->local, ':'), 1);
        $before = $descriptors();
        $client = Udp::connect('127.0.0.1', $port);
        $client->send('x', timeout: 1);
        unset($client);
        gc_collect_cycles();

        return [$before, $descriptors()];
    }));

    expect($after)->toBe($before);
})->with(Paths::both())->with(Backends::runners());

it('throws SocketClosed from a receive parked when another task closes the socket', function (Closure $path, string $reason, Closure $run): void {
    $thrown = $path(static fn(): string => $run(static fn(): string => Scope::open(static function (Scope $scope): string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $receiving = $scope->spawn(static function () use ($client): string {
            try {
                $client->receive(timeout: 1);
            } catch (SocketClosed $closed) {
                return $closed::class;
            }

            return 'returned';
        });
        Task::pass();
        $client->close();

        return $receiving->await();
    }, timeout: 2)));

    expect($thrown)->toBe(SocketClosed::class);
})->with(Paths::both())->with(Backends::runners());

it('reads null, not a report, when its condition is woken on an idle connected socket', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): ?string => $run(static fn(): ?string => Scope::open(static function (Scope $scope): ?string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $woken = new Condition();
        $receiving = $scope->spawn(static fn(): ?string => $client->receive(timeout: 1, or: $woken));
        Task::pass();
        $woken->wake();

        return $receiving->await();
    }, timeout: 2)));

    expect($seen)->toBeNull();
})->with(Paths::both())->with(Backends::runners());

it('keeps a report for the next receive when the receive that waited is cancelled before the loop looks', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $receiving = $scope->spawn(static fn(): ?string => $client->receive());
        Task::pass();
        $client->send('x', timeout: 1);
        usleep(20_000);
        $receiving->cancel();
        $seen = [];

        foreach ([static fn(): ?string => $receiving->await(), static fn(): ?string => $client->receive(timeout: 1)] as $receive) {
            try {
                $receive();
                $seen[] = 'returned';
            } catch (Cancelled|PeerUnreachable $thrown) {
                $seen[] = $thrown::class;
            }
        }

        $seen[] = $client->receive(timeout: 0);

        return $seen;
    }, timeout: 2)));

    expect($seen)->toBe([Cancelled::class, PeerUnreachable::class, null]);
})->with(Paths::both())->with(Backends::runners());

it('throws one PeerUnreachable for one refusal when another task\'s send takes the report after the driver woke a receive, and the receive then waits on and reads', function (Closure $path, string $reason, Closure $run): void {
    [$thrown, $received] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $thrown = [];
        $receiving = $scope->spawn(static function () use ($client, &$thrown): ?string {
            try {
                return $client->receive(timeout: 5);
            } catch (PeerUnreachable) {
                $thrown[] = 'receive';

                return null;
            }
        });
        $sending = $scope->spawn(static function () use ($client, &$thrown): void {
            Task::sleep(0.01);
            $until = hrtime(true) + 1_000_000_000;

            while (hrtime(true) < $until) {
                try {
                    $client->send('y', timeout: 1);
                } catch (PeerUnreachable) {
                    $thrown[] = 'send';

                    return;
                }

                Task::sleep(0.001);
            }
        });
        Task::pass();
        $client->send('x', timeout: 1);
        usleep(40_000);
        $sending->await();
        $server = Udp::bind('127.0.0.1', $port);
        $client->send('ping', timeout: 1);
        [, $from] = $server->receiveFrom(timeout: 1) ?? ['', ''];
        $server->send('back', $from, timeout: 1);

        return [$thrown, $receiving->await()];
    }, timeout: 8)));

    expect($thrown)->toBe(['send'])->and($received)->toBe('back');
})->with(Paths::both())->with(Backends::runners());

it('reads null when its condition is woken after another task\'s send took the report from under it, and the socket then sends and receives', function (Closure $path, string $reason, Closure $run): void {
    [$thrown, $seen] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $thrown = [];
        $woken = new Condition();
        $receiving = $scope->spawn(static function () use ($client, $woken, &$thrown): ?string {
            try {
                return $client->receive(timeout: 5, or: $woken);
            } catch (PeerUnreachable) {
                $thrown[] = 'receive';

                return null;
            }
        });
        $sending = $scope->spawn(static function () use ($client, &$thrown): void {
            Task::sleep(0.01);
            $until = hrtime(true) + 1_000_000_000;

            while (hrtime(true) < $until) {
                try {
                    $client->send('y', timeout: 1);
                } catch (PeerUnreachable) {
                    $thrown[] = 'send';

                    return;
                }

                Task::sleep(0.001);
            }
        });
        Task::pass();
        $client->send('x', timeout: 1);
        usleep(40_000);
        $sending->await();
        $woken->wake();
        $seen = [$receiving->await()];
        $server = Udp::bind('127.0.0.1', $port);
        $seen[] = $client->send('ping', timeout: 1);
        [, $from] = $server->receiveFrom(timeout: 1) ?? ['', ''];
        $server->send('back', $from, timeout: 1);
        $seen[] = $client->receive(timeout: 1);

        return [$thrown, $seen];
    }, timeout: 8)));

    expect($thrown)->toBe(['send'])->and($seen)->toBe([null, true, 'back']);
})->with(Paths::both())->with(Backends::runners());

it('never reports on a bound socket: after a datagram to a closed port it reads null', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function (): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $udp = Udp::bind('127.0.0.1', 0);

        return [$udp->send('x', "127.0.0.1:{$port}", timeout: 1), $udp->receive(timeout: 0), $udp->receive(timeout: 0.05)];
    }));

    expect($seen)->toBe([true, null, null]);
})->with(Paths::both())->with(Binds::runners());

it('reads a datagram and null at timeout 0 on a connected socket numbered 1,024 or higher, where stream_select() cannot be asked, and throws DescriptorLimit from a receive that waits', function (): void {
    $limits = posix_getrlimit();
    $soft = is_int($limits['soft openfiles']) ? $limits['soft openfiles'] : PHP_INT_MAX;
    $hard = is_int($limits['hard openfiles']) ? $limits['hard openfiles'] : PHP_INT_MAX;

    if ($hard < 1_200 || !posix_setrlimit(POSIX_RLIMIT_NOFILE, 1_200, $hard)) {
        $this->markTestSkipped('cannot raise the descriptor limit to 1,200');
    }

    $streams = [];
    Extensions::$hidden = ['sockets'];

    try {
        for ($i = 0; $i < 1_030; ++$i) {
            $streams[] = fopen(__FILE__, 'r');
        }

        $seen = Backends::runners()['select'][0](static function (): array {
            $peer = Udp::bind('127.0.0.1', 0);
            $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
            $peer->send('x', $client->local, timeout: 1);
            usleep(20_000);
            $seen = [$client->receive(timeout: 0), $client->receive(timeout: 0)];

            try {
                $client->receive(timeout: 1);
            } catch (DescriptorLimit $limit) {
                $seen[] = $limit->limit;
            }

            $peer->close();
            $client->close();

            return $seen;
        });

        expect($seen)->toBe(['x', null, 1_024]);
    } finally {
        Extensions::$hidden = [];

        foreach ($streams as $stream) {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
    }
})->skip(!function_exists('posix_setrlimit'), 'cannot raise the descriptor limit to 1,200');

it('reads a socket reported readable with nothing to read as a report without ext-sockets, the limit the documentation names', function (Closure $run): void {
    Extensions::$hidden = ['sockets'];

    try {
        $caught = $run(static function (): ?PeerUnreachable {
            $peer = Udp::bind('127.0.0.1', 0);
            $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));

            try {
                $client->receive(timeout: 1);
            } catch (PeerUnreachable $unreachable) {
                return $unreachable;
            }

            return null;
        });
    } finally {
        Extensions::$hidden = [];
    }

    expect($caught?->reason)->toBe(Paths::UNKNOWN);
})->with(Readability::onceBeforeAnythingIsThere());

it('answers null from a zero-timeout receive on a connected socket while another task waits to receive, and leaves the datagram to the task that waits', function (Closure $path, string $reason, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $waiting = $scope->spawn(static fn(): ?string => $client->receive(timeout: 2));
        Task::pass();
        $seen = [$client->receive(timeout: 0)];
        $peer->send('for the waiting task', $client->local, timeout: 1);
        $seen[] = $waiting->await();
        $seen[] = $client->receive(timeout: 0);
        $peer->close();
        $client->close();

        return $seen;
    }, timeout: 4)));

    expect($seen)->toBe([null, 'for the waiting task', null]);
})->with(Paths::both())->with(Backends::runners());
