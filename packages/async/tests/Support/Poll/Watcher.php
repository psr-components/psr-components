<?php

declare(strict_types=1);

namespace Io\Poll;

use StreamPollHandle;

final class Watcher
{
    /** @var list<Event> */
    public array $triggered = [];

    private bool $removed = false;

    /** @param list<Event> $events */
    public function __construct(
        public readonly StreamPollHandle $handle,
        public array $events,
        private readonly mixed $data,
        private readonly Context $context,
    ) {}

    public function getData(): mixed
    {
        return $this->data;
    }

    public function hasTriggered(Event $event): bool
    {
        return in_array($event, $this->triggered, true);
    }

    public function isActive(): bool
    {
        return !$this->removed && is_resource($this->handle->stream);
    }

    /** @param list<Event> $events */
    public function modifyEvents(array $events): void
    {
        if (!$this->isActive()) {
            throw new InactiveWatcherException('Cannot modify inactive watcher');
        }

        $this->events = $events;
    }

    public function remove(): void
    {
        if ($this->removed) {
            throw new InactiveWatcherException('Cannot remove inactive watcher');
        }

        $this->removed = true;
        $this->context->retire($this);
    }
}
