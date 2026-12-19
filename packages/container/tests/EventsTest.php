<?php

declare(strict_types=1);

use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Events\ServiceCreated;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Scoped;
use PsrComponents\Container\Tests\Fixtures\Checkout;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CurrentUser;
use PsrComponents\Container\Tests\Fixtures\Ledger;
use PsrComponents\Container\Tests\Fixtures\PaymentGateway;
use PsrComponents\Container\Tests\Fixtures\Session;
use PsrComponents\Container\Tests\Fixtures\Tally;
use PsrComponents\Container\Tests\Fixtures\Timer;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

function created(FakeEventDispatcher $events): array
{
    return array_map(static fn(object $event): array => $event instanceof ServiceCreated ? [$event->id, $event->class] : [], $events->dispatched());
}

it('dispatches once per service built', function (Closure $make): void {
    $events = new FakeEventDispatcher();
    $container = $make([Session::class => new Scoped(fn(): Session => new Session()), 'clock' => new Timer()], $events);
    $container->get(Checkout::class);
    $container->get(Checkout::class);
    $container->get('clock');

    expect(created($events))->toBe([
        [Timer::class, Timer::class],
        [PaymentGateway::class, PaymentGateway::class],
        [Checkout::class, Checkout::class],
    ]);

    $events->reset();
    $ledger = $container->get(Ledger::class);

    expect(created($events))->toBe([]);

    $ledger->timer;

    expect(created($events))->toBe([[Tally::class, Tally::class], [Ledger::class, Ledger::class]]);

    $events->reset();
    $first = $container->scope();
    $first->get(CurrentUser::class);
    $first->get(Session::class);
    $container->scope()->get(CurrentUser::class);

    expect(created($events))->toBe([
        [CurrentUser::class, CurrentUser::class],
        [Session::class, Session::class],
        [CurrentUser::class, CurrentUser::class],
    ]);
})->with(Containers::modes());

it('wraps a listener that throws', function (Closure $make): void {
    $events = new class implements EventDispatcherInterface {
        public function dispatch(object $event): object
        {
            throw new RuntimeException('listener down');
        }
    };
    $container = $make(['clock' => fn(): Timer => new Timer()], $events);
    $built = Containers::failure(fn() => $container->get(Timer::class));
    $made = Containers::failure(fn() => $container->get('clock'));

    expect($built)->toBeInstanceOf(ResolutionFailed::class)
        ->and($built->getMessage())->toContain('a ServiceCreated listener threw RuntimeException: listener down')
        ->and($built->getPrevious())->toBeInstanceOf(RuntimeException::class)
        ->and($made)->toBeInstanceOf(ResolutionFailed::class)
        ->and($made->getPrevious()?->getMessage())->toBe('listener down');
})->with(Containers::modes());
