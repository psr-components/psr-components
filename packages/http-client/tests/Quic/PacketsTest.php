<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Quic\Php\InitialSecrets;
use PsrComponents\Http\Client\Internal\Quic\Php\Keys;
use PsrComponents\Http\Client\Internal\Quic\Php\Packet;
use PsrComponents\Http\Client\Internal\Quic\Php\Packets;
use PsrComponents\Http\Client\Internal\Quic\Php\PacketType;
use PsrComponents\Http\Client\Internal\Quic\Php\ProtocolError;
use PsrComponents\Http\Client\Internal\Quic\Php\RetryIntegrity;
use PsrComponents\Http\Client\Internal\Quic\Php\TransportError;
use PsrComponents\Http\Client\Internal\Quic\VarInt;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Tests\Support\Quic\Forge;
use PsrComponents\Http\Client\Tests\Support\Quic\RfcVectors;

$keysFor = static fn(CipherSuite $suite): Keys => Keys::derive($suite, str_repeat("\x5a", $suite->hashLength()));

it('peeks and opens the RFC 9001 A.2 client Initial', function (): void {
    [$client] = InitialSecrets::for(RfcVectors::bytes(RfcVectors::DCID));
    $packet = RfcVectors::bytes(RfcVectors::CLIENT_INITIAL_PACKET);

    $opened = Packets::open($packet, $client, -1, 8);

    expect(Packets::peek($packet, 8))->toBe([PacketType::Initial, RfcVectors::bytes(RfcVectors::DCID)])
        ->and($opened)->toBeInstanceOf(Packet::class)
        ->and($opened->type)->toBe(PacketType::Initial)
        ->and($opened->version)->toBe(1)
        ->and($opened->dcid)->toBe(RfcVectors::bytes(RfcVectors::DCID))
        ->and($opened->scid)->toBe('')
        ->and($opened->token)->toBe('')
        ->and($opened->packetNumber)->toBe(2)
        ->and($opened->keyPhase)->toBeFalse()
        ->and($opened->payload)->toBe(str_pad(RfcVectors::bytes(RfcVectors::CLIENT_INITIAL_CRYPTO_FRAME), 1162, "\0"));
});

it('peeks and opens the RFC 9001 A.3 server Initial', function (): void {
    [, $server] = InitialSecrets::for(RfcVectors::bytes(RfcVectors::DCID));
    $packet = RfcVectors::bytes(RfcVectors::SERVER_INITIAL_PACKET);

    $opened = Packets::open($packet, $server, 0, 8);

    expect(Packets::peek($packet, 8))->toBe([PacketType::Initial, ''])
        ->and($opened->packetNumber)->toBe(1)
        ->and($opened->scid)->toBe(RfcVectors::bytes('f067a5502a4262b5'))
        ->and($opened->dcid)->toBe('')
        ->and(bin2hex(substr($opened->payload, 0, 12)))->toBe('020000000006004' . '05a020000');
});

it('splits the RFC 9001 A.3 server Initial coalesced with a sealed Handshake packet', function () use ($keysFor): void {
    $handshakeKeys = $keysFor(CipherSuite::Aes128GcmSha256);
    $initial = RfcVectors::bytes(RfcVectors::SERVER_INITIAL_PACKET);
    $handshake = Packets::seal(PacketType::Handshake, '', 'srv', '', 0, -1, "\x01", $handshakeKeys);
    $short = Packets::seal(PacketType::OneRtt, 'abcd', '', '', 0, -1, "\x01", $handshakeKeys);

    expect(Packets::split($initial . $handshake . $short, 4))->toBe([$initial, $handshake, $short])
        ->and(Packets::split($initial, 8))->toBe([$initial])
        ->and(Packets::split('', 8))->toBe([])
        ->and(Packets::peek($handshake, 4))->toBe([PacketType::Handshake, ''])
        ->and(Packets::peek($short, 4))->toBe([PacketType::OneRtt, 'abcd']);
});

