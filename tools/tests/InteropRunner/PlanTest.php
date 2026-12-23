<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Tools\InteropRunner\Plan;

it('expects the client to pass the in-scope Runner cases', function (): void {
    expect(Plan::expected())->toBe(['handshake', 'transfer', 'multiplexing', 'retry', 'chacha20', 'keyupdate', 'http3', 'longrtt', 'handshakeloss', 'transferloss', 'handshakecorruption', 'transfercorruption', 'blackhole', 'ipv6', 'amplificationlimit']);
});

it('plans the TESTCASE the pinned Runner gives the client for each expected test', function (string $test, string $testcase): void {
    expect(Plan::expected())->toContain($test)
        ->and(Plan::for($testcase))->toBeInstanceOf(Plan::class);
})->with([
    'handshake' => ['handshake', 'handshake'],
    'transfer' => ['transfer', 'transfer'],
    'multiplexing' => ['multiplexing', 'transfer'],
    'retry' => ['retry', 'retry'],
    'chacha20' => ['chacha20', 'chacha20'],
    'keyupdate' => ['keyupdate', 'keyupdate'],
    'http3' => ['http3', 'http3'],
    'longrtt' => ['longrtt', 'handshake'],
    'handshakeloss' => ['handshakeloss', 'multiconnect'],
    'transferloss' => ['transferloss', 'transfer'],
    'handshakecorruption' => ['handshakecorruption', 'multiconnect'],
    'transfercorruption' => ['transfercorruption', 'transfer'],
    'blackhole' => ['blackhole', 'transfer'],
    'ipv6' => ['ipv6', 'transfer'],
    'amplificationlimit' => ['amplificationlimit', 'transfer'],
]);

it('plans no Runner test name the client never receives as a TESTCASE, and no TESTCASE outside the expected tests', function (string $name): void {
    expect(Plan::for($name))->toBeNull();
})->with(['handshakeloss', 'handshakecorruption', 'multiplexing', 'longrtt', 'transferloss', 'ipv6', 'amplificationlimit', 'resumption', 'zerortt', 'v2', 'ecn', 'connectionmigration', 'versionnegotiation', '']);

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

it('says whether it speaks HTTP/3', function (): void {
    expect(Plan::for('http3')?->h3())->toBeTrue()
        ->and(Plan::for('transfer')?->h3())->toBeFalse();
});
