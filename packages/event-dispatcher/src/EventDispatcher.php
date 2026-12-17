<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use PsrComponents\EventDispatcher\Internal\Dispatch;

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
        return Dispatch::run($this->provider, $event);
    }
}
