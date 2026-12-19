<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final class Pipeline
{
    /** @var list<Timer> */
    public array $stages;

    public function __construct(public int $size = 1, Timer ...$stages)
    {
        $this->stages = array_values($stages);
    }
}
