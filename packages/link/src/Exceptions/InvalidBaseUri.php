<?php

declare(strict_types=1);

namespace PsrComponents\Link\Exceptions;

use InvalidArgumentException;

final class InvalidBaseUri extends InvalidArgumentException
{
    /** @internal */
    public function __construct(public readonly string $base)
    {
        parent::__construct(\sprintf('The base URI "%s" has no scheme, so relative links can\'t be resolved against it. Pass an absolute URI, such as the URI of the request that returned the links.', addcslashes($base, "\0..\37\177")));
    }
}
