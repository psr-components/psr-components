# psr-components/event-dispatcher

**A strict PSR-14 event dispatcher for PHP 8.5, with typed and attribute listener registration, priorities and a fake that asserts on dispatched events.**

An SDK shouldn't decide who hears its events: it accepts whatever `EventDispatcherInterface` the app hands it and dispatches typed events through that. What the SDK needs from an event package is a do-nothing default, a fake to prove in tests that it dispatched the right events, and, for apps and CLI tools, a dispatcher that's quick to wire. This package is those three: `NullEventDispatcher`, `FakeEventDispatcher` and `EventDispatcher` with its `ListenerProvider`. Listeners are matched by type, so a listener for an interface hears every event that implements it, and a listener that can't receive an event is rejected when you register it, not when the event fires.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/event-dispatcher
```

Requires PHP 8.5 or newer. The package depends only on `psr/event-dispatcher` and declares `psr/event-dispatcher-implementation`, so libraries that ask for "any PSR-14 implementation" accept it.

## Quickstart

Default to `NullEventDispatcher` in an SDK, so events are opt-in:

```php
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\EventDispatcher\NullEventDispatcher;

final readonly class OrderPlaced
{
    public function __construct(public string $orderId) {}
}

final readonly class OrdersApi
{
    public function __construct(private EventDispatcherInterface $events = new NullEventDispatcher()) {}

    public function place(string $orderId): void
    {
        $this->events->dispatch(new OrderPlaced($orderId));
    }
}
```

In an app, register listeners on a `ListenerProvider` and hand the SDK an `EventDispatcher`:

```php
use PsrComponents\EventDispatcher\EventDispatcher;
use PsrComponents\EventDispatcher\ListenerProvider;

$listeners = new ListenerProvider();
$listeners->listen(function (OrderPlaced $event): void {
    echo "Order {$event->orderId} placed\n";
});

$api = new OrdersApi(new EventDispatcher($listeners));
$api->place('A-1001');
```

## Core concepts

### Registering listeners

`ListenerProvider` registers listeners three ways:

| Method | Event type comes from |
| --- | --- |
| `ListenerProvider::listen($closure, $priority)` | the closure's first parameter type |
| `ListenerProvider::listenTo($eventClass, $closure, $priority)` | the class or interface you name |
| `ListenerProvider::subscribe($object)` | each method marked `#[Listener]`, from its parameter type |

A parameter type can be a class, an interface, a union of them, a nullable type, or `object` to hear every event. `listenTo()` accepts any closure, including first-class callables such as `$invokable(...)` and `handle_order(...)`, as long as its first parameter can receive every instance of the class you name: a listener typed `OrderPlaced` can't be registered for an interface that other events implement too.

`subscribe()` registers every public method of an object that carries the `Listener` attribute. Static methods work too:

```php
use PsrComponents\EventDispatcher\Listener;

final class OrderNotifications
{
    #[Listener(priority: 10)]
    public function onPlaced(OrderPlaced $event): void {}

    #[Listener]
    public static function audit(object $event): void {}
}

$listeners->subscribe(new OrderNotifications());
```

`subscribe()` checks every attributed method before it registers any, so a mistake leaves the provider unchanged.

### Matching and order

A listener hears an event when the event is an instance of the listener's type, so a listener for a parent class or an interface hears every event that extends or implements it. `ListenerProvider::getListenersForEvent()` returns the matching listeners with the highest priority first (`$attribute->priority` for subscribed methods, `0` by default) and in registration order among equal priorities, whichever way they were registered. It caches the result per event class and clears the cache whenever you register another listener.

### Dispatching

`EventDispatcher::dispatch()` calls each listener with the event and returns the same event object, so listeners can enrich it for the code that dispatched it. `EventDispatcher` works with any PSR-14 listener provider, and uses an empty `ListenerProvider` when you don't pass one. `NullEventDispatcher::dispatch()` returns the event without calling anything.

An event that implements `StoppableEventInterface` stops as soon as `isPropagationStopped()` returns `true`: no later listener runs, and an event that's already stopped reaches no listener at all. A listener's exception reaches the code that dispatched the event unchanged, and the listeners after it don't run.