it('seals and opens every packet type with every suite', function (CipherSuite $suite, PacketType $type, bool $keyPhase) use ($keysFor): void {
    $keys = $keysFor($suite);
    $token = $type === PacketType::Initial ? 'retry-token' : '';
    $scid = $type === PacketType::OneRtt ? '' : 'source-id';
    $sealed = Packets::seal($type, 'dest-id!', $scid, $token, 0x1_0005, 0x1_0000, 'frames', $keys, $keyPhase);

    $opened = Packets::open($sealed, $keys, 0x1_0003, 8);

    expect($opened->type)->toBe($type)
        ->and($opened->dcid)->toBe('dest-id!')
        ->and($opened->scid)->toBe($scid)
        ->and($opened->token)->toBe($token)
        ->and($opened->packetNumber)->toBe(0x1_0005)
        ->and($opened->payload)->toBe('frames')
        ->and($opened->keyPhase)->toBe($type === PacketType::OneRtt && $keyPhase)
        ->and(Packets::peek($sealed, 8))->toBe([$type, 'dest-id!']);
})->with([CipherSuite::Aes128GcmSha256, CipherSuite::Aes256GcmSha384, CipherSuite::ChaCha20Poly1305Sha256])
    ->with([PacketType::Initial, PacketType::Handshake, PacketType::OneRtt])
    ->with([false, true]);

it('encodes packet numbers in the shortest form the peer can decode', function () use ($keysFor): void {
    $keys = $keysFor(CipherSuite::Aes128GcmSha256);

    $short = Packets::seal(PacketType::OneRtt, 'dest-id!', '', '', 5, 4, "\x01", $keys);
    $long = Packets::seal(PacketType::OneRtt, 'dest-id!', '', '', 0x3000_0000, 0, "\x01", $keys);

    expect(strlen($short))->toBe(1 + 8 + 1 + 3 + 16)
        ->and(strlen($long))->toBe(1 + 8 + 4 + 1 + 16)
        ->and(Packets::open($short, $keys, 4, 8)->payload)->toBe("\x01\0\0")
        ->and(Packets::open($long, $keys, 0x2fff_ffff, 8)->packetNumber)->toBe(0x3000_0000);
});

it('pads the payload so a header protection sample exists', function () use ($keysFor): void {
    $keys = $keysFor(CipherSuite::ChaCha20Poly1305Sha256);

    $sealed = Packets::seal(PacketType::Handshake, 'd', 's', '', 1, 0, '', $keys);

    expect(Packets::open($sealed, $keys, 0, 0)->payload)->toBe("\0\0\0");
});

it('refuses to seal a type it cannot protect', function (PacketType $type): void {
    Packets::seal($type, 'd', 's', '', 0, -1, "\x01", Keys::derive(CipherSuite::Aes128GcmSha256, str_repeat("\0", 32)));
})->with([PacketType::ZeroRtt, PacketType::Retry, PacketType::VersionNegotiation])->throws(LogicException::class);

it('drops malformed datagrams without raising anything', function (string $datagram): void {
    set_error_handler(static function (int $number, string $message): never {
        throw new ErrorException($message, 0, $number);
    });

    try {
        $keys = Keys::derive(CipherSuite::Aes128GcmSha256, str_repeat("\0", 32));

        expect(Packets::split($datagram, 8))->toBe([])
            ->and(Packets::peek($datagram, 8))->toBeNull()
            ->and(Packets::open($datagram, $keys, 0, 8))->toBeNull();
    } finally {
        restore_error_handler();
    }
})->with(function (): Generator {
    $initial = RfcVectors::bytes(RfcVectors::SERVER_INITIAL_PACKET);
    $long = static fn(int $first, int $version, string $dcid, string $scid, string $rest = ''): string => chr($first) . pack('N', $version) . chr(strlen($dcid)) . $dcid . chr(strlen($scid)) . $scid . $rest;

    yield 'empty' => [''];
    yield 'only a first byte' => ["\xc0"];
    yield 'truncated version' => ["\xc0\0\0"];
    yield 'truncated connection id' => ["\xc0\0\0\0\x01\x08abc"];
    yield 'truncated token length' => [$long(0xc0, 1, 'd', 's')];
    yield 'token beyond datagram' => [$long(0xc0, 1, 'd', 's', "\x3f")];
    yield 'truncated length field' => [$long(0xe0, 1, 'd', 's', "\x40")];
    yield 'length beyond the datagram' => [substr($initial, 0, -1)];
    yield 'truncated mid header' => [substr($initial, 0, 12)];
    yield 'destination id of 21 bytes' => [$long(0xe0, 1, str_repeat('d', 21), 's', VarInt::encode(30) . str_repeat("\0", 30))];
    yield 'source id of 21 bytes' => [$long(0xe0, 1, 'd', str_repeat('s', 21), VarInt::encode(30) . str_repeat("\0", 30))];
    yield 'unknown version' => [$long(0xe0, 0xff00001d, 'd', 's', VarInt::encode(30) . str_repeat("\0", 30))];
    yield 'long header without the fixed bit' => [$long(0xa0, 1, 'd', 's', VarInt::encode(30) . str_repeat("\0", 30))];
    yield 'short header without the fixed bit' => ["\x00" . str_repeat("\0", 40)];
    yield 'short header shorter than the connection id' => ["\x40abc"];
    yield '0-RTT packet' => [$long(0xd0, 1, 'd', 's', VarInt::encode(30) . str_repeat("\0", 30))];
});

