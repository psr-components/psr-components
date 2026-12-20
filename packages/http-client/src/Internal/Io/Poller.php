<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

/**
 * @internal
 */
interface Poller
{
    /**
     * @param list<resource> $read
     * @param list<resource> $write
     * @return array{list<resource>, list<resource>}
     */
    public function wait(array $read, array $write, ?float $seconds): array;
}
