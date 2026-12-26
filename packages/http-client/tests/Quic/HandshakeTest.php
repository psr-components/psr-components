<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\Quic\Failures;
use PsrComponents\Http\Client\Internal\Quic\Php\Assembler;
use PsrComponents\Http\Client\Internal\Quic\Php\FrameCodec;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ack;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Crypto;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\HandshakeDone;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Padding;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\RetireConnectionId;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Stream;
use PsrComponents\Http\Client\Internal\Quic\Php\InitialSecrets;
use PsrComponents\Http\Client\Internal\Quic\Php\NewReno;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketSpace;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\Recovery;
use PsrComponents\Http\Client\Internal\Quic\Php\Rtt;
use PsrComponents\Http\Client\Internal\Quic\Php\Space;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportParameters;
use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Quic\LateInitials;
use PsrComponents\Http\Client\Tests\Support\Quic\Link;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;
use PsrComponents\Http\Client\Tests\Support\Tls13Server;
use PsrComponents\Http\Client\Tls;

it('completes a handshake with each cipher suite', function (CipherSuite $suite): void {
    $client = TestServer::core();
    $server = new TestServer(new Tls13Server(suite: $suite));
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked && $server->oneRttReceived > 0, 5_000 * Link::MS))->toBeTrue()
        ->and($client->failure())->toBeNull()
        ->and($client->established())->toBeTrue()
        ->and($client->alpn())->toBe('h3')
        ->and($client->peer()?->originalDestinationConnectionId)->toBe(TestServer::CLIENT_DCID)
        ->and($client->peer()?->initialSourceConnectionId)->toBe(TestServer::SCID)
        ->and($client->peer()?->retrySourceConnectionId)->toBeNull()
        ->and($client->peer()?->statelessResetToken)->toBe(TestServer::RESET_TOKEN)
        ->and($client->peer()?->maxAckDelay)->toBe(20)
        ->and($server->complete)->toBeTrue()
        ->and($server->retransmissions)->toBe(0)
        ->and($server->duplicateCrypto)->toBe(0)
        ->and($link->now)->toBeLessThan(200 * Link::MS);
})->with([
    'TLS_AES_128_GCM_SHA256' => [CipherSuite::Aes128GcmSha256],
    'TLS_AES_256_GCM_SHA384' => [CipherSuite::Aes256GcmSha384],
    'TLS_CHACHA20_POLY1305_SHA256' => [CipherSuite::ChaCha20Poly1305Sha256],
]);

it('pads every datagram that carries an Initial to 1200 bytes', function (TestServer $server, array $impairments): void {
    $client = TestServer::core();
    $link = new Link($client, $server, 7, 10 * Link::MS, $impairments, $impairments);

    expect($link->run(static fn(): bool => $client->established() && $server->handshakeDoneAcked, 10_000 * Link::MS))->toBeTrue();

    $initials = array_values(array_filter($link->sent['up'], Link::carriesInitial(...)));

    expect(count($initials))->toBeGreaterThanOrEqual(2)
        ->and(array_unique(array_map(strlen(...), $initials)))->toBe([1_200])
        ->and(max(array_map(strlen(...), $link->sent['up'])))->toBeLessThanOrEqual(1_200);
})->with([
    'a plain handshake' => [fn(): TestServer => new TestServer(), []],
    'a handshake after a Retry' => [fn(): TestServer => new TestServer(retry: 'valid'), []],
    'a handshake under 30% loss' => [fn(): TestServer => new TestServer(), ['loss' => 0.3]],
]);

it('stops sending Initial packets once it sends a Handshake packet and Handshake packets once the handshake is confirmed', function (): void {
    $client = TestServer::core();
    $server = new TestServer(lateInitialPing: true);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue();

    $confirmedAt = count($link->sent['up']);
    $link->run(static fn(): bool => false, $link->now + 3_000 * Link::MS);
    $types = array_map(static fn(string $datagram): array => array_map(static fn(string $packet): ?PacketType => Packets::peek($packet, 8)[0] ?? null, Packets::split($datagram, 8)), $link->sent['up']);
    $firstHandshake = null;

    foreach ($types as $index => $packets) {
        if (in_array(PacketType::Handshake, $packets, true)) {
            $firstHandshake ??= $index;
        }
    }

    expect($firstHandshake)->not->toBeNull();

    foreach ($types as $index => $packets) {
        if ($index > $firstHandshake) {
            expect($packets)->not->toContain(PacketType::Initial);
        }

        if ($index >= $confirmedAt - 1) {
            expect($packets)->not->toContain(PacketType::Handshake);
        }
    }
});

it('completes when the server coalesces Initial, Handshake and 1-RTT in one datagram', function (): void {
    $client = TestServer::core();
    $server = new TestServer(datagramSize: 4_000, halfRtt: true);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked && in_array(0, $server->acked['Application'], true), 5_000 * Link::MS))->toBeTrue()
        ->and($server->datagramTypes[0])->toBe(['Initial', 'Handshake', 'Application'])
        ->and($client->established())->toBeTrue()
        ->and($server->retransmissions)->toBe(0)
        ->and($server->duplicateCrypto)->toBe(0);
});

it("completes when the server's Handshake packets arrive before its Initial", function (int $packets, bool $halfRtt): void {
    $client = TestServer::core();
    $server = new TestServer(handshakeFirst: true, handshakePackets: $packets, halfRtt: $halfRtt);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked && (!$halfRtt || in_array(0, $server->acked['Application'], true)), 5_000 * Link::MS))->toBeTrue()
        ->and($server->datagramTypes[0])->not->toContain('Initial')
        ->and($server->datagramTypes)->toContain(['Initial'])
        ->and($client->established())->toBeTrue()
        ->and($server->retransmissions)->toBe(0)
        ->and($server->duplicateCrypto)->toBe(0)
        ->and($link->now)->toBeLessThan(200 * Link::MS);
})->with([
    'coalesced, with a 1-RTT packet' => [0, true],
    'in 8 Handshake packets, the buffer limit' => [PacketSpace::MAX_PENDING, false],
]);

