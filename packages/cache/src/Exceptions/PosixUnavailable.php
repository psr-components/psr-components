<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use Psr\Cache\CacheException;
use RuntimeException;

final class PosixUnavailable extends RuntimeException implements CacheException
{
    /** @internal */
    public function __construct()
    {
        parent::__construct('trustGroup: true needs ext-posix to read the groups of this process. Install ext-posix, or leave trustGroup off and give the directory to this user.');
    }
}
