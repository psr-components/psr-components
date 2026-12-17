<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Exceptions;

use InvalidArgumentException;
use Throwable;

final class InvalidTime extends InvalidArgumentException
{
    public function __construct(
        public readonly string $time,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            "Cannot read \"{$time}\" as a time. Use a date and time DateTimeImmutable accepts, such as \"2026-01-01 09:00:00\".",
            previous: $previous,
        );
    }
}
