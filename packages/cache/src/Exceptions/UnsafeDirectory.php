<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use Psr\Cache\CacheException;
use RuntimeException;

final class UnsafeDirectory extends RuntimeException implements CacheException
{
    /** @internal */
    public function __construct(
        public readonly string $directory,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('Refusing the cache directory "%s": it %s, so another local user could plant entries in it. Pass directory: with a path only this user can write, such as directory: "/var/cache/my-app".', addcslashes($directory, "\0..\37\177"), addcslashes($reason, "\0..\37\177")));
    }
}
