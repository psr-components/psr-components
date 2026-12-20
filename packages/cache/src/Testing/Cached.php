<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Testing;

use DateTimeImmutable;

final readonly class Cached
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        public string $key,
        public mixed $value,
        public ?DateTimeImmutable $expiresAt,
        public array $tags,
    ) {}
}
