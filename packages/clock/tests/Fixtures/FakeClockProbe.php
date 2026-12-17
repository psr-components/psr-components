<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PsrComponents\Clock\Testing\FakeClock;

final class FakeClockProbe extends TestCase
{
    public function testPassingAssertion(): void
    {
        $clock = new FakeClock();
        $clock->sleep(1);
        $clock->assertSlept(1);
    }

    public function testFailingAssertion(): void
    {
        new FakeClock()->assertSlept(1);
    }
}
