<?php

declare(strict_types=1);

use PsrComponents\Async\Condition;
use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\ListenFailed;
use PsrComponents\Async\Exceptions\PeerUnreachable;
use PsrComponents\Async\Exceptions\SocketClosed;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Net\Udp;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Binds;
use PsrComponents\Async\Tests\Support\Forger;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Async\Tests\Support\Readability;
use PsrComponents\Async\Tests\Support\Sockets;

/**
 * @param Closure(Closure): mixed $path
 * @param Closure(Udp): Udp $ready
 * @param Closure(Closure): mixed $run
 * @param ?Closure(Udp): void $attempt
 *
 * @return array{list<string>, ?string}
 */
function reportTakenAfterTheWake(Closure $path, Closure $ready, Closure $run, ?Closure $attempt = null): array
{
    $attempt ??= static function (Udp $client): void {
        $client->send('y', timeout: 1);
        Task::sleep(0.001);
    };

    /** @var array{list<string>, ?string} */
    return onAFreshClosedPort(static fn(): array => $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready, $attempt): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
        $thrown = [];
        $receiving = $scope->spawn(static function () use ($client, &$thrown): ?string {
            try {
                return $client->receive(timeout: 5);
            } catch (PeerUnreachable) {
                $thrown[] = 'receive';

                return null;
            }
        });
        $sending = $scope->spawn(static function () use ($client, $attempt, &$thrown): void {
            Task::sleep(0.01);
            $until = hrtime(true) + 1_000_000_000;

            while (hrtime(true) < $until) {
                try {
                    $attempt($client);
                } catch (PeerUnreachable) {
                    $thrown[] = 'send';

                    return;
                }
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
    }, timeout: 8))));
}

$forging = Forger::unavailable();
$linuxLoopbackOnly = 'skips on every family but Linux (Darwin, BSD, Solaris, Windows and Unknown): the second refusal must be back before the receive runs, which only Linux loopback does';

/**
 * @template T
 *
 * @param Closure(): T $scenario
 *
 * @return T
 */
function onAFreshClosedPort(Closure $scenario): mixed
{
    for ($tries = 1; ; ++$tries) {
        try {
            return $scenario();
        } catch (ListenFailed $taken) {
            if ($tries === 5) {
                throw $taken;
            }
        }
    }
}

function reportedWithinASecond(Udp $udp): bool
{
    $stream = Sockets::stream($udp);
    $until = hrtime(true) + 1_000_000_000;

    while (hrtime(true) < $until) {
        $read = [$stream];
        $write = null;
        $except = null;

        if (is_resource($stream) && stream_select($read, $write, $except, 0, 10_000) === 1) {
            return true;
        }
    }

    return false;
}

afterEach(function (): void {
    gc_collect_cycles();
});

it('throws PeerUnreachable from a receive that waits, in under 1 s of its timeout of 10 s, when nothing listens on the peer\'s port', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$sent, $caught, $elapsed, $port] = $path(static fn(): array => $run(static function () use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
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
})->with(Paths::all())->with(Backends::runners());

it('names no system error for a report that a connected socket\'s first receive finds with ext-sockets, from a receive that waits and from receive(timeout: 0)', function (float|int $timeout, Closure $run): void {
    [$imported, $reason] = $run(static function () use ($timeout): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $client->send('x', timeout: 1);
        usleep(50_000);
        $reason = null;

        try {
            $client->receive(timeout: $timeout);
        } catch (PeerUnreachable $unreachable) {
            $reason = $unreachable->reason;
        }

        return [Sockets::imported($client), $reason];
    });

    expect([$imported, $reason])->toBe([false, Paths::UNKNOWN]);
})->with(['waiting' => [1], 'at timeout 0' => [0]])->with(Backends::runners())->skip(!extension_loaded('sockets'), 'ext-sockets is not loaded');

