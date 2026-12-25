<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

/** @internal */
abstract class Waiter
{
    public int $due = 0;
    public int $order = 0;
    public int $slot = -1;
    public ?Waiter $before = null;
    public ?Waiter $after = null;
    public ?Queue $queue = null;
}