it('reassembles Handshake packets that arrive before the Initial and in reverse order', function (): void {
    $client = TestServer::core();
    $server = new TestServer(handshakeFirst: true, handshakePackets: 4, reverse: true);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue()
        ->and($client->established())->toBeTrue()
        ->and($server->retransmissions)->toBe(0)
        ->and($server->duplicateCrypto)->toBe(0);
});

it('leaves an ACK that does not fit for the next datagram', function (): void {
    $cc = new NewReno();
    $recovery = new Recovery(new Rtt(), $cc, 25 * Link::MS);
    $assembler = new Assembler($recovery, $cc, 3, 25 * Link::MS);
    $initial = new PacketSpace(Space::Initial);
    $handshake = new PacketSpace(Space::Handshake);
    [$client, $server] = InitialSecrets::for(TestServer::CLIENT_DCID);
    $initial->install($server, $client);
    $handshake->install($server, $client);
    $initial->sendCrypto(str_repeat('c', 3_000));
    $handshake->acks->received(0, true, 0);

    $first = $assembler->datagram([$initial, $handshake], TestServer::SCID, TestServer::CLIENT_SCID, '', 0, static fn(): null => null);
    $second = $assembler->datagram([$initial, $handshake], TestServer::SCID, TestServer::CLIENT_SCID, '', 0, static fn(): null => null);
    $third = $assembler->datagram([$initial, $handshake], TestServer::SCID, TestServer::CLIENT_SCID, '', 0, static fn(): null => null);

    expect(strlen((string) $first))->toBe(1_200)
        ->and(strlen((string) $second))->toBe(1_200)
        ->and(strlen((string) $third))->toBe(1_200)
        ->and(array_map(static fn(?string $datagram): int => count(Packets::split((string) $datagram, 8)), [$first, $second, $third]))->toBe([1, 1, 2])
        ->and($assembler->datagram([$initial, $handshake], TestServer::SCID, TestServer::CLIENT_SCID, '', 0, static fn(): null => null))->toBeNull();
});

it('answers a packet that elicited no ACK with a PING and an ACK while an earlier ACK is unconfirmed, once between probes and in the Initial and Handshake spaces only', function (Space $kind, array $sent): void {
    $cc = new NewReno();
    $assembler = new Assembler(new Recovery(new Rtt(), $cc, 25 * Link::MS), $cc, 3, 25 * Link::MS);
    $space = new PacketSpace($kind);
    [$client, $server] = InitialSecrets::for(TestServer::CLIENT_DCID);
    $space->install($server, $client);
    $frames = static function (int $now) use ($assembler, $space, $client): array {
        $datagram = $assembler->datagram([$space], TestServer::SCID, TestServer::CLIENT_SCID, '', $now, static fn(): null => null);
        $packet = $datagram === null ? null : Packets::open($datagram, $client, -1, 8);

        if ($packet === null) {
            return [];
        }

        return array_values(array_unique(array_map(static fn(object $frame): string => $frame::class, array_filter(FrameCodec::parse($packet->payload, $packet->type), static fn(object $frame): bool => !$frame instanceof Padding))));
    };
    $space->acks->received(0, true, 0);
    $due = $frames(25 * Link::MS);
    $space->acks->received(1, false, 1_000 * Link::MS);
    $answer = $frames(1_000 * Link::MS + 500_000);
    $space->acks->received(2, false, 2_000 * Link::MS);
    $second = $frames(2_000 * Link::MS);
    $space->probe(1);
    $probe = $frames(3_000 * Link::MS);
    $space->acks->received(3, false, 4_000 * Link::MS);
    $afterProbe = $frames(4_000 * Link::MS);
    $space->acks->acknowledged(3);
    $space->acks->received(4, false, 5_000 * Link::MS);

    expect([$due, $answer, $second, $probe, $afterProbe, $frames(5_000 * Link::MS)])->toBe($sent);
})->with([
    'the Initial space' => [Space::Initial, [[Ack::class], [Ack::class, Ping::class], [], [Ping::class], [Ack::class, Ping::class], []]],
    'the Handshake space' => [Space::Handshake, [[Ack::class], [Ack::class, Ping::class], [], [Ping::class], [Ack::class, Ping::class], []]],
    'the 1-RTT space, where the server\'s own probe timer recovers a lost ACK' => [Space::Application, [[Ack::class], [], [], [Ping::class], [], []]],
]);

it('holds the PING that answers a packet which elicited no ACK while the congestion window is closed', function (): void {
    $cc = new NewReno();
    $assembler = new Assembler(new Recovery(new Rtt(), $cc, 25 * Link::MS), $cc, 3, 25 * Link::MS);
    $space = new PacketSpace(Space::Initial);
    [$client, $server] = InitialSecrets::for(TestServer::CLIENT_DCID);
    $space->install($server, $client);
    $space->sendCrypto(str_repeat('c', 20_000));
    $send = static fn(int $now): ?string => $assembler->datagram([$space], TestServer::SCID, TestServer::CLIENT_SCID, '', $now, static fn(): null => null);
    $flight = 0;

    while ($send(0) !== null) {
        ++$flight;
    }

    $space->acks->received(0, true, 0);
    $due = $send(0);
    $space->acks->received(1, false, 1_000 * Link::MS);

    expect($flight)->toBe(10)
        ->and($cc->canSend(Assembler::MAX_DATAGRAM))->toBeFalse()
        ->and($due)->not->toBeNull()
        ->and($send(1_000 * Link::MS))->toBeNull();
});

it('drops a Handshake packet past the buffer limit and completes once the server retransmits it', function (): void {
    $client = TestServer::core();
    $server = new TestServer(handshakeFirst: true, handshakePackets: PacketSpace::MAX_PENDING + 1);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue()
        ->and($client->established())->toBeTrue()
        ->and($server->retransmissions)->toBeGreaterThanOrEqual(1);
});

