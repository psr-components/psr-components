<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use PsrComponents\EventDispatcher\Listener;

final class RepeatedSubscriber
{
    #[Listener]
    #[Listener(priority: 5)]
    public function onPlaced(OrderPlaced $event): void {}
}
