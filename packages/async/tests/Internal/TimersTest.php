<?php

declare(strict_types=1);

use PsrComponents\Async\Internal\Timers;
use PsrComponents\Async\Internal\Waiter;

final class TimerProbe extends Waiter
{
    public function __construct(public string $name) {}
}

it('takes timers by deadline, then by the order they were set', function (): void {
    $timers = new Timers();
    [$late, $first, $second] = [new TimerProbe('late'), new TimerProbe('first'), new TimerProbe('second')];
    $timers->set($late, 30);
    $timers->set($first, 10);
    $timers->set($second, 10);

    expect($timers->due())->toBe(10)->and($timers->take(9))->toBeNull()
        ->and($timers->take(10))->toBe($first)->and($timers->take(10))->toBe($second)
        ->and($timers->take(10))->toBeNull()->and($timers->take(30))->toBe($late)
        ->and($timers->due())->toBeNull()->and($late->slot)->toBe(-1);
});

it('clears a timer from any position and moves one that is set again', function (): void {
    $timers = new Timers();
    $probes = array_map(static fn(int $i): TimerProbe => new TimerProbe((string) $i), range(0, 6));
    foreach ($probes as $i => $probe) {
        $timers->set($probe, 10 * ($i + 1));
    }
    $timers->clear($probes[0]);
    $timers->clear($probes[3]);
    $timers->clear($probes[3]);
    $timers->set($probes[6], 5);

    $taken = [];
    while (($probe = $timers->take(PHP_INT_MAX)) instanceof TimerProbe) {
        $taken[] = $probe->name;
    }

    expect($taken)->toBe(['6', '1', '2', '4', '5'])->and($timers->count())->toBe(0);
});

it('counts timers and moves a timer set again to a later deadline', function (): void {
    $timers = new Timers();
    [$a, $b, $c] = [new TimerProbe('a'), new TimerProbe('b'), new TimerProbe('c')];
    $timers->set($a, 10);
    $timers->set($b, 20);
    $timers->set($c, 30);
    $timers->set($a, 40);

    expect($timers->count())->toBe(3)->and($timers->due())->toBe(20)
        ->and($timers->take(100))->toBe($b)->and($timers->take(100))->toBe($c)->and($timers->take(100))->toBe($a);
});

it('sifts the last entry up when it fills a hole under a later parent', function (): void {
    $timers = new Timers();
    $probes = array_map(static fn(int $i): TimerProbe => new TimerProbe((string) $i), range(0, 6));
    $deadlines = [10, 100, 20, 110, 120, 30, 40];
    foreach ($probes as $i => $probe) {
        $timers->set($probe, $deadlines[$i]);
    }
    $timers->clear($probes[3]);

    $taken = [];
    while (($probe = $timers->take(PHP_INT_MAX)) instanceof TimerProbe) {
        $taken[] = $probe->name;
    }

    expect($taken)->toBe(['0', '2', '5', '6', '1', '4']);
});

it('stays ordered through 10,000 random sets and clears', function (): void {
    $random = new \Random\Randomizer(new \Random\Engine\Mt19937(1));
    $timers = new Timers();
    $live = [];
    for ($i = 0; $i < 10_000; ++$i) {
        if ($live !== [] && $random->getInt(0, 2) === 0) {
            $key = $random->pickArrayKeys($live, 1)[0];
            $timers->clear($live[$key]);
            unset($live[$key]);
        } else {
            $timers->set($live[$i] = new TimerProbe((string) $i), $random->getInt(0, 1_000_000));
        }
    }

    $expected = array_values($live);
    usort($expected, static fn(TimerProbe $a, TimerProbe $b): int => [$a->due, (int) $a->name] <=> [$b->due, (int) $b->name]);

    $drained = [];
    while (($probe = $timers->take(PHP_INT_MAX)) instanceof TimerProbe) {
        $drained[] = $probe;
    }

    expect($drained)->toBe($expected)->and($timers->count())->toBe(0);
});
