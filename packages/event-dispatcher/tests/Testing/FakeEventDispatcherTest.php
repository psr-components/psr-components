<?php

declare(strict_types=1);

use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\EventDispatcher\ListenerProvider;
use PsrComponents\EventDispatcher\Testing\AssertionFailed;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\EventDispatcher\Testing\InvalidExpectation;
use PsrComponents\EventDispatcher\Tests\Fixtures\Order;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderEvent;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderPlaced;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderShipped;

function orderTrail(): FakeEventDispatcher
{
    $dispatcher = new FakeEventDispatcher();
    $dispatcher->dispatch(new OrderPlaced());
    $dispatcher->dispatch(new OrderShipped());
    $dispatcher->dispatch(new OrderShipped());

    return $dispatcher;
}

it('records events in order and still runs listeners when given a provider', function (): void {
    $provider = new ListenerProvider();
    $provider->listen(function (Order $event): void {
        $event->seen[] = 'listener';
    });
    $withListeners = new FakeEventDispatcher($provider);
    $alone = new FakeEventDispatcher();
    $placed = new OrderPlaced();
    $shipped = new OrderShipped();
    $unheard = new OrderPlaced();

    $withListeners->dispatch($placed);
    $withListeners->dispatch($shipped);
    $alone->dispatch($unheard);

    expect($withListeners)->toBeInstanceOf(EventDispatcherInterface::class)
        ->and($withListeners->dispatched())->toBe([$placed, $shipped])
        ->and($placed->seen)->toBe(['listener'])
        ->and($alone->dispatched())->toBe([$unheard])
        ->and($unheard->seen)->toBe([]);
});

it('records an event whose listener throws', function (): void {
    $provider = new ListenerProvider();
    $provider->listen(function (OrderPlaced $event): never {
        throw new RuntimeException('boom');
    });
    $dispatcher = new FakeEventDispatcher($provider);
    $event = new OrderPlaced();

    expect(fn() => $dispatcher->dispatch($event))->toThrow(RuntimeException::class, 'boom')
        ->and($dispatcher->dispatched())->toBe([$event]);
});

it('asserts by class, parent class, interface, closure and count', function (): void {
    $dispatcher = orderTrail();

    $dispatcher->assertDispatched(OrderShipped::class, times: 2);
    $dispatcher->assertDispatched(OrderEvent::class, times: 3);
    $dispatcher->assertDispatched(Order::class, fn(Order $event): bool => $event instanceof OrderShipped, 2);
    $dispatcher->assertDispatched(OrderPlaced::class);
    $dispatcher->assertNotDispatched(stdClass::class);
    $dispatcher->assertNotDispatched(OrderPlaced::class, fn(OrderPlaced $event): bool => $event->seen !== []);
    new FakeEventDispatcher()->assertNothingDispatched();

    expect($dispatcher->dispatched())->toHaveCount(3);
});

it('explains a failed assertion with every dispatched event', function (): void {
    $placed = OrderPlaced::class;
    $shipped = OrderShipped::class;
    $listing = "Dispatched:\n- {$placed}\n- {$shipped}\n- {$shipped}";
    $dispatcher = orderTrail();
    $anonymous = new FakeEventDispatcher();
    $anonymous->dispatch(new class {});

    expect(fn() => new FakeEventDispatcher()->assertDispatched($placed))
        ->toThrow(AssertionFailed::class, "Expected {$placed} to be dispatched. Nothing was dispatched.")
        ->and(fn() => $dispatcher->assertDispatched(stdClass::class))
        ->toThrow(AssertionFailed::class, 'Expected stdClass to be dispatched. ' . $listing)
        ->and(fn() => $dispatcher->assertDispatched($shipped, times: 1))
        ->toThrow(AssertionFailed::class, "Expected {$shipped} to be dispatched 1 time, but it was dispatched 2 times. {$listing}")
        ->and(fn() => $dispatcher->assertDispatched($placed, times: 2))
        ->toThrow(AssertionFailed::class, "Expected {$placed} to be dispatched 2 times, but it was dispatched 1 time. {$listing}")
        ->and(fn() => $dispatcher->assertNotDispatched($shipped, fn(OrderShipped $event): bool => true))
        ->toThrow(AssertionFailed::class, "Expected {$shipped} matching the given callback not to be dispatched, but it was dispatched 2 times. {$listing}")
        ->and(fn() => $dispatcher->assertNothingDispatched())
        ->toThrow(AssertionFailed::class, "Expected nothing to be dispatched. {$listing}")
        ->and(fn() => $anonymous->assertNothingDispatched())
        ->toThrow(AssertionFailed::class, "Expected nothing to be dispatched. Dispatched:\n- class@anonymous");
});

it('refuses expectations that cannot match', function (): void {
    $dispatcher = orderTrail();
    $unknown = 'Missing\Event is not a class or interface, so no event can match it; check the name and that it autoloads.';

    foreach ([fn() => $dispatcher->assertDispatched('Missing\Event'), fn() => $dispatcher->assertNotDispatched('Missing\Event')] as $call) {
        try {
            $call();
            $this->fail('No exception was thrown.');
        } catch (InvalidExpectation $exception) {
            expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
                ->and($exception->expectation)->toBe('event')
                ->and($exception->getMessage())->toBe($unknown);
        }
    }

    try {
        $dispatcher->assertDispatched(OrderPlaced::class, times: -1);
        $this->fail('No exception was thrown.');
    } catch (InvalidExpectation $exception) {
        expect($exception->expectation)->toBe('times')
            ->and($exception->getMessage())->toBe('The expected number of dispatched events must be zero or greater; got -1.');
    }
});

it('rejects a match callback that returns something other than a bool', function (): void {
    foreach ([fn() => orderTrail()->assertDispatched(OrderPlaced::class, fn(OrderPlaced $event): int => 1), fn() => orderTrail()->assertNotDispatched(OrderPlaced::class, fn(OrderPlaced $event): int => 1)] as $call) {
        try {
            $call();
            $this->fail('No exception was thrown.');
        } catch (InvalidExpectation $exception) {
            expect($exception->expectation)->toBe('match')
                ->and($exception->getMessage())->toBe('The match callback must return true or false; it returned int.');
        }
    }
});

it('forgets events on reset', function (): void {
    $dispatcher = orderTrail();

    $dispatcher->reset();

    expect($dispatcher->dispatched())->toBe([]);
    $dispatcher->assertNothingDispatched();
});
