<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

final readonly class Retrying
{
    /** @var list<string> */
    public array $tags;

    public function __construct(public Timer $timer, public int $retries = 3, string ...$tags)
    {
        $this->tags = array_values($tags);
    }
}
