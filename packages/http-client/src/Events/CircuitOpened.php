<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Events;

use DateTimeImmutable;

final readonly class CircuitOpened
{
    public function __construct(
        public string $origin,
        public DateTimeImmutable $until,
    ) {}
}
