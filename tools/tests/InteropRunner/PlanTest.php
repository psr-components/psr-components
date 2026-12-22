<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Tools\InteropRunner\Plan;

it('expects the client to pass the in-scope Runner cases', function (): void {
    expect(Plan::expected())->toBe(['handshake', 'transfer', 'multiplexing', 'retry', 'chacha20', 'keyupdate', 'http3', 'longrtt', 'handshakeloss', 'transferloss', 'handshakecorruption', 'transfercorruption', 'blackhole', 'ipv6', 'amplificationlimit']);
});

it('plans every expected case, the multiconnect case the Runner gives the client for handshakeloss, and no other', function (): void {
    $planned = array_filter(Plan::expected(), static fn(string $testcase): bool => Plan::for($testcase) instanceof Plan);

    expect($planned)->toBe(Plan::expected())
        ->and(Plan::for('multiconnect'))->toBeInstanceOf(Plan::class)
        ->and(Plan::for('resumption'))->toBeNull()
        ->and(Plan::for('rebind-port'))->toBeNull()
        ->and(Plan::for('rebind-addr'))->toBeNull()
        ->and(Plan::for(''))->toBeNull();
});

it('settles the ALPN, suites, key update and connection count per case', function (string $testcase, string $alpn, ?array $suites, ?int $keyUpdateAfter, bool $perConnection): void {
    $plan = Plan::for($testcase);

    expect($plan?->alpn)->toBe($alpn)
        ->and($plan?->suites)->toBe($suites)
        ->and($plan?->keyUpdateAfter)->toBe($keyUpdateAfter)
        ->and($plan?->perConnection)->toBe($perConnection);
})->with([
    'transfer' => ['transfer', 'hq-interop', null, null, false],
    'http3' => ['http3', 'h3', null, null, false],
    'chacha20' => ['chacha20', 'hq-interop', [CipherSuite::ChaCha20Poly1305Sha256], null, false],
    'keyupdate' => ['keyupdate', 'hq-interop', null, 10, false],
    'multiconnect' => ['multiconnect', 'hq-interop', null, null, true],
]);

it('builds the internal interop hooks from the plan and the key log sink', function (): void {
    $sink = static function (string $line): void {};
    $interop = Plan::for('chacha20')?->interop($sink);

    expect($interop?->suites)->toBe([CipherSuite::ChaCha20Poly1305Sha256])
        ->and($interop?->keyUpdateAfter)->toBeNull()
        ->and($interop?->keyLog)->toBe($sink);
});
