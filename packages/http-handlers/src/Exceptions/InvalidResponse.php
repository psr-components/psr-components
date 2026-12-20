<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Exceptions;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

final class InvalidResponse extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly ResponseInterface $response, public readonly string $reason)
    {
        parent::__construct(\sprintf('The response cannot be emitted: %s. Nothing was sent. Fix the response where it is built.', addcslashes($reason, "\0..\37\177")));
    }
}
