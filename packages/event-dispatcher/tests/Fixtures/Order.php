<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

abstract class Order implements OrderEvent
{
    /** @var list<string> */
    public array $seen = [];
}
