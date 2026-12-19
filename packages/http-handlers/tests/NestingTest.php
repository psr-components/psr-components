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
