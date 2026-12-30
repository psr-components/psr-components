# psr-components/event-dispatcher

PSR-14 event dispatching for PHP 8.5. Listeners are matched by their parameter type, so a listener for an interface hears every event that implements it, and a listener that can't receive its event is rejected when you register it, not when the event fires. `NullEventDispatcher` is a do-nothing default for libraries, and `FakeEventDispatcher` asserts on dispatched events. `EventDispatcher` is slightly faster than symfony/event-dispatcher on every benchmark ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#event-dispatcher)).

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

`assertDispatched()`, `assertNotDispatched()` and `assertNothingDispatched()` match by class or interface, and the fake calls no listeners unless you pass it a listener provider.

## Errors

| Exception         | Thrown when                                                                   |
| ----------------- | ----------------------------------------------------------------------------- |
| `InvalidListener` | a listener or subscriber can't receive events; the message says how to fix it |

`InvalidListener` extends `InvalidArgumentException`. A failed fake assertion throws `Testing\AssertionFailed`, an `AssertionError`, and an unknown class, a negative count or a closure that doesn't return a bool throws `Testing\InvalidExpectation`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/event-dispatcher/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
