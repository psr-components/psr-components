<?php

declare(strict_types=1);

final readonly class StreamPollHandle
{
    /** @param resource $stream */
    public function __construct(public mixed $stream) {}
}
