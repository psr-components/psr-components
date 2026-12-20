<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

/**
 * @internal
 */
final readonly class Deadline
{
    private function __construct(private int $at) {}

    public static function in(float $seconds): self
    {
        return new self(hrtime(true) + (int) ($seconds * 1e9));
    }

    public function remaining(): float
    {
        return (float) max(0, $this->at - hrtime(true)) / 1e9;
    }

    public function passed(): bool
    {
        return hrtime(true) >= $this->at;
    }

    public function earlier(self $other): self
    {
        return $other->at < $this->at ? $other : $this;
    }
}
