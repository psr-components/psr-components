<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Runtime;
use PsrComponents\Async\Task;
use PsrComponents\Async\Tests\Support\Virtual;
use PsrComponents\Clock\Testing\FakeClock;

it('sleeps on virtual time while no real time passes', function (): void {
    $start = hrtime(true);
    [, $clock] = Virtual::run(static function (): void {
        Task::sleep(3600);
        Task::sleep(0.25);
        Task::sleep(0);
    });

    expect(Virtual::elapsed($clock))->toBe(3600.25)->and($clock->slept())->toBe([3600.0, 0.25, 0.0])
        ->and(hrtime(true) - $start)->toBeLessThan(2_000_000_000);
});

it('sees a clock the test moves by hand', function (): void {
    [, $clock] = Virtual::run(static function (FakeClock $clock): void {
        $clock->advance(10);
        Task::sleep(5);
    });

    expect(Virtual::elapsed($clock))->toBe(15.0);
});

it('moves virtual time a whole microsecond for a shorter sleep', function (): void {
    [, $clock] = Virtual::run(static function (): void {
        Task::sleep(0.0000001);
    });

    expect(Virtual::elapsed($clock))->toBe(0.000001);
});

it('sleeps on hrtime under a real clock, whatever the clock says', function (): void {
    $frozen = new class implements ClockInterface {
        #[Override]
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2000-01-01');
        }
    };
    $start = hrtime(true);
    new Runtime($frozen)->run(static fn() => Task::sleep(0.05));

    expect(hrtime(true) - $start)->toBeGreaterThanOrEqual(50_000_000);
});

it('rejects a duration it cannot wait for', function (float|int $seconds): void {
    try {
        new Runtime()->run(static fn() => Task::sleep($seconds));
    } catch (InvalidOption $exception) {
        expect($exception->option)->toBe('seconds');

        return;
    }

    throw new RuntimeException('InvalidOption was not thrown.');
})->with([-1, -0.001, NAN, INF, 9_223_372_037]);

it('waits for the longest duration it accepts', function (): void {
    [, $clock] = Virtual::run(static function (): void {
        Task::sleep(9_223_372_036);
    });

    expect(Virtual::elapsed($clock))->toBe(9_223_372_036.0)->and($clock->slept())->toBe([9_223_372_036.0]);
});
