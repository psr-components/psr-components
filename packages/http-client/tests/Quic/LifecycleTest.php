<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathChallenge;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\PathResponse;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\InitialSecrets;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Quic\Link;
use PsrComponents\Http\Client\Tests\Support\Quic\Pump;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use Random\Engine\Mt19937;
use Random\Randomizer;

it('keeps a transfer intact across a key update the server initiates', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes(21, 1 << 19));
    $updated = false;

    expect($link->run(static function () use ($pump, $server, &$updated): bool {
        if (!$updated && \strlen($server->streams()->data[0] ?? '') >= 1 << 17) {
            $server->updateKeys();
            $updated = true;
        }

        return $pump->step();
    }, 60_000 * Link::MS))->toBeTrue()
        ->and($updated)->toBeTrue()
        ->and($pump->received === $pump->payload)->toBeTrue()
        ->and($server->streams()->data[0] === $pump->payload)->toBeTrue()
        ->and($server->keys()->received)->toContain(false)->toContain(true)
        ->and(end($server->keys()->received))->toBeTrue()
        ->and($server->keys()->responses)->toBe(0)
        ->and($client->failure())->toBeNull();
});

it('keeps a transfer intact across the key updates it initiates', function (): void {
    $client = TestServer::core(keyUpdateAfter: 100);
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes(22, 1 << 20));

    expect($link->run($pump->step(...), 60_000 * Link::MS))->toBeTrue()
        ->and($pump->received === $pump->payload)->toBeTrue()
        ->and($server->streams()->data[0] === $pump->payload)->toBeTrue()
        ->and($server->keys()->responses)->toBeGreaterThanOrEqual(5)
        ->and($client->failure())->toBeNull();
});

it('never initiates a key update before the handshake is confirmed', function (): void {
    $client = TestServer::core(keyUpdateAfter: 1);
    $server = new TestServer();
    $server->confirm = false;
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes(23, 1 << 16));

    expect($link->run($pump->step(...), 10_000 * Link::MS))->toBeTrue()
        ->and($pump->received === $pump->payload)->toBeTrue()
        ->and($server->keys()->received)->not->toContain(true)
        ->and($server->keys()->responses)->toBe(0);
});

it('opens a reordered packet from before a key update only within 3 × PTO of the update', function (int $offset, bool $expired, array $expected): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $held = $server->seal([new PathChallenge('held-pkt')]);
    $server->updateKeys();
    $server->send('Application', new Ping(), $link->now);
    $link->run(static fn(): bool => false, $link->now + 100 * Link::MS);
    $quiet = $link->now;
    $discard = (int) $client->timer();

    expect($discard - $quiet)->toBeGreaterThan(0)->toBeLessThan(3_000 * Link::MS);

    if ($expired) {
        $link->run(static fn(): bool => false, $discard + $offset);
    }

    $link->now = $discard + $offset;
    $client->receive($held, $link->now);
    $link->run(static fn(): bool => false, $link->now + 1_000 * Link::MS);

    expect(array_map(static fn(PathResponse $frame): string => $frame->data, $server->streams()->received(PathResponse::class)))->toBe($expected)
        ->and($client->failure())->toBeNull();
})->with([
    'just before the old keys are discarded' => [-1, true, ['held-pkt']],
    'just after' => [Link::MS, true, []],
    'just after, with no expire() call in between' => [Link::MS, false, []],
]);

it('updates its keys again only after the server acknowledges a packet sent with the current ones', function (): void {
    $client = TestServer::core(keyUpdateAfter: 1);
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $link->run(static fn(): bool => false, $link->now + 100 * Link::MS);
    $id = (int) $client->openBidirectional();
    $seen = count($server->keys()->received);

    foreach (['one', 'two', 'three'] as $chunk) {
        $client->write($id, $chunk, false);
        $server->receive((string) $client->transmit($link->now), $link->now);
    }

    $burst = array_slice($server->keys()->received, $seen);
    $client->write($id, 'four', true);
    $link->run(static fn(): bool => false, $link->now + 100 * Link::MS);

    expect($burst)->toHaveCount(3)
        ->and(array_unique($burst))->toHaveCount(1)
        ->and(array_slice($server->keys()->received, $seen + 3))->toContain(!$burst[0])
        ->and($server->streams()->data[$id] ?? '')->toBe('onetwothreefour');
});

