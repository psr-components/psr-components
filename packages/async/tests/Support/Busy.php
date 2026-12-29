<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use PsrComponents\Async\Scope;
use PsrComponents\Async\Task;

final class Busy
{
    private bool $stopped = false;

    public function __construct(Scope $scope, int $nanoseconds)
    {
        $scope->spawn(function () use ($nanoseconds): void {
            while (!$this->stopped) {
                $until = hrtime(true) + $nanoseconds;

                do {
                    $now = hrtime(true);
                } while ($now < $until);

                Task::sleep(0);
            }
        });
    }

    public function stop(): void
    {
        $this->stopped = true;
    }
}
