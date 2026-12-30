<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\TlsPolicy;
use PsrComponents\Async\Net\TlsClient;

it('offers with legacy the strict six first and then exactly seventeen older TLS 1.2 suites, by name', function (): void {
    expect(explode(':', TlsPolicy::LEGACY))->toBe([
        ...explode(':', TlsPolicy::SUITES),
        'ECDHE-ECDSA-AES128-SHA256',
        'ECDHE-RSA-AES128-SHA256',
        'ECDHE-ECDSA-AES256-SHA384',
        'ECDHE-RSA-AES256-SHA384',
        'ECDHE-ECDSA-AES128-SHA',
        'ECDHE-RSA-AES128-SHA',
        'ECDHE-ECDSA-AES256-SHA',
        'ECDHE-RSA-AES256-SHA',
        'DHE-RSA-AES128-GCM-SHA256',
        'DHE-RSA-AES256-GCM-SHA384',
        'DHE-RSA-CHACHA20-POLY1305',
        'AES128-GCM-SHA256',
        'AES256-GCM-SHA384',
        'AES128-SHA256',
        'AES256-SHA256',
        'AES128-SHA',
        'AES256-SHA',
    ])->and(explode(':', TlsPolicy::SUITES))->toBe([
        'ECDHE-ECDSA-AES128-GCM-SHA256',
        'ECDHE-RSA-AES128-GCM-SHA256',
        'ECDHE-ECDSA-AES256-GCM-SHA384',
        'ECDHE-RSA-AES256-GCM-SHA384',
        'ECDHE-ECDSA-CHACHA20-POLY1305',
        'ECDHE-RSA-CHACHA20-POLY1305',
    ]);
});

it('hands OpenSSL the legacy list only for a client made with legacy', function (): void {
    expect([
        TlsPolicy::client(new TlsClient('localhost', legacy: true), null)['ciphers'],
        TlsPolicy::client(TlsClient::insecure(legacy: true), null)['ciphers'],
        TlsPolicy::client(new TlsClient('localhost'), null)['ciphers'],
    ])->toBe([TlsPolicy::LEGACY, TlsPolicy::LEGACY, TlsPolicy::SUITES]);
});

it('names no suite of a kind it never offers, with legacy or without', function (string $kind): void {
    foreach ([...explode(':', TlsPolicy::LEGACY), ...explode(':', TlsPolicy::SUITES)] as $suite) {
        expect($suite)->not->toContain($kind);
    }
})->with(['3DES', 'DES', 'RC4', 'NULL', 'EXP', 'ADH', 'AECDH', 'MD5', 'PSK', 'SRP', 'CAMELLIA', 'ARIA', 'SEED', '@', '!', '+', 'ALL', 'DEFAULT', 'HIGH', 'MEDIUM', 'LOW']);
