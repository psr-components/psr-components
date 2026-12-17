<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use PsrComponents\EventDispatcher\Listener;

abstract class ParentSubscriber
{
    #[Listener]
    private function hidden(OrderPlaced $event): void {}
}
