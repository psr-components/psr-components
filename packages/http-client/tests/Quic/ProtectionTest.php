<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\Frames\ConnectionClose;
use PsrComponents\Http\Client\Internal\Quic\Php\Frames\Ping;
use PsrComponents\Http\Client\Internal\Quic\Php\InitialSecrets;
use PsrComponents\Http\Client\Internal\Quic\Php\Keys;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\RetryIntegrity;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tests\Support\Quic\Link;
use PsrComponents\Http\Client\Tests\Support\Quic\RfcVectors;
use PsrComponents\Http\Client\Tests\Support\Quic\TestServer;

it('derives the RFC 9001 A.1 client and server Initial keys', function (): void {
    [$client, $server] = InitialSecrets::for((string) hex2bin(RfcVectors::DCID));

    expect(bin2hex($client->secret))->toBe('c00cf151ca5be075ed0ebfb5c80323c42d6b7db67881289af4008f1f6c357aea')
        ->and(bin2hex($client->key))->toBe('1f369613dd76d5467730efcbe3b1a22d')
        ->and(bin2hex($client->iv))->toBe('fa044b2f42a3fd3b46fb255c')
        ->and(bin2hex($client->hp))->toBe('9f50449e04a0e810283a1e9933adedd2')
        ->and($client->suite)->toBe(CipherSuite::Aes128GcmSha256)
        ->and(bin2hex($server->secret))->toBe('3c199828fd139efd216c155ad844cc81fb82fa8d7446fa7d78be803acdda951b')
        ->and(bin2hex($server->key))->toBe('cf3a5331653c364c88f0f379b6067e37')
        ->and(bin2hex($server->iv))->toBe('0ac1493ca1905853b0bba03e')
        ->and(bin2hex($server->hp))->toBe('c206b8d9b9f0f37644430b490eeaa314');
});

it('protects the RFC 9001 A.2 client Initial byte for byte', function (): void {
    [$client] = InitialSecrets::for((string) hex2bin(RfcVectors::DCID));
    $payload = str_pad((string) hex2bin(
        RfcVectors::CLIENT_INITIAL_CRYPTO_FRAME
    ), 1162, "\0");
    $header = (string) hex2bin('c300000001088394c8f03e5157080000449e00000002');

    $sealed = $client->seal(2, $header, $payload);
    $sample = substr($sealed, 0, 16);
    $mask = $client->mask($sample);

    $protected = $header;
    $protected[0] = \chr(\ord($protected[0]) ^ (\ord($mask[0]) & 0x0f));
    for ($i = 0; $i < 4; ++$i) {
        $protected[18 + $i] = \chr(\ord($protected[18 + $i]) ^ \ord($mask[1 + $i]));
    }

    expect(bin2hex($sample))->toBe('d1b1c98dd7689fb8ec11d242b123dc9b')
        ->and(bin2hex($mask))->toBe('437b9aec36')
        ->and(bin2hex($protected))->toBe('c000000001088394c8f03e5157080000449e7b9aec34')
        ->and(strlen($sealed))->toBe(1178)
        ->and(bin2hex($protected . $sealed))->toBe(
            RfcVectors::CLIENT_INITIAL_PACKET
        );
});

it('unprotects the RFC 9001 A.3 server Initial', function (): void {
    [, $server] = InitialSecrets::for((string) hex2bin(RfcVectors::DCID));
    $packet = (string) hex2bin(
        RfcVectors::SERVER_INITIAL_PACKET
    );

    $mask = $server->mask(substr($packet, 22, 16));
    $header = substr($packet, 0, 20);
    $header[0] = \chr(\ord($header[0]) ^ (\ord($mask[0]) & 0x0f));
    $header[18] = \chr(\ord($header[18]) ^ \ord($mask[1]));
    $header[19] = \chr(\ord($header[19]) ^ \ord($mask[2]));

    expect(bin2hex($mask))->toBe('2ec0d8356a')
        ->and(bin2hex($header))->toBe('c1000000010008f067a5502a4262b50040750001')
        ->and(bin2hex((string) $server->open(1, $header, substr($packet, 20))))->toBe(
            '02000000000600405a020000560303eefce7f7b37ba1d1632e96677825ddf73988cfc79825df566dc5430b9a045a12001301'
        . '00002e00330024001d00209d3c940d89690b84d08a60993c144eca684d1081287c834d5311bcf32bb9da1a002b00020304'
        );
});

