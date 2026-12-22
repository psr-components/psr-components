<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Internal\Io\Connection;
use PsrComponents\Http\Client\Internal\Io\Deadline;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Io\Loop;
use PsrComponents\Http\Client\Internal\Io\Race;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Http3\H3Server;
use PsrComponents\Http\Client\Tests\Support\Pair;
use PsrComponents\Http\Client\Tests\Support\Reply;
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
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $connection = $loop->run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('3')
        ->and($pair->tcp->accepted())->toBe(0)
        ->and($broken)->toBe(0)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it('starts TCP after 250 ms when UDP is silent, returns it and marks the origin broken once', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $started = hrtime(true);
    $connection = $loop->run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark));
    $elapsed = (hrtime(true) - $started) / 1e9;
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('2')
        ->and($elapsed)->toBeGreaterThanOrEqual(0.25)->toBeLessThan(1.0)
        ->and($broken)->toBe(1)
        ->and($pair->datagrams())->toBeGreaterThan(0)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it('opens TCP at once and marks the origin broken when nothing listens on the UDP port', function (): void {
    $pair = Pair::refused(static fn(int $port): array => [[]]);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $started = hrtime(true);
    $connection = $loop->run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark));
    $elapsed = (hrtime(true) - $started) / 1e9;
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('2')
        ->and($elapsed)->toBeLessThan(0.25)
        ->and($broken)->toBe(1)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it('falls back to TCP and marks the origin broken when it rejects the HTTP/3 certificate', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[]], [], trusted: false);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $connection = $loop->run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('2')
        ->and($broken)->toBe(1)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it('negotiates only HTTP/1.1 over the TCP it falls back to when HTTP/2 is off', function (): void {
    $pair = Pair::silent(static fn(int $port): array => [[]]);
    $loop = new Loop();
    $connection = $loop->run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), 2, Deadline::in(5), Http2::Off, static function (): void {}));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('1.1');
});

it('returns QUIC when it finishes first after TCP started, and closes the TCP attempt', function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::noHandshake()]], [], handshakeDelayMs: 400);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $connection = $loop->run(static fn(): Connection => Race::connect(new Uri($pair->uri()), $pair->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('3')
        ->and($pair->tcp->awaitEnd()->accepted())->toBe(1)
        ->and($broken)->toBe(0)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it('waits for a slow QUIC handshake when TCP is refused, without marking the origin broken', function (): void {
    $server = H3Server::start([], handshakeDelayMs: 400);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $connection = $loop->run(static fn(): Connection => Race::connect(new Uri($server->uri()), $server->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark));
    $protocol = $connection->protocol;
    $connection->close();

    expect($protocol)->toBe('3')
        ->and($broken)->toBe(0)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it("throws TCP's failure and marks the origin broken when both refuse", function (): void {
    $probe = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('no free TCP port');
    $name = (string) stream_socket_get_name($probe, false);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    fclose($probe);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $failure = $loop->run(static function () use ($port, $mark): ?Failure {
        try {
            Race::connect(new Uri('https://127.0.0.1:' . $port . '/'), Tls::insecure(), 2, Deadline::in(5), Http2::Negotiate, $mark);
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->not->toContain('UDP')
        ->and($broken)->toBe(1)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it("marks the origin broken when QUIC fails after TCP started, and throws TCP's failure when TCP fails too", function (): void {
    $pair = Pair::start(static fn(int $port): array => [[Reply::noHandshake()]], [], trusted: false, handshakeDelayMs: 400);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $failure = $loop->run(static function () use ($pair, $mark): ?Failure {
        try {
            Race::connect(new Uri($pair->uri()), $pair->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark);
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });

    expect($failure?->failure)->toBe(NetworkFailure::Tls)
        ->and($failure?->getMessage())->toBe('the TLS handshake did not finish within 2 seconds')
        ->and($broken)->toBe(1)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});

it("waits for QUIC when TCP is refused, then marks the origin broken and throws TCP's failure when QUIC fails too", function (): void {
    $server = H3Server::start([], trusted: false, handshakeDelayMs: 400);
    $loop = new Loop();
    $broken = 0;
    $mark = static function () use (&$broken): void {
        ++$broken;
    };
    $started = hrtime(true);
    $failure = $loop->run(static function () use ($server, $mark): ?Failure {
        try {
            Race::connect(new Uri($server->uri()), $server->tls(), 2, Deadline::in(5), Http2::Negotiate, $mark);
        } catch (Failure $caught) {
            return $caught;
        }

        return null;
    });
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->not->toContain('UDP')
        ->and($elapsed)->toBeGreaterThan(0.4)
        ->and($broken)->toBe(1)
        ->and($loop->run(static fn(): int => 1))->toBe(1);
});
