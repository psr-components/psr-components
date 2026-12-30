<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Exceptions;

use PsrComponents\Dns\Internal\Text;
use PsrComponents\Dns\NameNotFoundExceptionInterface;
use RuntimeException;

final class NameNotFound extends RuntimeException implements NameNotFoundExceptionInterface
{
    public function __construct(public readonly string $name)
    {
        parent::__construct(sprintf('No address or name was found for %s. Check the spelling of the name or the zone it belongs to.', Text::shown($name)));
    }
}
