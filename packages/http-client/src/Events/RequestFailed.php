<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Events;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;

final readonly class RequestFailed
{
    public function __construct(
        public RequestInterface $request,
        public ClientExceptionInterface $error,
        public float $seconds,
    ) {}
}
