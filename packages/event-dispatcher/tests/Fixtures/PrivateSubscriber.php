<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use PsrComponents\EventDispatcher\Listener;

final class PrivateSubscriber
{
    #[Listener]
    public function onPlaced(OrderPlaced $event): void {}

    #[Listener]
    private function secret(OrderPlaced $event): void {}
}
