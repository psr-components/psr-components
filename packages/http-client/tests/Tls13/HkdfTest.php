<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Hkdf;

it('matches RFC 5869 test case 1', function (): void {
    $ikm = str_repeat("\x0b", 22);
    $salt = hex2bin('000102030405060708090a0b0c');
    $info = hex2bin('f0f1f2f3f4f5f6f7f8f9');

    $prk = Hkdf::extract('sha256', $salt, $ikm);

    expect(bin2hex($prk))->toBe('077709362c2e32df0ddc3f0dc47bba6390b6c73bb50f9c3122ec844ad7c2b3e5')
        ->and(bin2hex(Hkdf::expand('sha256', $prk, $info, 42)))
        ->toBe('3cb25f25faacd57a90434f64d0362f2a2d2d0a90cf1a5a4c5db02d56ecc4c5bf34007208d5b887185865');
});

it('treats an empty salt as zero bytes of the hash length', function (): void {
    expect(Hkdf::extract('sha256', '', 'ikm'))->toBe(Hkdf::extract('sha256', str_repeat("\0", 32), 'ikm'))
        ->and(Hkdf::extract('sha384', '', 'ikm'))->toBe(Hkdf::extract('sha384', str_repeat("\0", 48), 'ikm'));
});

it('derives the QUIC v1 client initial secret', function (): void {
    $salt = hex2bin('38762cf7f55934b34d179ae6a4c80cadccbb7f0a');
    $initial = Hkdf::extract('sha256', $salt, hex2bin('8394c8f03e515708'));
    $client = Hkdf::expandLabel('sha256', $initial, 'client in', '', 32);

    expect(bin2hex($initial))->toBe('7db5df06e7a69e432496adedb00851923595221596ae2ae9fb8115c1e9ed0a44')
        ->and(bin2hex($client))->toBe('c00cf151ca5be075ed0ebfb5c80323c42d6b7db67881289af4008f1f6c357aea')
        ->and(bin2hex(Hkdf::expandLabel('sha256', $client, 'quic key', '', 16)))->toBe('1f369613dd76d5467730efcbe3b1a22d');
});

it('derives a secret from a transcript hash', function (): void {
    $hash = hash('sha256', 'transcript', true);

    expect(Hkdf::deriveSecret('sha256', 'secret', 'derived', $hash))
        ->toBe(Hkdf::expandLabel('sha256', 'secret', 'derived', $hash, 32));
});

it('rejects an output longer than 255 hash blocks', function (): void {
    Hkdf::expand('sha256', str_repeat('a', 32), '', 255 * 32 + 1);
})->throws(LogicException::class);
