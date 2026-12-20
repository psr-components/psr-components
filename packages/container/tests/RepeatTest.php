<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;
use PsrComponents\Container\Events\ServiceCreated;
use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Exceptions\ScopeViolation;
use PsrComponents\Container\Internal\Definitions;
use PsrComponents\Container\Internal\PlanFile;
use PsrComponents\Container\Lazy;
use PsrComponents\Container\Scoped;
use PsrComponents\Container\Tests\Fixtures\Connection;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CountingPlans;
use PsrComponents\Container\Tests\Fixtures\CurrentUser;
use PsrComponents\Container\Tests\Fixtures\Hook;
use PsrComponents\Container\Tests\Fixtures\Hooked;
use PsrComponents\Container\Tests\Fixtures\Listener;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\OptionalLogger;
use PsrComponents\Container\Tests\Fixtures\Pausing;
use PsrComponents\Container\Tests\Fixtures\Profile;
use PsrComponents\Container\Tests\Fixtures\Retrying;
use PsrComponents\Container\Tests\Fixtures\ScopedLogger;
use PsrComponents\Container\Tests\Fixtures\Session;
use PsrComponents\Container\Tests\Fixtures\Throttle;
use PsrComponents\Container\Tests\Fixtures\Timer;
use PsrComponents\Container\Tests\Fixtures\Tour;
use PsrComponents\Container\Tests\Fixtures\Visit;

function repeatModes(): array
{
    return [
        ...Containers::modes(),
        'array plans' => [static function (array $definitions = [], ?EventDispatcherInterface $dispatcher = null): Container {
            $path = Containers::temporary();
            file_put_contents($path, '<?php return ' . var_export(Containers::recipes(), true) . ';');

            return new Container($definitions, $path, $dispatcher);
        }],
        'plans class' => [static function (array $definitions = [], ?EventDispatcherInterface $dispatcher = null): Container {
            $path = Containers::temporary();
            $class = 'PsrComponents\\Container\\Tests\\Generated\\Repeat' . bin2hex(random_bytes(6));
            PlanFile::write($path, Containers::recipes(), Definitions::normalise($definitions), $class);
            require $path;

            return new Container($definitions, dispatcher: $dispatcher, plansClass: $class);
        }],
    ];
}

function repeatOutcome(Closure $call): array
{
    try {
        return ['returned', get_debug_type($call())];
    } catch (Throwable $failure) {
        $previous = $failure->getPrevious();

        return [
            $failure::class,
            $failure->getMessage(),
            match (true) {
                $failure instanceof ResolutionFailed => [$failure->id, $failure->path, $failure->reason],
                $failure instanceof ScopeViolation => [$failure->shared, $failure->scoped, $failure->path],
                $failure instanceof CircularDependency => $failure->cycle,
                default => null,
            },
            $previous === null ? null : [$previous::class, $previous->getMessage()],
        ];
    }
}

function resolvedTwice(Closure $make, Closure $arrange, string $id = Hooked::class): array
{
    $outcomes = [];

    foreach (['first build', 'repeat'] as $round) {
        $listener = new Listener();
        $container = $make([], $listener);
        $hook = $container->get(Hook::class);

        if ($round === 'repeat') {
            $container->scope()->get($id);
        }

        $scope = $container->scope();
        $arrange($hook, $container, $scope, $listener);
        $outcomes[$round] = repeatOutcome(static fn(): mixed => $scope->get($id));
    }

    return $outcomes;
}