it('buffers at most 8 undecryptable packets per level', function (): void {
    $space = new PacketSpace(Space::Handshake);

    for ($i = 0; $i < PacketSpace::MAX_PENDING; ++$i) {
        expect($space->buffer("packet {$i}", $i * Link::MS))->toBeTrue();
    }

    expect($space->buffer('one too many', 9 * Link::MS))->toBeFalse()
        ->and($space->ready())->toBe([]);

    [$client, $server] = InitialSecrets::for('keys');
    $space->install($server, $client);
    $ready = $space->ready();

    expect($ready)->toHaveCount(PacketSpace::MAX_PENDING)
        ->and($ready[0])->toBe(['packet 0', 0])
        ->and($ready[7])->toBe(['packet 7', 7 * Link::MS])
        ->and($space->ready())->toBe([]);
});

it('acknowledges a Handshake flight it held until the ServerHello arrived with the time the flight waited for its keys as the ACK delay, less one millisecond', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);
    $hello = '';
    $flight = [];

    while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
        foreach (Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)) as $packet) {
            if ((Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Initial) {
                $hello .= $packet;
            } else {
                $flight[] = $packet;
            }
        }
    }

    foreach ($flight as $i => $packet) {
        $client->receive($packet, (20 + 1_000 * $i) * Link::MS);
    }

    $last = (20 + 1_000 * (\count($flight) - 1)) * Link::MS;
    $unlocked = $last + 5_000 * Link::MS;
    $client->receive($hello, $unlocked);
    $delays = [];
    $server->drop = static function (array $frames) use (&$delays): bool {
        if (array_any($frames, static fn(object $frame): bool => $frame instanceof Crypto)) {
            $delays = [...$delays, ...array_map(static fn(Ack $frame): int => $frame->delay, array_values(array_filter($frames, static fn(object $frame): bool => $frame instanceof Ack)))];
        }

        return false;
    };

    while (($datagram = $client->transmit($unlocked + 4 * Link::MS)) !== null) {
        $server->receive($datagram, $unlocked + 10 * Link::MS);
    }

    expect($flight)->not->toBe([])
        ->and($client->established())->toBeTrue()
        ->and($delays)->toBe([(5_000_000 - 1_000) >> 3]);
});

it('buffers out-of-order CRYPTO data up to 65,536 bytes beyond the read offset', function (): void {
    $space = new PacketSpace(Space::Handshake);

    expect($space->receiveCrypto(new Crypto(PacketSpace::MAX_CRYPTO_BUFFER - 1, 'x')))->toBe('')
        ->and(fn() => $space->receiveCrypto(new Crypto(PacketSpace::MAX_CRYPTO_BUFFER, 'x')))->toThrow(ProtocolError::class);

    try {
        $space->receiveCrypto(new Crypto(PacketSpace::MAX_CRYPTO_BUFFER, 'x'));
    } catch (ProtocolError $error) {
        expect($error->getCode())->toBe(TransportError::CryptoBufferExceeded->value);
    }
});

it('follows one Retry and validates retry_source_connection_id', function (): void {
    $client = TestServer::core();
    $server = new TestServer(retry: 'valid');
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue()
        ->and($client->peer()?->retrySourceConnectionId)->toBe(TestServer::RETRY_SCID)
        ->and($client->peer()?->originalDestinationConnectionId)->toBe(TestServer::CLIENT_DCID)
        ->and($server->initialDcids[0])->toBe(TestServer::CLIENT_DCID)
        ->and($server->initialDcids[1])->toBe(TestServer::RETRY_SCID)
        ->and(array_slice($server->initialDcids, 1))->not->toContain(TestServer::CLIENT_DCID);
});

it('drops a Retry that it must not follow', function (string $retry, ?string $retrySource): void {
    $client = TestServer::core();
    $server = new TestServer(retry: $retry);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue()
        ->and($client->peer()?->retrySourceConnectionId)->toBe($retrySource)
        ->and($server->initialDcids)->not->toContain(TestServer::SECOND_RETRY_SCID);
})->with([
    'a second Retry' => ['twice', TestServer::RETRY_SCID],
    'a Retry with a bad integrity tag' => ['bad tag', null],
    'a Retry whose SCID is our original DCID' => ['same scid', null],
    'a Retry with an empty token' => ['empty token', null],
]);

it('fails a Version Negotiation without version 1 as Connect', function (): void {
    $client = TestServer::core();
    $server = new TestServer(versions: [0x0a0a0a0a, 0xff00001d]);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $client->failure() !== null, 5_000 * Link::MS))->toBeTrue();

    $failure = $client->failure();

    expect($failure?->failure)->toBe(NetworkFailure::Connect)
        ->and($failure?->getMessage())->toContain('does not speak QUIC version 1')
        ->and(count($link->sent['up']))->toBe(1)
        ->and($client->transmit($link->now))->toBeNull()
        ->and($client->timer())->toBeNull();

    $client->receive((string) end($link->sent['down']), $link->now);
    $client->expire($link->now + 60_000 * Link::MS);

    expect($client->transmit($link->now))->toBeNull()
        ->and($client->failure())->toBe($failure)
        ->and(fn() => $client->established())->toThrow(Failure::class, $failure?->getMessage() ?? '');
});

it('ignores a Version Negotiation that lists version 1 or follows another packet', function (bool $late): void {
    $client = TestServer::core();
    $server = new TestServer(versions: $late ? [0x0a0a0a0a] : [0x0a0a0a0a, 1], versionsLate: $late);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue()
        ->and($client->failure())->toBeNull();
})->with([
    'listing version 1' => [false],
    'after the server Initial' => [true],
]);

it('closes with CRYPTO_ERROR when the TLS handshake fails', function (Tls13Server $tls, Alert $alert, string $message): void {
    $client = TestServer::core();
    $server = new TestServer($tls);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(0x100 + $alert->value)
        ->and($server->close?->reason)->toBe('')
        ->and($server->closeSpace)->toBe('Handshake')
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Tls)
        ->and($client->failure()?->getMessage())->toContain(sprintf('CRYPTO_ERROR (0x%x', 0x100 + $alert->value))->toContain($message)
        ->and($client->transmit($link->now))->toBeNull();
})->with([
    'a bad certificate' => [fn(): Tls13Server => new Tls13Server(trusted: false), Alert::BadCertificate, 'did not verify'],
    'an application protocol we did not offer' => [fn(): Tls13Server => new Tls13Server(alpn: 'h2'), Alert::NoApplicationProtocol, 'did not offer'],
]);

