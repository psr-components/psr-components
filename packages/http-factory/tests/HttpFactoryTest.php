<?php

declare(strict_types=1);

use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use PsrComponents\Http\Factory\Exceptions\InvalidUriType;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Exceptions\InvalidMethod;
use PsrComponents\Http\Message\Exceptions\InvalidStatusCode;
use PsrComponents\Http\Message\Exceptions\InvalidUri;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Uri;

it('implements every PSR-17 interface', function (): void {
    expect(new HttpFactory())
        ->toBeInstanceOf(RequestFactoryInterface::class)
        ->toBeInstanceOf(ResponseFactoryInterface::class)
        ->toBeInstanceOf(ServerRequestFactoryInterface::class)
        ->toBeInstanceOf(StreamFactoryInterface::class)
        ->toBeInstanceOf(UploadedFileFactoryInterface::class)
        ->toBeInstanceOf(UriFactoryInterface::class);
});

it('builds http-message objects', function (): void {
    $factory = new HttpFactory();
    $request = $factory->createRequest('GET', 'https://e.test/a');

    expect($request)->toBeInstanceOf(Request::class)
        ->and($request->getHeaderLine('Host'))->toBe('e.test')
        ->and($factory->createResponse(404))->toBeInstanceOf(Response::class)
        ->and($factory->createResponse(404)->getReasonPhrase())->toBe('Not Found')
        ->and($factory->createResponse(299, 'Custom')->getReasonPhrase())->toBe('Custom')
        ->and($factory->createServerRequest('GET', '/'))->toBeInstanceOf(ServerRequest::class)
        ->and($factory->createUri('/x?y'))->toBeInstanceOf(Uri::class)
        ->and((string) $factory->createUri('/x?y'))->toBe('/x?y');
});

it('accepts a UriInterface for the URI', function (): void {
    $uri = new Uri('https://e.test/a');
    $factory = new HttpFactory();

    expect($factory->createRequest('GET', $uri)->getUri())->toBe($uri)
        ->and($factory->createServerRequest('GET', $uri)->getUri())->toBe($uri);
});

it('rejects a URI that is neither a string nor a UriInterface', function (Closure $create, string $type): void {
    expect($create)->toThrow(InvalidUriType::class, "A URI must be a string or a UriInterface; got {$type}.");

    try {
        $create();
    } catch (InvalidUriType $exception) {
        expect($exception->type)->toBe($type);
    }
})->with([
    'int' => [fn() => new HttpFactory()->createRequest('GET', 42), 'int'],
    'null' => [fn() => new HttpFactory()->createServerRequest('GET', null), 'null'],
]);

it('stores server params without deriving anything from them', function (): void {
    $params = ['HTTP_HOST' => 'evil.test', 'REQUEST_METHOD' => 'GET', 'HTTP_X_A' => 'b'];
    $request = new HttpFactory()->createServerRequest('POST', '/p', $params);

    expect($request->getMethod())->toBe('POST')
        ->and($request->hasHeader('Host'))->toBeFalse()
        ->and($request->hasHeader('X-A'))->toBeFalse()
        ->and($request->getServerParams())->toBe($params);
});

it('lets http-message reject invalid input', function (Closure $create, string $exception): void {
    expect($create)->toThrow($exception);
})->with([
    'method' => [fn() => new HttpFactory()->createRequest('GE T', '/'), InvalidMethod::class],
    'status' => [fn() => new HttpFactory()->createResponse(99), InvalidStatusCode::class],
    'uri' => [fn() => new HttpFactory()->createUri('http://h:99999'), InvalidUri::class],
]);
