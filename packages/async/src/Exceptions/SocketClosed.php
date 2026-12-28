<?php

declare(strict_types=1);

namespace PsrComponents\Async\Exceptions;

use RuntimeException;

final class SocketClosed extends RuntimeException
{
    /** @internal */
    public function __construct()
    {
        parent::__construct('The socket was closed, before this operation began or while it waited. Stop using a socket once any task has closed it, and open a new one.');
    }
}
