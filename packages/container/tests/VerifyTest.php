<?php

declare(strict_types=1);

use PsrComponents\Container\Autowire;
use PsrComponents\Container\Container;
use PsrComponents\Container\Exceptions\CircularDependency;
use PsrComponents\Container\Exceptions\InvalidContainer;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Exceptions\ResolutionFailed;
use PsrComponents\Container\Exceptions\ScopeViolation;
use PsrComponents\Container\Lazy;
use PsrComponents\Container\Tests\Fixtures\ApiClient;
use PsrComponents\Container\Tests\Fixtures\Checkout;
use PsrComponents\Container\Tests\Fixtures\Connection;
use PsrComponents\Container\Tests\Fixtures\Containers;
use PsrComponents\Container\Tests\Fixtures\CurrentUser;
use PsrComponents\Container\Tests\Fixtures\CycleA;
use PsrComponents\Container\Tests\Fixtures\CycleB;
use PsrComponents\Container\Tests\Fixtures\FileLogger;
use PsrComponents\Container\Tests\Fixtures\Greeter;
use PsrComponents\Container\Tests\Fixtures\LazyA;
use PsrComponents\Container\Tests\Fixtures\LazyB;
use PsrComponents\Container\Tests\Fixtures\LoggerContract;
use PsrComponents\Container\Tests\Fixtures\PaymentGateway;
use PsrComponents\Container\Tests\Fixtures\Reporter;
use PsrComponents\Container\Tests\Fixtures\ScopedLogger;
use PsrComponents\Container\Tests\Fixtures\Shape;
use PsrComponents\Container\Tests\Fixtures\Suit;
use PsrComponents\Container\Tests\Fixtures\Timer;
use PsrComponents\Container\Tests\Fixtures\Unbound;
use PsrComponents\Container\Tests\Fixtures\Welcome;
use PsrComponents\EventDispatcher\Testing\FakeEventDispatcher;

function problems(Container $container, array $roots): array
{
    $failure = Containers::failure(fn() => $container->verify($roots));

    if (!$failure instanceof InvalidContainer) {
        throw $failure;
    }

    return $failure->problems;
}

it('verifies a sound graph', function (): void {
    $report = new Container([LoggerContract::class => FileLogger::class])->verify([Checkout::class, Reporter::class]);

    expect($report->planned)->toBe([Checkout::class, FileLogger::class, PaymentGateway::class, Reporter::class, Timer::class])
        ->and($report->skipped)->toBe([]);
});

it('lists every problem at once', function (): void {
    $problems = problems(new Container([
        Connection::class => new Autowire(dsn: 'x', port: 5432),
        ArrayObject::class => new Lazy(new Autowire()),
    ]), [Unbound::class, CycleA::class, Greeter::class, Suit::class]);

    expect(array_map(static fn(Throwable $problem): string => $problem::class, $problems))->toBe([
        ResolutionFailed::class,
        CircularDependency::class,
        ScopeViolation::class,
        NotFound::class,
        ResolutionFailed::class,
        ResolutionFailed::class,
    ])
        ->and($problems[0]->path)->toBe([Unbound::class, LoggerContract::class . ' $logger'])
        ->and($problems[1]->cycle)->toBe([CycleA::class, CycleB::class, CycleA::class])
        ->and($problems[2]->shared)->toBe(Greeter::class)
        ->and($problems[2]->path)->toBe([Greeter::class, CurrentUser::class])
        ->and($problems[4]->reason)->toContain('port')
        ->and($problems[5]->reason)->toContain('lazy')
        ->and(Containers::failure(fn() => new Container()->verify([Unbound::class]))->getMessage())->toContain(LoggerContract::class);
});

it('finds scope violations through aliases and others', function (): void {
    $problems = problems(new Container([LoggerContract::class => ScopedLogger::class]), [Welcome::class, Reporter::class]);

    expect($problems)->toHaveCount(2)
        ->and($problems[0]->path)->toBe([Welcome::class, Greeter::class, CurrentUser::class])
        ->and($problems[1]->shared)->toBe(Reporter::class)
        ->and($problems[1]->scoped)->toBe(ScopedLogger::class)
        ->and($problems[1]->path)->toBe([Reporter::class, LoggerContract::class, ScopedLogger::class]);
});

it('lets a lazy service break a cycle', function (): void {
    expect(new Container()->verify([LazyA::class, LazyB::class])->planned)->toBe([LazyA::class, LazyB::class]);
});

it('never calls factories', function (): void {
    $events = new FakeEventDispatcher();
    $container = new Container([Timer::class => fn(): Timer => throw new LogicException('called')], dispatcher: $events);

    expect($container->verify([Checkout::class])->planned)->toBe([Checkout::class, PaymentGateway::class]);
    $events->assertNothingDispatched();
});

it('skips non-services under a namespace root', function (): void {
    $report = new Container()->verify(['PsrComponents\\Container\\Tests\\Fixtures\\']);

    expect($report->skipped)->toHaveKey(Suit::class)
        ->and($report->skipped[Suit::class])->toContain('enum')
        ->and($report->skipped[Shape::class])->toContain('abstract')
        ->and($report->skipped[LoggerContract::class])->toContain('interface')
        ->and($report->skipped[ApiClient::class])->toContain('string $apiKey')
        ->and($report->skipped[CycleA::class])->toContain('Circular')
        ->and($report->skipped)->not->toHaveKey(Timer::class)
        ->and($report->planned)->toContain(Checkout::class)
        ->and($report->planned)->toContain(Timer::class)
        ->and(problems(new Container(), [ApiClient::class])[0])->toBeInstanceOf(ResolutionFailed::class);
});

it('scans broader and narrower namespace roots', function (): void {
    expect(new Container()->verify(['PsrComponents\\Container\\'])->planned)->toContain(Timer::class, Autowire::class)
        ->and(new Container()->verify(['Composer\\'])->planned)->toContain(Composer\InstalledVersions::class)
        ->and(new Container()->verify(['Nowhere\\'])->planned)->toBe([]);
});

it('follows mis-cased roots to their definitions and classes', function (): void {
    $report = new Container([LoggerContract::class => FileLogger::class])->verify([strtolower(LoggerContract::class), strtolower(Timer::class)]);

    expect($report->planned)->toBe([FileLogger::class, Timer::class]);
});
