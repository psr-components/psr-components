<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use DateTimeImmutable;

/**
 * @internal
 */
final class Circuit
{
    public int $failures = 0;

    public ?DateTimeImmutable $until = null;

    public ?DateTimeImmutable $trial = null;

    public int $generation = 0;

    public int $inFlight = 0;
}
