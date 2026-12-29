<?php

declare(strict_types=1);

namespace PsrComponents\Async;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Internal\Loop;
use PsrComponents\Async\Internal\Options;
use PsrComponents\Async\Internal\Queue;
use PsrComponents\Async\Internal\Signalbox;
use PsrComponents\Async\Internal\Strand;
use Throwable;

final class Signals
{
    /** @var list<int> */
    private array $held = [];

    /** @var array<int, true> */
    private array $kept = [];

    private readonly Queue $waiters;

    private bool $closed = false;

    public function __construct(int ...$signals)
    {
        if (Extensions::missing('pcntl')) {
            throw new MissingExtension('pcntl');
        }

        $signals = array_values($signals);

        if ($signals === []) {
            throw new InvalidOption('signals', 'must name at least one signal; pass the numbers to wait for, such as SIGINT and SIGTERM');
        }

        $repeated = array_keys(array_filter(array_count_values($signals), static fn(int $count): bool => $count > 1));

        if ($repeated !== []) {
            throw new InvalidOption('signals', sprintf('names %d more than once; pass each signal once', $repeated[0]));
        }

        $this->waiters = new Queue();

        try {
            foreach ($signals as $signal) {
                Signalbox::hold($this, $signal);
                $this->held[] = $signal;
            }
        } catch (Throwable $error) {
            $this->close();

            throw $error;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    public function wait(float|int|null $timeout = null): ?int
    {
        $nanoseconds = $timeout === null ? null : Options::nanoseconds('timeout', $timeout);
        $strand = Loop::strand();

        if (!$strand instanceof Strand) {
            return Loop::outside(fn(): ?int => $this->wait($timeout));
        }

        if (!$this->closed && $this->kept === []) {
            Signalbox::dispatch();
        }

        if ($this->closed) {
            return null;
        }

        $signal = array_key_first($this->kept);

        if ($signal !== null) {
            unset($this->kept[$signal]);

            return $signal;
        }

        if ($nanoseconds === 0) {
            return null;
        }

        $loop = $strand->loop;
        ++$loop->signals;

        try {
            return self::number($loop->park($this->waiters, $nanoseconds));
        } finally {
            --$loop->signals;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->kept = [];

        foreach ($this->held as $signal) {
            Signalbox::release($this, $signal);
        }

        while (($waiter = $this->waiters->shift()) instanceof Strand) {
            $waiter->loop->wake($waiter);
        }
    }

    /** @internal */
    public function deliver(int $signal): void
    {
        $waiter = $this->waiters->shift();

        if ($waiter instanceof Strand) {
            $waiter->loop->wake($waiter, $signal);

            return;
        }

        $this->kept[$signal] = true;
    }

    private static function number(mixed $woken): ?int
    {
        return is_int($woken) ? $woken : null;
    }
}
