<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use LogicException;

final class ForeignSuspension extends LogicException
{
    /** @internal */
    public function __construct(public readonly string $taskFile, public readonly int $taskLine)
    {
        parent::__construct(sprintf(
            'Code in the task defined at %s:%d suspends Fibers itself, so the runtime cannot resume it. Wait through this package (Io, Task::sleep(), Channel) inside tasks instead.',
            $taskFile,
            $taskLine,
        ));
    }
}
