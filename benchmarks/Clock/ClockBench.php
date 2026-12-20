<?php

declare(strict_types=1);

namespace PsrComponents\Benchmarks\Clock;

use DateInterval;
use DateTimeImmutable;
use Generator;
use InvalidArgumentException;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\ParamProviders;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

#[BeforeMethods('setUp')]
#[ParamProviders('implementations')]
final class ClockBench
{
    private const string START = '2026-01-01 00:00:00';

    private SystemClock|NativeClock $system;

    private FakeClock|MockClock $fake;

    private DateInterval $hour;

    public string $sink = '';

    public ?DateTimeImmutable $instant = null;

    /** @return Generator<string, array{name: string}> */
    public function implementations(): Generator
    {
        yield 'psr-components' => ['name' => 'psr-components'];
        yield 'symfony' => ['name' => 'symfony'];
    }

    /** @param array{name: string} $params */
    public function setUp(array $params): void
    {
        [$this->system, $this->fake] = match ($params['name']) {
            'psr-components' => [new SystemClock('UTC'), new FakeClock(self::START, 'UTC')],
            'symfony' => [new NativeClock('UTC'), new MockClock(self::START, 'UTC')],
            default => throw new InvalidArgumentException("Unknown implementation \"{$params['name']}\"."),
        };
        $this->hour = new DateInterval('PT1H');
    }

    public function benchNow(): void
    {
        $this->instant = $this->system->now();
    }

    public function benchNowFormatted(): void
    {
        $this->sink = $this->system->now()->format(DATE_RFC3339_EXTENDED);
    }

    public function benchSleepZero(): void
    {
        $this->system->sleep(0);
    }

    public function benchFakeNow(): void
    {
        $this->instant = $this->fake->now();
    }

    public function benchFakeSleep(): void
    {
        $this->fake->sleep(0.25);
    }

    public function benchFakeAdvance(): void
    {
        if ($this->fake instanceof FakeClock) {
            $this->fake->advance($this->hour);
        } else {
            $this->fake->modify('+1 hour');
        }
    }
}
