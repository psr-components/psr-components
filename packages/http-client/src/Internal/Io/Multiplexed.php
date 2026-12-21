<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use Closure;
use PsrComponents\Http\Client\Internal\BodySink;

/**
 * @internal
 */
interface Multiplexed
{
    /**
     * @param list<array{string, string}> $fields
     * @param Closure(): ?string $body
     * @param Closure(int, list<array{string, string}>): BodySink $sinkFor
     * @return array{int, list<array{string, string}>, BodySink}
     */
    public function send(array $fields, Closure $body, bool $head, Deadline $deadline, Closure $sinkFor): array;

    public function streams(): int;

    public function limit(): int;

    public function draining(): bool;

    public function closed(): bool;

    public function alive(): bool;
}
