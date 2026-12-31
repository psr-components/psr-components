<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Io;

use PsrComponents\Dns\Resolver;
use PsrComponents\Dns\ResolverInterface;

/**
 * @internal
 */
final class Resolvers
{
    private static ?ResolverInterface $shared = null;

    public static function shared(): ResolverInterface
    {
        return self::$shared ??= self::for(PHP_OS_FAMILY);
    }

    public static function for(string $family): ResolverInterface
    {
        return $family === 'Windows' ? new BlockingResolver() : Resolver::system();
    }
}
