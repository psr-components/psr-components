<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures\Roots;

final readonly class Record
{
    public function __construct(public string $name) {}
}
