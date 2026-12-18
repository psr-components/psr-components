<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Exceptions\RequestError;
use PsrComponents\Http\Client\Http2;
use PsrComponents\Http\Client\Tests\Fixtures\ForgedRequest;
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
    'line break in a value' => [fn(): RequestInterface => new ForgedRequest(new Request('GET', 'https://example.com/'), ['X-Test' => "a\r\nX-Injected: yes"]), 'GET https://example.com/ cannot be sent: the value of the header X-Test contains a line break or NUL byte. Remove it; a header value is a single line.'],
    'NUL in a value' => [fn(): RequestInterface => new ForgedRequest(new Request('GET', 'https://example.com/'), ['X-Test' => "a\0b"]), 'GET https://example.com/ cannot be sent: the value of the header X-Test contains a line break or NUL byte. Remove it; a header value is a single line.'],
    'space in a name' => [fn(): RequestInterface => new ForgedRequest(new Request('GET', 'https://example.com/'), ['X Test' => 'a']), "GET https://example.com/ cannot be sent: the header name \"X Test\" is not a valid token. Use only letters, digits and !#$%&'*+-.^_`|~."],
    'method with a line break' => [fn(): RequestInterface => new ForgedRequest(new Request('GET', 'https://example.com/'), method: "GET / HTTP/1.1\r\nX: y"), 'GET / HTTP/1.1\\r\\nX: y https://example.com/ cannot be sent: the method "GET / HTTP/1.1\\r\\nX: y" is not a valid token. Use a method such as GET or POST.'],
    'target with a space' => [fn(): RequestInterface => new ForgedRequest(new Request('GET', 'https://example.com/'), target: '/a b'), 'GET https://example.com/ cannot be sent: the request target has a space or control character at byte 2. Percent-encode it.'],
    'host with a line break' => [fn(): RequestInterface => new ForgedRequest(new Request('GET', 'https://example.com/'), host: "example.com\r\nX: y"), 'GET https://example.com\\r\\nX: y/ cannot be sent: the host "example.com\\r\\nX: y" contains a character a host name cannot hold. Check the URI.'],
    'host with a slash' => [fn(): RequestInterface => new ForgedRequest(new Request('GET', 'https://example.com/'), host: 'example.com/evil'), 'GET https://example.com/evil/ cannot be sent: the host "example.com/evil" contains a character a host name cannot hold. Check the URI.'],
    'word length' => [fn(): RequestInterface => new Request('POST', 'https://example.com/', ['Content-Length' => 'abc']), 'POST https://example.com/ cannot be sent: the Content-Length "abc" is not a number of bytes. Remove it and the client sets it from the body.'],
    'two lengths' => [fn(): RequestInterface => new Request('POST', 'https://example.com/', ['Content-Length' => ['1', '2']]), 'POST https://example.com/ cannot be sent: the Content-Length "1, 2" is not a number of bytes. Remove it and the client sets it from the body.'],
    'gzip transfer coding' => [fn(): RequestInterface => new Request('POST', 'https://example.com/', ['Transfer-Encoding' => 'gzip']), 'POST https://example.com/ cannot be sent: the Transfer-Encoding "gzip" does not end with chunked. Remove it and the client frames the body itself.'],
    'chunked twice' => [fn(): RequestInterface => new Request('POST', 'https://example.com/', ['Transfer-Encoding' => 'chunked, chunked']), 'POST https://example.com/ cannot be sent: the Transfer-Encoding "chunked, chunked" does not end with chunked. Remove it and the client frames the body itself.'],
    'substring chunked' => [fn(): RequestInterface => new Request('POST', 'https://example.com/', ['Transfer-Encoding' => 'notchunked']), 'POST https://example.com/ cannot be sent: the Transfer-Encoding "notchunked" does not end with chunked. Remove it and the client frames the body itself.'],
    'length disagrees with the body' => [fn(): RequestInterface => new Request('POST', 'https://example.com/', ['Content-Length' => '3'], 'hello'), 'POST https://example.com/ cannot be sent: the Content-Length "3" does not match the body, which has 5 bytes. Remove it and the client sets it from the body.'],
    'both framings' => [fn(): RequestInterface => new Request('POST', 'https://example.com/', ['Content-Length' => '5', 'Transfer-Encoding' => 'chunked']), 'POST https://example.com/ cannot be sent: it sets both Content-Length and Transfer-Encoding. Remove both and the client frames the body itself.'],
]);

it('accepts a body already encoded before chunking', function (): void {
    expect(new Client(http2: Http2::Off)->sendRequest(new Request('POST', 'https://example.com/', ['Transfer-Encoding' => 'gzip, chunked']))->getStatusCode())->toBe(501);
});

it('keeps credentials out of its messages', function (): void {
    $request = new Request('GET', 'ftp://user:secret@example.com/');

    expect(fn(): mixed => new Client()->sendRequest($request))
        ->toThrow(RequestError::class, 'GET ftp://example.com/ cannot be sent: the scheme ftp is not supported. Use http or https.');
});
