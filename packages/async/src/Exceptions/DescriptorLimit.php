<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class DescriptorLimit extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly int $limit)
    {
        parent::__construct(sprintf('stream_select cannot watch a descriptor numbered %d or higher. Run PHP 8.6, or install psr_async, to watch more.', $limit));
    }
}
