<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\InvalidDefinition;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Tests\Fixtures\Backoff;
use PsrComponents\Container\Tests\Fixtures\Connection;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CycleA;
use PsrComponents\Container\Tests\Fixtures\CycleB;
use PsrComponents\Container\Tests\Fixtures\FileLogger;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\Reporter;
use PsrComponents\Container\Tests\Fixtures\Repository;
use PsrComponents\Container\Tests\Fixtures\RetryPolicy;
use PsrComponents\Container\Tests\Fixtures\Shape;
use PsrComponents\Container\Tests\Fixtures\Timer;

it('aliases a class name', function (Closure $make): void {
    $container = $make([LoggerContract::class => FileLogger::class, Timer::class => Timer::class]);

    expect($container->get(LoggerContract::class))->toBe($container->get(FileLogger::class))
        ->and($container->get(LoggerContract::class))->toBeInstanceOf(FileLogger::class)
        ->and($container->get(Reporter::class)->logger)->toBe($container->get(FileLogger::class))
        ->and($container->get(Timer::class))->toBeInstanceOf(Timer::class)
        ->and($container->get(strtolower(LoggerContract::class)))->toBe($container->get(FileLogger::class));
})->with(Containers::modes());

it('has a mis-cased definition ID before resolving it', function (Closure $make): void {
    $container = $make([LoggerContract::class => FileLogger::class]);

    expect(interface_exists(LoggerContract::class))->toBeTrue()
        ->and($container->has(strtolower(LoggerContract::class)))->toBeTrue();
})->with(Containers::modes());

it('calls a factory once with the container', function (Closure $make): void {
    $calls = [];
    $container = $make([Connection::class => function (ContainerInterface $c) use (&$calls): Connection {
        $calls[] = $c;

        return new Connection('sqlite::memory:');
    }]);

    expect($container->get(Connection::class))->toBe($container->get(Connection::class))
        ->and($calls)->toBe([$container]);
})->with(Containers::modes());

it('serves an instance', function (Closure $make): void {
    $timer = new Timer();
    $container = $make([Timer::class => $timer, '\\' . LoggerContract::class => new FileLogger()]);

    expect($container->get(Timer::class))->toBe($timer)
        ->and($container->get(LoggerContract::class))->toBeInstanceOf(FileLogger::class);
})->with(Containers::modes());

it('has every definition', function (Closure $make): void {
    $container = $make([LoggerContract::class => FileLogger::class, Shape::class => fn(): Timer => new Timer(), 'config' => new Timer()]);

    expect($container->has(LoggerContract::class))->toBeTrue()
        ->and($container->has(Shape::class))->toBeTrue()
        ->and($container->has('config'))->toBeTrue()
        ->and($container->has(RetryPolicy::class))->toBeFalse();
})->with(Containers::modes());

it('autowires with named arguments', function (Closure $make): void {
    $container = $make([
        Connection::class => new Autowire(dsn: 'sqlite::memory:'),
        RetryPolicy::class => Autowire::of(Backoff::class, retries: 5),
    ]);
    $policy = $container->get(RetryPolicy::class);

    expect($container->get(Connection::class)->dsn)->toBe('sqlite::memory:')
        ->and($container->get(Connection::class)->retries)->toBe(1)
        ->and($policy)->toBeInstanceOf(Backoff::class)
        ->and($policy->retries)->toBe(5)
        ->and($container->get(Backoff::class))->not->toBe($policy)
        ->and($container->get(Backoff::class)->retries)->toBe(3);
})->with(Containers::modes());

it('passes an argument named class to the constructor', function (Closure $make): void {
    $container = $make([
        Repository::class => new Autowire(class: 'User'),
        'orders' => Autowire::of(Repository::class, class: 'Order', table: 'orders'),
    ]);

    expect($container->get(Repository::class)->class)->toBe('User')
        ->and($container->get('orders'))->toBeInstanceOf(Repository::class)
        ->and($container->get('orders')->class)->toBe('Order')
        ->and($container->get('orders')->table)->toBe('orders');
})->with(Containers::modes());

