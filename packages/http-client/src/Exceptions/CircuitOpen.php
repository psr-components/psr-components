<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Exceptions;

use DateTimeImmutable;
use DateTimeInterface;
use Override;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Internal\RequestValidator;
use RuntimeException;

final class CircuitOpen extends RuntimeException implements NetworkExceptionInterface
{
    /** @internal */
    public function __construct(
        public readonly RequestInterface $request,
        public readonly string $origin,
        public readonly DateTimeImmutable $until,
        public readonly bool $trial = false,
    ) {
        parent::__construct($trial ? sprintf(
            "%s was not sent: a trial request to %s is in flight after repeated failures. Wait for it, or check the server's health.",
            RequestValidator::describe($request),
            addcslashes($origin, "\0..\37\177"),
        ) : sprintf(
            "%s was not sent: the circuit for %s is open until %s after repeated failures. Wait until then, or check the server's health.",
            RequestValidator::describe($request),
            addcslashes($origin, "\0..\37\177"),
            $until->format(DateTimeInterface::RFC3339),
        ));
    }

    #[Override]
    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
