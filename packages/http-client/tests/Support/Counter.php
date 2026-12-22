<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

final class Counter
{
    public int $count = 0;

    public function __invoke(): void
    {
        ++$this->count;
    }
}
