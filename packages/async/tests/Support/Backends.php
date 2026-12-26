<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use PsrComponents\Async\Backend;
use PsrComponents\Async\Internal\Loop;

final class Backends
{
    /** @return array<string, array{Closure(Closure): mixed}> */
    public static function runners(): array
    {
        return [
            'select' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, backend: Backend::Select)->run($main)],
            'poll' => [static fn(Closure $main): mixed => new Loop(null, null, 100_000_000, backend: Backend::Poll)->run($main)],
        ];
    }
}
