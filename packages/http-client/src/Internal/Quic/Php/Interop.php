<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use Closure;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;

/**
 * @internal
 */
final readonly class Interop
{
    /**
     * @param list<CipherSuite>|null $suites
     * @param (Closure(string): void)|null $keyLog
     */
    public function __construct(
        public ?array $suites = null,
        public ?int $keyUpdateAfter = null,
        public ?Closure $keyLog = null,
        public ?int $integrityLimit = null,
    ) {}
}
