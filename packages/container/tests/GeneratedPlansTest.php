<?php

declare(strict_types=1);

use Psr\Container\ContainerInterface;
use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\PlanFileNotReadable;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Exceptions\ScopeViolation;
use PsrComponents\Container\Internal\CompiledPlans;
use PsrComponents\Container\Internal\PlanFile;
use PsrComponents\Container\Lazy;
use PsrComponents\Container\Scoped;
use PsrComponents\Container\Tests\Fixtures\Backoff;
use PsrComponents\Container\Tests\Fixtures\Checkout;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CurrentUser;
use PsrComponents\Container\Tests\Fixtures\Detonator;
use PsrComponents\Container\Tests\Fixtures\Exploding;
use PsrComponents\Container\Tests\Fixtures\FileLogger;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\PaymentGateway;
use PsrComponents\Container\Tests\Fixtures\Profile;
use PsrComponents\Container\Tests\Fixtures\Reporter;
use PsrComponents\Container\Tests\Fixtures\Retrying;
use PsrComponents\Container\Tests\Fixtures\Session;
use PsrComponents\Container\Tests\Fixtures\Throttle;
use PsrComponents\Container\Tests\Fixtures\Timer;
use PsrComponents\Container\Tests\Fixtures\Unbound;

function plannedWith(array $definitions, string ...$roots): string
{
    $path = Containers::temporary();
    new Container($definitions)->writePlans($path, $roots);

    return $path;
}

it('writes generated code that returns its class and the planned recipes', function (): void {
    $path = Containers::temporary();
    $report = new Container()->writePlans($path, [Checkout::class]);
    $class = require $path;

    expect($class)->toBeString()
        ->and(is_subclass_of($class, CompiledPlans::class))->toBeTrue()
        ->and(array_keys($class::recipes()))->toBe($report->planned)
        ->and($class::builders())->toHaveKeys([Checkout::class, PaymentGateway::class, Timer::class])
        ->and(PlanFile::read($path))->toBe([$class::recipes(), $class])
        ->and(require $path)->toBe($class);
});

it('names the class after its contents', function (): void {
    $first = plannedWith([], Checkout::class);
    $same = plannedWith([], Checkout::class);
    $other = plannedWith([], Timer::class);

    expect(require $first)->toBe(require $same)
        ->and(require $other)->not->toBe(require $first);
});

it('reads a plan file in the old data format', function (): void {
    $path = Containers::temporary();
    file_put_contents($path, '<?php return ' . var_export(Containers::recipes(Checkout::class, PaymentGateway::class, Timer::class), true) . ';');
    chmod($path, 0o644);
    $container = new Container(plans: $path);

    expect(PlanFile::read($path))->toBe([Containers::recipes(Checkout::class, PaymentGateway::class, Timer::class), null])
        ->and($container->get(Checkout::class))->toBeInstanceOf(Checkout::class)
        ->and(Containers::generated(Containers::failure(fn() => $container->get(Detonator::class))))->toBeFalse();
});

