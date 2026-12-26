<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use PsrComponents\Async\Internal\Driver;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Runtime;
use ReflectionProperty;

final class Watched
{
    public static function count(?Runtime $runtime = null): int
    {
        $loop = $runtime instanceof Runtime ? new ReflectionProperty(Runtime::class, 'loop')->getValue($runtime) : Loop::strand()?->loop ?? new ReflectionProperty(Loop::class, 'default')->getValue();
        $driver = $loop instanceof Loop ? new ReflectionProperty(Loop::class, 'driver')->getValue($loop) : null;

        return $driver instanceof Driver ? $driver->watching() : 0;
    }
}
