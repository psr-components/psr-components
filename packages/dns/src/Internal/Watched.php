<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Psr\Clock\ClockInterface;

/**
 * @internal
 * @template T
 */
final class Watched
{
    private ?float $looked = null;

    /** @var array{int, int}|null */
    private ?array $state = null;

    /** @var array{T}|null */
    private ?array $held = null;

    /** @param Closure(string): T $parse */
    public function __construct(private readonly string $path, private readonly ClockInterface $clock, private readonly Closure $parse) {}

    /** @return T */
    public function get(): mixed
    {
        $now = (float) $this->clock->now()->format('U.u');

        if ($this->held !== null && $this->looked !== null && $now >= $this->looked && $now - $this->looked < 5.0) {
            return $this->held[0];
        }

        $this->looked = $now;
        \clearstatcache(true, $this->path);
        $stat = @\stat($this->path);
        $state = $stat === false ? null : [$stat['mtime'], $stat['size']];

        if ($this->held === null || $state !== $this->state) {
            $this->state = $state;
            $this->held = [($this->parse)($state === null ? '' : (string) @\file_get_contents($this->path))];
        }

        return $this->held[0];
    }
}
