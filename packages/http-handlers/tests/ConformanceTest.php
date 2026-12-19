<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use PsrComponents\Http\Handlers\Pipeline;
use PsrComponents\Http\Handlers\Testing\FakeHandler;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;

function terminal(): Closure
{
    return static fn(ServerRequestInterface $request): ResponseInterface => new Response(200, [
        'X-Method' => $request->getMethod(),
        'X-Path' => $request->getUri()->getPath(),
        'X-Tenant' => (string) json_encode($request->getAttribute('tenant')),
        'X-Body' => (string) $request->getBody(),
    ]);
}

dataset('psr-15 handlers', [
    'pipeline' => [static fn(): RequestHandlerInterface => new Pipeline([], terminal())],
    'pipeline with closure middleware' => [static fn(): RequestHandlerInterface => new Pipeline([static fn(ServerRequestInterface $request, RequestHandlerInterface $next): ResponseInterface => $next->handle($request)], terminal())],
    'nested pipeline' => [static fn(): RequestHandlerInterface => new Pipeline([new Pipeline([new Pipeline()])], terminal())],
    'fake handler' => [static fn(): RequestHandlerInterface => new FakeHandler(terminal())],
]);

it('returns a response for every request shape', function (Closure $make, ServerRequestInterface $request, array $expected): void {
    $handler = $make();
    $before = clone $request;
    $response = $handler->handle($request);

    expect($response)->toBeInstanceOf(ResponseInterface::class)
        ->and([$response->getHeaderLine('X-Method'), $response->getHeaderLine('X-Path'), $response->getHeaderLine('X-Tenant'), $response->getHeaderLine('X-Body')])->toBe($expected)
        ->and($request->getAttributes())->toBe($before->getAttributes())
        ->and($request->getHeaders())->toBe($before->getHeaders());
})->with('psr-15 handlers')->with([
    'GET' => [new ServerRequest('GET', '/a'), ['GET', '/a', 'null', '']],
    'POST with a body' => [new ServerRequest('POST', '/orders')->withBody(new Response(body: 'payload')->getBody()), ['POST', '/orders', 'null', 'payload']],
    'with attributes' => [new ServerRequest('GET', '/t')->withAttribute('tenant', 'acme'), ['GET', '/t', '"acme"', '']],
]);