it('closes with CRYPTO_ERROR 0x12f when a HelloRetryRequest cookie is too large to send back', function (): void {
    $client = TestServer::core();
    $server = new TestServer(new Tls13Server(retryCookie: 65_400));
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(0x100 + Alert::IllegalParameter->value)
        ->and($server->close?->reason)->toBe('')
        ->and($server->closeSpace)->toBe('Initial')
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Tls)
        ->and($client->failure()?->getMessage())->toContain('CRYPTO_ERROR (0x12f, TLS alert IllegalParameter)')->toContain('65400-byte cookie');
});

it('sends the server no reason phrase when its trust file is gone, and names the file to the caller', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'psr-components-ca-');
    copy(Certificates::authority()['caFile'], $path);
    $client = TestServer::core(trust: new Tls(caFile: $path));
    unlink($path);
    $server = new TestServer();
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close)->toEqual(new ConnectionClose(false, 0x100 + Alert::UnknownCa->value, 0x06, ''))
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Tls)
        ->and($client->failure()?->getMessage())->toContain('CRYPTO_ERROR (0x130, TLS alert UnknownCa)')->toContain('the caFile option points to ' . $path . ', which no longer exists');
});

it('closes with INTERNAL_ERROR and no reason when an error of its own escapes while it reads a packet', function (): void {
    $error = new RuntimeException('boom');
    $client = TestServer::core(applicationError: static fn(int $code): string => throw $error);
    $server = new TestServer();
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $client->established(), 5_000 * Link::MS))->toBeTrue();

    $server->send('Application', new ConnectionClose(true, 0x101, 0, 'bye'), $link->now);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close)->toEqual(new ConnectionClose(false, TransportError::InternalError->value, 0, ''))
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getPrevious())->toBe($error)
        ->and($client->failure()?->getMessage())->toBe('the client closed the QUIC connection with INTERNAL_ERROR (0x1) on an error of its own while it read a packet (RuntimeException: boom). This is a defect in psr-components/http-client; please report it.');
});

it('keeps an error of its own that stopped the TLS handshake as the previous of the connection\'s failure', function (): void {
    $error = new RuntimeException('boom');
    $client = TestServer::core(keyLog: static fn(string $line): never => throw $error);
    $server = new TestServer();
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(0x100 + Alert::InternalError->value)
        ->and($server->close?->reason)->toBe('')
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Tls)
        ->and($client->failure()?->getPrevious())->toBe($error)
        ->and($client->failure()?->getMessage())->toContain('CRYPTO_ERROR (0x150, TLS alert InternalError)')->toContain('on an error of this client\'s own (RuntimeException: boom)');
});

it('closes with CRYPTO_ERROR 0x12a for a bad certificate', function (): void {
    $client = TestServer::core();
    $server = new TestServer(new Tls13Server(trusted: false));
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(0x12a)
        ->and($server->close?->application)->toBeFalse()
        ->and(fn() => $client->alpn())->toThrow(Failure::class)
        ->and(fn() => $client->peer())->toThrow(Failure::class);
});

it('rejects transport parameters that do not match the connection IDs', function (?string $retry, Closure $tamper): void {
    $client = TestServer::core();
    $server = new TestServer(retry: $retry, parameters: $tamper);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(TransportError::TransportParameterError->value)
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toContain('TRANSPORT_PARAMETER_ERROR (0x8)');
})->with([
    'a different original_destination_connection_id' => [null, fn(TransportParameters $p): TransportParameters => TestServer::with($p, ['originalDestinationConnectionId' => 'elsewhere'])],
    'no original_destination_connection_id' => [null, fn(TransportParameters $p): TransportParameters => TestServer::with($p, ['originalDestinationConnectionId' => null])],
    'a different initial_source_connection_id' => [null, fn(TransportParameters $p): TransportParameters => TestServer::with($p, ['initialSourceConnectionId' => 'elsewhere'])],
    'a retry_source_connection_id without a Retry' => [null, fn(TransportParameters $p): TransportParameters => TestServer::with($p, ['retrySourceConnectionId' => TestServer::RETRY_SCID])],
    'no retry_source_connection_id after a Retry' => ['valid', fn(TransportParameters $p): TransportParameters => TestServer::with($p, ['retrySourceConnectionId' => null])],
    'a different retry_source_connection_id after a Retry' => ['valid', fn(TransportParameters $p): TransportParameters => TestServer::with($p, ['retrySourceConnectionId' => 'elsewhere'])],
]);

it('closes with PROTOCOL_VIOLATION for frames and packets a server must not send', function (TestServer $server, int $code, string $space): void {
    $client = TestServer::core();
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe($code)
        ->and($server->closeSpace)->toBe($space)
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toContain(sprintf('(0x%x)', $code));
})->with([
    'an Initial with a token' => [fn(): TestServer => new TestServer(initialToken: 'token'), TransportError::ProtocolViolation->value, 'Initial'],
    'RETIRE_CONNECTION_ID' => [fn(): TestServer => new TestServer(extras: ['Application' => [new RetireConnectionId(0)]]), TransportError::ProtocolViolation->value, 'Handshake'],
    'HANDSHAKE_DONE before the handshake completes' => [fn(): TestServer => new TestServer(extras: ['Handshake' => [new HandshakeDone()]]), TransportError::ProtocolViolation->value, 'Handshake'],
    'CRYPTO data past the buffer limit' => [fn(): TestServer => new TestServer(extras: ['Handshake' => [new Crypto(70_000, 'x')]]), TransportError::CryptoBufferExceeded->value, 'Handshake'],
]);

