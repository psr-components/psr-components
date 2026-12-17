<?php

declare(strict_types=1);

use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\EventDispatcher\NullEventDispatcher;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderPlaced;

it('returns the event and calls nothing', function (): void {
    $event = new OrderPlaced();
    $dispatcher = new NullEventDispatcher();

    expect($dispatcher)->toBeInstanceOf(EventDispatcherInterface::class)
        ->and($dispatcher->dispatch($event))->toBe($event)
        ->and($event->seen)->toBe([]);
});