it('names the class it builds', function (): void {
    expect(new Autowire(dsn: 'x')->class)->toBeNull()
        ->and(new Autowire(dsn: 'x')->arguments)->toBe(['dsn' => 'x'])
        ->and(Autowire::of(Backoff::class, retries: 5)->class)->toBe(Backoff::class)
        ->and(Autowire::of(Backoff::class, retries: 5)->arguments)->toBe(['retries' => 5])
        ->and(Autowire::of(Repository::class, class: 'User')->arguments)->toBe(['class' => 'User']);
});

it('rejects an unknown Autowire argument', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make([Connection::class => new Autowire(dsn: 'x', port: 5432)])->get(Connection::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Connection::class])
        ->and($failure->reason)->toContain('port');
})->with(Containers::modes());

it('rejects malformed definitions at construction', function (array $definitions, string $id, string $reason): void {
    $failure = Containers::failure(fn() => new Container($definitions));

    expect($failure)->toBeInstanceOf(InvalidDefinition::class)
        ->and($failure->id)->toBe($id)
        ->and($failure->reason)->toContain($reason);
})->with([
    'integer key' => [[new Timer()], '0', 'integer key'],
    'positional argument' => [[Connection::class => new Autowire(Connection::class)], Connection::class, 'Autowire::of('],
    'scalar' => [[Timer::class => 42], Timer::class, 'int'],
    'null' => [[Timer::class => null], Timer::class, 'null'],
]);

it('fails on a factory that returns no object', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make([Timer::class => fn(): string => 'nope'])->get(Timer::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->reason)->toContain('string');
})->with(Containers::modes());

it('fails on an alias or Autowire whose target cannot be built', function (Closure $make, array $definitions, array $path): void {
    $failure = Containers::failure(fn() => $make($definitions)->get(LoggerContract::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe($path);
})->with(Containers::modes())->with([
    'alias' => [[LoggerContract::class => Shape::class], [LoggerContract::class, Shape::class]],
    'autowire' => [[LoggerContract::class => new Autowire()], [LoggerContract::class]],
]);

it('reports a cycle', function (Closure $make, array $definitions, string $id, array $cycle): void {
    $failure = Containers::failure(fn() => $make($definitions)->get($id));

    expect($failure)->toBeInstanceOf(CircularDependency::class)
        ->and($failure->cycle)->toBe($cycle)
        ->and($failure->getMessage())->toContain(implode(' → ', $cycle));
})->with(Containers::modes())->with([
    'constructors' => [[], CycleA::class, [CycleA::class, CycleB::class, CycleA::class]],
    'aliases' => [[LoggerContract::class => RetryPolicy::class, RetryPolicy::class => LoggerContract::class], LoggerContract::class, [LoggerContract::class, RetryPolicy::class, LoggerContract::class]],
    'factories' => [['loop' => static fn(ContainerInterface $container): mixed => $container->get('loop')], 'loop', ['loop', 'loop']],
]);

it('retries after a failed build', function (Closure $make): void {
    $attempts = 0;
    $container = $make([Connection::class => function () use (&$attempts): Connection {
        if (++$attempts === 1) {
            throw new RuntimeException('database down');
        }

        return new Connection('sqlite::memory:');
    }]);

    $failure = Containers::failure(fn() => $container->get(Connection::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->getPrevious()?->getMessage())->toBe('database down')
        ->and($container->get(Connection::class)->dsn)->toBe('sqlite::memory:');
})->with(Containers::modes());

it('wraps a NotFound thrown inside a factory', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make([Timer::class => fn(): Timer => throw new NotFound('elsewhere', 'is not a class')])->get(Timer::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Timer::class])
        ->and($failure->getPrevious())->toBeInstanceOf(NotFound::class);
})->with(Containers::modes());

it('keeps the path when a factory resolves something missing', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make([Timer::class => fn(ContainerInterface $c): object => $c->get('nope')])->get(Timer::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Timer::class, 'nope'])
        ->and($failure->getPrevious())->toBeNull();
})->with(Containers::modes());
