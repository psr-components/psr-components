<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final readonly class Completed
{
    public function __construct(public string $alpn, public string $transportParameters) {}
}
