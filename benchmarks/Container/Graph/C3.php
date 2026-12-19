<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Container\Graph;

final readonly class C3
{
    public function __construct(public C2 $a, public C1 $b) {}
}
