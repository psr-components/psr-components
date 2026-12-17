<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http1;

final readonly class Framing
{
    private function __construct(public FramingKind $kind, public int $length = 0) {}

    public static function none(): self
    {
        return new self(FramingKind::None);
    }

    public static function length(int $length): self
    {
        return new self(FramingKind::Length, $length);
    }

    public static function chunked(): self
    {
        return new self(FramingKind::Chunked);
    }

    public static function untilClose(): self
    {
        return new self(FramingKind::UntilClose);
    }
}
