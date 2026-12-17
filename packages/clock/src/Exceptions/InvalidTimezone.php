<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Exceptions;

use InvalidArgumentException;
use Throwable;

final class InvalidTimezone extends InvalidArgumentException
{
    public function __construct(
        public readonly string $timezone,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            "Unknown timezone \"{$timezone}\". Use an identifier from DateTimeZone::listIdentifiers(), such as \"UTC\" or \"Europe/Paris\".",
            previous: $previous,
        );
    }
}
