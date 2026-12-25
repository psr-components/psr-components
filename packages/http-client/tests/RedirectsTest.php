<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Internal\Redirects;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

function follow(RequestInterface $request, int $status, ?string $location, ?RequestInterface $original = null): ?RequestInterface
{
    $response = new Response($status);

    if ($location !== null) {
        $response = $response->withHeader('Location', $location);
    }

    return new Redirects(new HttpFactory())->next($original ?? $request, $request, $response);
}

it('follows redirect statuses with a Location', function (int $status): void {
    expect((string) follow(new Request('GET', 'https://api.example.com/a'), $status, '/b')?->getUri())->toBe('https://api.example.com/b');
})->with([301, 302, 303, 307, 308]);

it('returns other responses as they are', function (int $status, ?string $location): void {
    expect(follow(new Request('GET', 'https://api.example.com/a'), $status, $location))->toBeNull();
})->with([
    'success' => [200, '/b'],
    'not modified' => [304, '/b'],
    'multiple choices' => [300, '/b'],
    'no Location' => [302, null],
    'empty Location' => [302, ''],
    'unparsable Location' => [302, 'http://[bad'],
    'another scheme' => [302, 'ftp://files.example.com/'],
    'percent-encoded host' => [302, 'http://ex%61mple.com/'],
    'port out of range' => [302, 'http://example.com:65536/'],
    'empty host' => [302, 'https:///b'],
    'empty host with a port' => [302, 'https://:8443/b'],
    'network-path reference without a host' => [302, '///b'],
]);

it('resolves Location against the current URI', function (string $location, string $uri): void {
    expect((string) follow(new Request('GET', 'https://api.example.com/a/x?y=1'), 302, $location)?->getUri())->toBe($uri);
})->with([
    'parent' => ['../b', 'https://api.example.com/b'],
    'absolute path' => ['/c', 'https://api.example.com/c'],
    'query only' => ['?q=2', 'https://api.example.com/a/x?q=2'],
    'network path' => ['//other.example.com:8443/x', 'https://other.example.com:8443/x'],
    'absolute' => ['https://api.example.com:8080/z', 'https://api.example.com:8080/z'],
    'fragment dropped' => ['/d#part', 'https://api.example.com/d'],
]);

it('turns a redirected submission into a GET without a body', function (int $status, string $method): void {
    $request = new Request($method, 'https://api.example.com/form', ['Content-Type' => 'application/json', 'Content-Length' => '2', 'X-Keep' => '1'], '{}');
    $next = follow($request, $status, '/done');

    expect($next?->getMethod())->toBe('GET')
        ->and((string) $next?->getBody())->toBe('')
        ->and($next?->hasHeader('Content-Type'))->toBeFalse()
        ->and($next?->hasHeader('Content-Length'))->toBeFalse()
        ->and($next?->getHeaderLine('X-Keep'))->toBe('1');
})->with([
    '303 after POST' => [303, 'POST'],
    '303 after PUT' => [303, 'PUT'],
    '301 after POST' => [301, 'POST'],
    '302 after POST' => [302, 'POST'],
]);

it('keeps the method and body where the status says so', function (int $status, string $method): void {
    $next = follow(new Request($method, 'https://api.example.com/form', ['Content-Type' => 'text/plain'], 'body'), $status, '/again');

    expect($next?->getMethod())->toBe($method)
        ->and((string) $next?->getBody())->toBe('body')
        ->and($next?->getHeaderLine('Content-Type'))->toBe('text/plain');
})->with([
    '303 after HEAD' => [303, 'HEAD'],
    '301 after PUT' => [301, 'PUT'],
    '307 after POST' => [307, 'POST'],
    '308 after POST' => [308, 'POST'],
]);

it('returns a 307 whose body cannot be sent again', function (RequestInterface $request): void {
    expect(follow($request, 307, '/again'))->toBeNull();
})->with([
    'a POST' => [new Request('POST', 'https://api.example.com/upload', [], new UnsizedStream('once'))],
    'a foreign pipe reporting no bytes on a PUT' => [new Request('PUT', 'https://api.example.com/upload', [], new UnsizedStream('', 0))],
    'a foreign pipe reporting no bytes on a DELETE' => [new Request('DELETE', 'https://api.example.com/upload', [], new UnsizedStream('', 0))],
    'a foreign pipe of unknown size on a GET' => [new Request('GET', 'https://api.example.com/upload', [], new UnsizedStream('once'))],
    'a foreign pipe reporting no bytes on a GET with a length' => [new Request('GET', 'https://api.example.com/upload', ['Content-Length' => '4'], new UnsizedStream('once', 0))],
]);

