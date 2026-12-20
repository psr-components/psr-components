<?php

declare(strict_types=1);

use PsrComponents\EventDispatcher\Exceptions\InvalidListener;
use PsrComponents\EventDispatcher\ListenerProvider;
use PsrComponents\EventDispatcher\Tests\Fixtures\Order;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderEvent;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderListener;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderPlaced;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderShipped;

/** @return list<callable> */
function listenersFor(ListenerProvider $provider, object $event): array
{
    return [...$provider->getListenersForEvent($event)];
}

it('matches listeners by class, parent class and interface', function (): void {
    $provider = new ListenerProvider();
    $shipped = fn(OrderShipped $event): null => null;
    $parent = fn(Order $event): null => null;
    $any = fn(OrderEvent $event): null => null;
    $all = fn(object $event): null => null;

    foreach ([$shipped, $parent, $any, $all] as $listener) {
        $provider->listen($listener);
    }

    expect(listenersFor($provider, new OrderShipped()))->toBe([$shipped, $parent, $any, $all])
        ->and(listenersFor($provider, new OrderPlaced()))->toBe([$parent, $any, $all])
        ->and(listenersFor($provider, new stdClass()))->toBe([$all]);
});

it('orders by priority, then by registration', function (): void {
    $provider = new ListenerProvider();
    $a = fn(Order $event): null => null;
    $b = fn(object $event): null => null;
    $c = fn(object $event): null => null;
    $d = fn(object $event): null => null;
    $e = fn(Order $event): null => null;

    $provider->listen($a);
    $provider->listenTo(OrderEvent::class, $b, 10);
    $provider->listenTo(Order::class, $c);
    $provider->listen($d, -5);
    $provider->listen($e, 10);

    expect(listenersFor($provider, new OrderShipped()))->toBe([$b, $e, $a, $c, $d]);
});

it('sees listeners registered after an earlier lookup', function (): void {
    $provider = new ListenerProvider();
    $first = fn(OrderPlaced $event): null => null;
    $second = fn(OrderPlaced $event): null => null;
    $provider->listen($first);
    listenersFor($provider, new OrderPlaced());

    $provider->listen($second);

    expect(listenersFor($provider, new OrderPlaced()))->toBe([$first, $second]);
});

it('infers the event type from the first parameter', function (Closure $listener, array $matches, array $misses): void {
    $provider = new ListenerProvider();
    $provider->listen($listener);

    foreach ($matches as $event) {
        expect(listenersFor($provider, $event))->toBe([$listener]);
    }

    foreach ($misses as $event) {
        expect(listenersFor($provider, $event))->toBe([]);
    }
})->with([
    'class' => [fn(OrderPlaced $event): null => null, [new OrderPlaced()], [new OrderShipped(), new stdClass()]],
    'parent class' => [fn(Order $event): null => null, [new OrderPlaced(), new OrderShipped()], [new stdClass()]],
    'nullable' => [fn(?OrderPlaced $event): null => null, [new OrderPlaced()], [new stdClass()]],
    'union' => [fn(OrderPlaced|stdClass $event): null => null, [new OrderPlaced(), new stdClass()], [new ArrayObject()]],
    'union or null' => [fn(OrderPlaced|OrderShipped|null $event): null => null, [new OrderPlaced(), new OrderShipped()], [new stdClass()]],
    'object' => [fn(object $event): null => null, [new stdClass(), new OrderPlaced()], []],
    'optional extra parameter' => [fn(OrderPlaced $event, int $extra = 1): null => null, [new OrderPlaced()], [new stdClass()]],
    'variadic' => [fn(OrderPlaced ...$events): null => null, [new OrderPlaced()], [new stdClass()]],
    'self in a closure' => [new OrderListener()->selfTyped(), [new OrderListener()], [new OrderPlaced()]],
    'first-class callable' => [new OrderListener()(...), [new OrderPlaced()], [new stdClass()]],
]);

