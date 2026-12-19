<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

final readonly class Instance
{
    public function __construct(public object $instance) {}
}
