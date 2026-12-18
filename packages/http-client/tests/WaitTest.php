<?php

declare(strict_types=1);

use PsrComponents\Clock\Testing\FakeClock;
use PsrComponents\Http\Client\Internal\Wait;

it('still waits inside a fiber that no scheduler runs', function (): void {
    $clock = new FakeClock();
    $fiber = new Fiber(static fn() => Wait::for($clock, 2.0));
    $fiber->start();

    expect($fiber->isTerminated())->toBeTrue();
    $clock->assertSlept(2.0);
});
