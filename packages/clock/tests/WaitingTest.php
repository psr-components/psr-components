<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use PsrComponents\Clock\Exceptions\InvalidDuration;
use PsrComponents\Clock\Scheduler;
use PsrComponents\Clock\SleepingClock;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Clock\VirtualClock;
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
    public function sleep(float|int $seconds): void
    {
        $this->calls[] = 'sleep ' . $seconds;
    }

    #[Override]
    public function pass(): void
    {
        $this->calls[] = 'pass';
    }
}

final class TracingClock implements SleepingClock
{
    /** @var list<float|int> */
    public array $slept = [];

    public function __construct(private readonly SleepingClock $inner = new SystemClock()) {}

    #[Override]
    public function now(): DateTimeImmutable
    {
        return $this->inner->now();
    }

    #[Override]
    public function sleep(float|int $seconds): void
    {
        $this->slept[] = $seconds;
        $this->inner->sleep($seconds);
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

it('hands a wrapped real clock\'s wait to the scheduler instead of blocking', function (): void {
    $scheduler = new RecordingScheduler();
    $clock = new TracingClock();
    $started = hrtime(true);

    Waiting::within($scheduler, function () use ($scheduler, $clock): void {
        $scheduler->adopt(new Fiber(static fn(): bool => Waiting::wait($clock, 0.3)))->start();
    });

    expect($scheduler->calls)->toBe(['sleep 0.3'])
        ->and($clock->slept)->toBe([])
        ->and(hrtime(true) - $started)->toBeLessThan(250_000_000);
});

it('treats only a VirtualClock as virtual time', function (): void {
    expect(new FakeClock())->toBeInstanceOf(VirtualClock::class)
        ->and(new SystemClock())->not->toBeInstanceOf(VirtualClock::class)
        ->and(new ReflectionClass(VirtualClock::class)->isInterface())->toBeTrue()
        ->and(new ReflectionClass(VirtualClock::class)->getInterfaceNames())->toContain(SleepingClock::class)
        ->and(array_values(array_map(static fn(ReflectionMethod $method): string => $method->name, array_filter(new ReflectionClass(VirtualClock::class)->getMethods(), static fn(ReflectionMethod $method): bool => $method->class === VirtualClock::class))))->toBe(['advance', 'record']);
});

it('lets a scheduler take whole seconds', function (): void {
    expect((string) new ReflectionMethod(Scheduler::class, 'sleep')->getParameters()[0]->getType())->toBe('int|float');
});

it('cannot be instantiated', function (): void {
    $constructor = new ReflectionClass(Waiting::class)->getConstructor();

    expect($constructor?->isPrivate())->toBeTrue();

    $constructor?->invoke(new ReflectionClass(Waiting::class)->newInstanceWithoutConstructor());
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

it('rejects negative and non-finite durations', function (float|int $seconds, string $shown): void {
    expect(fn() => Waiting::wait(new FakeClock(), $seconds))->toThrow(InvalidDuration::class, "Cannot wait for {$shown} seconds.");
})->with([[-1, '-1'], [NAN, 'NAN'], [INF, 'INF']]);
