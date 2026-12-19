<?php

declare(strict_types=1);

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use PsrComponents\Container\Testing\FakeContainer;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\Timer;

dataset('psr-11 containers', [
    'runtime' => [static fn(array $entries): ContainerInterface => Containers::runtime($entries)],
    'planned' => [static fn(array $entries): ContainerInterface => Containers::planned($entries)],
    'fake' => [static fn(array $entries): ContainerInterface => new FakeContainer($entries)],
]);

it('returns the same entry every time', function (Closure $make): void {
    $timer = new Timer();
    $container = $make([Timer::class => $timer]);

    expect($container->get(Timer::class))->toBe($timer)
        ->and($container->get(Timer::class))->toBe($timer);
})->with('psr-11 containers');

it('has its entries and nothing unknown', function (Closure $make): void {
    $container = $make([Timer::class => new Timer()]);

    expect($container->has(Timer::class))->toBeTrue()
        ->and($container->has('nope'))->toBeFalse();
})->with('psr-11 containers');

it('throws a PSR-11 NotFound for a missing ID', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make([])->get('nope'));

    expect($failure)->toBeInstanceOf(NotFoundExceptionInterface::class)
        ->and($failure)->toBeInstanceOf(ContainerExceptionInterface::class)
        ->and($failure->getMessage())->toContain('"nope"');
})->with('psr-11 containers');
