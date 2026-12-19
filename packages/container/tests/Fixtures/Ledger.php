<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use PsrComponents\Container\Lazy;

#[Lazy]
final readonly class Ledger
{
    public function __construct(public Timer $timer, public Tally $tally)
    {
        $tally->count++;
    }
}
