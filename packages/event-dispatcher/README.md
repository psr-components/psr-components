# psr-components/event-dispatcher

**PSR-14 events for PHP 8.5, matched by the type a listener asks for.** A listener hears the events that match its parameter type, so a listener for an interface hears every event that implements it.

- **The parameter type is the subscription.** `$listeners->listen(function (OrderPlaced $event): void {})` is the whole registration.
- **Mistakes fail at registration.** A listener that cannot receive its event throws `InvalidListener`, and the message says how to fix it.
- **Subscribers by attribute.** `subscribe()` registers every public method marked `#[Listener]`, with priorities.
- **Defaults for libraries and tests.** `NullEventDispatcher` does nothing, and `FakeEventDispatcher` asserts on what your code dispatched.
- **Fast.** `EventDispatcher` is slightly faster than symfony/event-dispatcher on every benchmark: a dispatch to ten listeners takes 0.32 μs, against 0.35 μs ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#event-dispatcher)).

## Installation

```bash
composer require psr-components/event-dispatcher
```

## Quickstart

```php
use PsrComponents\EventDispatcher\EventDispatcher;
use PsrComponents\EventDispatcher\ListenerProvider;

final readonly class OrderPlaced
{
    public function __construct(public string $orderId) {}
}

$listeners = new ListenerProvider();
$listeners->listen(function (OrderPlaced $event): void {
    echo "Order {$event->orderId} placed\n";
});

$events = new EventDispatcher($listeners);
$events->dispatch(new OrderPlaced('A-1001'));
```

## Usage

### Subscribers

`subscribe()` registers every public method marked `#[Listener]`, static ones included. Higher priorities run first, then registration order, and a parameter typed `object` hears every event:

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

### Naming the event type

`listenTo()` names the event class or interface itself, so a listener typed wider, such as `object`, hears only that type:

```php
$listeners->listenTo(OrderPlaced::class, $auditLog->record(...), priority: -10);
```

## Testing

```php
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

$events = new FakeEventDispatcher();
new OrdersApi($events)->place('A-1001');

$events->assertDispatched(OrderPlaced::class, fn(OrderPlaced $event): bool => $event->orderId === 'A-1001', times: 1);
```

`assertDispatched()`, `assertNotDispatched()` and `assertNothingDispatched()` match by class or interface. The fake calls no listeners unless you pass it a listener provider. A failed assertion throws `Testing\AssertionFailed`, an `AssertionError`. An unknown class, a negative `times` or a closure that doesn't return a bool throws `Testing\InvalidExpectation`.

## Errors

| Exception         | Thrown when                                                                   |
| ----------------- | ----------------------------------------------------------------------------- |
| `InvalidListener` | a listener or subscriber can't receive events; the message says how to fix it |

`InvalidListener` extends `InvalidArgumentException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/event-dispatcher/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
