<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Events;

use Psr\Http\Message\RequestInterface;

final readonly class RequestSending
{
    public function __construct(
        public RequestInterface $request,
    ) {}
}