it('closes with PROTOCOL_VIOLATION once confirmed in a 1-RTT packet', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue();

    $server->send('Application', new RetireConnectionId(0), $link->now);

    expect($link->run(static fn(): bool => $server->close !== null, $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($server->close?->code)->toBe(TransportError::ProtocolViolation->value)
        ->and($server->closeSpace)->toBe('Application');
});

it('drops a packet whose connection IDs differ from the first packet of the datagram or the server Initial', function (string $foreign, int $retransmissions): void {
    $client = TestServer::core();
    $server = new TestServer(foreign: $foreign);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue()
        ->and($client->failure())->toBeNull()
        ->and($server->retransmissions)->toBe($retransmissions);
})->with([
    'a coalesced packet with another destination connection ID' => ['dcid', 0],
    'a Handshake packet with another source connection ID' => ['scid', 0],
    'every packet after a first packet with another destination connection ID' => ['first', 1],
]);

it('drops a packet it cannot decrypt and a Handshake packet it already processed', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 0);
    $datagram = (string) $server->transmit(0);

    $client->receive(substr_replace($datagram, \chr(\ord($datagram[60]) ^ 1), 60, 1), 0);

    expect($client->transmit(0))->toBeNull();

    $client->receive($datagram, 0);
    $replies = 0;

    while ($client->transmit(0) !== null) {
        ++$replies;
    }

    $client->receive(implode('', array_filter(Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)), static fn(string $packet): bool => (Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) !== PacketType::Initial)), 0);

    expect($replies)->toBeGreaterThan(0)
        ->and($client->transmit(0))->toBeNull()
        ->and($client->failure())->toBeNull();
});

it('declares its first Initial lost once a later probe is acknowledged, and completes', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $client->transmit(0);
    $timeout = (int) $client->timer();
    $client->expire($timeout);
    $client->transmit($timeout);
    $probe = (string) $client->transmit($timeout);
    $server->receive($probe, $timeout + 10 * Link::MS);
    $link = new Link($client, $server);
    $link->now = $timeout + 10 * Link::MS;

    while (($datagram = $server->transmit($link->now)) !== null) {
        $client->receive($datagram, $link->now + 10 * Link::MS);
    }

    $link->now += 10 * Link::MS;

    expect($timeout)->toBe(300 * Link::MS)
        ->and($link->run(static fn(): bool => $server->handshakeDoneAcked, $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($client->failure())->toBeNull();
});

it('carries its unacknowledged ClientHello in each Initial probe, so a server that receives only one of them can answer it', function (int $probe): void {
    $client = TestServer::core();
    $client->transmit(0);
    $timeout = (int) $client->timer();
    $client->expire($timeout);
    $probes = [(string) $client->transmit($timeout), (string) $client->transmit($timeout)];
    $server = new TestServer();
    $received = [];
    $server->drop = static function (array $frames) use (&$received): bool {
        $received = [...$received, ...$frames];

        return false;
    };
    $server->receive($probes[$probe], $timeout);

    expect(array_values(array_filter($received, static fn(object $frame): bool => $frame instanceof Crypto && $frame->offset === 0)))->toHaveCount(1)
        ->and($server->transmit($timeout))->not->toBeNull();
})->with(['the first probe' => [0], 'the second probe' => [1]]);

it('resends its lost request in a 1-RTT probe of its own beside each Handshake probe, so a server that discarded its Handshake keys and whose HANDSHAKE_DONE never arrives still receives it', function (bool $dropsRestOfDatagram): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->confirm = false;
    $server->discardHandshake = true;
    $server->dropsRestOfDatagram = $dropsRestOfDatagram;
    $server->drop = TestServer::dropFirst(Stream::class);
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established(), 1_000 * Link::MS);
    $id = (int) $client->openBidirectional();
    $client->write($id, 'GET /', true);

    expect($link->run(static fn(): bool => ($server->streams()->data[$id] ?? '') === 'GET /', $link->now + 10_000 * Link::MS))->toBeTrue()
        ->and($server->dropped)->toBe(1)
        ->and($client->failure())->toBeNull();
})->with([
    'a server that reads every coalesced packet' => [false],
    'a server that drops the rest of a datagram after a packet it cannot open, as quiche does' => [true],
]);

it('acknowledges the server\'s ACK-only Initial in its next probe, so a server whose ServerHello was lost learns it from the gap', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);

    while ($server->transmit(10 * Link::MS) !== null) {
    }

    $timeout = (int) $client->timer();
    $client->expire($timeout);
    $probes = [(string) $client->transmit($timeout), (string) $client->transmit($timeout)];
    $server->receive($probes[0], $timeout + 10 * Link::MS);
    $answer = (string) $server->transmit($timeout + 10 * Link::MS);
    $client->receive($answer, $timeout + 20 * Link::MS);
    $quiet = $client->transmit($timeout + 20 * Link::MS);
    $probeAt = (int) $client->timer();
    $client->expire($probeAt);
    $received = [];
    $server->drop = static function (array $frames) use (&$received): bool {
        $received = [...$received, ...$frames];

        return false;
    };
    $server->receive((string) $client->transmit($probeAt), $probeAt + 10 * Link::MS);

    expect(Link::carriesInitial($answer))->toBeTrue()
        ->and($quiet)->toBeNull()
        ->and(array_values(array_filter($received, static fn(object $frame): bool => $frame instanceof Ack)))->toHaveCount(1);
});

it('answers the server\'s ACK-only Initial with a PING and a fresh ACK while the packet that acknowledged its Initial PING may have been lost, so a server whose ServerHello was lost learns it from the gap without a late RTT sample', function (int $later, bool $answers): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);

    while ($server->transmit(10 * Link::MS) !== null) {
    }

    $server->send('Initial', new Ping(), 20 * Link::MS);
    $client->receive((string) $server->transmit(20 * Link::MS), 30 * Link::MS);
    $lost = (string) $client->transmit(30 * Link::MS);
    $probeAt = (int) $client->timer();
    $client->expire($probeAt);
    $received = [];
    $server->drop = static function (array $frames) use (&$received): bool {
        $received[] = array_values(array_filter($frames, static fn(object $frame): bool => $frame instanceof Ack || $frame instanceof Ping));

        return false;
    };
    $server->receive((string) $client->transmit($probeAt), $probeAt + 10 * Link::MS);
    $second = (string) $client->transmit($probeAt);
    $probes = $received;
    $received = [];
    $client->receive((string) $server->transmit($probeAt + 10 * Link::MS), $probeAt + 20 * Link::MS);
    $answer = $client->transmit($probeAt + 20 * Link::MS + $later);
    $server->receive((string) $answer, $probeAt + 30 * Link::MS);
    $answered = $received;
    $client->receive((string) $server->transmit($probeAt + 30 * Link::MS), $probeAt + 40 * Link::MS);

    expect(Link::carriesInitial($lost))->toBeTrue()
        ->and(Link::carriesInitial($second))->toBeTrue()
        ->and(array_merge(...$probes))->each->not->toBeInstanceOf(Ack::class)
        ->and($answer !== null)->toBe($answers)
        ->and(array_map(static fn(array $frames): array => array_map(static fn(object $frame): string => $frame::class, $frames), $answered))->toBe($answers ? [[Ack::class, Ping::class]] : [])
        ->and($client->transmit($probeAt + 40 * Link::MS))->toBeNull()
        ->and($client->failure())->toBeNull();
})->with([
    'in the same instant' => [0, true],
    'half a millisecond later, as a flush after a batch of datagrams is' => [500_000, true],
    'two milliseconds later, when the ACK would no longer be fresh' => [2 * Link::MS, false],
]);

