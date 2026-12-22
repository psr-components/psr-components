<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\AltSvc;

/**
 * @internal
 */
final readonly class Alternative
{
    public function __construct(
        public string $protocol,
        public string $host,
        public int $port,
        public int $maxAge,
    ) {}
}
