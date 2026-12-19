<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use PsrComponents\Container\Lazy;
use RuntimeException;

#[Lazy]
final class Fragile
{
    public string $state = 'ok';

    public function __construct(Tally $tally)
    {
        if (++$tally->count === 1) {
            throw new RuntimeException('first');
        }
    }
}
