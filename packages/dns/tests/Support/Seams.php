<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use PsrComponents\Dns\Internal\Idn;
use PsrComponents\Dns\Internal\Inherited;
use PsrComponents\Dns\Internal\Order;
use PsrComponents\Dns\Internal\Platform;
use PsrComponents\Dns\Internal\Process;

final class Seams
{
    public static int $fixed = 0;

    public static int $reset = 0;

    public static function fix(): void
    {
        ++self::$fixed;
        Order::$source = static fn(string $destination): string => $destination;
    }

    public static function reset(): void
    {
        ++self::$reset;
        Idn::$converter = null;
        Order::$source = null;
        Platform::$override = null;
        Process::$source = null;
        Inherited::$held = [];
        Machine::clean();
    }
}
