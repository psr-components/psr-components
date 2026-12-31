<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Exceptions\InvalidOption;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\Internal\TlsClients;
use PsrComponents\Http\Client\Internal\TlsContext;
use PsrComponents\Http\Client\NetworkFailure;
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

it('is strict by default and takes legacy by name, in insecure() too', fn() => expect([new Tls()->legacy, new Tls(legacy: true)->legacy, Tls::insecure(legacy: true)->legacy, Tls::insecure(legacy: true)->verify])->toBe([false, true, true, false]));

it('makes a verifying TlsClient for a host name with its CA file, its CA path and the protocols given', function (): void {
    $client = TlsClients::of(new Tls(caFile: __FILE__, caPath: __DIR__), 'api.example.com', ['h2', 'http/1.1']);

    expect([$client->name, $client->alpn, $client->caFile, $client->caPath, $client->verify, $client->legacy])->toBe(['api.example.com', ['h2', 'http/1.1'], __FILE__, __DIR__, true, false]);
});

it('names no host for an IP address, bracketed or not', fn(string $host) => expect(TlsClients::of(new Tls(), $host, ['http/1.1'])->name)->toBeNull())
    ->with(['127.0.0.1', '[::1]', '::1', 'fe80::1%en0', '[fe80::1%en0]']);

it('passes insecure and legacy on', function (): void {
    $client = TlsClients::of(Tls::insecure(legacy: true), 'localhost', ['http/1.1']);

    expect([$client->verify, $client->legacy])->toBe([false, true]);
});

it('fails as Resolve, naming the host, for a host no certificate can be checked against', function (string $host): void {
    expect(fn() => TlsClients::of(new Tls(), $host, ['http/1.1']))->toThrow(function (Failure $failure) use ($host): void {
        expect([$failure->failure, str_contains($failure->getMessage(), substr($host, 0, 40))])->toBe([NetworkFailure::Resolve, true]);
    });
})->with(['a~b.example', str_repeat('a', 254), '1.2.3.4%en0']);

it('passes legacy on for a verifying Tls', function (): void {
    expect(TlsClients::of(new Tls(legacy: true), 'api.example.com', ['http/1.1'])->legacy)->toBeTrue();
});

it('rejects authorities that do not exist', function (Closure $make, string $option, string $message): void {
    expect($make)->toThrow(function (InvalidOption $error) use ($option, $message): void {
        expect($error->option)->toBe($option)->and($error->getMessage())->toBe($message);
    });
})->with([
    'file' => [fn(): Tls => new Tls(caFile: '/missing/ca.pem'), 'caFile', 'The caFile option points to /missing/ca.pem, which does not exist. Pass the path of a PEM file of trusted certificates.'],
    'directory' => [fn(): Tls => new Tls(caPath: '/missing/certs'), 'caPath', 'The caPath option points to /missing/certs, which does not exist. Pass the path of a directory of trusted certificates.'],
]);
