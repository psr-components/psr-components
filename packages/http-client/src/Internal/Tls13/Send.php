<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final readonly class Send
{
    public function __construct(public Epoch $epoch, public string $bytes) {}
}
