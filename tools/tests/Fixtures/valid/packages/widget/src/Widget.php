<?php

declare(strict_types=1);

namespace PsrComponents\Widget;

final class Widget
{
    public const int LIMIT = 10;

    private const int HIDDEN = 1;

    public function __construct(public readonly int $size = 1, private readonly int $secret = 0) {}

    public function resize(int $size): self
    {
        return new self(min($size, self::LIMIT), $this->secret + self::HIDDEN);
    }

    private function shrink(): void {}
}
