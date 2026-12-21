<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Exceptions;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Internal\RequestValidator;
use RuntimeException;

final class ResponseError extends RuntimeException implements ClientExceptionInterface
{
    /** @internal */
    public function __construct(public readonly RequestInterface $request, public readonly string $reason)
    {
        parent::__construct(sprintf('%s received an invalid response: %s. Check that the server speaks HTTP correctly, or report it to its owner.', RequestValidator::describe($request), addcslashes(preg_replace('/\.$/D', '', $reason) ?? $reason, "\0..\37\177")));
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
