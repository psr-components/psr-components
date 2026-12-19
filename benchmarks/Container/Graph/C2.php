<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Container\Graph;

final readonly class C2
{
    public function __construct(public C1 $a, public C1 $b) {}
}