it('names the system\'s error for a report that a connected socket\'s second or a later receive finds with ext-sockets, from a receive that waits and from receive(timeout: 0), holds the socket imported from its second receive on, and names the system\'s error for a refused send after it', function (int $before, float|int $timeout, Closure $run): void {
    [$imported, $received, $sent] = $run(static function () use ($before, $timeout): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $imported = [Sockets::imported($client)];

        for ($receive = 0; $receive < $before; ++$receive) {
            $client->receive(timeout: 0);
            $imported[] = Sockets::imported($client);
        }

        $client->send('x', timeout: 1);
        usleep(50_000);
        $received = null;

        try {
            $client->receive(timeout: $timeout);
        } catch (PeerUnreachable $unreachable) {
            $received = $unreachable->reason;
        }

        $imported[] = Sockets::imported($client);
        $until = hrtime(true) + 1_000_000_000;
        $sent = null;

        while ($sent === null && hrtime(true) < $until) {
            try {
                $client->send('y', timeout: 1);
                Task::sleep(0.001);
            } catch (PeerUnreachable $refused) {
                $sent = $refused->reason;
            }
        }

        return [$imported, $received, $sent];
    });

    expect([$imported, $received, $sent])->toBe([[false, false, ...array_fill(0, $before, true)], 'Connection refused', 'Connection refused']);
})->with(['at its second receive' => [1], 'at its third receive' => [2]])->with(['waiting' => [1], 'at timeout 0' => [0]])->with(Backends::runners())->skip(!extension_loaded('sockets'), 'ext-sockets is not loaded');

it('asks the driver once at a connected socket\'s first zero-timeout receive with ext-sockets, and nothing at its second', function (Closure $run): void {
    $seen = $run(static function (): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1));
        $seen = [];

        foreach (['first', 'second'] as $receive) {
            $before = Readability::$questions;
            $seen[$receive] = [$client->receive(timeout: 0), Readability::$questions - $before];
        }

        return $seen;
    });

    expect($seen)->toBe(['first' => [null, 1], 'second' => [null, 0]]);
})->with(Readability::asTheSystemSays())->skip(!extension_loaded('sockets'), 'ext-sockets is not loaded');

it('keeps a connected socket on the stream path for good when ext-sockets was hidden as its second receive began, though the extension is visible at its third', function (Closure $run): void {
    $seen = $run(static function (): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = Udp::connect('127.0.0.1', $port);
        $seen = [$client->receive(timeout: 0)];
        $hidden = Extensions::$hidden;
        Extensions::$hidden = ['sockets'];

        try {
            $seen[] = $client->receive(timeout: 0);
        } finally {
            Extensions::$hidden = $hidden;
        }

        $client->send('x', timeout: 1);
        usleep(50_000);
        $before = Readability::$questions;

        try {
            $seen[] = $client->receive(timeout: 0);
        } catch (PeerUnreachable $unreachable) {
            $seen[] = $unreachable->reason;
        }

        return [...$seen, Readability::$questions - $before, Sockets::imported($client)];
    });

    expect($seen)->toBe([null, null, Paths::UNKNOWN, 1, false]);
})->with(Readability::asTheSystemSays())->skip(!extension_loaded('sockets'), 'ext-sockets is not loaded');

it('throws PeerUnreachable from a receive with no timeout and from receiveFrom()', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $thrown = $path(static fn(): array => $run(static fn(): array => Scope::open(static function () use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $thrown = [];

        foreach ([static fn(Udp $client): ?string => $client->receive(), static fn(Udp $client): ?array => $client->receiveFrom()] as $receive) {
            $client = $ready(Udp::connect('127.0.0.1', $port));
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
})->with(Paths::all())->with(Backends::runners());

it('throws PeerUnreachable from a zero-timeout receive without suspending', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$caught, $turns] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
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
})->with(Paths::all())->with(Backends::runners());

it('reports once, then reads null, and sends and receives once something listens', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = onAFreshClosedPort(static fn(): array => $path(static fn(): array => $run(static function () use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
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
    })));

    expect($seen)->toBe([null, true, 'back']);
})->with(Paths::all())->with(Backends::runners());

