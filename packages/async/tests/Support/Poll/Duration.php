<?php

declare(strict_types=1);

namespace Time;

final readonly class Duration
{
    private function __construct(
        public int $seconds,
        public int $nanoseconds,
    ) {}

    public static function fromNanoseconds(int $nanoseconds): self
    {
        return new self(intdiv($nanoseconds, 1_000_000_000), $nanoseconds % 1_000_000_000);
    }
}
