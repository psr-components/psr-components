<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Override;
use Psr\Clock\ClockInterface;

/** @internal */
final class System implements Backend
{
    private const int ALONE = 30;

    private float $until = 0.0;

    private bool $records = true;

    private ?Backend $made = null;

    /** @param Closure(): Backend $own */
    public function __construct(private readonly Mdns|Resolved $service, private readonly Closure $own, private readonly ClockInterface $clock, private readonly Reports $reports) {}

    #[Override]
    public function addresses(string $name, Trace $trace): array
    {
        return $this->ask(static fn(Backend $backend): array => $backend->addresses($name, $trace), false);
    }

    #[Override]
    public function records(string $name, int $type, Trace $trace): Outcome
    {
        $call = static fn(Backend $backend): Outcome => $backend->records($name, $type, $trace);

        return $this->records ? $this->ask($call, true) : $call($this->own());
    }

    #[Override]
    public function names(string $address, Trace $trace): Outcome
    {
        return $this->ask(static fn(Backend $backend): Outcome => $backend->names($address, $trace), false);
    }

    #[Override]
    public function close(): void
    {
        $this->service->close();
        $this->own()->close();
    }

    /**
     * @template T
     *
     * @param Closure(Backend): T $call
     *
     * @return T
     */
    private function ask(Closure $call, bool $query): mixed
    {
        if ($this->now() < $this->until) {
            return $call($this->own());
        }

        try {
            return $call($this->service);
        } catch (Unusable $unusable) {
            if ($query && $unusable->method) {
                $this->withoutRecords($unusable);
            } else {
                $this->leave($unusable);
            }

            return $call($this->own());
        }
    }

    private function leave(Unusable $unusable): void
    {
        $now = $this->now();

        if ($now >= $this->until) {
            $this->until = $now + (float) self::ALONE;
            $this->reports->notice("{service} cannot be used, so the package's own client answers for {seconds} seconds: {reason}.", ['service' => $unusable->service, 'reason' => $unusable->reason, 'seconds' => self::ALONE]);
        }
    }

    private function withoutRecords(Unusable $unusable): void
    {
        if ($this->records) {
            $this->records = false;
            $this->reports->notice("{service} cannot answer queries, so the package's own client answers every query from now on: {reason}.", ['service' => $unusable->service, 'reason' => $unusable->reason]);
        }
    }

    private function own(): Backend
    {
        return $this->made ??= ($this->own)();
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
