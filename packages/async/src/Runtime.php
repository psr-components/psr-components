<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use Closure;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Drivers;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Strand;

final readonly class Runtime
{
    public Backend $backend;

    private Loop $loop;

    public function __construct(?ClockInterface $clock = null, ?LoggerInterface $logger = null, float|int $stall = 0.1)
    {
        $nanoseconds = Options::nanoseconds('stall', $stall);

        if ($nanoseconds === 0) {
            throw new InvalidOption('stall', 'must be more than 0 seconds: it is how long a task may run without suspending before the logger hears of it');
        }

        $this->backend = Drivers::detect();
        $this->loop = new Loop($clock, $logger, $nanoseconds, backend: $this->backend);
    }

    /**
     * @template T
     * @param Closure(): T $main
     * @return T
     */
    public function run(Closure $main): mixed
    {
        return Loop::strand()?->loop === $this->loop ? $main() : $this->loop->run($main);
    }

    public static function running(): bool
    {
        return Loop::strand() instanceof Strand;
    }
}