it('follows a server whose first 1-RTT packet is already in key phase 1', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->app !== null, 1_000 * Link::MS);
    $server->updateKeys();

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS))->toBeTrue();

    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes(24, 1 << 16));

    expect($link->run($pump->step(...), $link->now + 10_000 * Link::MS))->toBeTrue()
        ->and($pump->received === $pump->payload)->toBeTrue()
        ->and(end($server->keys()->received))->toBeTrue()
        ->and($client->failure())->toBeNull();
});

it('follows a second server key update once it has acknowledged the first', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);

    foreach ([true, false] as $phase) {
        $server->updateKeys();
        $server->send('Application', new Ping(), $link->now);
        $link->run(static fn(): bool => false, $link->now + 100 * Link::MS);

        expect(end($server->keys()->received))->toBe($phase);
    }

    expect($client->failure())->toBeNull();
});

it('closes with KEY_UPDATE_ERROR when the server updates its keys twice without waiting for an acknowledgement', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->updateKeys();
    $server->send('Application', new Ping(), $link->now);
    $server->updateKeys();
    $server->send('Application', new Ping(), $link->now);

    expect($link->run(static fn(): bool => $server->close !== null, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(TransportError::KeyUpdateError->value)
        ->and($server->close?->application)->toBeFalse()
        ->and($server->closeSpace)->toBe('Application')
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toContain('KEY_UPDATE_ERROR (0xe)');
});

it('closes silently once the agreed idle timeout passes without a packet from the server', function (?int $local, int $peer, int $seconds): void {
    $client = TestServer::core(local: $local === null ? null : TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['maxIdleTimeout' => $local]));
    $server = new TestServer(parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['maxIdleTimeout' => $peer]));
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->silent = true;
    $silent = $link->now;

    expect($link->run(static fn(): bool => $client->failure() !== null, $link->now + 600_000 * Link::MS))->toBeTrue()
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Timeout)
        ->and($client->failure()?->getMessage())->toContain(sprintf('the server sent nothing for %d seconds', $seconds))
        ->and($link->now - $silent)->toBeGreaterThan(($seconds * 1_000 - 50) * Link::MS)->toBeLessThanOrEqual($seconds * 1_000 * Link::MS)
        ->and($client->transmit($link->now))->toBeNull()
        ->and($client->timer())->toBeNull();
})->with([
    'the server\'s shorter timeout' => [null, 5_000, 5],
    'our shorter timeout' => [null, 60_000, 30],
    'the server sending none' => [null, 0, 30],
    'this client sending none' => [0, 10_000, 10],
]);

it('stays open however long the server is silent when neither side sets a usable idle timeout', function (int $peer): void {
    $client = TestServer::core(local: TestServer::with(TransportParameters::client(TestServer::CLIENT_SCID), ['maxIdleTimeout' => 0]));
    $server = new TestServer(parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['maxIdleTimeout' => $peer]));
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->silent = true;

    expect($link->run(static fn(): bool => $client->failure() !== null, $link->now + 600_000 * Link::MS))->toBeFalse()
        ->and($client->failure())->toBeNull();

    $client->expire($link->now + 600_000 * Link::MS);

    expect($client->failure())->toBeNull();
})->with([
    'both zero' => [0],
    'the server at the varint maximum' => [(1 << 62) - 1],
]);

it('waits at least 3 × PTO before an idle close', function (): void {
    $client = TestServer::core();
    $server = new TestServer(parameters: static fn(TransportParameters $parameters): TransportParameters => TestServer::with($parameters, ['maxIdleTimeout' => 1]));
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->silent = true;
    $silent = $link->now;

    expect($link->run(static fn(): bool => $client->failure() !== null, $link->now + 600_000 * Link::MS))->toBeTrue()
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Timeout)
        ->and($client->failure()?->getMessage())->toMatch('/the server sent nothing for 0\.\d+ seconds/')
        ->and($link->now - $silent)->toBeGreaterThan(100 * Link::MS)->toBeLessThan(2_000 * Link::MS);
});

it('fails as Connect when the server never replies', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->silent = true;
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $client->failure() !== null, 600_000 * Link::MS))->toBeTrue()
        ->and($link->now)->toBe(30_000 * Link::MS)
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Connect)
        ->and($client->failure()?->getMessage())->toContain('did not reply within 30 seconds');
});

