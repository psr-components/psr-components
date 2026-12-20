<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use Fiber;

/**
 * @internal
 */
final class Task
{
    public private(set) bool $done = false;

    public private(set) mixed $result = null;

    /**
     * @psalm-param Fiber $fiber
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public function __construct(public readonly Fiber $fiber, private ?Closure $work) {}

    public function run(): void
    {
        $work = $this->work;
        $this->work = null;

        if ($work instanceof Closure) {
            $this->result = $work();
            $this->done = true;
        }
    }
}