it('drops packets that cannot be decrypted or sampled', function () use ($keysFor): void {
    $keys = $keysFor(CipherSuite::Aes128GcmSha256);
    $other = $keysFor(CipherSuite::Aes256GcmSha384);
    $sealed = Packets::seal(PacketType::OneRtt, 'dest-id!', '', '', 9, 8, 'payload', $keys);
    $flipped = substr($sealed, 0, -1) . chr(ord($sealed[strlen($sealed) - 1]) ^ 1);
    $initial = Packets::seal(PacketType::Initial, 'd', 's', 't', 9, 8, 'payload', $keys);
    $tooShortForSample = "\x40abcdefgh" . str_repeat("\x07", 3 + 16);

    expect(Packets::open($flipped, $keys, 8, 8))->toBeNull()
        ->and(Packets::open($sealed, $other, 8, 8))->toBeNull()
        ->and(Packets::open($sealed, $keys, 8, 7))->toBeNull()
        ->and(Packets::open($tooShortForSample, $keys, 8, 8))->toBeNull()
        ->and(Packets::open(substr($tooShortForSample, 0, -1), $keys, 8, 8))->toBeNull()
        ->and(Packets::open(substr($sealed, 0, 1 + 8 + 3), $keys, 8, 8))->toBeNull()
        ->and(Packets::open($initial, $keys, 8, 8)?->payload)->toBe('payload')
        ->and(Packets::open($initial . 'trailing', $keys, 8, 8)?->payload)->toBe('payload');
});

it('opens a packet whose sample ends exactly at the end of the packet', function () use ($keysFor): void {
    $keys = $keysFor(CipherSuite::Aes128GcmSha256);
    $sealed = Packets::seal(PacketType::OneRtt, 'abcdefgh', '', '', 1, 0, '', $keys);

    expect(strlen($sealed))->toBe(1 + 8 + 1 + 3 + 16)
        ->and(Packets::open($sealed, $keys, 0, 8)?->packetNumber)->toBe(1)
        ->and(Packets::open(substr($sealed, 0, -1), $keys, 0, 8))->toBeNull();
});

it('does not open Retry or Version Negotiation packets', function (): void {
    $keys = Keys::derive(CipherSuite::Aes128GcmSha256, str_repeat("\0", 32));
    $retry = RfcVectors::bytes(RfcVectors::RETRY_PACKET);
    $negotiation = "\x80\0\0\0\0\x01d\x01s" . pack('N', 1);

    expect(Packets::open($retry, $keys, 0, 8))->toBeNull()
        ->and(Packets::open($negotiation, $keys, 0, 8))->toBeNull()
        ->and(Packets::peek($retry, 8))->toBe([PacketType::Retry, ''])
        ->and(Packets::peek($negotiation, 8))->toBe([PacketType::VersionNegotiation, 'd'])
        ->and(Packets::split($retry . 'x', 8))->toBe([$retry . 'x']);
});

