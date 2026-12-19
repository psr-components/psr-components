<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Testing;

use DateTimeImmutable;

final readonly class Written
{
    public function __construct(
        public string $key,
        public mixed $value,
        public ?DateTimeImmutable $expiresAt,
    ) {}
}
