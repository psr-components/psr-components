<?php

declare(strict_types=1);

namespace PsrComponents\Container\Internal;

/**
 * @internal
 */
final readonly class Alias
{
    public function __construct(public string $target) {}
}
