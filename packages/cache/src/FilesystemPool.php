<?php

declare(strict_types=1);

namespace PsrComponents\Cache;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Cache\Exceptions\DirectoryNotWritable;
use PsrComponents\Cache\Exceptions\InvalidOption;
use PsrComponents\Cache\Exceptions\PosixUnavailable;
use PsrComponents\Cache\Exceptions\UnsafeDirectory;
use PsrComponents\Cache\Exceptions\UnsupportedPlatform;
use PsrComponents\Cache\Internal\Core;
use PsrComponents\Cache\Internal\Delegates;
use PsrComponents\Cache\Internal\Directory;
use PsrComponents\Cache\Internal\FilesystemStore;
use PsrComponents\Clock\SystemClock;
use Random\Randomizer;

final readonly class FilesystemPool implements Cache
{
    use Delegates;

    private FilesystemStore $store;

    /**
     * @throws DirectoryNotWritable
     * @throws InvalidOption
     * @throws PosixUnavailable
     * @throws UnsafeDirectory
     * @throws UnsupportedPlatform
     */
    public function __construct(
        ?string $directory = null,
        string $namespace = '',
        bool $trustGroup = false,
        ?int $defaultLifetime = null,
        float $lockTimeout = 10.0,
        private ClockInterface $clock = new SystemClock(),
        ?EventDispatcherInterface $dispatcher = null,
        Randomizer $randomizer = new Randomizer(),
    ) {
        $this->store = new FilesystemStore(Directory::prepare($directory, $trustGroup), $namespace, $trustGroup);
        $this->core = new Core($this->store, $namespace, $defaultLifetime, $lockTimeout, $clock, $dispatcher, $randomizer);
    }

    public function prune(): int
    {
        return $this->store->prune((float) $this->clock->now()->format('U.u'));
    }
}
