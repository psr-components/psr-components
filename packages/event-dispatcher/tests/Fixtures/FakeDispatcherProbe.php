<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderPlaced;

final class FakeDispatcherProbe extends TestCase
{
    public function testPassingAssertion(): void
    {
        $dispatcher = new FakeEventDispatcher();
        $dispatcher->dispatch(new OrderPlaced());
        $dispatcher->assertDispatched(OrderPlaced::class);
    }

    public function testFailingAssertion(): void
    {
        new FakeEventDispatcher()->assertDispatched(OrderPlaced::class);
    }
}
