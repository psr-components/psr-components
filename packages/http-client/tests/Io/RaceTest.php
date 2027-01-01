<?php

declare(strict_types=1);

use PsrComponents\Async\Exceptions\Cancelled;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Paths;
use PsrComponents\Async\Tests\Support\Scripted;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Dns\Testing\FakeResolver;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Connector;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Race;
use PsrComponents\Http\Client\Internal\Io\Resolvers;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Counter;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Pair;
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

it('waits 250 ms for QUIC before it starts TCP', function (): void {
    expect(Race::DELAY)->toBe(0.25);
});

it('returns the QUIC connection when the server answers over UDP and never opens TCP', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[]], []);
    $broken = new Counter();
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('3')
        ->and($pair->tcp->accepted())->toBe(0)
        ->and($broken->count)->toBe(0);
});

it('starts TCP after 250 ms when UDP is silent, returns it and marks the origin broken once', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $broken = new Counter();
    $started = hrtime(true);
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...)));
    $elapsed = (hrtime(true) - $started) / 1e9;
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('2')
        ->and($elapsed)->toBeGreaterThanOrEqual(0.25)->toBeLessThan(1.0)
        ->and($broken->count)->toBe(1)
        ->and($pair->datagrams())->toBeGreaterThan(0);
});

it('does not mark the origin broken when TCP wins while the QUIC server has answered', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[]], [], stallHandshake: true);
    $broken = new Counter();
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('2')
        ->and($broken->count)->toBe(0);
});

it('opens TCP at once and marks the origin broken when nothing listens on the UDP port', function (Closure $path): void {
    $elapsed = [];

    do {
        $pair = Pair::refused(static fn(int $port): array => [[]]);
        $broken = new Counter();
        $started = hrtime(true);
        $connection = $path(static fn(): Connection => Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...))));
        $elapsed[] = (hrtime(true) - $started) / 1e9;
        $protocol = $connection->protocol;
        $connection->close();

        expect($protocol)->toBe('2')
            ->and($broken->count)->toBe(1);
    } while (min($elapsed) >= Race::DELAY && count($elapsed) < 5);

    expect(min($elapsed))->toBeLessThan(Race::DELAY);
})->with(Paths::both());

it('falls back to TCP and marks the origin broken when it rejects the HTTP/3 certificate', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[]], [], trusted: false);
    $broken = new Counter();
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('2')
        ->and($broken->count)->toBe(1);
});

it('negotiates only HTTP/1.1 over the TCP it falls back to when HTTP/2 is off', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Off, new Counter()(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('1.1');
});

it('returns QUIC when it finishes first after TCP started, and closes the TCP attempt', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::noHandshake()]], [], handshakeDelayMs: 400);
    $broken = new Counter();
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 5, Deadline::in(10), Http2::Negotiate, $broken(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('3')
        ->and($pair->tcp->awaitEnd()->accepted())->toBe(1)
        ->and($broken->count)->toBe(0);
});

