<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

use PsrComponents\Async\Condition;

/**
 * @internal
 */
interface Datagrams
{
    public function send(string $datagram): void;

    public function receive(float $seconds = 0.0, ?Condition $kick = null): ?string;

    public function close(): void;
}
