# psr-components/event-dispatcher

**A strict PSR-14 event dispatcher for PHP 8.5, with typed and attribute listener registration, priorities and a fake that asserts on dispatched events.**

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

## Installation

```bash
composer require psr-components/event-dispatcher
```

## Quickstart

This package is under construction.

## Core concepts

`ListenerProvider` matches listeners to events by class, by parent class, and by interface. `ListenerProvider::listen()` reads the event class from a closure's first parameter, `ListenerProvider::listenTo()` takes it explicitly, `ListenerProvider::subscribe()` registers every public method of an object marked with the `Listener` attribute, whose `$attribute->priority` orders it among the others, and `ListenerProvider::getListenersForEvent()` returns them by priority, then registration order.

## Testing

`FakeEventDispatcher` records every event; `FakeEventDispatcher::dispatched()` returns them and `FakeEventDispatcher::reset()` forgets them. `FakeEventDispatcher::assertDispatched()`, `FakeEventDispatcher::assertNotDispatched()` and `FakeEventDispatcher::assertNothingDispatched()` throw `AssertionFailed` when they fail, and `InvalidExpectation` for an expectation that can't match, with `$exception->expectation` naming which part.

`EventDispatcher::dispatch()` calls a provider's listeners for each event and stops when a stoppable event says so; `NullEventDispatcher::dispatch()` calls nothing.

## Errors

`InvalidListener` is thrown when a listener can't receive an event; `$exception->listener` names it.

## Next steps

- Read the [PSR-14 specification](https://www.php-fig.org/psr/psr-14/).