it('computes and verifies the RFC 9001 A.4 Retry integrity tag', function (): void {
    $retry = (string) hex2bin(
        'ff000000010008f067a5502a4262b5746f6b656e04a265ba2eff4d829058fb3f0f2496ba'
    );
    $dcid = (string) hex2bin(RfcVectors::DCID);
    $body = substr($retry, 0, -16);

    expect(bin2hex(RetryIntegrity::tag($dcid, $body)))->toBe('04a265ba2eff4d829058fb3f0f2496ba')
        ->and(RetryIntegrity::verify($dcid, $retry))->toBeTrue()
        ->and(RetryIntegrity::verify((string) hex2bin('0000000000000000'), $retry))->toBeFalse()
        ->and(RetryIntegrity::verify($dcid, substr($retry, 0, -1) . "\0"))->toBeFalse()
        ->and(RetryIntegrity::verify($dcid, 'short'))->toBeFalse();
});

it('reproduces the RFC 9001 A.5 ChaCha20-Poly1305 short header packet', function (): void {
    $keys = Keys::derive(CipherSuite::ChaCha20Poly1305Sha256, (string) hex2bin('9ac312a7f877468ebe69422748ad00a15443f18203a07d6060f688f30f21632b'));

    expect(bin2hex($keys->key))->toBe('c6d98ff3441c3fe1b2182094f69caa2ed4b716b65488960a7a984979fb23e1c8')
        ->and(bin2hex($keys->iv))->toBe('e0459b3474bdd0e44a41c144')
        ->and(bin2hex($keys->hp))->toBe('25a282b9e82f06f21f488917a4fc8f1b73573685608597d0efcb076b0ab7a7a4');

    $header = (string) hex2bin('4200bff4');
    $sealed = $keys->seal(654_360_564, $header, "\x01");
    $mask = $keys->mask((string) hex2bin('5e5cd55c41f69080575d7999c25a5bfb'));

    expect(bin2hex($sealed))->toBe('655e5cd55c41f69080575d7999c25a5bfb')
        ->and(bin2hex($mask))->toBe('aefefe7d03')
        ->and($keys->open(654_360_564, $header, $sealed))->toBe("\x01");

    $protected = $header;
    $protected[0] = \chr(\ord($protected[0]) ^ (\ord($mask[0]) & 0x1f));
    for ($i = 0; $i < 3; ++$i) {
        $protected[1 + $i] = \chr(\ord($protected[1 + $i]) ^ \ord($mask[1 + $i]));
    }

    expect(bin2hex($protected . $sealed))->toBe('4cfe4189655e5cd55c41f69080575d7999c25a5bfb');
});

it('derives the next generation of keys with the RFC 9001 A.5 ku value and the same header protection key', function (): void {
    $keys = Keys::derive(CipherSuite::ChaCha20Poly1305Sha256, (string) hex2bin('9ac312a7f877468ebe69422748ad00a15443f18203a07d6060f688f30f21632b'));
    $next = $keys->next();

    expect(bin2hex($next->secret))->toBe('1223504755036d556342ee9361d253421a826c9ecdf3c7148684b36b714881f9')
        ->and($next->hp)->toBe($keys->hp)
        ->and($next->key)->not->toBe($keys->key)
        ->and($next->suite)->toBe($keys->suite);
});

