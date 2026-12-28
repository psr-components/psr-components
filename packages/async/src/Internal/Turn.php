<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Turn extends Waiter
{
    public function __construct(public readonly Strand $strand) {}
}
