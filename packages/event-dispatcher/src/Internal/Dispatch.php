<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher\Internal;

use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;

/**
 * @internal
 */
final class Dispatch
{
    /**
     * @template T of object
     * @param T $event
     * @return T
     */
    public static function run(ListenerProviderInterface $provider, object $event): object
    {
        $stoppable = $event instanceof StoppableEventInterface;
        /** @var iterable<callable> $listeners */
        $listeners = $provider->getListenersForEvent($event);

        foreach ($listeners as $listener) {
            if ($stoppable && $event->isPropagationStopped()) {
                return $event;
            }

            $listener($event);
        }

        return $event;
    }
}
