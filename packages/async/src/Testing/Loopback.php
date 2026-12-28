<?php

declare(strict_types=1);

namespace PsrComponents\Async\Testing;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Pipe;
use PsrComponents\Async\Net\Connection;

final class Loopback
{
    /** @return array{Connection, Connection} */
    public static function pair(int $buffer = 65_536): array
    {
        if ($buffer < 1) {
            throw new InvalidOption('buffer', sprintf('must be at least 1, not %d', $buffer));
        }

        [$a, $b] = Pipe::pair($buffer);

        return [new Connection($a), new Connection($b)];
    }
}
