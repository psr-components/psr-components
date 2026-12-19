<?php

declare(strict_types=1);

use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\InvalidDefinition;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Lazy;
use PsrComponents\Container\Scoped;
use PsrComponents\Container\Tests\Fixtures\Connection;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\Fragile;
use PsrComponents\Container\Tests\Fixtures\LazyA;
use PsrComponents\Container\Tests\Fixtures\LazyB;
use PsrComponents\Container\Tests\Fixtures\Ledger;
use PsrComponents\Container\Tests\Fixtures\Plain;
use PsrComponents\Container\Tests\Fixtures\Tally;
use PsrComponents\Container\Tests\Fixtures\Timer;

function isLazy(object $object): bool
{
    return new ReflectionClass($object)->isUninitializedLazyObject($object);
}

it('defers construction until first use', function (Closure $make): void {
    $container = $make();
    $ledger = $container->get(Ledger::class);
    $tally = $container->get(Tally::class);

    expect($ledger::class)->toBe(Ledger::class)
        ->and(isLazy($ledger))->toBeTrue()
        ->and($tally->count)->toBe(0)
        ->and($ledger->timer)->toBe($container->get(Timer::class))
        ->and(isLazy($ledger))->toBeFalse()
        ->and($tally->count)->toBe(1)
        ->and($ledger->tally)->toBe($tally)
        ->and($tally->count)->toBe(1)
        ->and($container->get(Ledger::class))->toBe($ledger);
})->with(Containers::modes());

it('initializes a lazy class without a constructor', function (Closure $make): void {
    $plain = $make()->get(Plain::class);

    expect(isLazy($plain))->toBeTrue()
        ->and($plain->state)->toBe('ready');
})->with(Containers::modes());

it('makes a definition lazy', function (Closure $make, Lazy|Scoped $definition, bool $scoped): void {
    $container = $make([Connection::class => $definition]);
    $resolver = $scoped ? $container->scope() : $container;
    $connection = $resolver->get(Connection::class);

    expect(isLazy($connection))->toBeTrue()
        ->and($connection->dsn)->toBe('sqlite::memory:')
        ->and($resolver->get(Connection::class))->toBe($connection);
})->with(Containers::modes())->with([
    'lazy' => [new Lazy(new Autowire(dsn: 'sqlite::memory:')), false],
    'scoped lazy' => [new Scoped(new Lazy(new Autowire(dsn: 'sqlite::memory:'))), true],
    'lazy scoped' => [new Lazy(new Scoped(new Autowire(dsn: 'sqlite::memory:'))), true],
]);

it('breaks a cycle', function (Closure $make): void {
    $container = $make();
    $a = $container->get(LazyA::class);

    expect($a->b->a)->toBe($a)
        ->and($container->get(LazyB::class))->toBe($a->b);
})->with(Containers::modes());

it('reports a failing lazy constructor at first use', function (Closure $make): void {
    $fragile = $make()->get(Fragile::class);
    $failure = Containers::failure(fn() => $fragile->state);

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Fragile::class])
        ->and($failure->getPrevious()?->getMessage())->toBe('first')
        ->and(isLazy($fragile))->toBeTrue()
        ->and($fragile->state)->toBe('ok');
})->with(Containers::modes());

it('fails to make an internal class lazy', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make([ArrayObject::class => new Lazy(new Autowire())])->get(ArrayObject::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->reason)->toContain('lazy');
})->with(Containers::modes());

it('rejects lazy factories and malformed wrappers', function (Lazy|Scoped $definition, string $reason): void {
    $failure = Containers::failure(fn() => new Container([Connection::class => $definition]));

    expect($failure)->toBeInstanceOf(InvalidDefinition::class)
        ->and($failure->reason)->toContain($reason);
})->with([
    'factory' => [new Lazy(fn(): Connection => new Connection('x')), 'return a lazy object'],
    'scoped factory' => [new Lazy(new Scoped(fn(): Connection => new Connection('x'))), 'return a lazy object'],
    'twice' => [new Lazy(new Scoped(new Lazy(new Autowire(dsn: 'x')))), 'twice'],
    'class name' => [new Lazy(Connection::class), '#[Lazy]'],
    'empty' => [new Lazy(), 'needs a definition'],
]);
