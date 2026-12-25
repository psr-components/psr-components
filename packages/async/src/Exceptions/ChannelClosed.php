<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class ChannelClosed extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly bool $sending)
    {
        parent::__construct($sending
            ? 'A send met a closed channel. Stop sending once the channel is closed.'
            : 'A receive met a closed channel with nothing left in it. Stop receiving once the channel is closed and empty.');
    }
}
