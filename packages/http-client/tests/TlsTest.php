<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Internal\TlsContext;
use PsrComponents\Http\Client\Tls;

it('verifies peers by default', function (): void {
    $options = TlsContext::options(new Tls(), 'api.example.com');

    expect(new Tls()->verify)->toBeTrue()
        ->and($options['verify_peer'])->toBeTrue()
        ->and($options['verify_peer_name'])->toBeTrue()
        ->and($options['peer_name'])->toBe('api.example.com')
        ->and($options['SNI_enabled'])->toBeTrue()
        ->and($options['crypto_method'])->toBe(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)
        ->and($options)->not->toHaveKeys(['cafile', 'capath', 'allow_self_signed']);
});

it('trusts the authorities it is given', function (): void {
    $tls = new Tls(caFile: __FILE__, caPath: __DIR__);
    $options = TlsContext::options($tls, 'localhost');

    expect($tls->caFile)->toBe(__FILE__)
        ->and($tls->caPath)->toBe(__DIR__)
        ->and($options['cafile'])->toBe(__FILE__)
        ->and($options['capath'])->toBe(__DIR__);
});

it('turns verification off only when asked by name', function (): void {
    $tls = Tls::insecure();
    $options = TlsContext::options($tls, 'localhost');

    expect($tls->verify)->toBeFalse()
        ->and($options['verify_peer'])->toBeFalse()
        ->and($options['verify_peer_name'])->toBeFalse()
        ->and($options['allow_self_signed'])->toBeTrue();
});

it('rejects authorities that do not exist', function (Closure $make, string $option, string $message): void {
    expect($make)->toThrow(function (InvalidOption $error) use ($option, $message): void {
        expect($error->option)->toBe($option)->and($error->getMessage())->toBe($message);
    });
})->with([
    'file' => [fn(): Tls => new Tls(caFile: '/missing/ca.pem'), 'caFile', 'The caFile option points to /missing/ca.pem, which does not exist. Pass the path of a PEM file of trusted certificates.'],
    'directory' => [fn(): Tls => new Tls(caPath: '/missing/certs'), 'caPath', 'The caPath option points to /missing/certs, which does not exist. Pass the path of a directory of trusted certificates.'],
]);
