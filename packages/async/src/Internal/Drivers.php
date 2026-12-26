<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Backend;

/** @internal */
final class Drivers
{
    public static function detect(int $version = PHP_VERSION_ID, string $family = PHP_OS_FAMILY): Backend
    {
        return $version >= 80_600 && $family !== 'Windows' ? Backend::Poll : Backend::Select;
    }

    public static function make(Backend $backend): Driver
    {
        return $backend === Backend::Poll ? new PollDriver() : new SelectDriver();
    }
}
