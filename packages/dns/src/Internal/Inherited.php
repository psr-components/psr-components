<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Async\Net\Connection;

/** @internal */
final class Inherited
{
    /** @var list<Connection> */
    public static array $held = [];
}
