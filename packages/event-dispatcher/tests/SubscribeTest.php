<?php

declare(strict_types=1);

use PsrComponents\EventDispatcher\Exceptions\InvalidListener;
use PsrComponents\EventDispatcher\ListenerProvider;
use PsrComponents\EventDispatcher\Tests\Fixtures\ChildSubscriber;
use PsrComponents\EventDispatcher\Tests\Fixtures\EmptySubscriber;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderPlaced;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderSubscriber;
use PsrComponents\EventDispatcher\Tests\Fixtures\ParentSubscriber;
use PsrComponents\EventDispatcher\Tests\Fixtures\PrivateSubscriber;
use PsrComponents\EventDispatcher\Tests\Fixtures\RepeatedSubscriber;
use PsrComponents\EventDispatcher\Tests\Fixtures\TraitSubscriber;
use PsrComponents\EventDispatcher\Tests\Fixtures\UntypedSubscriber;

/** @param list<callable> $listeners */
function callAll(array $listeners, object $event): void
{
    foreach ($listeners as $listener) {
        $listener($event);
    }
}

it('registers every attributed public method', function (): void {
    OrderSubscriber::$audited = [];
    $subscriber = new OrderSubscriber();
    $provider = new ListenerProvider();
    $provider->subscribe($subscriber);

    callAll([...$provider->getListenersForEvent(new OrderPlaced())], new OrderPlaced());
    $placedCalls = $subscriber->calls;
    $subscriber->calls = [];
    callAll([...$provider->getListenersForEvent($subscriber)], $subscriber);

    expect($placedCalls)->toBe(['onAny', 'onPlaced'])
        ->and(OrderSubscriber::$audited)->toBe([OrderPlaced::class, OrderSubscriber::class])
        ->and($subscriber->calls)->toBe(['onSelf'])
        ->and(count([...$provider->getListenersForEvent(new OrderPlaced())]))->toBe(3)
        ->and(count([...$provider->getListenersForEvent(new stdClass())]))->toBe(1);
});

it('interleaves subscribed listeners with others by priority and registration', function (): void {
    $subscriber = new OrderSubscriber();
    $provider = new ListenerProvider();
    $provider->listen(function (OrderPlaced $event) use ($subscriber): void {
        $subscriber->calls[] = 'first';
    });
    $provider->subscribe($subscriber);
    $provider->listen(function (OrderPlaced $event) use ($subscriber): void {
        $subscriber->calls[] = 'second';
    }, 5);

    callAll([...$provider->getListenersForEvent(new OrderPlaced())], new OrderPlaced());

    expect($subscriber->calls)->toBe(['onAny', 'second', 'first', 'onPlaced']);
});

it('rejects subscribers it cannot register', function (object $subscriber, string $listener, string $problem): void {
    $provider = new ListenerProvider();

    try {
        $provider->subscribe($subscriber);
        $this->fail('No exception was thrown.');
    } catch (InvalidListener $exception) {
        expect($exception->listener)->toBe($listener)
            ->and($exception->getMessage())->toBe("The listener {$listener} {$problem}")
            ->and([...$provider->getListenersForEvent(new OrderPlaced())])->toBe([]);
    }
})->with([
    'private method' => [new PrivateSubscriber(), PrivateSubscriber::class . '::secret', 'is marked #[Listener] but is not public; make it public.'],
    'private method on a parent class' => [new ChildSubscriber(), ParentSubscriber::class . '::hidden', 'is marked #[Listener] but is not public; make it public.'],
    'repeated attribute' => [new RepeatedSubscriber(), RepeatedSubscriber::class . '::onPlaced', 'is marked #[Listener] more than once; keep one and set its priority there.'],
    'no attributed methods' => [new EmptySubscriber(), EmptySubscriber::class, 'has no methods marked #[Listener]; add #[Listener] to the methods that handle events.'],
    'untyped parameter' => [new UntypedSubscriber(), UntypedSubscriber::class . '::onAnything', 'has an untyped first parameter; type it with the event class it handles, or object for every event.'],
]);

it('resolves self in a trait method to the class that uses the trait', function (): void {
    $subscriber = new TraitSubscriber();
    $provider = new ListenerProvider();
    $provider->subscribe($subscriber);

    callAll([...$provider->getListenersForEvent($subscriber)], $subscriber);

    expect($subscriber->heard)->toBe(['onSelf'])
        ->and([...$provider->getListenersForEvent(new OrderPlaced())])->toBe([]);
});