it('keeps probing after the server acknowledges its Handshake PING while the server\'s Handshake flight is missing, and acknowledges the server\'s ACK-only reply in the next probe', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);
    $hello = '';
    $flight = [];

    while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
        foreach (Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)) as $packet) {
            if ((Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Initial) {
                $hello .= $packet;
            } else {
                $flight[] = $packet;
            }
        }
    }

    $client->receive($hello, 20 * Link::MS);
    $server->receive((string) $client->transmit(20 * Link::MS), 30 * Link::MS);
    $pingAt = (int) $client->timer();
    $client->expire($pingAt);
    $server->receive((string) $client->transmit($pingAt), $pingAt + 10 * Link::MS);
    $client->receive((string) $server->transmit($pingAt + 10 * Link::MS), $pingAt + 20 * Link::MS);
    $quiet = $client->transmit($pingAt + 20 * Link::MS);
    $probeAt = (int) $client->timer();
    $client->expire($probeAt);
    $received = [];
    $server->drop = static function (array $frames) use (&$received): bool {
        $received[] = array_map(static fn(object $frame): string => $frame::class, array_values(array_filter($frames, static fn(object $frame): bool => $frame instanceof Ack || $frame instanceof Ping)));

        return false;
    };
    $server->receive((string) $client->transmit($probeAt), $probeAt + 10 * Link::MS);
    $server->drop = null;
    $client->receive((string) $server->transmit($probeAt + 10 * Link::MS), $probeAt + 20 * Link::MS);
    $nextAt = (int) $client->timer();
    $client->receive(implode('', $flight), $probeAt + 30 * Link::MS);
    $link = new Link($client, $server);
    $link->now = $probeAt + 30 * Link::MS;

    expect($flight)->not->toBe([])
        ->and($quiet)->toBeNull()
        ->and($probeAt - $pingAt)->toBeLessThan(5_000 * Link::MS)
        ->and($received)->toBe([[Ack::class, Ping::class]])
        ->and($nextAt - $probeAt)->toBeGreaterThan($probeAt - $pingAt)
        ->and($nextAt - $probeAt)->toBeLessThan(10_000 * Link::MS)
        ->and($link->run(static fn(): bool => $server->handshakeDoneAcked, $link->now + 5_000 * Link::MS))->toBeTrue()
        ->and($client->failure())->toBeNull();
});

it('stops probing once its handshake is complete and the server has acknowledged its Finished, while HANDSHAKE_DONE has yet to arrive', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);

    while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
        $client->receive($datagram, 20 * Link::MS);
    }

    while (($datagram = $client->transmit(20 * Link::MS)) !== null) {
        $server->receive($datagram, 30 * Link::MS);
    }

    $acknowledged = 0;

    while (($datagram = $server->transmit(30 * Link::MS)) !== null) {
        foreach (Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)) as $packet) {
            if ((Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Handshake) {
                $client->receive($packet, 40 * Link::MS);
                ++$acknowledged;
            }
        }
    }

    $sent = 0;

    while ($client->transmit(40 * Link::MS) !== null) {
        ++$sent;
    }

    expect($acknowledged)->toBeGreaterThan(0)
        ->and($client->established())->toBeTrue()
        ->and($server->handshakeDoneAcked)->toBeFalse()
        ->and($sent)->toBe(0)
        ->and((int) $client->timer() - 40 * Link::MS)->toBeGreaterThan(20_000 * Link::MS);
});

it('reaches its idle timeout after a few backed-off probes when the server falls silent with its Handshake flight still missing', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);
    $hello = '';

    while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
        foreach (Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)) as $packet) {
            $hello .= (Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Initial ? $packet : '';
        }
    }

    $client->receive($hello, 20 * Link::MS);
    $server->receive((string) $client->transmit(20 * Link::MS), 30 * Link::MS);
    $pingAt = (int) $client->timer();
    $client->expire($pingAt);
    $server->receive((string) $client->transmit($pingAt), $pingAt + 10 * Link::MS);
    $last = $pingAt + 20 * Link::MS;
    $client->receive((string) $server->transmit($pingAt + 10 * Link::MS), $last);
    $probes = 0;
    $times = [$last];
    $now = $last;

    while (!$client->failure() instanceof Failure && ($at = $client->timer()) !== null && $probes < 100) {
        $now = $at;
        $client->expire($now);

        if ($client->transmit($now) !== null) {
            $times[] = $now;

            do {
                ++$probes;
            } while ($client->transmit($now) !== null);
        }
    }

    $gaps = array_map(static fn(int $later, int $earlier): int => $later - $earlier, \array_slice($times, 1), \array_slice($times, 0, -1));
    $sorted = $gaps;
    sort($sorted);

    expect($client->failure()?->failure)->toBe(NetworkFailure::Timeout)
        ->and(\count($gaps))->toBeGreaterThanOrEqual(3)
        ->and($gaps)->toBe($sorted)
        ->and($gaps[\count($gaps) - 1])->toBeGreaterThanOrEqual(2 * $gaps[1])
        ->and($probes)->toBeLessThanOrEqual(20)
        ->and($now - $last)->toBeLessThanOrEqual(31_000 * Link::MS);
});

