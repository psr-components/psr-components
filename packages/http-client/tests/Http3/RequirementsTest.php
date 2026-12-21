<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Http3\Requirements;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tls;

it('names what ext-openssl lacks', function (Capabilities $lacking, string $missing): void {
    expect(Requirements::problem(new Tls(), $lacking, 'Linux', static fn(string $name): string => ''))
        ->toBe('needs ' . $missing . ' from ext-openssl, which this PHP build lacks. Use a PHP built against OpenSSL 3 or later, or pass Http3::Off');
})->with([
    'everything' => [new Capabilities([], false, false, false, false), 'aes-128-gcm, aes-128-ecb, X25519 or secp256r1 key exchange, RSA-PSS signature verification'],
    'RSA-PSS only' => [new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, false, true), 'RSA-PSS signature verification'],
]);

it('names what ext-openssl lacks before the Windows trust store', function (): void {
    expect(Requirements::problem(new Tls(), new Capabilities(['aes-128-ecb'], true, true, true, true), 'Windows', static fn(string $name): string => ''))
        ->toStartWith('needs aes-128-gcm from ext-openssl');
});

it('asks for a CA bundle on Windows when nothing names one', function (string|false $unset): void {
    expect(Requirements::problem(new Tls(), new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, true, true), 'Windows', static fn(string $name): string|false => $unset))
        ->toBe("needs a CA bundle on Windows, because the QUIC handshake cannot read the Windows certificate store. Pass new Tls(caFile: '/path/to/cacert.pem') or set openssl.cafile, or pass Http3::Off");
})->with([
    'settings that are empty' => [''],
    'settings PHP does not know' => [false],
]);

it('finds no problem', function (string $trust, string $os, array $ini): void {
    $tls = match ($trust) {
        'caFile' => new Tls(caFile: Certificates::authority()['caFile']),
        'caPath' => new Tls(caPath: sys_get_temp_dir()),
        'insecure' => Tls::insecure(),
        default => new Tls(),
    };

    expect(Requirements::problem($tls, new Capabilities(['aes-128-gcm', 'aes-128-ecb'], true, true, true, true), $os, static fn(string $name): string => $ini[$name] ?? ''))->toBeNull();
})->with([
    'Windows with caFile' => ['caFile', 'Windows', []],
    'Windows with caPath' => ['caPath', 'Windows', []],
    'Windows with openssl.cafile' => ['none', 'Windows', ['openssl.cafile' => 'C:\\certs\\cacert.pem']],
    'Windows with openssl.capath' => ['none', 'Windows', ['openssl.capath' => 'C:\\certs']],
    'Windows without verification' => ['insecure', 'Windows', []],
    'Darwin' => ['none', 'Darwin', []],
    'Linux' => ['none', 'Linux', []],
]);
