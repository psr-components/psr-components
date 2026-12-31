<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\ConnectionLost;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\TimedOut;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Net\Connection;
use PsrComponents\Async\Net\Tcp;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Backends;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Async\Tests\Support\ScriptedOperations;
use PsrComponents\Async\Tests\Support\Sockets;
use PsrComponents\Clock\Testing\FakeClock;

it('connects, accepts and echoes', function (string $host, Closure $run): void {
    $probe = @stream_socket_server('tcp://' . (str_contains($host, ':') ? "[{$host}]" : $host) . ':0');

    if ($probe === false) {
        $this->markTestSkipped("cannot listen on {$host}");
    }

    fclose($probe);
    $seen = $run(static function () use ($host): array {
        $listener = Tcp::listen($host, 0);
        $client = Tcp::connect($host, (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1);
        $client->write('ping');
        $server?->write((string) $server->read());
        $seen = [$client->read(), $client->remote === $listener->local, $server?->remote === $client->local, $client->local !== ''];
        $client->close();
        $listener->close();

        return $seen;
    });

    expect($seen)->toBe(['ping', true, true, true]);
})->with(['127.0.0.1', '::1'])->with(Backends::runners());

it('connects through a list of one address with one attempt, as through the address alone', function (Closure $run): void {
    $seen = $run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect(['127.0.0.1'], (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1);
        $operations = Loop::strand()?->loop->operations();
        $seen = [$client->remote === $listener->local, $server?->remote === $client->local, $operations instanceof ScriptedOperations ? $operations->dialled : null];
        $client->close();
        $listener->close();

        return $seen;
    });

    expect($seen)->toBe([true, true, ['127.0.0.1']]);
})->with(Scripted::runners());

it('throws ConnectFailed with the system\'s answer when nothing listens on the port', function (Closure $run): void {
    $run(static function (): void {
        $listener = Tcp::listen('127.0.0.1', 0);
        $port = (int) $listener->port;
        $listener->close();

        expect(static fn() => Tcp::connect('127.0.0.1', $port, timeout: 1))->toThrow(static function (ConnectFailed $failed) use ($port): void {
            expect($failed->port)->toBe($port)
                ->and(array_keys($failed->answers))->toBe(['127.0.0.1'])
                ->and($failed->answers['127.0.0.1'])->not->toBe('');
        });
    });
})->with(Backends::runners());

it('throws TimedOut naming the connect when the address never answers', function (Closure $run): void {
    $run(static function (): void {
        $began = hrtime(true);

        expect(static fn() => Tcp::connect('192.0.2.1', 80, timeout: 0.05))->toThrow(static function (TimedOut $timedOut): void {
            expect($timedOut->operation)->toBe('connect')->and($timedOut->seconds)->toBe(0.05);
        })
            ->and(hrtime(true) - $began)->toBeGreaterThanOrEqual(50_000_000)->toBeLessThan(1_000_000_000);
    });
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it('carries the one address with no answer yet when a connect to it times out after 0.05 s', function (Closure $run): void {
    $seen = $run(static function (): array {
        try {
            Tcp::connect('192.0.2.1', 80, timeout: 0.05);
        } catch (TimedOut $error) {
            return [$error->operation, $error->answers];
        }

        return ['connected'];
    });

    expect($seen)->toBe(['connect', ['192.0.2.1' => null]]);
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it('throws TimedOut naming the connect from a timeout of 0 that would have to wait, without suspending', function (Closure $run): void {
    $seen = $run(static fn(): mixed => Scope::open(static function (Scope $scope): array {
        $runs = 0;
        $done = false;
        $scope->spawn(static function () use (&$runs, &$done): void {
            while (!$done) {
                ++$runs;
                Task::pass();
            }
        });

        try {
            Tcp::connect('192.0.2.1', 80, timeout: 0);
            $seen = ['connected'];
        } catch (TimedOut $timedOut) {
            $seen = [$timedOut->operation, $timedOut->seconds];
        }

        $seen[] = $runs;
        $done = true;

        return $seen;
    }));

    expect($seen)->toBe(['connect', 0.0, 0]);
})->with(Scripted::runners(['192.0.2.1' => Scripted::dead()]));

it('throws TimedOut naming the connect when its timeout ran out before it first looked, though a listener is there, and leaves nothing open', function (Closure $run): void {
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    expect($listener)->not->toBeFalse();
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($listener, false), ':'), 1);
    gc_collect_cycles();
    $open = count(get_resources('stream'));

    $seen = $run(static function () use ($port): array {
        try {
            Tcp::connect('127.0.0.1', $port, timeout: 0.000000001)->close();

            return ['connected'];
        } catch (TimedOut $timedOut) {
            return [$timedOut->operation, $timedOut->seconds];
        }
    });

    expect($seen)->toBe(['connect', 0.000000001])->and(count(get_resources('stream')))->toBe($open);

    fclose($listener);
})->with(Backends::runners());

it('closes what it opened when a connect is cancelled in its first wait', function (Closure $run): void {
    $seen = $run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $port = (int) $listener->port;
        $open = count(get_resources('stream'));
        $seen = Scope::open(static function (Scope $scope) use ($port): array {
            $connect = $scope->spawn(static fn(): Connection => Tcp::connect('127.0.0.1', $port, timeout: 1));
            Task::pass();
            $connect->cancel();

            try {
                $connect->await();
            } catch (Cancelled) {
                return ['cancelled'];
            }

            return ['connected'];
        });
        $seen[] = count(get_resources('stream')) === $open;
        $server = $listener->accept(timeout: 0.05);
        $seen[] = $server === null ? '' : $server->read(timeout: 1);
        $listener->close();

        return $seen;
    });

    expect($seen)->toBe(['cancelled', true, '']);
})->with(Backends::runners());