it('waits for a slow QUIC handshake when TCP is refused, without marking the origin broken', function (): void {
    $server = H3Server::start([], handshakeDelayMs: 400);
    $broken = new Counter();
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($server->uri()), $server->tls(), Resolvers::shared(), 5, Deadline::in(10), Http2::Negotiate, $broken(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('3')
        ->and($broken->count)->toBe(0);
});

it("throws TCP's failure and marks the origin broken when both refuse", function (): void {
    $probe = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('no free TCP port');
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    fclose($probe);
    $broken = new Counter();
    $failure = Tasks::run(static function () use ($port, $broken): ?Failure {
        try {
            Race::connect(new Uri('https://127.0.0.1:' . $port . '/'), Tls::insecure(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->not->toContain('UDP')
        ->and($broken->count)->toBe(1);
});

it("marks the origin broken when QUIC fails after TCP started, and throws TCP's failure when TCP fails too", function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::noHandshake()]], [], trusted: false, handshakeDelayMs: 400);
    $broken = new Counter();
    $failure = Tasks::run(static function () use ($pair, $broken): ?Failure {
        try {
            Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toStartWith("the TLS handshake with 127.0.0.1 did not finish: connectTimeout's 2 seconds ran out. Raise connectTimeout,")
        ->and($broken->count)->toBe(1);
});

it('marks the origin broken when QUIC fails after TCP started, and returns TCP when it connects later', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::handshakeAfter(3_500_000)]], [], trusted: false, handshakeDelayMs: 400);
    $broken = new Counter();
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 5, Deadline::in(10), Http2::Negotiate, $broken(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('2')
        ->and($broken->count)->toBe(1);
});

it("waits for QUIC when TCP is refused, then marks the origin broken and throws TCP's failure when QUIC fails too", function (): void {
    $server = H3Server::start([], trusted: false, handshakeDelayMs: 400);
    $broken = new Counter();
    $started = hrtime(true);
    $failure = Tasks::run(static function () use ($server, $broken): ?Failure {
        try {
            Race::connect(new Uri($server->uri()), $server->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->not->toContain('UDP')
        ->and($elapsed)->toBeGreaterThan(0.4)
        ->and($broken->count)->toBe(1);
});

it("marks the origin broken when UDP stays silent until the caller's own deadline passes", function (float $timeout): void {
    $pair = Pair::silent(static fn(int $port): array => [[Reply::noHandshake()]]);
    $broken = new Counter();
    $failure = Tasks::run(static function () use ($pair, $broken, $timeout): ?Failure {
        try {
            Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in($timeout), Http2::Negotiate, $broken(...));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure)->toBeInstanceOf(Failure::class)
        ->and($broken->count)->toBe(1);
})->with(['before TCP starts' => [0.1], 'after TCP started' => [0.5]]);

it("does not mark the origin broken when the QUIC server answered but the caller's own deadline passed before the handshake finished", function (float $timeout): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::noHandshake()]], [], stallHandshake: true);
    $broken = new Counter();
    $failure = Tasks::run(static function () use ($pair, $broken, $timeout): ?Failure {
        try {
            Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in($timeout), Http2::Negotiate, $broken(...));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure)->toBeInstanceOf(Failure::class)
        ->and($broken->count)->toBe(0);
})->with(['before TCP starts' => [0.1], 'after TCP started' => [0.5]]);

it('asks the resolver once for both attempts of a race', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $dns = new FakeResolver();
    $dns->returns('localhost', ['127.0.0.1']);
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri('https://localhost:' . $pair->port() . '/'), $pair->tls(), $dns, 2, Deadline::in(5), Http2::Negotiate, new Counter()(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect([$dns->resolved(), $protocol, $pair->datagrams() > 0, $pair->tcp->accepted()])->toBe([['localhost'], '2', true, 1]);
});

it('ends a race as Resolve without blaming HTTP/3 when the lookup fails, and sends nothing, though the system resolves that name, localhost, to the port that listens', function (): void {
    $udp = CountingUdp::start();
    $dns = new FakeResolver();
    $dns->fails('localhost', new NameNotFound('localhost'));
    $broken = new Counter();
    $failure = Tasks::run(static function () use ($udp, $dns, $broken): ?Failure {
        try {
            Race::connect(new Uri('https://localhost:' . $udp->port . '/'), new Tls(), $dns, 0.3, Deadline::in(5), Http2::Negotiate, $broken(...));
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect([$failure?->failure, $broken->count, $udp->received(), $dns->resolved()])->toBe([NetworkFailure::Resolve, 0, 0, ['localhost']]);
});

it('gives TCP every address and QUIC the first when the first answers neither', function (Closure $run): void {
    $pair = Pair::start(static fn(int $port): array => [[]], []);
    $dns = new FakeResolver();
    $dns->returns('localhost', ['::1', '127.0.0.1']);
    $connection = $run(static fn(): Connection => Race::connect(new Uri('https://localhost:' . $pair->port() . '/'), $pair->tls(), $dns, 2, Deadline::in(5), Http2::Negotiate, new Counter()(...)));
    $protocol = $connection->protocol;
    $connection->close();

    expect([$protocol, $pair->tcp->accepted(), $pair->h3?->connections(), $dns->resolved()])->toBe(['2', 1, 0, ['localhost']]);
})->with(Scripted::runners(['::1' => Scripted::dead()]));

it('measures the 250 ms head start from when QUIC starts, after a lookup of 0.3 s', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $dns = new SlowResolver(0.3);
    $started = hrtime(true);
    $connection = Tasks::run(static fn(): Connection => Race::connect(new Uri('https://localhost:' . $pair->port() . '/'), $pair->tls(), $dns, 5, Deadline::in(10), Http2::Negotiate, new Counter()(...)));
    $elapsed = (hrtime(true) - $started) / 1e9;
    $protocol = $connection->protocol;
    $connection->close();

    expect([$protocol, $dns->calls, $elapsed >= 0.55])->toBe(['2', 1, true]);
});

it('closes both attempts without marking the origin broken when its caller is cancelled mid-race', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[Reply::noHandshake()]]);
    $broken = new Counter();
    [$thrown, $stopped] = Tasks::run(static function () use ($pair, $broken): array {
        $thrown = null;
        $caller = Tasks::spawn(static function () use ($pair, $broken, &$thrown): void {
            try {
                Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...));
            } catch (Cancelled $cancelled) {
                $thrown = $cancelled;

                throw $cancelled;
            }
        });
        UdpServer::eventually(static fn(): bool => $pair->tcp->accepted() === 1);
        $caller->cancel();
        UdpServer::eventually(static function () use (&$thrown): bool {
            return $thrown instanceof Cancelled;
        });
        $quietSince = hrtime(true);
        UdpServer::eventually(static function () use ($pair, &$quietSince): bool {
            if ($pair->datagrams() > 0) {
                $quietSince = hrtime(true);
            }

            return hrtime(true) - $quietSince >= 250_000_000;
        });
        Task::sleep(1.3);

        return [$thrown, $pair->datagrams()];
    });

    expect($thrown)->toBeInstanceOf(Cancelled::class)
        ->and($stopped)->toBe(0)
        ->and($pair->tcp->awaitEnd()->accepted())->toBe(1)
        ->and($broken->count)->toBe(0);
});

it('cancels both attempts without marking the origin broken when a sibling task fails', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[Reply::noHandshake()]]);
    $broken = new Counter();
    $error = null;

    try {
        Tasks::run(static function () use ($pair, $broken): Connection {
            Tasks::spawn(static function () use ($pair): never {
                UdpServer::eventually(static fn(): bool => $pair->tcp->accepted() === 1);

                throw new RuntimeException('another task failed');
            });

            return Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $broken(...));
        });
    } catch (RuntimeException $caught) {
        $error = $caught;
    }

    expect($error?->getMessage())->toBe('another task failed')
        ->and($pair->tcp->awaitEnd()->accepted())->toBe(1)
        ->and($broken->count)->toBe(0);
});