it('rejects listeners it cannot type', function (Closure $listener, string $problem): void {
    $where = 'closure at ' . __FILE__ . ':' . new ReflectionFunction($listener)->getStartLine();

    try {
        new ListenerProvider()->listen($listener);
        $this->fail('No exception was thrown.');
    } catch (InvalidListener $exception) {
        expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
            ->and($exception->listener)->toBe($where)
            ->and($exception->getMessage())->toBe("The listener {$where} {$problem}");
    }
})->with([
    'no parameter' => [fn(): null => null, 'takes no parameter; give it one parameter typed with the event class it handles.'],
    'untyped' => [fn($event): null => null, 'has an untyped first parameter; type it with the event class it handles, or object for every event.'],
    'mixed' => [fn(mixed $event): null => null, 'has an untyped first parameter; type it with the event class it handles, or object for every event.'],
    'scalar' => [fn(string $event): null => null, 'has a first parameter of type string, which is not a class; type it with the event class it handles.'],
    'scalar in a union' => [fn(OrderPlaced|string $event): null => null, 'has a first parameter of type string, which is not a class; type it with the event class it handles.'],
    'intersection' => [fn(OrderEvent&Countable $event): null => null, 'has an intersection type; type it with one class or interface, or register it with listenTo().'],
    'two required parameters' => [fn(OrderPlaced $event, int $extra): null => null, 'requires 2 parameters, but a dispatcher passes only the event; make the others optional.'],
    'unknown class' => [fn(Missing\Event $event): null => null, 'listens to Missing\Event, which is not a class or interface; check the name and that it autoloads.'],
]);

it('registers any closure for an explicit event class', function (): void {
    $provider = new ListenerProvider();
    $invokable = new OrderListener()(...);
    $function = is_object(...);
    $provider->listenTo(OrderEvent::class, $invokable);
    $provider->listenTo(OrderPlaced::class, $function);

    expect(listenersFor($provider, new OrderPlaced()))->toBe([$invokable, $function])
        ->and(listenersFor($provider, new stdClass()))->toBe([])
        ->and(fn() => $provider->listenTo('Missing\Event', fn(): null => null))
        ->toThrow(InvalidListener::class, 'listens to Missing\Event, which is not a class or interface; check the name and that it autoloads.')
        ->and(fn() => $provider->listenTo(OrderPlaced::class, str_replace(...)))
        ->toThrow(InvalidListener::class, 'The listener str_replace requires 3 parameters, but a dispatcher passes only the event; make the others optional.')
        ->and(fn() => $provider->listenTo(OrderPlaced::class, new OrderListener()->record(...)))
        ->toThrow(InvalidListener::class, 'The listener ' . OrderListener::class . '::record requires 2 parameters');
});

it('accepts an explicit listener whose parameter receives every event of the class', function (Closure $listener): void {
    $provider = new ListenerProvider();
    $provider->listenTo(OrderPlaced::class, $listener);

    expect(listenersFor($provider, new OrderPlaced()))->toBe([$listener]);
})->with([
    'same class' => [fn(OrderPlaced $event): null => null],
    'parent class' => [fn(Order $event): null => null],
    'interface' => [fn(OrderEvent $event): null => null],
    'union with a parent' => [fn(stdClass|Order $event): null => null],
    'object' => [fn(object $event): null => null],
    'untyped' => [fn($event): null => null],
    'nullable' => [fn(?OrderPlaced $event): null => null],
    'intersection it satisfies' => [fn(Order&OrderEvent $event): null => null],
]);

it('rejects an explicit listener that cannot receive every event of the class', function (string $event, Closure $listener, string $problem): void {
    expect(fn() => new ListenerProvider()->listenTo($event, $listener))
        ->toThrow(InvalidListener::class, $problem);
})->with([
    'narrower class' => [OrderEvent::class, fn(OrderPlaced $event): null => null, 'has a first parameter of type ' . OrderPlaced::class . ', which cannot receive every ' . OrderEvent::class . '; widen the parameter type or register it for a narrower class.'],
    'unrelated class' => [OrderPlaced::class, fn(stdClass $event): null => null, 'has a first parameter of type stdClass, which cannot receive every ' . OrderPlaced::class . '; widen the parameter type or register it for a narrower class.'],
    'intersection it does not satisfy' => [Order::class, fn(Order&Countable $event): null => null, 'has a first parameter of type ' . Order::class . '&Countable, which cannot receive every ' . Order::class . '; widen the parameter type or register it for a narrower class.'],
    'scalar' => [OrderPlaced::class, strlen(...), 'The listener strlen has a first parameter of type string, which is not a class; type it with the event class it handles.'],
    'no parameter' => [OrderPlaced::class, time(...), 'The listener time takes no parameter; give it one parameter typed with the event class it handles.'],
]);

it('takes an explicit listener as a Closure', function (): void {
    expect((string) new ReflectionMethod(ListenerProvider::class, 'listenTo')->getParameters()[1]->getType())->toBe('Closure');
});
