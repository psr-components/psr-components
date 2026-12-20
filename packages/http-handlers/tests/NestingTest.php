<?php

declare(strict_types=1);

use Psr\Http\Server\MiddlewareInterface;
use PsrComponents\Http\Handlers\Pipeline;
use PsrComponents\Http\Handlers\Tests\Fixtures\AddHeader;
use PsrComponents\Http\Handlers\Tests\Fixtures\Counting;
use PsrComponents\Http\Handlers\Tests\Fixtures\Messages;
use PsrComponents\Http\Handlers\Tests\Fixtures\RecordingContainer;

it('appends with pipe() and leaves the original unchanged', function (): void {
    $container = new RecordingContainer(['c' => new AddHeader('c')]);
    $original = new Pipeline([new AddHeader('a')], Messages::echo(), $container);
    $longer = $original->pipe(new AddHeader('b'), 'c');

    expect($original->handle(Messages::request())->getHeaderLine('X-Seen'))->toBe('a')
        ->and($longer->handle(Messages::request())->getHeaderLine('X-Seen'))->toBe('a,b,c');
});

it('validates entries passed to pipe()', function (): void {
    expect(failure(fn() => new Pipeline([new AddHeader('a')])->pipe('needs-a-container'))->position)->toBe(1);
});

it('delegates to the outer handler when nested', function (): void {
    $innerFallback = new Counting();
    $inner = new Pipeline([new AddHeader('inner')], $innerFallback);
    $outer = new Pipeline([new AddHeader('outer'), $inner, new AddHeader('after')], Messages::echo());
    $response = $outer->handle(Messages::request());

    expect($inner)->toBeInstanceOf(MiddlewareInterface::class)
        ->and($response->getHeaderLine('X-Seen'))->toBe('outer,inner,after')
        ->and($innerFallback->count)->toBe(0);
});

it('throws nothing when an empty pipeline is used as middleware', function (): void {
    $fallback = new Counting();
    $response = new Pipeline()->process(Messages::request(), $fallback);

    expect($response->getHeaderLine('X-Count'))->toBe('1');
});

it('nests closures and lazy entries', function (): void {
    $inner = new Pipeline(['lazy', static fn($request, $next) => $next->handle($request)], container: new RecordingContainer(['lazy' => new AddHeader('lazy')]));

    expect(new Pipeline([$inner], Messages::echo())->handle(Messages::request())->getHeaderLine('X-Seen'))->toBe('lazy');
});

it('keeps each outer pipeline\'s handler when one pipeline is nested in several', function (): void {
    $inner = new Pipeline([new AddHeader('inner')]);
    $first = new Pipeline([$inner], static fn(): Psr\Http\Message\ResponseInterface => new PsrComponents\Http\Message\Response(201));
    $second = new Pipeline([$inner], static fn(): Psr\Http\Message\ResponseInterface => new PsrComponents\Http\Message\Response(202));

    expect(array_map(static fn(Pipeline $outer): int => $outer->handle(Messages::request())->getStatusCode(), [$first, $second, $first, $first, $second]))->toBe([201, 202, 201, 201, 202]);
});

it('keeps nothing from a request once its outer pipeline is gone', function (): void {
    $inner = new Pipeline([new AddHeader('inner')]);
    $scope = new RecordingContainer(['add' => new AddHeader('outer')]);
    $outer = new Pipeline([$inner, 'add'], Messages::echo(), $scope);
    $outer->handle(Messages::request());
    $released = WeakReference::create($scope);
    unset($outer, $scope);
    gc_collect_cycles();

    expect($released->get())->toBeNull()
        ->and(new Pipeline([$inner], Messages::echo())->handle(Messages::request())->getHeaderLine('X-Seen'))->toBe('inner');
});

it('keeps concurrent requests apart in a nested pipeline', function (): void {
    $inner = new Pipeline([new PsrComponents\Http\Handlers\Tests\Fixtures\Suspends(), new AddHeader('inner')]);
    $first = new Pipeline([$inner], static fn(): Psr\Http\Message\ResponseInterface => new PsrComponents\Http\Message\Response(201));
    $second = new Pipeline([$inner], static fn(): Psr\Http\Message\ResponseInterface => new PsrComponents\Http\Message\Response(202));
    $a = new Fiber(static fn(): Psr\Http\Message\ResponseInterface => $first->handle(Messages::request()));
    $b = new Fiber(static fn(): Psr\Http\Message\ResponseInterface => $second->handle(Messages::request()));

    $a->start();
    $b->start();
    $a->resume();
    $b->resume();

    expect($a->getReturn()->getStatusCode())->toBe(201)
        ->and($b->getReturn()->getStatusCode())->toBe(202);
});

it('keeps closure positions inside a nested pipeline', function (): void {
    $inner = new Pipeline([new AddHeader('a'), static fn($request, $next): string => 'nope']);
    $failure = failure(fn() => new Pipeline([new AddHeader('outer'), $inner], Messages::echo())->handle(Messages::request()));

    expect($failure)->toBeInstanceOf(PsrComponents\Http\Handlers\Exceptions\InvalidMiddleware::class)
        ->and($failure->position)->toBe(1);
});

it('warns when a piped pipeline is discarded', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        new Pipeline()->pipe(new AddHeader('a'));
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe(['The return value of method PsrComponents\Http\Handlers\Pipeline::pipe() should either be used or intentionally ignored by casting it as (void)']);
});