it('builds through the generated code', function (): void {
    $container = new Container(plans: plannedWith([], Detonator::class));
    $failure = Containers::failure(fn() => $container->get(Detonator::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->path)->toBe([Detonator::class, Exploding::class])
        ->and($failure->reason)->toBe('the constructor threw RuntimeException: boom')
        ->and(Containers::generated($failure))->toBeTrue()
        ->and(Containers::generated(Containers::failure(fn() => new Container()->get(Detonator::class))))->toBeFalse();
});

it('builds a class the plan names with the arguments it was planned with', function (): void {
    $definitions = [LoggerContract::class => Autowire::of(FileLogger::class), Retrying::class => new Autowire()];
    $container = new Container($definitions, plannedWith($definitions, Reporter::class, Retrying::class));

    expect($container->get(LoggerContract::class))->toBeInstanceOf(FileLogger::class)
        ->and($container->get(LoggerContract::class))->not->toBe($container->get(FileLogger::class))
        ->and($container->get(Reporter::class)->logger)->toBe($container->get(LoggerContract::class))
        ->and($container->get(Retrying::class)->retries)->toBe(3)
        ->and($container->get(Retrying::class)->timer)->toBe($container->get(Timer::class));
});

it('passes the runtime arguments to a generated Autowire definition', function (): void {
    $path = plannedWith([Backoff::class => new Autowire(retries: 7), Throttle::class => new Autowire(timer: new Timer())], Backoff::class, Throttle::class);
    $timer = new Timer();
    $container = new Container([Backoff::class => new Autowire(retries: 9), Throttle::class => new Autowire(timer: $timer)], $path);
    $class = require $path;

    expect($class::builders()[Backoff::class][2])->toBe(['retries' => true])
        ->and($class::builders()[Throttle::class][2])->toBe(['timer' => true])
        ->and($container->get(Backoff::class)->retries)->toBe(9)
        ->and($container->get(Backoff::class)->timer)->toBe($container->get(Timer::class))
        ->and($container->get(Throttle::class)->limit)->toBe(10)
        ->and($container->get(Throttle::class)->timer)->toBe($timer);
});

it('builds a generated Autowire definition only when the runtime arguments name the planned parameters', function (array $runtime, bool $generated): void {
    $path = plannedWith([Backoff::class => new Autowire(retries: 7)], Backoff::class);
    $failure = Containers::failure(fn() => new Container([Backoff::class => new Autowire(...$runtime)], $path)->get(Backoff::class));
    $interpreted = Containers::failure(fn() => new Container([Backoff::class => new Autowire(...$runtime)])->get(Backoff::class));

    expect($failure)->toBeInstanceOf($interpreted::class)
        ->and($failure->path)->toBe($interpreted->path)
        ->and($failure->getPrevious()::class)->toBe($interpreted->getPrevious()::class)
        ->and(Containers::generated($failure))->toBe($generated);
})->with([
    'the same' => [['retries' => 'many'], true],
    'more' => [['retries' => 'many', 'timer' => new Timer()], false],
    'others' => [['timer' => 'none'], false],
]);

it('reports an argument for no parameter of a generated Autowire definition as the interpreter does', function (): void {
    $path = plannedWith([Backoff::class => new Autowire(retries: 7)], Backoff::class);
    $failure = Containers::failure(fn() => new Container([Backoff::class => new Autowire(retries: 7, nope: 1)], $path)->get(Backoff::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->getMessage())->toBe(Containers::failure(fn() => new Container([Backoff::class => new Autowire(retries: 7, nope: 1)])->get(Backoff::class))->getMessage());
});

it('lets a runtime definition override a generated dependency', function (): void {
    $path = plannedWith([], Checkout::class);
    $timer = new Timer();
    $container = new Container([Timer::class => fn(): Timer => $timer], $path);

    expect($container->get(Checkout::class)->timer)->toBe($timer)
        ->and($container->get(PaymentGateway::class)->timer)->toBe($timer);
});

it('falls back to the interpreter when the runtime definition differs from the planned one', function (array $planned, array $runtime): void {
    $container = new Container([...$runtime, Exploding::class => $runtime[Exploding::class]], plannedWith($planned, Exploding::class));

    expect(Containers::generated(Containers::failure(fn() => $container->scope()->get(Exploding::class))))->toBeFalse();
})->with([
    'none planned' => [[], [Exploding::class => new Autowire()]],
    'none at runtime' => [[Exploding::class => new Autowire()], [Exploding::class => fn(): Exploding => new Exploding()]],
    'scoped at runtime' => [[Exploding::class => new Autowire()], [Exploding::class => new Scoped(new Autowire())]],
    'shared at runtime' => [[Exploding::class => new Scoped(new Autowire())], [Exploding::class => new Autowire()]],
]);

it('falls back to the interpreter when the runtime definition makes a planned service lazy', function (): void {
    $factory = [Exploding::class => fn(): Exploding => new Exploding()];
    $container = new Container([...$factory, Detonator::class => new Lazy(new Autowire())], plannedWith([...$factory, Detonator::class => new Autowire()], Detonator::class));
    $ghost = $container->get(Detonator::class);

    expect(new ReflectionClass($ghost)->isUninitializedLazyObject($ghost))->toBeTrue()
        ->and(Containers::generated(Containers::failure(fn() => $ghost->exploding)))->toBeFalse();
});

it('uses the generated code when the runtime definition matches the planned one', function (): void {
    $definitions = [Exploding::class => new Scoped(new Autowire())];
    $container = new Container($definitions, plannedWith($definitions, Exploding::class));
    $failure = Containers::failure(fn() => $container->scope()->get(Exploding::class));

    expect(Containers::generated($failure))->toBeTrue()
        ->and(Containers::failure(fn() => $container->get(Exploding::class)))->toBeInstanceOf(ScopeViolation::class);
});

it('uses the interpreter when a planned definition is absent at runtime', function (): void {
    $path = plannedWith([Timer::class => new Scoped(new Autowire())], Session::class, Timer::class);
    $container = new Container(plans: $path);

    expect($container->get(Timer::class))->toBe($container->get(Timer::class));
});

it('reports a cycle through a factory with the same path as the interpreter', function (): void {
    $path = plannedWith([], Checkout::class);
    $definitions = [Timer::class => fn(ContainerInterface $c): Timer => $c->get(Checkout::class)->timer];

    $planned = Containers::failure(fn() => new Container($definitions, $path)->get(Checkout::class));
    $runtime = Containers::failure(fn() => new Container($definitions)->get(Checkout::class));

    expect($planned)->toBeInstanceOf(CircularDependency::class)
        ->and($planned->cycle)->toBe($runtime->cycle);
});

it('names the generated owner of a scope violation', function (): void {
    $path = plannedWith([], Checkout::class);
    $failure = Containers::failure(fn() => new Container([Timer::class => new Scoped(new Autowire())], $path)->scope()->get(Checkout::class));

    expect($failure)->toBeInstanceOf(ScopeViolation::class)
        ->and($failure->shared)->toBe(PaymentGateway::class)
        ->and($failure->path)->toBe([Checkout::class, PaymentGateway::class, Timer::class]);
});

it('refuses a generated scoped service from the root', function (): void {
    $failure = Containers::failure(fn() => new Container(plans: plannedWith([], CurrentUser::class))->get(CurrentUser::class));

    expect($failure)->toBeInstanceOf(ScopeViolation::class)
        ->and($failure->shared)->toBeNull()
        ->and($failure->path)->toBe([CurrentUser::class]);
});

it('builds a scoped generated service per scope with the scope as its container', function (): void {
    $container = new Container(plans: plannedWith([], Profile::class));
    $scope = $container->scope();

    expect($scope->get(Profile::class)->container)->toBe($scope)
        ->and($scope->get(Profile::class)->user)->toBe($scope->get(CurrentUser::class))
        ->and($scope->get(Profile::class)->timer)->toBe($container->get(Timer::class))
        ->and($container->scope()->get(Profile::class))->not->toBe($scope->get(Profile::class));
});

it('reports an unbound dependency of a generated service at its parameter', function (): void {
    $recipes = Containers::recipes(Unbound::class);
    $path = Containers::temporary();
    PlanFile::write($path, $recipes);
    $failure = Containers::failure(fn() => new Container(plans: $path)->get(Unbound::class));
    $runtime = Containers::failure(fn() => new Container()->get(Unbound::class));

    expect($failure)->toBeInstanceOf(ResolutionFailed::class)
        ->and($failure->getMessage())->toBe($runtime->getMessage())
        ->and($failure->path)->toBe($runtime->path);
});

it('leaves a class with an optional class-typed parameter to the interpreter', function (): void {
    $path = plannedWith([], Throttle::class);
    $class = require $path;

    expect($class::builders())->not->toHaveKey(Throttle::class)
        ->and($class::builders())->toHaveKey(Timer::class)
        ->and(new Container(plans: $path)->get(Throttle::class)->timer)->toBeInstanceOf(Timer::class);
});

it('never writes a class or parameter name that is not an identifier as code', function (): void {
    $recipes = Containers::recipes(Timer::class);
    $recipes['Evil\\Name;echo 1;//'] = [false, false, []];
    $recipes[Checkout::class] = [false, false, [['x){echo 1;}//', Timer::class, Timer::class, false]]];
    $recipes[PaymentGateway::class] = [false, false, [['timer', 'Timer;echo 1;//', 'Timer', false]]];
    $path = Containers::temporary();
    PlanFile::write($path, $recipes);
    [$read, $class] = PlanFile::read($path);

    expect($class::builders())->toHaveKey(Timer::class)
        ->and($class::builders())->not->toHaveKey('Evil\\Name;echo 1;//')
        ->and($class::builders())->not->toHaveKey(Checkout::class)
        ->and($class::builders())->not->toHaveKey(PaymentGateway::class)
        ->and($read)->toBe($recipes);
});

it('rejects a plan file that returns a string naming no plans class', function (string $returned): void {
    $path = Containers::temporary();
    file_put_contents($path, '<?php return ' . var_export($returned, true) . ';');
    chmod($path, 0o644);
    $failure = Containers::failure(fn() => new Container(plans: $path));

    expect($failure)->toBeInstanceOf(PlanFileNotReadable::class)
        ->and($failure->reason)->toBe('it returns string, not an array of plans');
})->with(['a class that is not plans' => ['stdClass'], 'no class' => ['PsrComponents\\Container\\Plans\\Missing']]);
