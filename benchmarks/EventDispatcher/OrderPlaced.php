<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\EventDispatcher;

final class OrderPlaced implements Placed
{
    public int $handled = 0;
}
