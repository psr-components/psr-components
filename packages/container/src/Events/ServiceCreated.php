<?php

declare(strict_types=1);

namespace PsrComponents\Container\Events;

final readonly class ServiceCreated
{
    public function __construct(public string $id, public string $class) {}
}
