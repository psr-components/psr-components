<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Exceptions;

use Psr\Cache\CacheException;
use RuntimeException;

final class ApcuUnavailable extends RuntimeException implements CacheException
{
    /** @internal */
    public function __construct(public readonly bool $extensionLoaded)
    {
        parent::__construct($extensionLoaded
            ? 'APCu is loaded but disabled. Set apc.enabled=1, and apc.enable_cli=1 to use it from the command line, or use another pool.'
            : 'The apcu extension is not loaded. Install it with "pecl install apcu", enable it with apc.enable_cli=1 for the command line, or use another pool.');
    }
}
