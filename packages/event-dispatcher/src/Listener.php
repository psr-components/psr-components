<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Listener
{
    public function __construct(public int $priority = 0) {}
}
