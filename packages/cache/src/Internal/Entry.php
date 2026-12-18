<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Internal;

/**
 * @internal
 */
final readonly class Entry
{
    /**
     * @param array<array-key, int> $tags
     */
    public function __construct(
        public mixed $payload,
        public bool $serialized,
        public ?float $expiresAt,
        public float $delta,
        public array $tags,
    ) {}
}
