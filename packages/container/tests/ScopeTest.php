<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\InvalidDefinition;
use PsrComponents\Container\Exceptions\ScopeViolation;
use PsrComponents\Container\Scoped;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CurrentUser;
use PsrComponents\Container\Tests\Fixtures\Greeter;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\Profile;
use PsrComponents\Container\Tests\Fixtures\ScopedLogger;
use PsrComponents\Container\Tests\Fixtures\Session;
use PsrComponents\Container\Tests\Fixtures\SharedProbe;
use PsrComponents\Container\Tests\Fixtures\Timer;
use PsrComponents\Container\Tests\Fixtures\Welcome;

it('builds a scoped service once per scope', function (Closure $make): void {
    $container = $make([Session::class => new Scoped(fn(): Session => new Session())]);
    $first = $container->scope();
    $second = $container->scope();

    expect($first->get(CurrentUser::class))->toBe($first->get(CurrentUser::class))
        ->and($second->get(CurrentUser::class))->not->toBe($first->get(CurrentUser::class))
        ->and($first->get(Session::class))->toBe($first->get(Session::class))
        ->and($second->get(Session::class))->not->toBe($first->get(Session::class))
        ->and($first->get(Timer::class))->toBe($second->get(Timer::class))
        ->and($container->get(Timer::class))->toBe($first->get(Timer::class))
        ->and($first->get(Profile::class)->timer)->toBe($container->get(Timer::class))
        ->and($first->get(Profile::class)->user)->toBe($first->get(CurrentUser::class));
})->with(Containers::modes());

it('opens sibling scopes from a scope', function (Closure $make): void {
    $container = $make();
    $first = $container->scope();
    $sibling = $first->scope();

    expect($sibling)->not->toBe($first)
        ->and($sibling->get(CurrentUser::class))->not->toBe($first->get(CurrentUser::class))
        ->and($sibling->get(Timer::class))->toBe($first->get(Timer::class));
})->with(Containers::modes());

it('refuses scoped services from the root', function (Closure $make): void {
    $failure = Containers::failure(fn() => $make()->get(CurrentUser::class));

    expect($failure)->toBeInstanceOf(ScopeViolation::class)
        ->and($failure->shared)->toBeNull()
        ->and($failure->scoped)->toBe(CurrentUser::class)
        ->and($failure->path)->toBe([CurrentUser::class])
        ->and($failure->getMessage())->toContain('$container->scope()');
})->with(Containers::modes());

it('refuses a shared service that depends on a scoped one', function (Closure $make, string $id, string $shared, array $path): void {
    $failure = Containers::failure(fn() => $make()->scope()->get($id));

    expect($failure)->toBeInstanceOf(ScopeViolation::class)
        ->and($failure->shared)->toBe($shared)
        ->and($failure->scoped)->toBe(CurrentUser::class)
        ->and($failure->path)->toBe($path)
        ->and($failure->getMessage())->toContain(implode(' → ', $path));
})->with(Containers::modes())->with([
    'directly' => [Greeter::class, Greeter::class, [Greeter::class, CurrentUser::class]],
    'through another' => [Welcome::class, Greeter::class, [Welcome::class, Greeter::class, CurrentUser::class]],
]);

it('refuses a scoped service a shared factory asks for', function (Closure $make): void {
    $container = $make([Timer::class => function (ContainerInterface $c): Timer {
        $c->get(CurrentUser::class);

        return new Timer();
    }]);
    $failure = Containers::failure(fn() => $container->scope()->get(Timer::class));

    expect($failure)->toBeInstanceOf(ScopeViolation::class)
        ->and($failure->shared)->toBe(Timer::class)
        ->and($failure->path)->toBe([Timer::class, CurrentUser::class]);
})->with(Containers::modes());