it('reads null from an idle connected socket at timeout 0 and after its timeout of 0.05 s, never a report', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$seen, $waited] = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $seen = [$client->receive(timeout: 0)];
        $began = hrtime(true);
        $seen[] = $client->receive(timeout: 0.05);

        return [$seen, (hrtime(true) - $began) / 1_000_000_000];
    }));

    expect($seen)->toBe([null, null])->and($waited)->toBeGreaterThanOrEqual(0.05);
})->with(Paths::all())->with(Backends::runners());

it('reads a datagram and then null when silence follows it', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $peer->send('x', $client->local, timeout: 1);

        return [$client->receive(timeout: 1), $client->receive(timeout: 0), $client->receive(timeout: 0.05)];
    }));

    expect($seen)->toBe(['x', null, null]);
})->with(Paths::all())->with(Backends::runners());

it('takes a zero-length datagram for a datagram, waiting and at timeout 0', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));

        foreach (['', 'a', '', 'b'] as $datagram) {
            $peer->send($datagram, $client->local, timeout: 1);
        }

        return [$client->receive(timeout: 1), $client->receive(timeout: 1), $client->receive(timeout: 0), $client->receive(timeout: 0)];
    }));

    expect($seen)->toBe(['', 'a', '', 'b']);
})->with(Paths::all())->with(Backends::runners());

it('reports the sender of a datagram on a connected socket as the peer\'s own local address', function (Closure $path, string $reason, Closure $ready, Closure $run, string $host): void {
    [$received, $local] = $path(static fn(): array => $run(static function () use ($host, $ready): array {
        $server = Udp::bind($host, 0);
        $client = $ready(Udp::connect($host, (int) substr((string) strrchr($server->local, ':'), 1)));
        $server->send('x', $client->local, timeout: 1);

        return [$client->receiveFrom(timeout: 1), $server->local];
    }));

    expect($received)->toBe(['x', $local]);
})->with(Paths::all())->with(Backends::runners())->with(['IPv4' => ['127.0.0.1'], 'IPv6' => ['::1']]);

it('cuts a datagram longer than limit to limit with no sign and loses the rest', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $peer->send('abcdefgh', $client->local, timeout: 1);
        $peer->send('next', $client->local, timeout: 1);

        return [$client->receive(4, timeout: 1), $client->receive(timeout: 1)];
    }));

    expect($seen)->toBe(['abcd', 'next']);
})->with(Paths::all())->with(Backends::runners());

it('asks the driver nothing for a zero-timeout receive once ext-sockets reads the socket, and once while it does not', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$seen, $asked] = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $before = Readability::$questions;
        $seen = $client->receive(timeout: 0);

        return [$seen, Readability::$questions - $before];
    }));

    expect($seen)->toBeNull()->and($asked)->toBe($reason === Paths::UNKNOWN ? 1 : 0);
})->with(Paths::all())->with(Readability::asTheSystemSays());

it('waits on when a socket is reported readable with nothing to read, and returns the datagram that arrives, with ext-sockets after two receives', function (Closure $run): void {
    $seen = $run(static fn(): ?string => Scope::open(static function (Scope $scope): ?string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = Paths::receivedTwice(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $scope->spawn(static function () use ($peer, $client): void {
            Task::sleep(0.05);
            $peer->send('late', $client->local, timeout: 1);
        });

        return $client->receive(timeout: 1);
    }, timeout: 2));

    expect($seen)->toBe('late');
})->with(Readability::onceBeforeAnythingIsThere())->skip(!extension_loaded('sockets'), 'ext-sockets is not loaded');

it('leaves a socket opened after close() alone when the closed one is destroyed', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($peer->local, ':'), 1);
        $first = $ready(Udp::connect('127.0.0.1', $port));
        $first->close();
        $second = $ready(Udp::connect('127.0.0.1', $port));
        unset($first);
        gc_collect_cycles();
        $scope->spawn(static function () use ($peer): void {
            [$datagram, $from] = $peer->receiveFrom(timeout: 1) ?? ['', ''];
            $peer->send($datagram, $from, timeout: 1);
        });

        return [$second->send('ping', timeout: 1), $second->receive(timeout: 1)];
    }, timeout: 2)));

    expect($seen)->toBe([true, 'ping']);
})->with(Paths::all())->with(Backends::runners());

