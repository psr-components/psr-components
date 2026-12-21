<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Exceptions;

use Override;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Internal\RequestValidator;
use RuntimeException;

final class RequestError extends RuntimeException implements RequestExceptionInterface
{
    /** @internal */
    public function __construct(public readonly RequestInterface $request, public readonly string $reason)
    {
        parent::__construct(sprintf('%s cannot be sent: %s.', RequestValidator::describe($request), addcslashes(preg_replace('/\.$/D', '', $reason) ?? $reason, "\0..\37\177")));
    }

    #[Override]
    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