it('refuses anything but an IP address before any system call, and names psr-components/dns', function (string $address): void {
    expect(static fn() => Tcp::connect($address, 80, timeout: 1))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('address')->and($error->getMessage())->toContain('psr-components/dns');
    });
})->with(['localhost', 'example.com', '', '127.0.0.1:80', '[::1]']);

it('refuses to connect to a port outside 1 to 65,535', function (int $port): void {
    expect(static fn() => Tcp::connect('127.0.0.1', $port, timeout: 1))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('port');
    });
})->with([0, -1, 65_536]);

it('refuses a host that is not an IP address for a listener', function (): void {
    expect(static fn() => Tcp::listen('localhost', 0))->toThrow(static function (InvalidOption $error): void {
        expect($error->option)->toBe('host');
    });
});

it('waits real time on a socket under FakeClock, and the clock does not move', function (): void {
    $clock = new FakeClock('2026-01-01 00:00:00');
    $before = $clock->now();
    [$read, $elapsed] = new Runtime($clock)->run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1);
        $began = hrtime(true);
        $read = $client->read(timeout: 0.03);
        $elapsed = hrtime(true) - $began;
        $server?->close();
        $listener->close();

        return [$read, $elapsed];
    });

    expect($read)->toBeNull()
        ->and($elapsed)->toBeGreaterThanOrEqual(30_000_000)->toBeLessThan(1_000_000_000)
        ->and($clock->now())->toEqual($before);
});

it('tells a reset from a clean end', function (Closure $run): void {
    $seen = $run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $seen = [];

        foreach (['clean', 'reset'] as $ending) {
            $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
            $server = $listener->accept(timeout: 1);
            $server?->write('last');

            if ($ending === 'reset') {
                $client->write('never read');
                $server?->read(1, timeout: 1);
            }

            $server?->close();
            $reads = [];

            try {
                while (count($reads) < 3) {
                    $reads[] = $client->read(timeout: 1);
                }

                $seen[] = $reads;
            } catch (ConnectionLost $lost) {
                $seen[] = [in_array($reads, [[], ['last']], true), $lost->remote === $client->remote, $lost->cut];

                try {
                    $client->read();
                } catch (ConnectionLost) {
                    $seen[] = 'still lost';
                }
            }

            $client->close();
        }

        return $seen;
    });

    expect($seen)->toBe([['last', '', ''], [true, true, false], 'still lost']);
})->with(Backends::runners());

it('reads every reset as a reset, however soon it lands after a read that found nothing', function (Closure $run): void {
    $seen = $run(static function (): array {
        $listener = Tcp::listen('127.0.0.1', 0);
        $seen = [];

        for ($i = 0; $i < 500; ++$i) {
            $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
            $server = $listener->accept(timeout: 1);
            $client->write('never read');
            $server?->read(1, timeout: 1);
            $server?->close();

            try {
                $seen[] = var_export($client->read(timeout: 1), true);
            } catch (ConnectionLost) {
                $seen[] = 'lost';
            }

            $client->close();
        }

        $listener->close();

        return array_count_values($seen);
    });

    expect($seen)->toBe(['lost' => 500]);
})->with(Backends::runners());

it('names the peer it lost', function (Closure $run): void {
    $run(static function (): void {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $listener->accept(timeout: 1)?->close();
        $listener->close();

        $lost = Sockets::lose(static fn() => $client->write('x'));

        expect($lost)->toBeInstanceOf(ConnectionLost::class)
            ->and($lost?->remote)->toBe($client->remote)
            ->and($client->remote)->not->toBe('');
    });
})->with(Backends::runners());

it('listens and connects on a link-local address with its zone, and reports names without the zone', function (Closure $run): void {
    $probe = @stream_socket_server('tcp://[fe80::1%lo0]:0');

    if ($probe === false) {
        $this->markTestSkipped('no link-local address on lo0');
    }

    fclose($probe);
    $seen = $run(static function (): array {
        $listener = Tcp::listen('fe80::1%lo0', 0);
        $client = Tcp::connect('fe80::1%lo0', (int) $listener->port, timeout: 1);
        $server = $listener->accept(timeout: 1);
        $client->write('zoned');
        $seen = [$server?->read(), str_contains($listener->local, '%'), str_starts_with($listener->local, '[fe80::1]:')];
        $client->close();
        $listener->close();

        return $seen;
    });

    expect($seen)->toBe(['zoned', false, true]);
})->with(Backends::runners());

it('turns off Nagle on each connection it connects', function (Closure $run): void {
    $nodelay = $run(static function (): mixed {
        $listener = Tcp::listen('127.0.0.1', 0);
        $client = Tcp::connect('127.0.0.1', (int) $listener->port, timeout: 1);
        $stream = new ReflectionProperty(Connection::class, 'socket')->getValue($client)->stream;
        $socket = socket_import_stream($stream);
        $nodelay = $socket instanceof Socket ? socket_get_option($socket, SOL_TCP, TCP_NODELAY) : null;
        $client->close();
        $listener->close();

        return $nodelay;
    });

    expect($nodelay)->toBeGreaterThan(0);
})->with(Backends::runners())->skip(!extension_loaded('sockets'), 'needs ext-sockets');
