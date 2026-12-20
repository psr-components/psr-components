<?php

declare(strict_types=1);

namespace PsrComponents\Link\Exceptions;

use LogicException;
use Psr\Link\LinkInterface;

final class LinkNotWritable extends LogicException
{
    /** @internal */
    public function __construct(public readonly LinkInterface $link, public readonly string $reason)
    {
        parent::__construct(\sprintf('The link to "%s" can\'t be written as a Link header. %s', addcslashes($link->getHref(), "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