it('protects with every cipher suite and rejects tampering without leaving OpenSSL errors', function (CipherSuite $suite): void {
    $keys = Keys::derive($suite, str_repeat("\x42", $suite->hashLength()));
    $header = 'header-bytes';
    $sealed = $keys->seal(7, $header, 'hello quic');

    $flipped = $sealed;
    $flipped[strlen($flipped) - 1] = \chr(\ord($flipped[strlen($flipped) - 1]) ^ 1);

    OpenSslErrors::drain();

    expect($keys->open(7, $header, $sealed))->toBe('hello quic')
        ->and(strlen($sealed))->toBe(10 + 16)
        ->and($keys->open(7, $header, $flipped))->toBeNull()
        ->and($keys->open(7, $header, substr($sealed, 0, -1)))->toBeNull()
        ->and($keys->open(7, $header, substr($sealed, 0, 15)))->toBeNull()
        ->and($keys->open(7, $header, ''))->toBeNull()
        ->and($keys->open(8, $header, $sealed))->toBeNull()
        ->and($keys->open(7, 'other-header', $sealed))->toBeNull()
        ->and(OpenSslErrors::drain())->toBe([])
        ->and(strlen($keys->mask(str_repeat("\x01", 16))))->toBe(5);
})->with([
    CipherSuite::Aes128GcmSha256,
    CipherSuite::Aes256GcmSha384,
    CipherSuite::ChaCha20Poly1305Sha256,
]);
it('refuses a header protection sample that is not 16 bytes', function (int $length): void {
    $keys = Keys::derive(CipherSuite::Aes128GcmSha256, str_repeat("\x42", 32));

    $keys->mask(str_repeat("\x01", $length));
})->with([0, 15, 17, 32])->throws(LogicException::class, 'sample');

it('closes with AEAD_LIMIT_REACHED once more packets than the limit fail authentication', function (): void {
    $forge = static fn(string $packet): string => substr_replace($packet, $packet[-1] ^ "\x01", -1, 1);
    $client = TestServer::core(integrityLimit: 3);
    $server = new TestServer();
    $server->receive((string) $client->transmit(0), 0);
    $flight = [];

    while (($datagram = $server->transmit(0)) !== null) {
        $flight = [...$flight, ...Packets::split($datagram, \strlen(TestServer::CLIENT_SCID))];
    }

    $type = static fn(string $packet): ?PacketType => Packets::peek($packet, \strlen(TestServer::CLIENT_SCID))[0] ?? null;
    $handshake = array_values(array_filter($flight, static fn(string $packet): bool => $type($packet) === PacketType::Handshake));

    foreach ($flight as $packet) {
        if ($type($packet) === PacketType::Initial) {
            $client->receive($packet, 0);
        }
    }

    $client->receive($forge($handshake[0]), 0);
    $link = new Link($client, $server);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue();

    $client->receive($forge($server->seal([new Ping()])), $link->now);
    $client->receive($server->seal([new Ping()]), $link->now);
    $client->receive($forge($server->seal([new Ping()])), $link->now);
    $silent = $client->failure();
    $client->receive($forge($server->seal([new Ping()])), $link->now);

    expect($silent)->toBeNull()
        ->and($client->failure()?->failure)->toBe(NetworkFailure::Closed)
        ->and($client->failure()?->getMessage())->toContain('AEAD_LIMIT_REACHED (0xf)')->toContain('More than 3 packets failed authentication')
        ->and($link->run(static fn(): bool => $server->close !== null, 5_000 * Link::MS))->toBeTrue()
        ->and($server->close)->toEqual(new ConnectionClose(false, TransportError::AeadLimitReached->value, 0, 'More than 3 packets failed authentication on this connection, the integrity limit of its cipher (RFC 9001 section 6.6).'));
});

it('counts no packet that opens, and none it has no keys for, towards the integrity limit', function (): void {
    $client = TestServer::core(integrityLimit: 0);
    $server = new TestServer();
    $link = new Link($client, $server, down: ['duplicate' => 0.5, 'reorder' => 0.5]);

    expect($link->run(static fn(): bool => $server->handshakeDoneAcked, 5_000 * Link::MS))->toBeTrue();

    $id = (int) $client->openBidirectional();
    $client->write($id, str_repeat('x', 50_000), true);
    $echoed = 0;

    expect($link->run(static function () use ($client, $id, &$echoed): bool {
        $echoed += \strlen($client->read($id));

        return $client->finished($id);
    }, 20_000 * Link::MS))->toBeTrue()
        ->and($echoed)->toBe(50_000)
        ->and($link->sent['down'])->not->toBe([])
        ->and($client->failure())->toBeNull();
});