it('closes with PROTOCOL_VIOLATION when reserved bits are set after decryption', function (string $header, string $payload, Keys $keys): void {
    $packet = Forge::protect($keys, $header, 7, $payload);

    try {
        Packets::open($packet, $keys, 6, 4);
        $this->fail('Expected a ProtocolError.');
    } catch (ProtocolError $error) {
        expect($error->getCode())->toBe(TransportError::ProtocolViolation->value);
    }
})->with(function (): Generator {
    $keys = Keys::derive(CipherSuite::Aes128GcmSha256, str_repeat("\x11", 32));

    yield 'short header' => ["\x48abcd\x07", "\x01\0\0", $keys];
    yield 'short header, other reserved bit' => ["\x50abcd\x07", "\x01\0\0", $keys];
    yield 'long header' => ["\xe4" . pack('N', 1) . "\x01d\x01s" . VarInt::encode(1 + 3 + 16) . "\x07", "\x01\0\0", $keys];
});

it('accepts zero reserved bits and the key phase bit from the forge', function (): void {
    $keys = Keys::derive(CipherSuite::Aes128GcmSha256, str_repeat("\x11", 32));
    $packet = Forge::protect($keys, "\x44abcd\x07", 7, "\x01\0\0");

    $opened = Packets::open($packet, $keys, 6, 4);

    expect($opened->keyPhase)->toBeTrue()
        ->and($opened->packetNumber)->toBe(7);
});

it('parses the RFC 9001 A.4 Retry packet', function (): void {
    $retry = RfcVectors::bytes(RfcVectors::RETRY_PACKET);

    $parsed = Packets::retry($retry);

    expect($parsed)->toBe([
        'scid' => RfcVectors::bytes('f067a5502a4262b5'),
        'token' => 'token',
        'tag' => RfcVectors::bytes('04a265ba2eff4d829058fb3f0f2496ba'),
    ])->and(RetryIntegrity::verify(RfcVectors::bytes(RfcVectors::DCID), $retry))->toBeTrue()
        ->and(Packets::retry(substr($retry, 0, -17)))->toBeNull()
        ->and(Packets::retry(RfcVectors::bytes(RfcVectors::SERVER_INITIAL_PACKET)))->toBeNull()
        ->and(Packets::retry(''))->toBeNull()
        ->and(Packets::retry("\xf0" . pack('N', 1) . "\x01d\x01sshort"))->toBeNull();
});

it('lists the versions of a Version Negotiation packet', function (): void {
    $negotiation = "\x8a\0\0\0\0\x04abcd\x02ef" . pack('N*', 1, 0xff00001d, 0x6b3343cf);

    expect(Packets::versions($negotiation))->toBe([1, 0xff00001d, 0x6b3343cf])
        ->and(Packets::versions("\x8a\0\0\0\0\x04abcd\x02ef"))->toBeNull()
        ->and(Packets::versions($negotiation . "\x01"))->toBeNull()
        ->and(Packets::versions(RfcVectors::bytes(RfcVectors::SERVER_INITIAL_PACKET)))->toBeNull()
        ->and(Packets::versions("\x8a\0\0\0\0\x04ab"))->toBeNull()
        ->and(Packets::versions(''))->toBeNull();
});

it('accepts a Version Negotiation packet with long connection ids and no fixed bit', function (): void {
    $negotiation = "\x80\0\0\0\0\xff" . str_repeat('d', 255) . "\0" . pack('N', 1);

    expect(Packets::versions($negotiation))->toBe([1])
        ->and(Packets::peek($negotiation, 8)[0])->toBe(PacketType::VersionNegotiation);
});

it('splits arbitrary bytes into contiguous prefixes and opens none of them', function (int $seed): void {
    $keys = Keys::derive(CipherSuite::Aes128GcmSha256, str_repeat("\0", 32));
    $random = new Random\Randomizer(new Random\Engine\Mt19937($seed));
    $bytes = $random->getBytes($random->getInt(1, 80));
    $bytes[0] = chr(ord($bytes[0]) | 0x40);

    $packets = Packets::split($bytes, 8);
    $joined = implode('', $packets);

    expect($joined)->toBe(substr($bytes, 0, strlen($joined)));

    foreach ($packets as $packet) {
        expect(Packets::peek($packet, 8))->not->toBeNull()
            ->and(Packets::open($packet, $keys, 0, 8))->toBeNull();
    }
})->with(range(0, 255));