it('fires the idle close once when expire() comes ten minutes late', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $id = (int) $client->openBidirectional();
    $client->write($id, str_repeat('x', 50_000), false);
    $sent = 0;

    while ($client->transmit($link->now) !== null) {
        ++$sent;
    }

    $late = $link->now + 600_000 * Link::MS;
    $timer = (int) $client->timer();
    $client->expire($late);
    $failure = $client->failure();

    expect($sent)->toBeGreaterThan(0)
        ->and($timer)->toBeLessThan($late)
        ->and($failure?->failure)->toBe(NetworkFailure::Timeout)
        ->and($failure?->getMessage())->toContain('the server sent nothing for 30 seconds')
        ->and($client->transmit($late))->toBeNull()
        ->and($client->timer())->toBeNull();

    $client->receive($server->seal([new Ping()]), $late);
    $client->expire($late + 600_000 * Link::MS);
    $client->expire(PHP_INT_MAX);

    expect($client->failure())->toBe($failure)
        ->and($client->transmit(PHP_INT_MAX))->toBeNull()
        ->and(static fn() => $client->write($id, 'more', false))->toThrow(Failure::class, $failure?->getMessage() ?? '');
});

it('enforces the idle timeout on the first call after it passes, before acting on anything', function (bool $receive): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $late = $link->now + 31_000 * Link::MS;
    $id = (int) $client->openBidirectional();
    $client->write($id, 'late', true);

    if ($receive) {
        $client->receive($server->seal([new Ping()]), $late);
    } else {
        expect($client->transmit($late))->toBeNull();
    }

    expect($client->failure()?->failure)->toBe(NetworkFailure::Timeout)
        ->and($client->transmit($late))->toBeNull();
})->with([
    'a datagram arrives' => [true],
    'the application sends' => [false],
]);

it('closes with a CONNECTION_CLOSE the server sees with our code and reason', function (bool $established, bool $application, int $code, string $reason, string $space): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);

    if ($established) {
        $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    }

    $client->close(0x101, 'done with it');

    expect($link->run(static fn(): bool => $server->close !== null, $link->now + 1_000 * Link::MS))->toBeTrue()
        ->and($server->close?->application)->toBe($application)
        ->and($server->close?->code)->toBe($code)
        ->and($server->close?->reason)->toBe($reason)
        ->and($server->closeSpace)->toBe($space)
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toContain('application error 0x101')->toContain('done with it')
        ->and(static fn() => $client->openBidirectional())->toThrow(Failure::class);

    $client->close(0x102, 'again');

    expect($client->failure()?->getMessage())->toContain('0x101');
})->with([
    'after the handshake' => [true, true, 0x101, 'done with it', 'Application'],
    'before the handshake' => [false, false, TransportError::ApplicationError->value, '', 'Initial'],
]);

it('answers packets while closing with at most one CONNECTION_CLOSE per datagram and per 10 ms, then goes quiet', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $now = $link->now;
    $client->close(0x101, 'done');
    $first = (string) $client->transmit($now);

    expect($first)->not->toBe('')
        ->and($client->transmit($now))->toBeNull();

    $ping = static fn(): string => $server->seal([new Ping()]);
    $client->receive($ping(), $now + 5 * Link::MS);

    expect($client->transmit($now + 5 * Link::MS))->toBeNull();

    $client->receive($ping(), $now + 10 * Link::MS);
    $client->receive($ping(), $now + 11 * Link::MS);
    $again = (string) $client->transmit($now + 11 * Link::MS);

    expect($again)->not->toBe('')
        ->and($client->transmit($now + 11 * Link::MS))->toBeNull();

    $client->receive('not for this connection', $now + 30 * Link::MS);

    expect($client->transmit($now + 30 * Link::MS))->toBeNull();

    $server->receive($again, $now + 20 * Link::MS);
    $end = (int) $client->timer();

    expect($server->close?->code)->toBe(0x101)
        ->and($server->close?->reason)->toBe('done')
        ->and($end - $now)->toBeGreaterThan(30 * Link::MS)->toBeLessThan(5_000 * Link::MS);

    $client->receive($ping(), $end - 1);

    expect($client->transmit($end - 1))->not->toBeNull();

    $client->expire($end);
    $client->receive($ping(), $end + 20 * Link::MS);

    expect($client->transmit($end + 20 * Link::MS))->toBeNull()
        ->and($client->timer())->toBeNull();
});