it('leaves no descriptor open when a connected socket is dropped without close()', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$before, $after] = $path(static fn(): array => $run(static function () use ($ready): array {
        $descriptors = static fn(): int => is_array($open = scandir('/dev/fd')) ? count($open) : 0;
        $peer = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($peer->local, ':'), 1);
        $before = $descriptors();
        $client = $ready(Udp::connect('127.0.0.1', $port));
        $client->send('x', timeout: 1);
        unset($client);
        gc_collect_cycles();

        return [$before, $descriptors()];
    }));

    expect($after)->toBe($before);
})->with(Paths::all())->with(Backends::runners());

it('throws SocketClosed from a receive parked when another task closes the socket', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $thrown = $path(static fn(): string => $run(static fn(): string => Scope::open(static function (Scope $scope) use ($ready): string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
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
})->with(Paths::all())->with(Backends::runners());

it('reads null, not a report, when its condition is woken on an idle connected socket', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): ?string => $run(static fn(): ?string => Scope::open(static function (Scope $scope) use ($ready): ?string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $woken = new Condition();
        $receiving = $scope->spawn(static fn(): ?string => $client->receive(timeout: 1, or: $woken));
        Task::pass();
        $woken->wake();

        return $receiving->await();
    }, timeout: 2)));

    expect($seen)->toBeNull();
})->with(Paths::all())->with(Backends::runners());

it('keeps a report for the next receive when the receive that waited is cancelled before the loop looks', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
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
})->with(Paths::all())->with(Backends::runners());

it('throws one PeerUnreachable for one refusal when another task\'s send takes the report after the driver woke a receive, and the receive then waits on and reads', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$thrown, $received] = reportTakenAfterTheWake($path, $ready, $run);

    expect($thrown)->toBe(['send'])->and($received)->toBe('back');
})->with(Paths::all())->with(Backends::runners());

it('reads null when its condition is woken after another task\'s send took the report from under it, and the socket then sends and receives', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$thrown, $seen] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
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
})->with(Paths::all())->with(Backends::runners());

it('throws the second of two refusals at a waiting receive after the caller\'s own send took the first, in under 1 s of its 10 s timeout', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$seen, $elapsed] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
        $began = hrtime(true);
        $receiving = $scope->spawn(static function () use ($client): string {
            try {
                return $client->receive(timeout: 10) ?? 'null';
            } catch (PeerUnreachable $unreachable) {
                return $unreachable->reason;
            }
        });
        Task::pass();
        $seen = [$client->send('x', timeout: 1)];
        usleep(20_000);

        try {
            $client->send('y', timeout: 1);
            $seen[] = 'sent';
        } catch (PeerUnreachable) {
            $seen[] = 'send';
        }

        $seen[] = $client->send('z', timeout: 1);
        usleep(20_000);
        $seen[] = $receiving->await();

        return [$seen, (hrtime(true) - $began) / 1_000_000_000];
    }, timeout: 15)));

    expect($seen)->toBe([true, 'send', true, $reason])->and($elapsed)->toBeLessThan(1.0);
})->with(Paths::inferred())->with(Backends::runners())->skip(PHP_OS_FAMILY !== 'Linux', $linuxLoopbackOnly);

