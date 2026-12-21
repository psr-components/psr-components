<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Php;

/**
 * @internal
 */
enum Role: int
{
    case Client = 0;
    case Server = 1;

    public function initiated(int $streamId): bool
    {
        return ($streamId & 1) === $this->value;
    }
}
