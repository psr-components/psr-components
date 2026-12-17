<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use DateTimeImmutable;

final class Circuit
{
    public int $failures = 0;

    public ?DateTimeImmutable $until = null;
}
