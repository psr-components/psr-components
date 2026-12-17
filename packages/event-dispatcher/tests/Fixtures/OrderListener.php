<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use Closure;

final class OrderListener
{
    /** @var list<OrderEvent> */
    public array $calls = [];

    public function __invoke(OrderEvent $event): void
    {
        $this->calls[] = $event;
    }

    public function selfTyped(): Closure
    {
        return fn(self $listener): null => null;
    }

    public function record(OrderEvent $event, string $note): void
    {
        $this->calls[] = $event;
    }
}
