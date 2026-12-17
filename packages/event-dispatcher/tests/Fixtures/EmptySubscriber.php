<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

final class EmptySubscriber
{
    public function onPlaced(OrderPlaced $event): void {}
}
