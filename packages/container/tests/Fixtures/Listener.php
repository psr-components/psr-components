<?php

declare(strict_types=1);

namespace PsrComponents\Container\Tests\Fixtures;

use Closure;
use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Events\ServiceCreated;

final class Listener implements EventDispatcherInterface
{
    public ?Closure $on = null;

    /** @var list<array{string, string}> */
    public array $created = [];

    #[Override]
    public function dispatch(object $event): object
    {
        if ($event instanceof ServiceCreated) {
            $this->created[] = [$event->id, $event->class];
        }

        if ($this->on instanceof Closure) {
            ($this->on)($event);
        }

        return $event;
    }
}
