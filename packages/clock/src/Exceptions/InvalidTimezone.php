<?php

declare(strict_types=1);

namespace PsrComponents\Clock\Exceptions;

use InvalidArgumentException;
use Throwable;

final class InvalidTimezone extends InvalidArgumentException
{
    /** @internal */
    public function __construct(
        public readonly string $timezone,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Unknown timezone "%s". Use an identifier from DateTimeZone::listIdentifiers(), such as "UTC" or "Europe/Paris".', addcslashes($timezone, "\0..\37\177")),
            previous: $previous,
        );
    }
}
