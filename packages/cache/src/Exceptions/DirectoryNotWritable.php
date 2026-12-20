<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use Psr\Cache\CacheException;
use RuntimeException;

final class DirectoryNotWritable extends RuntimeException implements CacheException
{
    /** @internal */
    public function __construct(public readonly string $directory)
    {
        parent::__construct(sprintf('The cache directory "%s" cannot be written by this process. Fix its permissions, or pass directory: with a path this user can write.', addcslashes($directory, "\0..\37\177")));
    }
}
