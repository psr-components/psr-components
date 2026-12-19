<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Exceptions\InvalidMiddleware;
use PsrComponents\Http\Handlers\Exceptions\RequestNotHandled;
use PsrComponents\Http\Handlers\Pipeline;
use PsrComponents\Http\Handlers\Tests\Fixtures\AddHeader;
use PsrComponents\Http\Handlers\Tests\Fixtures\CallsNextTwice;
use PsrComponents\Http\Handlers\Tests\Fixtures\Counting;
use PsrComponents\Http\Handlers\Tests\Fixtures\Messages;
use PsrComponents\Http\Handlers\Tests\Fixtures\ShortCircuit;
use PsrComponents\Http\Handlers\Tests\Fixtures\Suspends;
use PsrComponents\Http\Message\Response;

function failure(Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $caught) {
        return $caught;
    }

    throw new LogicException('Expected an exception.');
}

it('runs middleware in order and then the fallback', function (): void {
    $response = new Pipeline([new AddHeader('a'), new AddHeader('b')], Messages::echo())->handle(Messages::request());

    expect($response->getHeaderLine('X-Seen'))->toBe('a,b')
        ->and($response->getHeader('X-Added'))->toBe(['b', 'a']);
});

it('lets middleware answer without the rest', function (): void {
    $fallback = new Counting();
    $response = new Pipeline([new ShortCircuit(), new AddHeader('never')], $fallback)->handle(Messages::request());

    expect($response->getStatusCode())->toBe(204)
        ->and($response->hasHeader('X-Added'))->toBeFalse()
        ->and($fallback->count)->toBe(0);
});

it('accepts closures as middleware and fallback', function (): void {
    $pipeline = new Pipeline(
        [static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface => $next->handle($request->withAttribute('seen', ['closure']))->withHeader('X-Closure', 'yes')],
        Messages::echo(),
    );
    $response = $pipeline->handle(Messages::request());

    expect($response->getHeaderLine('X-Seen'))->toBe('closure')
        ->and($response->getHeaderLine('X-Closure'))->toBe('yes');
});

it('accepts a handler as the fallback', function (): void {
    $fallback = new Counting();

    expect(new Pipeline([], $fallback)->handle(Messages::request())->getHeaderLine('X-Count'))->toBe('1');
});

it('runs the rest of the pipeline again when middleware calls its handler twice', function (): void {
    $fallback = new Counting();
    $response = new Pipeline([new CallsNextTwice(), new AddHeader('inner')], $fallback)->handle(Messages::request());

    expect($fallback->count)->toBe(2)
        ->and($response->getHeaderLine('X-Count'))->toBe('2')
        ->and($response->getHeaderLine('X-Attempt'))->toBe('2')
        ->and($response->getHeader('X-Added'))->toBe(['inner']);
});

it('keeps concurrent requests apart', function (): void {
    $pipeline = new Pipeline([new AddHeader('a'), new Suspends(), new AddHeader('b')], Messages::echo());
    $first = new Fiber(static fn(): ResponseInterface => $pipeline->handle(Messages::request()->withHeader('X-Id', 'first')));
    $second = new Fiber(static fn(): ResponseInterface => $pipeline->handle(Messages::request()->withHeader('X-Id', 'second')));

    $first->start();
    $second->start();
    $second->resume();
    $first->resume();

    expect($first->getReturn()->getHeaderLine('X-Id'))->toBe('first')
        ->and($second->getReturn()->getHeaderLine('X-Id'))->toBe('second')
        ->and($first->getReturn()->getHeaderLine('X-Seen'))->toBe('a,b')
        ->and($second->getReturn()->getHeaderLine('X-Seen'))->toBe('a,b');
});

it('throws RequestNotHandled without a fallback', function (): void {
    $request = Messages::request();
    $failure = failure(fn() => new Pipeline([new AddHeader('a')])->handle($request));

    expect($failure)->toBeInstanceOf(RequestNotHandled::class)
        ->and($failure->request)->toBeInstanceOf(ServerRequestInterface::class)
        ->and($failure->request->getAttribute('seen'))->toBe(['a'])
        ->and($failure->getMessage())->toContain('fallback:');
});

it('rejects an entry of the wrong type', function (array $middleware, int $position, string $entry): void {
    $failure = failure(fn() => new Pipeline($middleware, Messages::echo()));

    expect($failure)->toBeInstanceOf(InvalidMiddleware::class)
        ->and($failure->position)->toBe($position)
        ->and($failure->entry)->toBe($entry);
})->with([
    'an integer' => [[new AddHeader('a'), 42], 1, 'int'],
    'an object that is not middleware' => [[new stdClass()], 0, 'stdClass'],
    'a string without a container' => [[AddHeader::class], 0, AddHeader::class],
    'a keyed array' => [['first' => new AddHeader('a')], 0, AddHeader::class],
]);

it('rejects a closure that returns no response', function (): void {
    $middleware = failure(fn() => new Pipeline([static fn(ServerRequestInterface $request, RequestHandlerInterface $next): string => 'nope'], Messages::echo())->handle(Messages::request()));
    $fallback = failure(fn() => new Pipeline([new AddHeader('a')], static fn(): string => 'nope')->handle(Messages::request()));

    expect($middleware)->toBeInstanceOf(InvalidMiddleware::class)
        ->and($middleware->position)->toBe(0)
        ->and($middleware->getMessage())->toContain('string')
        ->and($fallback)->toBeInstanceOf(InvalidMiddleware::class)
        ->and($fallback->position)->toBe(1)
        ->and($fallback->entry)->toBe('Closure');
});

it('returns the fallback response untouched', function (): void {
    $response = new Response(418);

    expect(new Pipeline([], static fn(): ResponseInterface => $response)->handle(Messages::request()))->toBe($response);
});
