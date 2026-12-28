<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use PsrComponents\Async\Internal\StreamOperations;
use PsrComponents\Async\Net\Connection;

final class Sockets
{
    /** @return array{Connection, Connection} */
    public static function pair(): array
    {
        [$a, $b] = Pairs::sockets();

        return [self::adopt($a), self::adopt($b)];
    }

    /** @param resource $stream */
    public static function adopt(mixed $stream): Connection
    {
        return new Connection(new StreamOperations()->adopt($stream));
    }
}
