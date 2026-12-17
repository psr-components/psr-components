<?php

declare(strict_types=1);

namespace PsrComponents\EventDispatcher;

use Override;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class NullEventDispatcher implements EventDispatcherInterface
{
    /**
     * @template T of object
     * @param T $event
     * @return T
     */
    #[Override]
    public function dispatch(object $event): object
    {
        return $event;
    }
}
