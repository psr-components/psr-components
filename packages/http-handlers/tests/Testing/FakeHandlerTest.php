<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use PsrComponents\Http\Handlers\Testing\AssertionFailed;
use PsrComponents\Http\Handlers\Testing\FakeHandler;
use PsrComponents\Http\Handlers\Testing\Internal\Assertions;
use PsrComponents\Http\Handlers\Testing\InvalidExpectation;
use PsrComponents\Http\Handlers\Tests\Fixtures\Messages;
use PsrComponents\Http\Message\Response;

it('returns the response and records every request', function (): void {
    $response = new Response(201, body: 'made');
    $response->getBody()->getContents();
    $fake = new FakeHandler($response);
    $first = Messages::request('POST', '/orders');
    $second = Messages::request();

    expect($fake->handle($first))->toBe($response)
        ->and($response->getBody()->getContents())->toBe('made');

    $fake->handle($second);

    expect($fake->handled())->toBe([$first, $second]);

    $fake->reset();

    expect($fake->handled())->toBe([]);
});

it('passes the request to a closure response', function (): void {
    $fake = new FakeHandler(static fn(ServerRequestInterface $request): ResponseInterface => new Response(200, ['X-Path' => $request->getUri()->getPath()]));

    expect($fake->handle(Messages::request('GET', '/users/9'))->getHeaderLine('X-Path'))->toBe('/users/9');
});

it('matches by pattern', function (string $match, bool $expected): void {
    $fake = new FakeHandler(new Response());
    $fake->handle(Messages::request('POST', 'https://shop.example/orders/7?x=1'));

    if ($expected) {
        $fake->assertHandled($match);
    } else {
        $fake->assertNotHandled($match);
    }

    expect(true)->toBeTrue();
})->with([
    'method and path wildcard' => ['POST /orders/*', true],
    'lower-case method' => ['post /orders/7?x=1', true],
    'other method' => ['GET /orders/*', false],
    'any method' => ['/orders/*', true],
    'star method' => ['* /orders/7?x=1', true],
    'everything' => ['*', true],
    'exact path without the query' => ['POST /orders/7', false],
    'host is not part of the match' => ['https://shop.example/orders/*', false],
]);

it('matches by closure', function (): void {
    $fake = new FakeHandler(new Response());
    $request = Messages::request('POST', '/orders/7');
    $fake->handle($request);
    $fake->assertHandled(static fn(ServerRequestInterface $handled): bool => $handled === $request, times: 1);
    $fake->assertNotHandled(static fn(ServerRequestInterface $handled): bool => $handled->getMethod() === 'GET');

    expect(fn() => $fake->assertNotHandled(static fn(): bool => true))->toThrow(AssertionFailed::class, 'Expected no request matching the given callback to be handled, but 1 was.');
});

it('counts with times', function (): void {
    $fake = new FakeHandler(new Response());
    $fake->handle(Messages::request('GET', '/a'));
    $fake->assertHandled('*', times: 1);
    $fake->handle(Messages::request('GET', '/b?page=2'));
    $fake->assertHandled('*', times: 2);
    $fake->assertHandled('GET /c', times: 0);

    expect(fn() => $fake->assertHandled('*', times: 3))->toThrow(AssertionFailed::class, "Expected a request matching * to be handled 3 times, but 2 were. Handled:\n- GET /a\n- GET /b?page=2")
        ->and(fn() => $fake->assertHandled('GET /a', times: 2))->toThrow(AssertionFailed::class, 'to be handled 2 times, but 1 was.')
        ->and(fn() => $fake->assertHandled('GET /a', times: 1))->not->toThrow(AssertionFailed::class);
});

it('fails when a request was not handled', function (): void {
    $fake = new FakeHandler(new Response());

    expect(fn() => $fake->assertHandled('GET /a'))->toThrow(AssertionFailed::class, 'Expected a request matching GET /a to be handled. Nothing was handled.');
});

it('asserts nothing or not handled', function (): void {
    $fake = new FakeHandler(new Response());
    $fake->assertNothingHandled();
    $fake->handle(Messages::request('DELETE', '/orders/7'));

    expect(fn() => $fake->assertNothingHandled())->toThrow(AssertionFailed::class, "Expected nothing to be handled. Handled:\n- DELETE /orders/7")
        ->and(fn() => $fake->assertNotHandled('DELETE /orders/*'))->toThrow(AssertionFailed::class, 'Expected no request matching DELETE /orders/* to be handled, but 1 was.')
        ->and(fn() => $fake->assertHandled(static fn(): int => 1))->toThrow(InvalidExpectation::class, 'The match callback must return true or false; it returned int.')
        ->and(fn() => $fake->assertNotHandled(static fn(): int => 1))->toThrow(InvalidExpectation::class, 'The match callback must return true or false; it returned int.');

    try {
        $fake->assertHandled(static fn(): string => 'yes');
    } catch (InvalidExpectation $caught) {
        expect($caught->expectation)->toBe('match');
    }
});

it('rejects impossible expectations', function (): void {
    $fake = new FakeHandler(new Response());
    $wrong = new FakeHandler(static fn(): string => 'nope');

    expect(fn() => $fake->assertHandled('  '))->toThrow(InvalidExpectation::class, 'The pattern is empty.')
        ->and(fn() => $fake->assertHandled('*', times: -1))->toThrow(InvalidExpectation::class, 'got -1')
        ->and(fn() => $wrong->handle(Messages::request()))->toThrow(InvalidExpectation::class, 'The response callback must return a ResponseInterface; it returned string.');

    try {
        $wrong->handle(Messages::request());
    } catch (InvalidExpectation $caught) {
        expect($caught->expectation)->toBe('response');
    }
});

it('counts passing assertions for PHPUnit', function (): void {
    $before = PHPUnit\Framework\Assert::getCount();
    Assertions::pass();

    expect(PHPUnit\Framework\Assert::getCount())->toBe($before + 1);
});