it('resends its CONNECTION_CLOSE after a protocol error when the server keeps sending', function (): void {
    $client = TestServer::core();
    $server = new TestServer(initialToken: 'not allowed');
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 1_000 * Link::MS))->toBeTrue();

    $closes = count($link->sent['up']);
    $client->receive((string) $link->sent['down'][0], $link->now + 20 * Link::MS);

    expect($client->transmit($link->now + 20 * Link::MS))->not->toBeNull()
        ->and($client->failure()?->getMessage())->toContain('PROTOCOL_VIOLATION (0xa)')
        ->and($closes)->toBeGreaterThan(0);
});

it('drains after the server closes the connection and surfaces its code and reason', function (ConnectionClose $frame, string $code, string $reason): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->shutdown($frame, $link->now);

    expect($link->run(static fn(): bool => $client->failure() !== null, $link->now + 1_000 * Link::MS))->toBeTrue();

    $failure = $client->failure();
    $sent = count($link->sent['up']);

    expect($failure?->failure)->toBe(NetworkFailure::Closed)
        ->and($failure?->getMessage())->toContain('the server closed the QUIC connection with ' . $code)->toContain($reason)
        ->and($client->timer())->toBeNull();

    $client->receive($server->seal([new Ping()]), $link->now);
    $client->expire($link->now + 60_000 * Link::MS);

    expect($client->transmit($link->now))->toBeNull()
        ->and(count($link->sent['up']))->toBe($sent)
        ->and($client->failure())->toBe($failure)
        ->and(static fn() => $client->read(3))->toThrow(Failure::class, $failure?->getMessage() ?? '')
        ->and(static fn() => $client->write(0, 'x', false))->toThrow(Failure::class, $failure?->getMessage() ?? '');
})->with([
    'an application error' => [new ConnectionClose(true, 0x10c, 0, 'going away'), 'application error 0x10c', 'going away'],
    'a transport error' => [new ConnectionClose(false, 0x0a, 0x08, 'bad stream'), 'PROTOCOL_VIOLATION (0xa)', 'bad stream'],
    'a TLS alert' => [new ConnectionClose(false, 0x128, 0x06, 'handshake failure'), 'CRYPTO_ERROR (0x128)', 'handshake failure'],
    'an unknown transport error' => [new ConnectionClose(false, 0x5a, 0, ''), 'an unknown transport error (0x5a)', 'no reason given'],
    'a reason with control characters' => [new ConnectionClose(false, 0x00, 0, "bye\r\nnow"), 'NO_ERROR (0x0)', 'bye\\r\\nnow'],
]);

it('drains on a CONNECTION_CLOSE in a Handshake packet that arrived before its keys', function (): void {
    $client = TestServer::core();
    $server = new TestServer(handshakeFirst: true, extras: ['Handshake' => [new ConnectionClose(false, 0x0a, 0, 'refused early')]]);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $client->failure() !== null, 1_000 * Link::MS))->toBeTrue()
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toContain('PROTOCOL_VIOLATION (0xa): refused early')
        ->and($client->timer())->toBeNull()
        ->and($client->transmit($link->now))->toBeNull();
});

it('closes on a stateless reset carrying the token the server issued', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $sent = count($link->sent['up']);
    $client->receive(TestServer::statelessReset(), $link->now);

    expect($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toContain('the server reset the connection')
        ->and($client->transmit($link->now))->toBeNull()
        ->and($client->timer())->toBeNull()
        ->and(count($link->sent['up']))->toBe($sent);
});

it('times out 30 seconds after the last packet it processed, however often that packet is replayed', function (bool $replay, int $seconds, bool $open): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $recorded = $server->seal([new Ping()]);
    $client->receive($recorded, $link->now);
    $elapsed = 0;

    while ($elapsed < 300 && $client->failure() === null) {
        $elapsed += 15;
        $now = $link->now + $elapsed * 1_000 * Link::MS;
        $client->receive($replay ? $recorded : $server->seal([new Ping()]), $now);
        $client->expire($now);

        while ($client->transmit($now) !== null) {
        }
    }

    expect($elapsed)->toBe($seconds)
        ->and($client->failure() === null)->toBe($open)
        ->and($client->failure()?->getMessage() ?? 'the server sent nothing for 30 seconds')->toContain('the server sent nothing for 30 seconds');
})->with([
    'the same packet every 15 seconds' => [true, 30, false],
    'a new packet every 15 seconds' => [false, 300, true],
]);