it('closes the connection that won when its caller is cancelled before the race returns it', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $calls = 0;
    $thrown = Tasks::run(static function () use ($pair, &$calls): ?Cancelled {
        $thrown = null;
        $caller = null;
        $caller = Tasks::spawn(static function () use ($pair, &$calls, &$caller, &$thrown): void {
            $cancel = static function () use (&$calls, &$caller): void {
                ++$calls;
                $caller?->cancel();
            };

            try {
                Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, $cancel);
            } catch (Cancelled $cancelled) {
                $thrown = $cancelled;

                throw $cancelled;
            }
        });
        UdpServer::eventually(static function () use (&$thrown): bool {
            return $thrown instanceof Cancelled;
        });

        return $thrown;
    });

    expect($thrown)->toBeInstanceOf(Cancelled::class)
        ->and($calls)->toBe(1)
        ->and($pair->tcp->awaitEnd()->accepted())->toBe(1);
});

it('fails only its caller when an attempt throws something other than a Failure, and closes the connection that attempt opened', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    [$error, $sibling] = Tasks::run(static function () use ($pair): array {
        $sibling = Tasks::spawn(static function (): string {
            Task::sleep(0.6);

            return 'finished';
        });
        $error = null;

        try {
            Race::connect(new Uri($pair->uri()), $pair->tls(), Resolvers::shared(), 2, Deadline::in(5), Http2::Negotiate, static fn(): never => throw new LogicException('the Alt-Svc cache broke'));
        } catch (LogicException $caught) {
            $error = $caught;
        }

        return [$error, $sibling->await()];
    });

    expect($error?->getMessage())->toBe('the Alt-Svc cache broke')
        ->and($sibling)->toBe('finished')
        ->and($pair->tcp->awaitEnd()->accepted())->toBe(1);
});

