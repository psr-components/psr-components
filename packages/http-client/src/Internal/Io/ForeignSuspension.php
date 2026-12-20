<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Fiber;
use LogicException;

/**
 * @internal
 */
final class ForeignSuspension extends LogicException
{
    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function __construct(public readonly Fiber $fiber)
    {
        parent::__construct('A Fiber suspended without waiting on the loop; the code it runs suspends Fibers itself.');
    }
}