it('resends its Finished as soon as the server repeats its Handshake flight, before its own probe timer fires', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);

    while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
        $client->receive($datagram, 300 * Link::MS);
    }

    while ($client->transmit(300 * Link::MS) !== null) {
    }

    $server->expire((int) $server->timer());

    while (($datagram = $server->transmit(110 * Link::MS)) !== null) {
        $client->receive($datagram, 400 * Link::MS);
    }

    while (($datagram = $client->transmit(400 * Link::MS)) !== null) {
        $server->receive($datagram, 410 * Link::MS);
    }

    expect($client->established())->toBeTrue()
        ->and((int) $client->timer())->toBeGreaterThan(400 * Link::MS)
        ->and($server->complete)->toBeTrue();
});

it('resends its Finished as soon as the server repeats its Initial flight after the client discarded its Initial keys, before its own probe timer fires', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);

    while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
        $client->receive($datagram, 300 * Link::MS);
    }

    while ($client->transmit(300 * Link::MS) !== null) {
    }

    $server->expire((int) $server->timer());
    $initials = 0;

    while (($datagram = $server->transmit(110 * Link::MS)) !== null) {
        foreach (Packets::split($datagram, \strlen(TestServer::CLIENT_SCID)) as $packet) {
            if ((Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Initial) {
                ++$initials;
                $client->receive($packet, 400 * Link::MS);
            }
        }
    }

    while (($datagram = $client->transmit(400 * Link::MS)) !== null) {
        $server->receive($datagram, 410 * Link::MS);
    }

    expect($initials)->toBeGreaterThan(0)
        ->and($client->established())->toBeTrue()
        ->and((int) $client->timer())->toBeGreaterThan(400 * Link::MS)
        ->and($server->complete)->toBeTrue();
});

it('spends no early Finished resend on copies of a server Initial it has already seen, however far apart they arrive', function (): void {
    $late = LateInitials::afterHandshake();
    $copies = array_map(static fn(int $at): int => $late->resends($late->initial, $at * Link::MS), [21, 100, 200, 300]);
    $repeat = $late->variant(1);

    expect($copies)->toBe([0, 0, 0, 0])
        ->and($late->resends($repeat, 400 * Link::MS))->toBe(1)
        ->and($late->resends($repeat, 500 * Link::MS))->toBe(0)
        ->and($late->resends($repeat, 600 * Link::MS))->toBe(0)
        ->and($late->client->failure())->toBeNull();
});

it('resends its Finished early for distinct server Initials at most once per minimum RTT and at most four times', function (): void {
    $late = LateInitials::afterHandshake();
    $resends = array_map(static fn(int $n, int $at): int => $late->resends($late->variant($n), $at * Link::MS), range(1, 6), [21, 40, 41, 61, 81, 101]);

    expect($resends)->toBe([1, 0, 1, 1, 1, 0])
        ->and($late->client->failure())->toBeNull();
});

it('forgets the oldest of the 16 server Initials it remembers', function (): void {
    $late = LateInitials::afterHandshake();
    $burst = array_sum(array_map(static fn(int $n): int => $late->resends($late->variant($n), 21 * Link::MS), range(1, 16)));

    expect($burst)->toBe(1)
        ->and($late->resends($late->variant(16), 100 * Link::MS))->toBe(0)
        ->and($late->resends($late->initial, 200 * Link::MS))->toBe(1)
        ->and($late->client->failure())->toBeNull();
});

it('ignores a server Initial once the handshake is confirmed', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $server->handshakeDoneAcked, 1_000 * Link::MS);
    $initial = array_values(array_filter(Packets::split($link->sent['down'][0], \strlen(TestServer::CLIENT_SCID)), static fn(string $packet): bool => (Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null) === PacketType::Initial))[0];

    while ($client->transmit($link->now) !== null) {
    }

    $client->receive($initial, $link->now);

    expect($client->transmit($link->now))->toBeNull()
        ->and($client->failure())->toBeNull();
});

it('spends none of its early Finished resends on a server repeat that arrives before it has a Finished to resend', function (): void {
    $client = TestServer::core();
    $server = new TestServer(handshakePackets: 3);
    $server->receive((string) $client->transmit(0), 10 * Link::MS);
    $now = 10 * Link::MS;

    for ($repeat = 0; $repeat <= 4; ++$repeat) {
        if ($repeat > 0) {
            $server->expire((int) $server->timer());
            $now += Link::MS;
        }

        $datagrams = [];

        while (($datagram = $server->transmit($now)) !== null) {
            $datagrams[] = $datagram;
        }

        foreach (array_slice($datagrams, 0, -1) as $datagram) {
            $client->receive($datagram, $now);
        }

        while ($client->transmit($now) !== null) {
        }
    }

    $server->expire((int) $server->timer());
    $now += Link::MS;

    while (($datagram = $server->transmit($now)) !== null) {
        $client->receive($datagram, $now);
    }

    while ($client->transmit($now) !== null) {
    }

    $server->expire((int) $server->timer());
    $now += Link::MS;

    while (($datagram = $server->transmit($now)) !== null) {
        $client->receive($datagram, $now);
    }

    while (($datagram = $client->transmit($now)) !== null) {
        $server->receive($datagram, $now);
    }

    expect($client->established())->toBeTrue()
        ->and($server->complete)->toBeTrue();
});

it('resends its Finished early at most four times however often the server repeats its Handshake flight', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 10 * Link::MS);

    while (($datagram = $server->transmit(10 * Link::MS)) !== null) {
        $client->receive($datagram, 300 * Link::MS);
    }

    while ($client->transmit(300 * Link::MS) !== null) {
    }

    $finished = 0;
    $server->drop = static function (array $frames) use (&$finished): bool {
        $finished += count(array_filter($frames, static fn(object $frame): bool => $frame instanceof Crypto));

        return true;
    };

    for ($repeat = 1; $repeat <= 6; ++$repeat) {
        $server->expire((int) $server->timer());
        $now = (300 + $repeat) * Link::MS;

        while (($datagram = $server->transmit($now)) !== null) {
            $client->receive($datagram, $now);
        }

        while (($datagram = $client->transmit($now)) !== null) {
            $server->receive($datagram, $now);
        }
    }

    expect($finished)->toBe(4)
        ->and($server->complete)->toBeFalse();
});

