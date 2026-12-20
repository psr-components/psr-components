<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Tests\Fixtures;

use Closure;
use Fiber;
use Override;
use PsrComponents\Clock\Scheduler;
use PsrComponents\Clock\Waiting;
use WeakMap;

final class FiberScheduler implements Scheduler
{
    /** @var WeakMap<Fiber<mixed, mixed, mixed, mixed>, true> */
    private WeakMap $fibers;

    public function __construct()
    {
        $this->fibers = new WeakMap();
    }

    /**
     * @param list<Closure(): mixed> $tasks
     * @return list<mixed>
     */
    public function run(array $tasks): array
    {
        return Waiting::within($this, function () use ($tasks): array {
            $fibers = [];

            foreach ($tasks as $task) {
                $fiber = new Fiber($task);
                $this->fibers[$fiber] = true;
                $fibers[] = $fiber;
            }

            foreach ($fibers as $fiber) {
                $fiber->start();
            }

            while (array_filter($fibers, static fn(Fiber $fiber): bool => !$fiber->isTerminated()) !== []) {
                foreach ($fibers as $fiber) {
                    if ($fiber->isSuspended()) {
                        $fiber->resume();
                    }
                }
            }

            return array_map(static fn(Fiber $fiber): mixed => $fiber->getReturn(), $fibers);
        });
    }

    #[Override]
    public function owns(Fiber $fiber): bool
    {
        return isset($this->fibers[$fiber]);
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        Fiber::suspend();
    }

    #[Override]
    public function pass(): void
    {
        Fiber::suspend();
    }
}