it('does not mark the origin broken when its lookup leaves QUIC no time to dial: no datagram leaves and the race fails as Connect', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[Reply::noHandshake()]]);
    $broken = new Counter();
    $deadline = Deadline::in(0.05);
    $resolver = new class ($deadline) implements ResolverInterface {
        public function __construct(private readonly Deadline $deadline) {}

        #[Override]
        public function resolve(string $name): array
        {
            while (!$this->deadline->passed()) {
            }

            return ['127.0.0.1'];
        }

        #[Override]
        public function query(string $name, int $type): array
        {
            return [];
        }
    };
    $outcome = Tasks::run(static function () use ($pair, $broken, $resolver, $deadline): Connection|Failure {
        try {
            return Race::connect(new Uri('https://localhost:' . $pair->port() . '/'), $pair->tls(), $resolver, 5, $deadline, Http2::Negotiate, $broken(...));
        } catch (Failure $failure) {
            return $failure;
        }
    });

    expect($outcome instanceof Failure ? $outcome->failure : $outcome)->toBe(NetworkFailure::Connect)
        ->and([$broken->count, $pair->datagrams()])->toBe([0, 0]);
});

it("says the request's timeout ended a QUIC handshake when the request's deadline was nearer than connectTimeout", function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $failure = Tasks::run(static function () use ($pair): ?Failure {
        try {
            Connector::quic(new Uri($pair->uri()), $pair->tls(), new FakeResolver(), 5, Deadline::in(0.2))->close();

            return null;
        } catch (Failure $caught) {
            return $caught;
        }
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toMatch('/^the QUIC handshake with 127\.0\.0\.1:' . $pair->port() . " did not finish: the request's timeout ran out, with \\d+(\\.\\d+)? seconds of it left for this step\\. Raise the request's timeout, or check that the server accepts HTTP\\/3 on UDP port " . $pair->port() . '/')
        ->not->toContain('connectTimeout');
});

it('says how much of connectTimeout the lookup left when a QUIC handshake runs out of connectTimeout after a slow lookup', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $failure = Tasks::run(static function () use ($pair): ?Failure {
        try {
            Connector::quic(new Uri('https://localhost:' . $pair->port() . '/'), $pair->tls(), new SlowResolver(0.2), 1, Deadline::in(10))->close();

            return null;
        } catch (Failure $caught) {
            return $caught;
        }
    });

    $read = preg_match("/^the QUIC handshake with localhost:\\d+ \\(127\\.0\\.0\\.1\\) did not finish: connectTimeout's 1 seconds ran out, and the lookup used (\\d+(?:\\.\\d+)?) seconds of them\\. Raise connectTimeout, or check that the server accepts HTTP\\/3 on UDP port \\d+/", (string) $failure?->getMessage(), $used);

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and([$read, (float) ($used[1] ?? 0) > 0])->toBe([1, true], (string) $failure?->getMessage());
});
