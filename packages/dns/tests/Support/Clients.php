<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Tests\Support;

use Psr\Clock\ClockInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Dns\Internal\Client;
use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\Reports;

final class Clients
{
    /** @param list<string> $servers */
    public static function to(array $servers, float $serverTimeout = 5.0, int $attempts = 1, bool $rotate = false, ?ClockInterface $clock = null, ?Reports $reports = null): Client
    {
        $config = Config::of($servers, [], 1, $serverTimeout, $attempts, $rotate);

        return new Client(static fn(): Config => $config, $clock ?? new SystemClock(), $reports ?? new Reports());
    }
}
