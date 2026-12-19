<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Container\Graph;

final readonly class C11
{
    public function __construct(public C10 $a, public C5 $b) {}
}