### Performance

The benchmarks compare `EventDispatcher` with symfony/event-dispatcher, dispatching a fresh event each time. CI fails a change that makes psr-components take more than 1.10 times Symfony's time on any of them. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Operation | psr-components | Symfony |
|---|---|---|
| Dispatch with no listeners | 0.07 μs | 0.08 μs |
| Dispatch an event nobody listens to, with listeners for other events | 0.07 μs | 0.08 μs |
| Dispatch to one listener | 0.11 μs | 0.12 μs |
| Dispatch to ten listeners with mixed priorities | 0.32 μs | 0.35 μs |

Over a `ListenerProvider`, `EventDispatcher` reads the listeners the provider has cached for an event class without calling it through the PSR-14 interface, and returns the event at once when no listener matches. Any other PSR-14 provider is asked on every dispatch.

## Testing

`FakeEventDispatcher` records every event it's given. Pass it where your code expects a dispatcher:

```php
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

it('announces each order', function (): void {
    $events = new FakeEventDispatcher();
    $api = new OrdersApi($events);

    $api->place('A-1001');
    $api->place('A-1002');

    $events->assertDispatched(OrderPlaced::class, times: 2);
    $events->assertDispatched(OrderPlaced::class, fn(OrderPlaced $event): bool => $event->orderId === 'A-1002');
});
```

`FakeEventDispatcher::assertDispatched()` takes an event class or interface, an optional closure, and an optional count. A parent class or interface matches every event that extends or implements it. The closure receives each matching event and returns `true` for a match or `false`; any other return value throws `InvalidExpectation`. With a count, the assertion wants exactly that many matching events. `FakeEventDispatcher::assertNotDispatched()` takes the same class and closure, and `FakeEventDispatcher::assertNothingDispatched()` wants no events at all.

A failed assertion throws `AssertionFailed`, which PHPUnit and Pest report as a test failure, and lists every event in the order it was dispatched:

```text
Expected App\OrderShipped to be dispatched. Dispatched:
- App\OrderPlaced
- App\OrderPlaced
```

A passing assertion counts as an assertion when PHPUnit is loaded, so a test that only uses the fake isn't flagged as risky. An assertion that names a class or interface that doesn't exist throws `InvalidExpectation` instead of passing, so a typo can't hide a missing event.

By default the fake calls no listeners. Pass it a provider, and it also runs that provider's listeners exactly as `EventDispatcher` would, for code that reads back what listeners changed on an event. `FakeEventDispatcher::dispatched()` returns the recorded events in order and `FakeEventDispatcher::reset()` forgets them. `FakeEventDispatcher` runs the same conformance tests as `EventDispatcher`.

## Errors

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidListener` | `InvalidArgumentException` | a listener can't receive an event: it takes no parameter, its first parameter is untyped, scalar or an intersection type, it requires more than one parameter, its parameter can't receive every event of the class passed to `listenTo()`, it names a class that doesn't exist, it's a non-public method marked `#[Listener]` or a method marked more than once, or a subscriber has no such methods | `InvalidListener::$listener`: the closure's file and line, `Class::method`, the function name, or the subscriber's class; `InvalidListener::$reason`: what is wrong with it |
| `InvalidExpectation` | `InvalidArgumentException` | a fake assertion names a class that doesn't exist, gets a negative count, or its closure returns something other than a bool | `InvalidExpectation::$expectation`: `event`, `times` or `match` |
| `AssertionFailed` | `AssertionError` | a fake assertion fails | the message lists every dispatched event |

`InvalidListener` lives in `PsrComponents\EventDispatcher\Exceptions`; `InvalidExpectation` and `AssertionFailed` live in `PsrComponents\EventDispatcher\Testing`. Every `InvalidListener` message says how to fix the listener. Listener exceptions are never wrapped. The package throws the exceptions in `PsrComponents\EventDispatcher\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

## Next steps

- Read the [PSR-14 specification](https://www.php-fig.org/psr/psr-14/) for the full interface contract.
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
