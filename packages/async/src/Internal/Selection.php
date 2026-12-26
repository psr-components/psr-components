<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
final class Selection extends Waiter
{
    public function __construct(public readonly Strand $strand, public readonly int|string $key) {}
}
