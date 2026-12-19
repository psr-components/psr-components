<?php

declare(strict_types=1);

namespace PsrComponents\Container;

final readonly class PlanReport
{
    /**
     * @param list<string> $planned
     * @param array<string, string> $skipped
     */
    public function __construct(public array $planned, public array $skipped) {}
}
