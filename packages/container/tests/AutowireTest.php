<?php

declare(strict_types=1);

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Tests\Fixtures\Checkout;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\Detonator;
use PsrComponents\Container\Tests\Fixtures\Exploding;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\OptionalLogger;
use PsrComponents\Container\Tests\Fixtures\PaymentGateway;
use PsrComponents\Container\Tests\Fixtures\Pipeline;
use PsrComponents\Container\Tests\Fixtures\RequiredLogger;
use PsrComponents\Container\Tests\Fixtures\Retrying;
use PsrComponents\Container\Tests\Fixtures\Shape;
use PsrComponents\Container\Tests\Fixtures\Store;
use PsrComponents\Container\Tests\Fixtures\Suit;
use PsrComponents\Container\Tests\Fixtures\Throttle;
use PsrComponents\Container\Tests\Fixtures\Timer;
use PsrComponents\Container\Tests\Fixtures\Unbound;
use PsrComponents\Container\Tests\Fixtures\Union;

it('autowires a class with no setup', function (): void {
    $checkout = new Container()->get(Checkout::class);

    expect($checkout)->toBeInstanceOf(Checkout::class)
        ->and($checkout->gateway)->toBeInstanceOf(PaymentGateway::class)
        ->and($checkout->timer)->toBeInstanceOf(Timer::class);
});

it('shares every service', function (Closure $make): void {
    $container = $make();
    $checkout = $container->get(Checkout::class);

    expect($container->get(Checkout::class))->toBe($checkout)
        ->and($checkout->gateway->timer)->toBe($checkout->timer)
        ->and($container->get(Timer::class))->toBe($checkout->timer);
})->with(Containers::modes());

it('uses parameter defaults and skips variadics', function (Closure $make): void {
    $retrying = $make()->get(Retrying::class);

    expect($retrying->retries)->toBe(3)
        ->and($retrying->tags)->toBe([]);
})->with(Containers::modes());

it('passes nothing to a class-typed variadic', function (Closure $make): void {
    $pipeline = $make()->get(Pipeline::class);

    expect($pipeline->size)->toBe(1)
        ->and($pipeline->stages)->toBe([]);
})->with(Containers::modes());

it('passes a dependency by name after a skipped default', function (Closure $make): void {
    $throttle = $make([])->get(Throttle::class);

    expect($throttle->limit)->toBe(10)
        ->and($throttle->timer)->toBeInstanceOf(Timer::class);
})->with(Containers::modes());

it('passes null only as a default', function (Closure $make): void {
    $container = $make();

    expect($container->get(OptionalLogger::class)->logger)->toBeNull();

    $failure = Containers::failure(fn() => $container->get(RequiredLogger::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([RequiredLogger::class, '?' . LoggerContract::class . ' $logger']);
})->with(Containers::modes());

it('normalises class IDs', function (Closure $make): void {
    $container = $make();
    $timer = $container->get(Timer::class);
    $checkout = $container->get(Checkout::class);

    expect($container->get(strtolower(Timer::class)))->toBe($timer)
        ->and($container->get('\\' . Timer::class))->toBe($timer)
        ->and($container->has('\\' . strtoupper(Timer::class)))->toBeTrue()
        ->and($container->get(strtoupper(Checkout::class)))->toBe($checkout);
})->with(Containers::modes());

it('resolves itself', function (Closure $make): void {
    $container = $make();

    expect($container->get(ContainerInterface::class))->toBe($container)
        ->and($container->get(Container::class))->toBe($container)
        ->and($container->has(ContainerInterface::class))->toBeTrue()
        ->and($container->has(Container::class))->toBeTrue();
})->with(Containers::modes());

it('resolves itself under any spelling of its name', function (Closure $make): void {
    $container = $make(['self' => strtolower(ContainerInterface::class)]);

    expect($container->get('\\' . ContainerInterface::class))->toBe($container)
        ->and($container->get(strtoupper(Container::class)))->toBe($container)
        ->and($container->has(strtolower(ContainerInterface::class)))->toBeTrue()
        ->and($container->has('\\' . Container::class))->toBeTrue()
        ->and($container->get('self'))->toBe($container)
        ->and($container->verify(['\\' . ContainerInterface::class, strtolower(Container::class)])->planned)->toBe([]);
})->with(Containers::modes());

it('throws NotFound for an unknown or uninstantiable ID', function (Closure $make, string $id, string $why): void {
    $container = $make();
    $failure = Containers::failure(fn() => $container->get($id));

    expect($container->has($id))->toBeFalse()
        ->and($failure)->toBeInstanceOf(NotFound::class)
        ->and($failure)->toBeInstanceOf(NotFoundExceptionInterface::class)
        ->and($failure->id)->toBe($id)
        ->and($failure->getMessage())->toContain($why)
        ->and($failure->getMessage())->toContain('definition');
})->with(Containers::modes())->with([
    'not a class' => ['nope', 'is not a class'],
    'interface' => [LoggerContract::class, 'is an interface'],
    'abstract' => [Shape::class, 'is abstract'],
    'enum' => [Suit::class, 'is an enum'],
    'private constructor' => [PsrComponents\Container\Tests\Fixtures\Hidden::class, 'has a non-public constructor'],
]);

it('fails with the dependency path', function (Closure $make, string $id, array $path, string $reason): void {
    $failure = Containers::failure(fn() => $make()->get($id));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure)->toBeInstanceOf(ContainerExceptionInterface::class)
        ->and($failure)->not->toBeInstanceOf(NotFoundExceptionInterface::class)
        ->and($failure->id)->toBe($id)
        ->and($failure->path)->toBe($path)
        ->and($failure->reason)->toContain($reason)
        ->and($failure->getMessage())->toContain(implode(' → ', $path));
})->with(Containers::modes())->with([
    'builtin' => [Store::class, [Store::class, PsrComponents\Container\Tests\Fixtures\Billing::class, PsrComponents\Container\Tests\Fixtures\ApiClient::class, 'string $apiKey'], 'Autowire'],
    'unbound interface' => [Unbound::class, [Unbound::class, LoggerContract::class . ' $logger'], 'is an interface'],
    'union' => [Union::class, [Union::class, Timer::class . '|' . PsrComponents\Container\Tests\Fixtures\FileLogger::class . ' $either'], 'Autowire'],
]);

it('wraps a constructor exception', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make()->get(Detonator::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Detonator::class, Exploding::class])
        ->and($failure->getPrevious())->toBeInstanceOf(RuntimeException::class)
        ->and($failure->getPrevious()?->getMessage())->toBe('boom');
})->with(Containers::modes());

it('lets a container error from inside a constructor through', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make()->get(PsrComponents\Container\Tests\Fixtures\Reentrant::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([PsrComponents\Container\Tests\Fixtures\Reentrant::class, 'nope'])
        ->and($failure->getPrevious())->toBeNull();
})->with(Containers::modes());
