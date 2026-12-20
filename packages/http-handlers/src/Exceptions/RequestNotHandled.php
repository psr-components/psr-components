<?php

declare(strict_types=1);

namespace PsrComponents\Http\Handlers\Exceptions;

use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class RequestNotHandled extends RuntimeException
{
    /** @internal */
    public function __construct(public readonly ServerRequestInterface $request)
    {
        parent::__construct(\sprintf(
            'No middleware answered %s %s, and the pipeline has no fallback. Pass fallback: to new Pipeline(), or end the pipeline with middleware that always responds.',
            addcslashes($request->getMethod(), "\0..\37\177"),
            addcslashes($request->getUri()->getPath(), "\0..\37\177"),
        ));
    }
}