it('follows a 307 whose foreign pipe reports no bytes on a method without a body', function (string $method): void {
    expect(follow(new Request($method, 'https://api.example.com/a', [], new UnsizedStream('', 0)), 307, '/b')?->getMethod())->toBe($method);
})->with(['GET', 'HEAD', 'OPTIONS', 'TRACE']);

it('keeps credentials on the same origin and drops them elsewhere', function (string $location, bool $kept): void {
    $credentials = ['Authorization' => 'Bearer t', 'Cookie' => 'c=1', 'Proxy-Authorization' => 'Basic p', 'X-Api-Key' => 'sk_live_123', 'X-Auth-Token' => 'abc', 'Private-Token' => 'p', 'X-Session-Id' => 's', 'X-Client-Secret' => 'c', 'X-Signature' => 'sig', 'X-Password' => 'pw', 'X-Jwt-Assertion' => 'j', 'X-Credentials' => 'c', 'X-Passphrase' => 'pp', 'X-Csrf-Token' => 'x', 'X-Bearer' => 'b', 'Cookie2' => '$Version=1'];
    $request = new Request('GET', 'https://user:pass@api.example.com/a', [...$credentials, 'X-Other' => 'stays', 'Accept' => 'application/json']);
    $next = follow($request, 302, $location);

    expect(array_map(static fn(string $name): bool => (bool) $next?->hasHeader($name), array_keys($credentials)))->toBe(array_fill(0, count($credentials), $kept))
        ->and($next?->getUri()->getUserInfo())->toBe($kept ? 'user:pass' : '')
        ->and($next?->getHeaderLine('X-Other'))->toBe('stays')
        ->and($next?->getHeaderLine('Accept'))->toBe('application/json');
})->with([
    'same origin' => ['/b', true],
    'same origin, other case and explicit port' => ['https://API.example.com:443/b', true],
    'other host' => ['https://evil.example.com/b', false],
    'other port' => ['https://api.example.com:8443/b', false],
]);

it('drops the headers it is told carry credentials, only on the way to another origin', function (string $location, bool $kept): void {
    $request = new Request('GET', 'https://api.example.com/a', ['X-JFrog-Art-Api' => 'AKCp8', 'X-Other' => 'stays']);
    $next = new Redirects(new HttpFactory(), ['x-jfrog-art-api'])->next($request, $request, new Response(302, ['Location' => $location]));

    expect($next?->hasHeader('X-JFrog-Art-Api'))->toBe($kept)
        ->and($next?->getHeaderLine('X-Other'))->toBe('stays');
})->with([
    'same origin' => ['/b', true],
    'other host' => ['https://evil.example.com/b', false],
]);

it('treats another scheme as another origin', function (): void {
    $next = follow(new Request('GET', 'http://api.example.com/a', ['Authorization' => 'Bearer t', 'X-Api-Key' => 'k']), 302, 'https://api.example.com/b');

    expect($next?->hasHeader('Authorization'))->toBeFalse()
        ->and($next?->hasHeader('X-Api-Key'))->toBeFalse();
});

it('compares origins with the original request', function (): void {
    $original = new Request('GET', 'https://api.example.com/a', ['Authorization' => 'Bearer t']);
    $current = new Request('GET', 'https://cdn.example.com/b', ['Authorization' => 'Bearer t']);

    expect(follow($current, 302, '/c', $original)?->hasHeader('Authorization'))->toBeFalse();
});

it('never follows from https to http', function (): void {
    expect(follow(new Request('GET', 'https://api.example.com/a'), 302, 'http://api.example.com/a'))->toBeNull()
        ->and(follow(new Request('GET', 'http://api.example.com/a'), 302, 'https://api.example.com/a'))->not->toBeNull();
});

it('keeps a Host the caller set only on the same origin', function (): void {
    $request = new Request('GET', 'https://10.0.0.5/a', ['Host' => 'internal.example.com']);

    expect(follow($request, 302, '/b')?->getHeaderLine('Host'))->toBe('internal.example.com')
        ->and(follow($request, 302, 'https://other.example.com/b')?->getHeaderLine('Host'))->toBe('other.example.com');
});

it('ignores credentials in a Location', function (): void {
    expect(follow(new Request('GET', 'https://api.example.com/a'), 302, 'https://mallory:pw@api.example.com/b')?->getUri()->getUserInfo())->toBe('');
});

it('derives the request target from the new URI when the caller set one', function (): void {
    $request = new Request('GET', 'https://api.example.com/a')->withRequestTarget('/custom');

    expect(follow($request, 302, 'https://other.example.com/b?x=1')?->getRequestTarget())->toBe('/b?x=1')
        ->and(follow($request, 302, 'https://other.example.com')?->getRequestTarget())->toBe('/');
});
