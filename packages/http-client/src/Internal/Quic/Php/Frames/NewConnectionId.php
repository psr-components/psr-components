<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php\Frames;

/**
 * @internal
 */
final readonly class NewConnectionId
{
    public function __construct(public int $sequence, public int $retirePriorTo, public string $connectionId, public string $resetToken) {}
}