it('resolves a repeated scoped service as its first build did', function (Closure $make, Closure $arrange, string $id, array $expected): void {
    $outcomes = resolvedTwice($make, $arrange, $id);

    expect($outcomes['repeat'])->toBe($outcomes['first build'])
        ->and($outcomes['first build'])->toBe($expected);
})->with(repeatModes())->with([
    'a constructor that throws' => [
        static function (Hook $hook): void {
            $hook->run = static fn() => throw new RuntimeException('boom');
        },
        Hooked::class,
        [ResolutionFailed::class, 'Could not resolve "' . Hooked::class . '" (' . Hooked::class . '): the constructor threw RuntimeException: boom', [Hooked::class, [Hooked::class], 'the constructor threw RuntimeException: boom'], [RuntimeException::class, 'boom']],
    ],
    'a constructor that throws under another service' => [
        static function (Hook $hook): void {
            $hook->run = static fn() => throw new RuntimeException('boom');
        },
        Tour::class,
        [ResolutionFailed::class, 'Could not resolve "' . Tour::class . '" (' . Tour::class . ' → ' . Hooked::class . '): the constructor threw RuntimeException: boom', [Tour::class, [Tour::class, Hooked::class], 'the constructor threw RuntimeException: boom'], [RuntimeException::class, 'boom']],
    ],
    'a constructor that resolves a missing service' => [
        static function (Hook $hook, Container $container, Container $scope): void {
            $hook->run = static fn() => $scope->get('missing.service');
        },
        Hooked::class,
        repeatOutcome(static fn() => throw new ResolutionFailed(Hooked::class, [Hooked::class, 'missing.service'], 'missing.service is not a class with no definition. Add a definition for it, such as missing.service::class => SomeImplementation::class.')),
    ],
    'a constructor that resolves a scoped service from the root' => [
        static function (Hook $hook, Container $container): void {
            $hook->run = static fn() => $container->get(CurrentUser::class);
        },
        Hooked::class,
        repeatOutcome(static fn() => throw new ScopeViolation(null, CurrentUser::class, [Hooked::class, CurrentUser::class])),
    ],
    'a constructor that resolves itself' => [
        static function (Hook $hook, Container $container, Container $scope): void {
            $hook->run = static fn() => $scope->get(Hooked::class);
        },
        Hooked::class,
        repeatOutcome(static fn() => throw new CircularDependency([Hooked::class, Hooked::class])),
    ],
    'a listener that resolves the service it was told about' => [
        static function (Hook $hook, Container $container, Container $scope, Listener $listener): void {
            $listener->on = static function (object $event) use ($scope): void {
                if ($event instanceof ServiceCreated && $event->id === Hooked::class) {
                    $scope->get(Hooked::class);
                }
            };
        },
        Hooked::class,
        repeatOutcome(static fn() => throw new ResolutionFailed(Hooked::class, [Hooked::class], 'a ServiceCreated listener threw ' . CircularDependency::class . ': ' . new CircularDependency([Hooked::class, Hooked::class])->getMessage(), new CircularDependency([Hooked::class, Hooked::class]))),
    ],
    'a listener that throws' => [
        static function (Hook $hook, Container $container, Container $scope, Listener $listener): void {
            $listener->on = static fn() => throw new RuntimeException('listener down');
        },
        Hooked::class,
        [ResolutionFailed::class, 'Could not resolve "' . Hooked::class . '" (' . Hooked::class . '): a ServiceCreated listener threw RuntimeException: listener down', [Hooked::class, [Hooked::class], 'a ServiceCreated listener threw RuntimeException: listener down'], [RuntimeException::class, 'listener down']],
    ],
    'a constructor that returns' => [
        static function (): void {},
        Hooked::class,
        ['returned', Hooked::class],
    ],
]);

it('dispatches ServiceCreated for every repeated construction', function (Closure $make): void {
    $listener = new Listener();
    $container = $make(['visit' => new Scoped(Autowire::of(Visit::class))], $listener);

    foreach ([1, 2, 3] as $round) {
        $scope = $container->scope();
        $scope->get(CurrentUser::class);
        $scope->get(Visit::class);
        $scope->get('visit');
    }

    expect($listener->created)->toBe([
        [CurrentUser::class, CurrentUser::class],
        [Timer::class, Timer::class],
        [Visit::class, Visit::class],
        ['visit', Visit::class],
        [CurrentUser::class, CurrentUser::class],
        [Visit::class, Visit::class],
        ['visit', Visit::class],
        [CurrentUser::class, CurrentUser::class],
        [Visit::class, Visit::class],
        ['visit', Visit::class],
    ]);
})->with(repeatModes());

it('builds a repeated scoped service from the current scope and the shared services', function (Closure $make): void {
    $container = $make();
    $warm = $container->scope();
    $first = $container->scope();
    $second = $container->scope();
    $warm->get(Visit::class);
    $user = $first->get(CurrentUser::class);
    $visit = $first->get(Visit::class);
    $other = $second->get(Visit::class);

    expect($visit->user)->toBe($user)
        ->and($visit->timer)->toBe($container->get(Timer::class))
        ->and($first->get(Visit::class))->toBe($visit)
        ->and($other)->not->toBe($visit)
        ->and($other->user)->toBe($second->get(CurrentUser::class))
        ->and($other->user)->not->toBe($user)
        ->and($other->timer)->toBe($visit->timer)
        ->and($warm->get(Visit::class))->not->toBe($visit);
})->with(repeatModes());

it('gives a repeated scoped service a shared service built after its scope opened', function (Closure $make): void {
    $container = $make();
    $later = $container->scope();
    $container->scope()->get(Pausing::class);
    $timer = $container->get(Timer::class);

    expect($later->get(Pausing::class)->timer)->toBe($timer);
})->with(repeatModes());

it('refuses a repeated scoped service from the root every time', function (Closure $make): void {
    $container = $make();
    $container->scope()->get(Visit::class);
    $container->scope()->get(Visit::class);

    foreach ([1, 2] as $attempt) {
        $failure = Containers::failure(fn() => $container->get(Visit::class));

        expect($failure)->toBeInstanceOf(ScopeViolation::class)
            ->and($failure->shared)->toBeNull()
            ->and($failure->path)->toBe([Visit::class]);
    }
})->with(repeatModes());

it('builds a repeated scoped service in two fibers and keeps the first one finished', function (Closure $make, bool $warm): void {
    $listener = new Listener();
    $container = $make([], $listener);

    if ($warm) {
        $container->scope()->get(Pausing::class);
    }

    $scope = $container->scope();
    $first = new Fiber(static fn(): object => $scope->get(Pausing::class));
    $second = new Fiber(static fn(): object => $scope->get(Pausing::class));
    $first->start();
    $second->start();
    $second->resume();
    $first->resume();

    expect($second->getReturn())->toBeInstanceOf(Pausing::class)
        ->and($first->getReturn())->toBe($second->getReturn())
        ->and($scope->get(Pausing::class))->toBe($second->getReturn())
        ->and(array_count_values(array_column($listener->created, 0))[Pausing::class])->toBe($warm ? 3 : 2);
})->with(repeatModes())->with(['first build' => [false], 'repeat' => [true]]);

