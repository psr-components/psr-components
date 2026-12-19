<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Container\Graph;

final readonly class C4
{
    public function __construct(public C3 $a, public C2 $b) {}
}
