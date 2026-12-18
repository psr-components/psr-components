<?php

declare(strict_types=1);

namespace PsrComponents\Cache;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Cache\Exceptions\ApcuUnavailable;
use PsrComponents\Cache\Exceptions\InvalidOption;
use PsrComponents\Cache\Internal\ApcuStore;
use PsrComponents\Cache\Internal\Core;
use PsrComponents\Cache\Internal\Delegates;
use PsrComponents\Clock\SystemClock;
use Random\Randomizer;

final readonly class ApcuPool implements Cache
{
    use Delegates;

    /**
     * @throws ApcuUnavailable
     * @throws InvalidOption
     */
    public function __construct(
        string $namespace = '',
        ?int $defaultLifetime = null,
        float $lockTimeout = 10.0,
        ClockInterface $clock = new SystemClock(),
        ?EventDispatcherInterface $dispatcher = null,
        Randomizer $randomizer = new Randomizer(),
    ) {
        $this->core = new Core(new ApcuStore($namespace, $lockTimeout), $namespace, $defaultLifetime, $lockTimeout, $clock, $dispatcher, $randomizer);
    }
}
