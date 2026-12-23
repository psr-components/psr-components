<?php

declare(strict_types=1);

namespace PsrComponents\Tools\InteropRunner;

use Closure;
use PsrComponents\Http\Client\Internal\Quic\Php\Interop;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;

final readonly class Plan
{
    public const string HQ = 'hq-interop';

    public const string H3 = 'h3';

    private const int KEY_UPDATE_AFTER = 10;

    private const string PER_CONNECTION = 'multiconnect';

    private const array CLIENT_TESTCASES = ['handshake', 'transfer', 'retry', 'chacha20', 'keyupdate', 'http3', self::PER_CONNECTION];

    private const array RUNNER_TESTS = [
        'handshake',
        'transfer',
        'multiplexing',
        'retry',
        'chacha20',
        'keyupdate',
        'http3',
        'longrtt',
        'handshakeloss',
        'transferloss',
        'handshakecorruption',
        'transfercorruption',
        'blackhole',
        'ipv6',
        'amplificationlimit',
    ];

    /** @param list<CipherSuite>|null $suites */
    private function __construct(
        public string $alpn = self::HQ,
        public ?array $suites = null,
        public ?int $keyUpdateAfter = null,
        public bool $perConnection = false,
    ) {}

    /** @return list<string> */
    public static function expected(): array
    {
        return self::RUNNER_TESTS;
    }

    public static function for(string $testcase): ?self
    {
        if (!\in_array($testcase, self::CLIENT_TESTCASES, true)) {
            return null;
        }

        return match ($testcase) {
            'http3' => new self(self::H3),
            'chacha20' => new self(suites: [CipherSuite::ChaCha20Poly1305Sha256]),
            'keyupdate' => new self(keyUpdateAfter: self::KEY_UPDATE_AFTER),
            self::PER_CONNECTION => new self(perConnection: true),
            default => new self(),
        };
    }

    public function h3(): bool
    {
        return $this->alpn === self::H3;
    }

    /** @param (Closure(string): void)|null $keyLog */
    public function interop(?Closure $keyLog): Interop
    {
        return new Interop($this->suites, $this->keyUpdateAfter, $keyLog);
    }
}
