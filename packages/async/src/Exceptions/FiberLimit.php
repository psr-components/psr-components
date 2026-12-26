<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class FiberLimit extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly int $fibers)
    {
        parent::__construct(sprintf('The process cannot start another Fiber; %d are in use or promised to tasks that have not started. Run fewer tasks at once, raise vm.max_map_count, or lower fiber.stack_size.', $fibers));
    }
}
