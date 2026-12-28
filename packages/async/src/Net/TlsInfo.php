<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

final readonly class TlsInfo
{
    /** @internal */
    public function __construct(public string $version, public string $cipher, public ?string $alpn) {}
}