it('gives the resolving container', function (Closure $make): void {
    $given = [];
    $container = $make([
        Session::class => new Scoped(function (ContainerInterface $c) use (&$given): Session {
            $given['scoped'] = $c;

            return new Session();
        }),
        Timer::class => function (ContainerInterface $c) use (&$given): Timer {
            $given['shared'] = $c;

            return new Timer();
        },
    ]);
    $scope = $container->scope();
    $scope->get(Session::class);
    $scope->get(Timer::class);

    expect($given['scoped'])->toBe($scope)
        ->and($given['shared'])->toBe($container)
        ->and($scope->get(Profile::class)->container)->toBe($scope)
        ->and($scope->get(SharedProbe::class)->container)->toBe($container)
        ->and($scope->get(ContainerInterface::class))->toBe($scope);
})->with(Containers::modes());

it('inherits scope through an alias', function (Closure $make): void {
    $container = $make([LoggerContract::class => ScopedLogger::class]);
    $first = $container->scope();

    expect($first->get(LoggerContract::class))->toBe($first->get(ScopedLogger::class))
        ->and($container->scope()->get(LoggerContract::class))->not->toBe($first->get(LoggerContract::class))
        ->and(Containers::failure(fn() => $container->get(LoggerContract::class)))->toBeInstanceOf(ScopeViolation::class)
        ->and(Containers::failure(fn() => $container->get(LoggerContract::class))->shared)->toBeNull();
})->with(Containers::modes());

it('shares a service the root builds after a scope opened', function (Closure $make): void {
    $container = $make();
    $scope = $container->scope();
    $timer = $container->get(Timer::class);

    expect($scope->get(Timer::class))->toBe($timer)
        ->and($scope->scope()->get(Timer::class))->toBe($timer);
})->with(Containers::modes());

it('keeps a scoped service out of the root after a scope builds it', function (Closure $make): void {
    $container = $make([LoggerContract::class => ScopedLogger::class]);
    $scope = $container->scope();
    $scope->get(CurrentUser::class);
    $scope->get(LoggerContract::class);

    expect(Containers::failure(fn() => $container->get(CurrentUser::class)))->toBeInstanceOf(ScopeViolation::class)
        ->and(Containers::failure(fn() => $container->get(LoggerContract::class)))->toBeInstanceOf(ScopeViolation::class)
        ->and($container->scope()->get(CurrentUser::class))->not->toBe($scope->get(CurrentUser::class));
})->with(Containers::modes());

it('frees a container and its scopes without the cycle collector', function (Closure $make): void {
    gc_collect_cycles();

    (static function () use ($make): void {
        $container = $make();
        $container->get(Timer::class);
        $container->scope()->get(CurrentUser::class);
        $container->with([])->get(Timer::class);
    })();

    expect(gc_collect_cycles())->toBe(0);
})->with(Containers::modes());

it('rejects a wrapped class name or an empty wrapper', function (Scoped $definition, string $reason): void {
    $failure = Containers::failure(fn() => new Container([LoggerContract::class => $definition]));

    expect($failure)->toBeInstanceOf(InvalidDefinition::class)
        ->and($failure->reason)->toContain($reason);
})->with([
    'class name' => [new Scoped(ScopedLogger::class), '#[Scoped]'],
    'empty' => [new Scoped(), 'needs a definition'],
]);

it('keeps request state out of shared services', function (Closure $make): void {
    $container = $make();
    $seen = [];

    foreach (['ada', 'grace', 'linus'] as $name) {
        $request = $container->scope();
        $seen[] = $request->get(CurrentUser::class)->name;
        $request->get(CurrentUser::class)->name = $name;
        $seen[] = $request->get(Profile::class)->user->name;
    }

    expect($seen)->toBe(['guest', 'ada', 'guest', 'grace', 'guest', 'linus']);
})->with(Containers::modes());

it('scopes an Autowire definition', function (Closure $make): void {
    $container = $make([PsrComponents\Container\Tests\Fixtures\Connection::class => new Scoped(new PsrComponents\Container\Autowire(dsn: 'sqlite::memory:'))]);
    $scope = $container->scope();
    $connection = $scope->get(PsrComponents\Container\Tests\Fixtures\Connection::class);

    expect($connection->dsn)->toBe('sqlite::memory:')
        ->and($scope->get(PsrComponents\Container\Tests\Fixtures\Connection::class))->toBe($connection)
        ->and($container->scope()->get(PsrComponents\Container\Tests\Fixtures\Connection::class))->not->toBe($connection);
})->with(Containers::modes());