it('throws a second refusal that arrives in the turn in which another task\'s send took the first at a receive that waits, in under 1 s of its 10 s timeout', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$seen, $elapsed] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
        $began = hrtime(true);
        $receiving = $scope->spawn(static function () use ($client): string {
            try {
                return $client->receive(timeout: 10) ?? 'null';
            } catch (PeerUnreachable $unreachable) {
                return $unreachable->reason;
            }
        });
        $sent = [];
        $sending = $scope->spawn(static function () use ($client, &$sent): void {
            Task::sleep(0.01);

            try {
                $client->send('y', timeout: 1);
                $sent[] = 'sent';
            } catch (PeerUnreachable) {
                $sent[] = 'send';
            }

            $sent[] = $client->send('z', timeout: 1);
        });
        Task::pass();
        $seen = [$client->send('x', timeout: 1)];
        usleep(40_000);
        $sending->await();

        return [[...$seen, ...$sent, $receiving->await()], (hrtime(true) - $began) / 1_000_000_000];
    }, timeout: 15)));

    expect($seen)->toBe([true, 'send', true, $reason])->and($elapsed)->toBeLessThan(1.0);
})->with(Paths::inferred())->with(Backends::runners())->skip(PHP_OS_FAMILY !== 'Linux', $linuxLoopbackOnly);

it('throws at a wake with nothing to read that comes after the caller\'s own send took an earlier report', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
        $receiving = $scope->spawn(static function () use ($client): string {
            try {
                return $client->receive(timeout: 2) ?? 'null';
            } catch (PeerUnreachable $unreachable) {
                return $unreachable->reason;
            }
        });
        Task::pass();
        $seen = [$client->send('x', timeout: 1)];
        reportedWithinASecond($client);

        try {
            $client->send('y', timeout: 1);
            $seen[] = 'sent';
        } catch (PeerUnreachable) {
            $seen[] = 'send';
        }

        $seen[] = $receiving->await();

        return $seen;
    }, timeout: 5)));

    expect($seen)->toBe([true, 'send', $reason]);
})->with(Paths::inferred())->with(Readability::onceBeforeAnythingIsThere());

it('throws one PeerUnreachable when a task\'s send in a nested runtime takes the report after the driver woke a receive, and the receive then waits on and reads', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$thrown, $received] = reportTakenAfterTheWake($path, $ready, $run, static function (Udp $client): void {
        new Runtime()->run(static function () use ($client): void {
            Task::sleep(0.001);
            $client->send('y', timeout: 1);
        });
    });

    expect($thrown)->toBe(['send'])->and($received)->toBe('back');
})->with(Paths::all())->with(Backends::runners());

it('never reports on a bound socket: after a datagram to a closed port it reads null', function (Closure $path, Closure $run): void {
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

it('reads a socket reported readable with nothing to read as a report at its first receive with ext-sockets and at any receive without, the limit the documentation names', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $caught = $path(static fn(): ?PeerUnreachable => $run(static function () use ($ready): ?PeerUnreachable {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));

        try {
            $client->receive(timeout: 1);
        } catch (PeerUnreachable $unreachable) {
            return $unreachable;
        }

        return null;
    }));

    expect($caught?->reason)->toBe($reason);
})->with(Paths::inferred())->with(Readability::onceBeforeAnythingIsThere());

it('answers null from a zero-timeout receive on a connected socket while another task waits to receive, and leaves the datagram to the task that waits', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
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
})->with(Paths::all())->with(Backends::runners());

it('waits on past a wake that the driver says saw no error, and returns the datagram that comes next, within its timeout', function (Closure $path, string $reason, Closure $ready, Closure $run, string $later): void {
    [$seen, $flaggings] = $path(static fn(): array => $run(static fn(): array => Scope::open(static function (Scope $scope) use ($ready, $later): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $scope->spawn(static function () use ($peer, $client, $later): void {
            Task::sleep(0.05);
            $peer->send($later, $client->local, timeout: 1);
        });

        return [$client->receive(timeout: 2), Readability::$flaggings];
    }, timeout: 4)));

    expect([$seen, $flaggings])->toBe([$later, 1]);
})->with(Paths::inferred())->with(Readability::emptyThenSaying(false))->with(['a datagram' => ['later'], 'a zero-length datagram' => ['']]);

