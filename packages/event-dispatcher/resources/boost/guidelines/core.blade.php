@verbatim
## psr-components/event-dispatcher

**PSR-14 events for PHP 8.5, matched by the type a listener asks for.** A listener hears the events that match its parameter type, so a listener for an interface hears every event that implements it.

### Quickstart

<code-snippet name="Quickstart" lang="php">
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
</code-snippet>

### Usage

#### Subscribers

`subscribe()` registers every public method marked `#[Listener]`, static ones included. Higher priorities run first, then registration order, and a parameter typed `object` hears every event:

<code-snippet name="Subscribers" lang="php">
use PsrComponents\EventDispatcher\Listener;

final class OrderNotifications
{
    #[Listener(priority: 10)]
    public function onPlaced(OrderPlaced $event): void {}

    #[Listener]
    public static function audit(object $event): void {}
}

$listeners->subscribe(new OrderNotifications());
</code-snippet>

#### Naming the event type

`listenTo()` names the event class or interface itself, so a listener typed wider, such as `object`, hears only that type:

<code-snippet name="Naming the event type" lang="php">
$listeners->listenTo(OrderPlaced::class, $auditLog->record(...), priority: -10);
</code-snippet>

### Testing

<code-snippet name="Testing with FakeEventDispatcher" lang="php">
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

$events = new FakeEventDispatcher();
new OrdersApi($events)->place('A-1001');

$events->assertDispatched(OrderPlaced::class, fn(OrderPlaced $event): bool => $event->orderId === 'A-1001', times: 1);
</code-snippet>

`assertDispatched()`, `assertNotDispatched()` and `assertNothingDispatched()` match by class or interface. The fake calls no listeners unless you pass it a listener provider. A failed assertion throws `Testing\AssertionFailed`, an `AssertionError`. An unknown class, a negative `times` or a closure that doesn't return a bool throws `Testing\InvalidExpectation`.

### Best practices

- Type your code against `Psr\EventDispatcher\EventDispatcherInterface` rather than psr-components classes, so any PSR-14 implementation can replace this one.
- In tests, use `PsrComponents\EventDispatcher\Testing\FakeEventDispatcher` instead of a mock, and check what your code did with its `assert*()` methods.
- Catch the specific exceptions in `PsrComponents\EventDispatcher\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
