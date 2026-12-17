<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Events;

final readonly class CircuitClosed
{
    public function __construct(
        public string $origin,
    ) {}
}