it('throws PeerUnreachable at a wake with nothing to read that the driver says saw an error, or cannot tell', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$caught, $flaggings] = $path(static fn(): array => $run(static function () use ($ready): array {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));

        try {
            $client->receive(timeout: 2);
            $caught = 'returned';
        } catch (PeerUnreachable $unreachable) {
            $caught = $unreachable->reason;
        }

        return [$caught, Readability::$flaggings];
    }));

    expect([$caught, $flaggings])->toBe([$reason, 1]);
})->with(Paths::inferred())->with([...Readability::emptyThenSaying(true), ...Readability::emptyThenSaying(null)]);

it('asks the driver nothing when another task\'s send took the report since the wake', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$thrown, $received] = reportTakenAfterTheWake($path, $ready, $run);

    expect([$thrown, $received, Readability::$flaggings])->toBe([['send'], 'back', 0]);
})->with(Paths::inferred())->with(Readability::saying(true));

it('throws at a wake after another task\'s send took the report when the driver then says the socket is readable and the read finds nothing, and asks the driver nothing about the wake', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$thrown, $received] = reportTakenAfterTheWake($path, $ready, $run);

    expect([$thrown, $received, Readability::$flaggings])->toBe([['send', 'receive'], null, 0]);
})->with(Paths::inferred())->with(Readability::readableWithNothingToRead());

it('asks the driver nothing at timeout 0', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    [$caught, $flaggings] = $path(static fn(): array => $run(static function () use ($ready): array {
        $closed = Udp::bind('127.0.0.1', 0);
        $port = (int) substr((string) strrchr($closed->local, ':'), 1);
        $closed->close();
        $client = $ready(Udp::connect('127.0.0.1', $port));
        $client->send('x', timeout: 1);
        reportedWithinASecond($client);

        try {
            $client->receive(timeout: 0);
            $caught = 'returned';
        } catch (PeerUnreachable $unreachable) {
            $caught = $unreachable->reason;
        }

        return [$caught, Readability::$flaggings];
    }));

    expect([$caught, $flaggings])->toBe([$reason, 0]);
})->with(Paths::inferred())->with(Readability::saying(false));

it('waits on past a datagram that fails its checksum and returns the next one, on Io\\Poll on Linux', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): ?string => $run(static fn(): ?string => Scope::open(static function (Scope $scope) use ($ready): ?string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $receiving = $scope->spawn(static fn(): ?string => $client->receive(timeout: 2));
        Task::pass();
        Forger::datagram($peer->local, $client->local, str_repeat('b', 200), false);
        Task::sleep(0.05);
        $peer->send('good', $client->local, timeout: 1);

        return $receiving->await();
    }, timeout: 4)));

    expect($seen)->toBe('good');
})->with(Paths::inferred())->with(array_intersect_key(Backends::runners(), ['poll' => true]))->skip(PHP_VERSION_ID < 80_600, 'needs Io\\Poll of PHP 8.6, which tells an error from a datagram on Linux')->skip($forging !== null, (string) $forging);

it('throws PeerUnreachable for a datagram that fails its checksum on the stream_select() driver, the limit the documentation names', function (Closure $path, string $reason, Closure $ready, Closure $run): void {
    $seen = $path(static fn(): string => $run(static fn(): string => Scope::open(static function (Scope $scope) use ($ready): string {
        $peer = Udp::bind('127.0.0.1', 0);
        $client = $ready(Udp::connect('127.0.0.1', (int) substr((string) strrchr($peer->local, ':'), 1)));
        $receiving = $scope->spawn(static function () use ($client): string {
            try {
                return $client->receive(timeout: 2) ?? 'null';
            } catch (PeerUnreachable $unreachable) {
                return $unreachable->reason;
            }
        });
        Task::pass();
        Forger::datagram($peer->local, $client->local, str_repeat('b', 200), false);
        Task::sleep(0.05);
        $peer->send('good', $client->local, timeout: 1);

        return $receiving->await();
    }, timeout: 4)));

    expect($seen)->toBe($reason);
})->with(Paths::inferred())->with(array_intersect_key(Backends::runners(), ['select' => true]))->skip($forging !== null, (string) $forging);