it('calls a scoped factory in every scope', function (Closure $make): void {
    $calls = 0;
    $container = $make([Session::class => new Scoped(function () use (&$calls): Session {
        $calls++;

        return new Session();
    })]);
    $sessions = [];

    foreach ([1, 2, 3] as $round) {
        $sessions[] = $container->scope()->get(Session::class);
    }

    expect($calls)->toBe(3)
        ->and(array_unique(array_map(spl_object_id(...), $sessions)))->toHaveCount(3);
})->with(repeatModes());

it('makes a lazy scoped service lazy in every scope', function (Closure $make): void {
    $container = $make([Visit::class => new Scoped(new Lazy(new Autowire()))]);

    foreach ([1, 2, 3] as $round) {
        $scope = $container->scope();
        $visit = $scope->get(Visit::class);

        expect(new ReflectionClass(Visit::class)->isUninitializedLazyObject($visit))->toBeTrue()
            ->and($visit->user)->toBe($scope->get(CurrentUser::class));
    }
})->with(repeatModes());

it('resolves a scoped alias in every scope', function (Closure $make): void {
    $container = $make([LoggerContract::class => ScopedLogger::class]);
    $loggers = [];

    foreach ([1, 2, 3] as $round) {
        $scope = $container->scope();
        $loggers[] = $scope->get(LoggerContract::class);

        expect($scope->get(LoggerContract::class))->toBe($scope->get(ScopedLogger::class));
    }

    expect(array_unique(array_map(spl_object_id(...), $loggers)))->toHaveCount(3);
})->with(repeatModes());

it('passes given arguments in every scope', function (Closure $make): void {
    $container = $make([Connection::class => new Scoped(new Autowire(dsn: 'sqlite::memory:', retries: 4))]);

    foreach ([1, 2, 3] as $round) {
        $connection = $container->scope()->get(Connection::class);

        expect($connection->dsn)->toBe('sqlite::memory:')
            ->and($connection->retries)->toBe(4);
    }
})->with(repeatModes());

it('fills optional and builtin parameters in every scope', function (Closure $make): void {
    $container = $make([
        Throttle::class => new Scoped(new Autowire()),
        OptionalLogger::class => new Scoped(new Autowire()),
        Retrying::class => new Scoped(new Autowire()),
    ]);

    foreach ([1, 2, 3] as $round) {
        $scope = $container->scope();

        expect($scope->get(Throttle::class)->limit)->toBe(10)
            ->and($scope->get(Throttle::class)->timer)->toBe($container->get(Timer::class))
            ->and($scope->get(OptionalLogger::class)->logger)->toBeNull()
            ->and($scope->get(Retrying::class)->retries)->toBe(3)
            ->and($scope->get(Retrying::class)->tags)->toBe([])
            ->and($scope->get(Retrying::class)->timer)->toBe($container->get(Timer::class));
    }
})->with(repeatModes());

it('gives a repeated scoped service that asks for the container its own scope', function (Closure $make): void {
    $container = $make();

    foreach ([1, 2, 3] as $round) {
        $scope = $container->scope();
        $scope->get(CurrentUser::class);

        expect($scope->get(Profile::class)->container)->toBe($scope)
            ->and($scope->get(Profile::class)->user)->toBe($scope->get(CurrentUser::class));
    }

    expect($container->scope()->get(ContainerInterface::class))->not->toBe($container);
})->with(repeatModes());

it('builds a repeated scoped service without the generated builder that built it first', function (bool $file): void {
    $path = Containers::temporary();
    $class = 'PsrComponents\\Container\\Tests\\Generated\\Counted' . bin2hex(random_bytes(6));
    PlanFile::write($path, Containers::recipes(), [], $class);
    require $path;
    CountingPlans::$plans = $class;
    CountingPlans::$built = [];

    if ($file) {
        $plans = Containers::temporary();
        file_put_contents($plans, '<?php return ' . var_export(CountingPlans::class, true) . ';');
        $container = new Container([], $plans);
    } else {
        $container = new Container(plansClass: CountingPlans::class);
    }

    $first = $container->scope();
    $first->get(CurrentUser::class);
    $first->get(Visit::class);
    $first->get(Hooked::class);
    $built = CountingPlans::$built;
    $second = $container->scope();
    $user = $second->get(CurrentUser::class);
    $visit = $second->get(Visit::class);
    $second->get(Hooked::class);

    expect($built)->toBe([CurrentUser::class, Visit::class, Hooked::class])
        ->and(CountingPlans::$built)->toBe($built)
        ->and($visit->user)->toBe($user)
        ->and($visit->timer)->toBe($container->get(Timer::class))
        ->and($visit)->not->toBe($first->get(Visit::class));
})->with(['plan file' => [true], 'plans class' => [false]]);
