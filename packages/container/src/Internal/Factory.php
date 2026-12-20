<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

use Closure;

/**
 * @internal
 */
final readonly class Factory
{
    public function __construct(public Closure $factory, public bool $scoped = false) {}
}
