<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Exceptions;

use Override;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Internal\RequestValidator;
use PsrComponents\Http\Client\NetworkFailure;
use RuntimeException;

final class NetworkError extends RuntimeException implements NetworkExceptionInterface
{
    public function __construct(
        public readonly RequestInterface $request,
        public readonly NetworkFailure $failure,
        public readonly bool $sent,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf(
            '%s failed: %s. %s.',
            RequestValidator::describe($request),
            addcslashes(preg_replace('/\.$/D', '', $reason) ?? $reason, "\0..\37\177"),
            match ($failure) {
                NetworkFailure::Resolve => 'Check the host name, and that DNS works from this machine',
                NetworkFailure::Connect => 'Check that the server is running and reachable on that port',
                NetworkFailure::Tls => "Check the server's certificate; for a private authority, pass new Tls(caFile: ...)",
                NetworkFailure::Timeout => 'Raise the timeout option, or find out why the server is slow',
                NetworkFailure::Closed => 'Send it again only if it is safe to repeat',
            },
        ));
    }

    #[Override]
    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