it('still gives up at the second retransmission timeout when a packet it already processed arrives after an ICMP error', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $recorded = $server->seal([new Ping()]);
    $client->receive($recorded, $link->now);
    $client->write((int) $client->openBidirectional(), 'anyone there?', true);
    $server->silent = true;
    $client->unreachable();
    $client->receive($recorded, $link->now);

    expect($link->run(static fn(): bool => $client->failure() !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toStartWith('the network reported the server unreachable over UDP');
});

it('lets an Initial with another source connection ID, sent after the server\'s first, neither restart the idle timer nor clear an ICMP error', function (bool $unreachable, string $message): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 0);

    while (($datagram = $server->transmit(0)) !== null) {
        foreach (Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)) as $packet) {
            if ((Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Initial) {
                $client->receive($packet, 0);
            }
        }
    }

    $answered = $client->answered();
    $foreign = Packets::seal(PacketType::Initial, TestServer::CLIENT_SCID, TestServer::FOREIGN_DCID, '', 40, -1, "\x01" . str_repeat("\x00", 40), InitialSecrets::for(TestServer::CLIENT_DCID)[1]);

    if ($unreachable) {
        $client->unreachable();
    }

    $client->receive($foreign, 15_000 * Link::MS);
    $now = $unreachable ? 15_000 * Link::MS : 30_000 * Link::MS;

    for ($step = 0; $step < 20 && $client->failure() === null; ++$step) {
        $client->expire($now);

        while ($client->transmit($now) !== null) {
        }

        $now = $unreachable ? (int) ($client->timer() ?? $now) : $now;
    }

    expect($answered)->toBeTrue()
        ->and($client->failure()?->getMessage() ?? 'still open')->toContain($message)
        ->and($now)->toBeLessThanOrEqual(30_000 * Link::MS);
})->with([
    'the idle timer' => [false, 'for 30 seconds'],
    'an ICMP error' => [true, 'the server answered over UDP, then the network reported it unreachable'],
]);

it('fails as Closed only at the second retransmission timeout after an ICMP error when nothing arrives from the server', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $client->write((int) $client->openBidirectional(), 'anyone there?', true);
    $server->silent = true;
    $client->unreachable();
    $sent = count($link->sent['up']);

    expect($link->run(static fn(): bool => $client->failure() !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toStartWith('the network reported the server unreachable over UDP')
        ->and(count($link->sent['up']) - $sent)->toBeGreaterThanOrEqual(2)
        ->and($client->transmit($link->now))->toBeNull()
        ->and($client->timer())->toBeNull();
});

it('drops a datagram that only looks like a stateless reset', function (string $datagram): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $client->receive($datagram, $link->now);

    expect($client->failure())->toBeNull()
        ->and($client->transmit($link->now))->toBeNull();
})->with([
    'another token' => [TestServer::statelessReset('another token 01')],
    'the token in a datagram too short to be a reset' => [TestServer::statelessReset(length: 20)],
]);

it('never closes an established connection for 1,000 random, forged or corrupted datagrams', function (int $seed): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $random = new Randomizer(new Mt19937($seed));

    for ($index = 0; $index < 1_000; ++$index) {
        $size = $random->getInt(1, 1_500);
        $bytes = $random->getBytes($size);
        $datagram = match ($index % 4) {
            0 => $bytes,
            1 => substr(\chr(0x40 | (\ord($bytes[0]) & 0x3f)) . TestServer::CLIENT_SCID . $bytes, 0, max($size, 1)),
            2 => substr("\xe0\x00\x00\x00\x01\x08" . TestServer::CLIENT_SCID . "\x08" . TestServer::SCID . $bytes, 0, max($size, 1)),
            default => (static function () use ($server, $random): string {
                $packet = $server->seal([new Ping()]);
                $at = $random->getInt(0, \strlen($packet) - 1);

                return substr_replace($packet, \chr(\ord($packet[$at]) ^ $random->getInt(1, 255)), $at, 1);
            })(),
        };
        $client->receive($datagram, $link->now);
    }

    $pump = new Pump($client, (int) $client->openBidirectional(), Pump::bytes($seed, 10_000));

    expect($client->failure())->toBeNull()
        ->and($link->run($pump->step(...), $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($pump->received === $pump->payload)->toBeTrue();
})->with([1, 2, 3]);
