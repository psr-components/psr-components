<?php

declare(strict_types=1);

namespace PsrComponents\Cache;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Cache\Exceptions\InvalidOption;
use PsrComponents\Cache\Internal\Core;
use PsrComponents\Cache\Internal\Delegates;
use PsrComponents\Cache\Internal\MemoryStore;
use PsrComponents\Clock\SystemClock;
use Random\Randomizer;

final readonly class MemoryPool implements Cache
{
    use Delegates;

    /**
     * @throws InvalidOption
     */
    public function __construct(
        string $namespace = '',
        ?int $defaultLifetime = null,
        ?int $maxItems = null,
        float $lockTimeout = 10.0,
        ClockInterface $clock = new SystemClock(),
        ?EventDispatcherInterface $dispatcher = null,
        Randomizer $randomizer = new Randomizer(),
    ) {
        if ($maxItems !== null && $maxItems < 1) {
            throw new InvalidOption('maxItems', sprintf('must be 1 or more; got %d. Pass null for no limit', $maxItems));
        }

        $this->core = new Core(new MemoryStore($maxItems), $namespace, $defaultLifetime, $lockTimeout, $clock, $dispatcher, $randomizer);
    }
}
