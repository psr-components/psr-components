<?php

declare(strict_types=1);

use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CycleA;
use PsrComponents\Container\Tests\Fixtures\Suspending;

it('builds a service in two fibers at once and shares the first one finished', function (Closure $make): void {
    $container = $make();
    $first = new Fiber(static fn(): object => $container->get(Suspending::class));
    $second = new Fiber(static fn(): object => $container->get(Suspending::class));

    $first->start();
    $second->start();
    $second->resume();
    $first->resume();

    expect($second->getReturn())->toBeInstanceOf(Suspending::class)
        ->and($first->getReturn())->toBe($second->getReturn())
        ->and($container->get(Suspending::class))->toBe($second->getReturn());
})->with(Containers::modes());

it('throws NotFound in one fiber while another is building', function (Closure $make): void {
    $container = $make();
    $building = new Fiber(static fn(): object => $container->get(Suspending::class));
    $building->start();

    $failure = Containers::failure(static fn(): object => new Fiber(static fn(): mixed => $container->get('missing'))->start());

    expect($failure)->toBeInstanceOf(NotFound::class);
})->with(Containers::modes());

it('detects a cycle inside a fiber', function (Closure $make): void {
    $container = $make();

    $failure = Containers::failure(static fn(): mixed => new Fiber(static fn(): object => $container->get(CycleA::class))->start());

    expect($failure)->toBeInstanceOf(CircularDependency::class);
})->with(Containers::modes());
