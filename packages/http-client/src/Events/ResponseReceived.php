<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Events;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class ResponseReceived
{
    public function __construct(
        public RequestInterface $request,
        public ResponseInterface $response,
        public float $seconds,
    ) {}
}
