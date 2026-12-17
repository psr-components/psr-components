<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Tests\Fixtures\RawHeaderRequest;
use PsrComponents\Http\Message\Request;

it('refuses requests it cannot send', function (Closure $make, string $message): void {
    $request = $make();

    expect(fn(): mixed => new Client()->sendRequest($request))->toThrow(function (RequestError $error) use ($request, $message): void {
        expect($error->getRequest())->toBe($request)
            ->and($error->request)->toBe($request)
            ->and($error->getMessage())->toBe($message);
    });
})->with([
    'relative' => [fn(): RequestInterface => new Request('GET', '/relative'), 'GET /relative cannot be sent: the URI has no scheme. Use an absolute URI such as https://api.example.com/users.'],
    'no scheme' => [fn(): RequestInterface => new Request('GET', 'example.com/path'), 'GET example.com/path cannot be sent: the URI has no scheme. Use an absolute URI such as https://api.example.com/users.'],
    'unsupported scheme' => [fn(): RequestInterface => new Request('GET', 'ftp://example.com/'), 'GET ftp://example.com/ cannot be sent: the scheme ftp is not supported. Use http or https.'],
    'no host' => [fn(): RequestInterface => new Request('GET', 'https:/path'), 'GET https:/path cannot be sent: the URI has no host. Use an absolute URI such as https://api.example.com/users.'],
    'line break in a value' => [fn(): RequestInterface => new RawHeaderRequest(new Request('GET', 'https://example.com/'), 'X-Test', "a\r\nX-Injected: yes"), 'GET https://example.com/ cannot be sent: the value of the header X-Test contains a line break or NUL byte. Remove it; a header value is a single line.'],
    'NUL in a value' => [fn(): RequestInterface => new RawHeaderRequest(new Request('GET', 'https://example.com/'), 'X-Test', "a\0b"), 'GET https://example.com/ cannot be sent: the value of the header X-Test contains a line break or NUL byte. Remove it; a header value is a single line.'],
    'space in a name' => [fn(): RequestInterface => new RawHeaderRequest(new Request('GET', 'https://example.com/'), 'X Test', 'a'), "GET https://example.com/ cannot be sent: the header name \"X Test\" is not a valid token. Use only letters, digits and !#$%&'*+-.^_`|~."],
]);

it('keeps credentials out of its messages', function (): void {
    $request = new Request('GET', 'ftp://user:secret@example.com/');

    expect(fn(): mixed => new Client()->sendRequest($request))
        ->toThrow(RequestError::class, 'GET ftp://example.com/ cannot be sent: the scheme ftp is not supported. Use http or https.');
});
