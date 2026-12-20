<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use Psr\EventDispatcher\StoppableEventInterface;
use PsrComponents\EventDispatcher\Internal\Lookup;

final readonly class EventDispatcher implements EventDispatcherInterface
{
    private ?Lookup $lookup;

    public function __construct(private ListenerProviderInterface $provider = new ListenerProvider())
    {
        $this->lookup = Lookup::of($provider);
    }

    /**
     * @template T of object
     * @param T $event
     * @return T
     */
    #[Override]
    public function dispatch(object $event): object
    {
        /** @var iterable<callable> $listeners */
        $listeners = $this->lookup->byClass[$event::class] ?? $this->provider->getListenersForEvent($event);

        if ($listeners === []) {
            return $event;
        }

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
