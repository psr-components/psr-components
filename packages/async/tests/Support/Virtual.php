<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use Closure;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Scope;
use PsrComponents\Clock\Testing\FakeClock;

final class Virtual
{
    private const string START = '2026-01-01 00:00:00';

    /** @return array{mixed, FakeClock} */
    public static function run(Closure $main, ?LoggerInterface $logger = null): array
    {
        $clock = new FakeClock(self::START);

        return [new Runtime($clock, $logger)->run(static fn(): mixed => $main($clock)), $clock];
    }

    /** @return array{mixed, FakeClock} */
    public static function scope(Closure $body, ?LoggerInterface $logger = null, ?FakeClock $clock = null, float|int|null $timeout = null): array
    {
        $clock ??= new FakeClock(self::START);

        return [new Runtime($clock, $logger)->run(static fn(): mixed => Scope::open($body, $timeout)), $clock];
    }

    public static function elapsed(FakeClock $clock): float
    {
        $start = new DateTimeImmutable(self::START, $clock->timezone);
        $now = $clock->now();
        $microseconds = ($now->getTimestamp() - $start->getTimestamp()) * 1_000_000 + $now->getMicrosecond() - $start->getMicrosecond();

        return (float) $microseconds / 1_000_000.0;
    }
}