it('completes despite 30% loss in each direction', function (int $seed): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server, $seed, 10 * Link::MS, ['loss' => 0.3], ['loss' => 0.3]);

    expect($link->run(static fn(): bool => $client->established() && $server->complete, 10_000 * Link::MS))->toBeTrue()
        ->and($link->lost['up'] + $link->lost['down'])->toBeGreaterThan(0);
})->with([3, 5, 7, 8, 14, 17, 24, 28]);

it('completes despite reordering, duplication and corruption', function (int $seed): void {
    $client = TestServer::core();
    $server = new TestServer(halfRtt: true);
    $impairments = ['reorder' => 0.3, 'duplicate' => 0.2, 'corrupt' => 0.1];
    $link = new Link($client, $server, $seed, 10 * Link::MS, $impairments, $impairments);

    expect($link->run(static fn(): bool => $client->established() && $server->handshakeDoneAcked, 10_000 * Link::MS))->toBeTrue()
        ->and($client->failure())->toBeNull();
})->with([1, 2, 3, 4]);

it('maps failures to network failures that name the QUIC error', function (): void {
    $flow = new ProtocolError(TransportError::FlowControlError, 'The server sent too much.');
    $local = Failures::local($flow->getCode(), $flow->getMessage());
    $rejected = ProtocolError::crypto(Alert::BadCertificate, 'Rejected.');
    $crypto = Failures::local($rejected->getCode(), $rejected->getMessage());
    $handshake = Failures::handshake(Alert::DecryptError->value, 'the server Finished message does not match');
    $version = Failures::versionNegotiation();

    expect($local->failure)->toBe(NetworkFailure::Closed)
        ->and($local->getMessage())->toContain('FLOW_CONTROL_ERROR (0x3)')->toContain('The server sent too much.')
        ->and($crypto->getMessage())->toContain('CRYPTO_ERROR (0x12a)')
        ->and($handshake->failure)->toBe(NetworkFailure::Tls)
        ->and($handshake->getMessage())->toContain('CRYPTO_ERROR (0x133')->toContain('DecryptError')->toContain('the server Finished message does not match')
        ->and($version->failure)->toBe(NetworkFailure::Connect)
        ->and($version->getMessage())->toContain('does not speak QUIC version 1');
});

it('adds the fall-back advice to a no-ALPN failure with one period between the sentences', function (string $reason): void {
    $failure = Failures::handshake(Alert::NoApplicationProtocol->value, $reason);

    expect($failure->getMessage())->toEndWith('(0x178, TLS alert NoApplicationProtocol): the server selected no application protocol. The server does not accept the application protocol this client asked for on this UDP port; set http3: Http3::Off to reach it over TCP.');
})->with(['without a period' => ['the server selected no application protocol'], 'with a period' => ['the server selected no application protocol.']]);

it('counts the server as answered once a datagram from it opens as a packet, a valid Retry or a Version Negotiation', function (Closure $server, bool $answered): void {
    $client = TestServer::core();
    $peer = $server();
    $before = $client->answered();
    $client->receive('not a packet', 0);
    $garbage = $client->answered();
    $peer->receive((string) $client->transmit(0), 0);
    $client->receive((string) $peer->transmit(0), 0);

    expect([$before, $garbage, $client->answered()])->toBe([false, false, $answered]);
})->with([
    'an Initial' => [fn(): TestServer => new TestServer(), true],
    'a Retry' => [fn(): TestServer => new TestServer(retry: 'valid'), true],
    'a Retry with a bad integrity tag' => [fn(): TestServer => new TestServer(retry: 'bad tag'), false],
    'a Version Negotiation that lists version 1' => [fn(): TestServer => new TestServer(versions: [0x0a0a0a0a, 1]), true],
]);

it('stays answered after a Version Negotiation fails the connection', function (): void {
    $client = TestServer::core();
    $server = new TestServer(versions: [0x0a0a0a0a]);
    $server->receive((string) $client->transmit(0), 0);
    $client->receive((string) $server->transmit(0), 0);

    expect($client->failure()?->failure)->toBe(NetworkFailure::Connect)
        ->and($client->answered())->toBeTrue();
});

it('keeps its memory flat while the server sends 20,000 PING packets and acknowledges nothing, and exchanges data once the server acknowledges again', function (): void {
    $client = TestServer::core();
    $server = new TestServer();
    $link = new Link($client, $server);
    $link->run(static fn(): bool => $client->established() && $server->handshakeDoneAcked, 1_000 * Link::MS);
    $server->silent = true;
    $now = $link->now;
    $drain = static function () use ($client, &$now): void {
        if (($timer = $client->timer()) !== null && $timer <= $now) {
            $client->expire($now);
        }

        while ($client->transmit($now) !== null) {
        }
    };
    $pings = static function (int $count) use ($client, $server, $drain, &$now): void {
        for ($packet = 0; $packet < $count; ++$packet) {
            $now += 100_000;
            $client->receive($server->seal([new Ping()]), $now);
            $drain();
        }
    };
    $pings(2_000);
    $before = memory_get_usage();
    $pings(20_000);
    $grown = memory_get_usage() - $before;
    $tracked = $client->tracked();
    $failure = $client->failure();
    $server->silent = false;
    $link->now = $now;
    $id = (int) $client->openBidirectional();
    $client->write($id, 'still here', true);
    $echo = '';
    $echoed = $link->run(static function () use ($client, $id, &$echo): bool {
        $echo .= $client->read($id);

        return $client->finished($id);
    }, $now + 5_000 * Link::MS);

    expect($grown)->toBeLessThan(512 * 1_024)
        ->and($tracked)->toBeLessThan(512)
        ->and($failure)->toBeNull()
        ->and($echoed)->toBeTrue()
        ->and($echo)->toBe('still here');
});
