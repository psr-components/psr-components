<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Events;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class RetryScheduled
{
    public function __construct(
        public RequestInterface $request,
        public int $attempt,
        public float $delay,
        public ResponseInterface|ClientExceptionInterface $reason,
    ) {}
}
