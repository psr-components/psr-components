<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Scheduler;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Clock\Waiting;

final class RecordingScheduler implements Scheduler
{
    /** @var list<string> */
    public array $calls = [];

    /** @var WeakMap<Fiber<mixed, mixed, mixed, mixed>, true> */
    private WeakMap $fibers;

    public function __construct()
    {
        $this->fibers = new WeakMap();
    }

    /** @param Fiber<mixed, mixed, mixed, mixed> $fiber */
    public function adopt(Fiber $fiber): Fiber
    {
        $this->fibers[$fiber] = true;

        return $fiber;
    }

    #[Override]
    public function owns(Fiber $fiber): bool
    {
        return isset($this->fibers[$fiber]);
    }

    #[Override]
    public function sleep(float $seconds): void
    {
        $this->calls[] = 'sleep ' . $seconds;
    }

    #[Override]
    public function pass(): void
    {
        $this->calls[] = 'pass';
    }
}

function plainClock(): ClockInterface
{
    return new class implements ClockInterface {
        #[Override]
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable();
        }
    };
}

it('blocks outside any fiber', function (): void {
    $clock = new FakeClock();

    expect(Waiting::wait($clock, 2))->toBeTrue();
    $clock->assertSlept(2.0);

    $started = hrtime(true);

    expect(Waiting::wait(plainClock(), 0.01))->toBeTrue()
        ->and(hrtime(true) - $started)->toBeGreaterThanOrEqual(10_000_000);
});

it('suspends only the waiting fiber under a registered scheduler', function (): void {
    $scheduler = new RecordingScheduler();

    $waited = Waiting::within($scheduler, function () use ($scheduler): mixed {
        $fiber = $scheduler->adopt(new Fiber(static fn(): bool => Waiting::wait(new SystemClock(), 2)));
        $fiber->start();

        return $fiber->getReturn();
    });

    expect($waited)->toBeTrue()
        ->and($scheduler->calls)->toBe(['sleep 2']);
});

it('advances a fake clock and yields under a scheduler', function (): void {
    $scheduler = new RecordingScheduler();
    $clock = new FakeClock('2026-12-18T00:00:00+00:00');

    Waiting::within($scheduler, function () use ($scheduler, $clock): void {
        $scheduler->adopt(new Fiber(static fn(): bool => Waiting::wait($clock, 2)))->start();
    });

    expect($clock->now()->format('H:i:s'))->toBe('00:00:02')
        ->and($scheduler->calls)->toBe(['pass']);
});

it('refuses to wait in a fiber no scheduler owns', function (): void {
    $clock = new FakeClock();
    $alone = new Fiber(static fn(): bool => Waiting::wait($clock, 2));
    $alone->start();

    $scheduler = new RecordingScheduler();
    $foreign = Waiting::within($scheduler, static function () use ($clock): mixed {
        $fiber = new Fiber(static fn(): bool => Waiting::wait($clock, 2));
        $fiber->start();

        return $fiber->getReturn();
    });

    expect($alone->getReturn())->toBeFalse()
        ->and($foreign)->toBeFalse()
        ->and($scheduler->calls)->toBe([])
        ->and($clock->slept())->toBe([]);
});

it('restores the previous scheduler', function (): void {
    $outer = new RecordingScheduler();
    $inner = new RecordingScheduler();

    Waiting::within($outer, function () use ($outer, $inner): void {
        try {
            Waiting::within($inner, static fn(): never => throw new RuntimeException('inner failed'));
        } catch (RuntimeException) {
        }

        Waiting::within($inner, static fn(): null => null);
        $outer->adopt(new Fiber(static fn(): bool => Waiting::wait(new SystemClock(), 1)))->start();
    });

    $after = new Fiber(static fn(): bool => Waiting::wait(new SystemClock(), 1));
    $after->start();

    expect($outer->calls)->toBe(['sleep 1'])
        ->and($inner->calls)->toBe([])
        ->and($after->getReturn())->toBeFalse();
});

it('returns what the task returns', function (): void {
    expect(Waiting::within(new RecordingScheduler(), static fn(): int => 42))->toBe(42);
});

it('rejects negative and non-finite durations', function (float|int $seconds): void {
    Waiting::wait(new FakeClock(), $seconds);
})->throws(InvalidDuration::class)->with([-1, NAN, INF]);
