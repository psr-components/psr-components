<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Tests\Fixtures;

use PsrComponents\EventDispatcher\Listener;

final class OrderSubscriber
{
    /** @var list<string> */
    public static array $audited = [];

    /** @var list<string> */
    public array $calls = [];

    #[Listener]
    public function onPlaced(OrderPlaced $event): void
    {
        $this->calls[] = 'onPlaced';
    }

    #[Listener(priority: 5)]
    public function onAny(OrderEvent $event): void
    {
        $this->calls[] = 'onAny';
    }

    #[Listener]
    public static function audit(object $event): void
    {
        self::$audited[] = $event::class;
    }

    #[Listener]
    public function onSelf(self $event): void
    {
        $this->calls[] = 'onSelf';
    }

    public function helper(OrderPlaced $event): void
    {
        $this->calls[] = 'helper';
    }
}
