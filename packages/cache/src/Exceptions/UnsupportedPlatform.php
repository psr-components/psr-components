<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use Psr\Cache\CacheException;
use RuntimeException;

final class UnsupportedPlatform extends RuntimeException implements CacheException
{
    /** @internal */
    public function __construct(public readonly string $os)
    {
        parent::__construct(sprintf('FilesystemPool does not support %s: it relies on POSIX permissions, flock() and rename(). Use ApcuPool or MemoryPool there.', addcslashes($os, "\0..\37\177")));
    }
}
