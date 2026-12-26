<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Async;

use Generator;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;

final class WaitBench
{
    private const int CALLS = 10_000;

    public int $running = 0;

    /** @return Generator<string, array{name: string}> */
    public function runningImplementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
    }

    #[ParamProviders('runningImplementations')]
    #[Revs(10)]
    #[Iterations(10)]
    public function benchRunning10000(): void
    {
        $this->running = 0;

        Scope::open(function (): void {
            for ($i = 0; $i < self::CALLS; ++$i) {
                if (Runtime::running()) {
                    ++$this->running;
                }
            }
        });
    }
}
