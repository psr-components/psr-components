<?php

declare(strict_types=1);

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;
use PsrComponents\EventDispatcher\EventDispatcher;
use PsrComponents\EventDispatcher\ListenerProvider;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;
use PsrComponents\EventDispatcher\Tests\Fixtures\Order;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderPlaced;
use PsrComponents\EventDispatcher\Tests\Fixtures\OrderShipped;
use PsrComponents\EventDispatcher\Tests\Fixtures\StoppableOrder;

dataset('dispatchers', [
    'dispatcher' => fn(): array => [fn(ListenerProviderInterface $provider): EventDispatcherInterface => new EventDispatcher($provider)],
    'fake' => fn(): array => [fn(ListenerProviderInterface $provider): EventDispatcherInterface => new FakeEventDispatcher($provider)],
]);

function recording(string $name, int $priority = 0, ?Closure $then = null): array
{
    return [function (Order $event) use ($name, $then): void {
        $event->seen[] = $name;

        if ($then instanceof Closure) {
            $then($event);
        }
    }, $priority];
}

/** @param list<array{Closure, int}> $listeners */
function providerWith(array $listeners): ListenerProvider
{
    $provider = new ListenerProvider();

    foreach ($listeners as [$listener, $priority]) {
        $provider->listen($listener, $priority);
    }

    return $provider;
}

it('returns the event it was given', function (array $subject): void {
    [$make] = $subject;
    $quiet = new OrderPlaced();
    $heard = new OrderPlaced();

    expect($make(new ListenerProvider())->dispatch($quiet))->toBe($quiet)
        ->and($make(providerWith([recording('a')]))->dispatch($heard))->toBe($heard)
        ->and($heard->seen)->toBe(['a']);
})->with('dispatchers');

it('calls listeners in provider order with the event', function (array $subject): void {
    [$make] = $subject;
    $event = $make(providerWith([recording('a'), recording('b', 10), recording('c')]))->dispatch(new OrderPlaced());

    expect($event->seen)->toBe(['b', 'a', 'c']);
})->with('dispatchers');

it('stops when a listener stops the event', function (array $subject): void {
    [$make] = $subject;
    $stops = 1;
    $dispatcher = $make(providerWith([
        recording('a'),
        recording('b', then: function (Order $event) use (&$stops): void {
            if ($event instanceof StoppableOrder && $stops-- > 0) {
                $event->stop();
            }
        }),
        recording('c'),
    ]));

    $first = $dispatcher->dispatch(new StoppableOrder());
    $second = $dispatcher->dispatch(new StoppableOrder());
    $plain = $dispatcher->dispatch(new OrderPlaced());

    expect($first->seen)->toBe(['a', 'b'])
        ->and($first->isPropagationStopped())->toBeTrue()
        ->and($second->seen)->toBe(['a', 'b', 'c'])
        ->and($second->isPropagationStopped())->toBeFalse()
        ->and($plain->seen)->toBe(['a', 'b', 'c']);
})->with('dispatchers');

it('runs every listener for a stoppable event nobody stops', function (array $subject): void {
    [$make] = $subject;

    expect($make(providerWith([recording('a'), recording('b')]))->dispatch(new StoppableOrder())->seen)->toBe(['a', 'b']);
})->with('dispatchers');

it('calls no listener for an event already stopped', function (array $subject): void {
    [$make] = $subject;
    $event = new StoppableOrder();
    $event->stop();

    expect($make(providerWith([recording('a')]))->dispatch($event)->seen)->toBe([]);
})->with('dispatchers');

it('lets a listener exception through unchanged', function (array $subject): void {
    [$make] = $subject;
    $boom = new RuntimeException('boom');
    $provider = providerWith([recording('a'), recording('c', -1)]);
    $provider->listen(function (OrderShipped $event) use ($boom): never {
        throw $boom;
    });
    $dispatcher = $make($provider);
    $shipped = new OrderShipped();

    try {
        $dispatcher->dispatch($shipped);
        $this->fail('No exception was thrown.');
    } catch (RuntimeException $exception) {
        expect($exception)->toBe($boom)
            ->and($shipped->seen)->toBe(['a']);
    }

    expect($dispatcher->dispatch(new OrderPlaced())->seen)->toBe(['a', 'c']);
})->with('dispatchers');

it('works with any PSR-14 provider', function (array $subject): void {
    [$make] = $subject;
    $provider = new class implements ListenerProviderInterface {
        #[Override]
        public function getListenersForEvent(object $event): iterable
        {
            yield static function (Order $event): void {
                $event->seen[] = 'generated';
            };
        }
    };

    expect($make($provider)->dispatch(new OrderPlaced())->seen)->toBe(['generated']);
})->with('dispatchers');

it('returns an event nobody listens to without asking whether it was stopped', function (array $subject): void {
    [$make] = $subject;
    $event = new StoppableOrder();
    $provider = new ListenerProvider();
    $provider->listen(function (OrderShipped $event): void {
        $event->seen[] = 'shipped';
    });

    expect($make($provider)->dispatch($event))->toBe($event)
        ->and($event->seen)->toBe([])
        ->and($event->checks)->toBe(0);
})->with('dispatchers');

it('runs a listener registered after it dispatched the same event class', function (array $subject): void {
    [$make] = $subject;
    $provider = providerWith([recording('a')]);
    $dispatcher = $make($provider);
    $dispatcher->dispatch(new OrderPlaced());

    $provider->listen(recording('b')[0]);

    expect($dispatcher->dispatch(new OrderPlaced())->seen)->toBe(['a', 'b']);
})->with('dispatchers');

it('asks any other PSR-14 provider on every dispatch', function (array $subject): void {
    [$make] = $subject;
    $provider = new class implements ListenerProviderInterface {
        public int $asked = 0;

        #[Override]
        public function getListenersForEvent(object $event): array
        {
            ++$this->asked;

            return [];
        }
    };
    $dispatcher = $make($provider);

    $dispatcher->dispatch(new OrderPlaced());
    $dispatcher->dispatch(new OrderPlaced());

    expect($provider->asked)->toBe(2);
})->with('dispatchers');

it('keeps the listeners of a cloned provider apart from the original', function (array $subject): void {
    [$make] = $subject;
    $original = providerWith([recording('a')]);
    $before = $make($original);
    $before->dispatch(new OrderPlaced());
    $copy = clone $original;
    $after = $make($copy);
    $after->dispatch(new OrderPlaced());

    $copy->listen(recording('copy')[0]);
    $copied = $after->dispatch(new OrderPlaced());
    $kept = $before->dispatch(new OrderPlaced());
    $original->listen(recording('original')[0]);

    expect($copied->seen)->toBe(['a', 'copy'])
        ->and($kept->seen)->toBe(['a'])
        ->and($before->dispatch(new OrderPlaced())->seen)->toBe(['a', 'original'])
        ->and($after->dispatch(new OrderPlaced())->seen)->toBe(['a', 'copy']);
})->with('dispatchers');

it('defaults to an empty ListenerProvider', function (): void {
    $event = new OrderPlaced();

    expect(new EventDispatcher()->dispatch($event))->toBe($event)
        ->and($event->seen)->toBe([]);
});
