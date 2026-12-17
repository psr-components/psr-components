<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;

final readonly class EventDispatcher implements EventDispatcherInterface
{
    public function __construct(private ListenerProviderInterface $provider = new ListenerProvider()) {}

    /**
     * @template T of object
     * @param T $event
     * @return T
     */
    #[Override]
    public function dispatch(object $event): object
    {
        /** @var iterable<callable> $listeners */
        $listeners = $this->provider->getListenersForEvent($event);

        if (!$event instanceof StoppableEventInterface) {
            foreach ($listeners as $listener) {
                $listener($event);
            }

            return $event;
        }

        foreach ($listeners as $listener) {
            if ($event->isPropagationStopped()) {
                return $event;
            }

            $listener($event);
        }

        return $event;
    }
}
