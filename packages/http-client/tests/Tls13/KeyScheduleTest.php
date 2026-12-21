<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\KeySchedule;
use PsrComponents\Http\Client\Tests\Tls13\Rfc8448;

it('reproduces the RFC 8448 simple handshake secrets', function (): void {
    $schedule = new KeySchedule(CipherSuite::Aes128GcmSha256);

    [$clientHandshake, $serverHandshake] = $schedule->handshakeSecrets(
        hex2bin(Rfc8448::SHARED_SECRET),
        hex2bin(Rfc8448::HELLO_HASH),
    );

    expect(bin2hex($clientHandshake))->toBe(Rfc8448::CLIENT_HANDSHAKE_TRAFFIC_SECRET)
        ->and(bin2hex($serverHandshake))->toBe(Rfc8448::SERVER_HANDSHAKE_TRAFFIC_SECRET);

    [$clientApplication, $serverApplication] = $schedule->applicationSecrets(hex2bin(Rfc8448::SERVER_FINISHED_HASH));

    expect(bin2hex($clientApplication))->toBe(Rfc8448::CLIENT_APPLICATION_TRAFFIC_SECRET)
        ->and(bin2hex($serverApplication))->toBe(Rfc8448::SERVER_APPLICATION_TRAFFIC_SECRET);

    expect(bin2hex($schedule->finished($serverHandshake, hex2bin(Rfc8448::CERTIFICATE_VERIFY_HASH))))
        ->toBe(Rfc8448::SERVER_VERIFY_DATA)
        ->and(bin2hex($schedule->finished($clientHandshake, hex2bin(Rfc8448::SERVER_FINISHED_HASH))))
        ->toBe(Rfc8448::CLIENT_VERIFY_DATA);
});

it('derives the handshake secrets only once', function (): void {
    $schedule = new KeySchedule(CipherSuite::Aes128GcmSha256);
    $schedule->handshakeSecrets(hex2bin(Rfc8448::SHARED_SECRET), hex2bin(Rfc8448::HELLO_HASH));
    $schedule->handshakeSecrets(hex2bin(Rfc8448::SHARED_SECRET), hex2bin(Rfc8448::HELLO_HASH));
})->throws(LogicException::class, 'once');

it('refuses application secrets before the handshake secrets exist', function (): void {
    new KeySchedule(CipherSuite::Aes128GcmSha256)->applicationSecrets(str_repeat("\0", 32));
})->throws(LogicException::class);
