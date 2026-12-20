<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Internal\Http1\Framing;
use PsrComponents\Http\Client\Internal\Http1\FramingKind;
use PsrComponents\Http\Client\Internal\Http1\RequestWriter;
use PsrComponents\Http\Client\Tests\Fixtures\ForgedRequest;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\Uri;

it('writes the request target it is given instead of working it out again', function (): void {
    expect(RequestWriter::head(new Request('GET', 'https://api.example.com/users'), false, '/given?x=1'))->toStartWith("GET /given?x=1 HTTP/1.1\r\nHost: api.example.com\r\n");
});

it('writes the request line and the headers it adds', function (): void {
    $request = new Request('GET', 'https://api.example.com/users?page=2');

    expect(RequestWriter::head($request, false))->toBe("GET /users?page=2 HTTP/1.1\r\nHost: api.example.com\r\nUser-Agent: psr-components/http-client\r\n\r\n")
        ->and(RequestWriter::head($request, true))->toBe("GET /users?page=2 HTTP/1.1\r\nHost: api.example.com\r\nUser-Agent: psr-components/http-client\r\nAccept-Encoding: gzip, deflate\r\n\r\n");
});

it('derives Host from the URI', function (string $uri, string $target, string $host): void {
    $head = RequestWriter::head(new ForgedRequest(new Request('GET', $uri)->withoutHeader('Host'), ['X-Probe' => '1']), false);

    expect($head)->toStartWith("GET {$target} HTTP/1.1\r\nHost: {$host}\r\n");
})->with([
    'empty path' => ['https://example.com', '/', 'example.com'],
    'custom port' => ['http://example.com:8080/a', '/a', 'example.com:8080'],
    'default port' => ['https://example.com:443/a', '/a', 'example.com'],
    'IPv6' => ['http://[::1]:8080/', '/', '[::1]:8080'],
]);

it('brackets an IPv6 host a URI returns bare', function (): void {
    $request = new ForgedRequest(new Request('GET', 'http://localhost:8080/')->withoutHeader('Host'), host: '::1');

    expect(RequestWriter::head($request, false))->toStartWith("GET / HTTP/1.1\r\nHost: [::1]:8080\r\n");
});

it('keeps headers the caller set instead of adding its own', function (): void {
    $request = new Request('GET', 'https://a.example/', ['Host' => 'b.example', 'User-Agent' => 'sdk/1.0', 'Accept-Encoding' => 'br']);
    $head = RequestWriter::head($request, true);

    expect($head)->toBe("GET / HTTP/1.1\r\nHost: b.example\r\nUser-Agent: sdk/1.0\r\nAccept-Encoding: br\r\n\r\n");
});

it('turns URI credentials into basic authorization when none is set', function (): void {
    $request = new Request('GET', 'https://user:pa%20ss@api.example.com/');

    expect(RequestWriter::head($request, false))->toContain("\r\nAuthorization: Basic " . base64_encode('user:pa ss') . "\r\n")
        ->and(RequestWriter::head($request->withHeader('Authorization', 'Bearer t'), false))->toContain("\r\nAuthorization: Bearer t\r\n")
        ->not->toContain('Basic');
});

it('writes repeated header values as separate lines in order', function (): void {
    $request = new Request('GET', 'https://api.example.com/', ['X-Tag' => ['a', 'b']]);

    expect(RequestWriter::head($request, false))->toContain("X-Tag: a\r\nX-Tag: b\r\n");
});

it('frames the body', function (Closure $make, FramingKind $kind, int $length, ?string $line): void {
    $request = $make();
    $framing = RequestWriter::framing($request);
    $head = RequestWriter::head($request, false);

    expect($framing->kind)->toBe($kind)->and($framing->length)->toBe($length);

    if ($line === null) {
        expect($head)->not->toContain('Content-Length')->not->toContain('Transfer-Encoding');
    } else {
        expect(substr_count($head, $line))->toBe(1);
    }
})->with([
    'sized body' => [fn(): Request => new Request('POST', 'https://a.example/', [], 'hello'), FramingKind::Length, 5, "\r\nContent-Length: 5\r\n"],
    'unsized body' => [fn(): Request => new Request('POST', 'https://a.example/', [], new UnsizedStream('hello')), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
    'empty GET' => [fn(): Request => new Request('GET', 'https://a.example/'), FramingKind::None, 0, null],
    'empty DELETE' => [fn(): Request => new Request('DELETE', 'https://a.example/'), FramingKind::None, 0, null],
    'empty POST' => [fn(): Request => new Request('POST', 'https://a.example/'), FramingKind::Length, 0, "\r\nContent-Length: 0\r\n"],
    'caller length' => [fn(): Request => new Request('PUT', 'https://a.example/', ['Content-Length' => '5'], new UnsizedStream('hello')), FramingKind::Length, 5, "\r\nContent-Length: 5\r\n"],
    'pipe' => [fn(): Request => new Request('POST', 'https://a.example/', [], new Stream(popen('printf hello', 'r'))), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
    'foreign pipe reporting no bytes' => [fn(): Request => new Request('POST', 'https://a.example/', [], new UnsizedStream('hello', 0)), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
    'foreign pipe reporting no bytes on a GET' => [fn(): Request => new Request('GET', 'https://a.example/', [], new UnsizedStream('payload', 0)), FramingKind::None, 0, null],
    'foreign pipe reporting no bytes on a HEAD' => [fn(): Request => new Request('HEAD', 'https://a.example/', [], new UnsizedStream('', 0)), FramingKind::None, 0, null],
    'foreign pipe reporting no bytes on an OPTIONS' => [fn(): Request => new Request('options', 'https://a.example/', [], new UnsizedStream('', 0)), FramingKind::None, 0, null],
    'foreign pipe reporting no bytes on a TRACE' => [fn(): Request => new Request('TRACE', 'https://a.example/', [], new UnsizedStream('', 0)), FramingKind::None, 0, null],
    'foreign pipe reporting no bytes on a DELETE' => [fn(): Request => new Request('DELETE', 'https://a.example/', [], new UnsizedStream('', 0)), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
    'foreign pipe reporting no bytes on a GET with a length' => [fn(): Request => new Request('GET', 'https://a.example/', ['Content-Length' => '5'], new UnsizedStream('hello', 0)), FramingKind::Length, 5, "\r\nContent-Length: 5\r\n"],
    'foreign body reporting a negative size' => [fn(): Request => new Request('POST', 'https://a.example/', [], new UnsizedStream('hello', -1)), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
    'empty foreign body reporting a negative size' => [fn(): Request => new Request('PUT', 'https://a.example/', [], new UnsizedStream('', -1)), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
    'foreign body reporting a negative size on a GET' => [fn(): Request => new Request('GET', 'https://a.example/', [], new UnsizedStream('', -1)), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
    'seekable foreign body reporting its size' => [fn(): Request => new Request('POST', 'https://a.example/', [], new UnsizedStream('hello', 5)), FramingKind::Length, 5, "\r\nContent-Length: 5\r\n"],
    'caller chunked' => [fn(): Request => new Request('PUT', 'https://a.example/', ['Transfer-Encoding' => 'chunked'], 'hello'), FramingKind::Chunked, 0, "\r\nTransfer-Encoding: chunked\r\n"],
]);

it('writes chunks', function (): void {
    expect(RequestWriter::chunk('abc'))->toBe("3\r\nabc\r\n")
        ->and(RequestWriter::chunk(str_repeat('x', 255)))->toStartWith("ff\r\n")
        ->and(RequestWriter::chunk(''))->toBe('')
        ->and(RequestWriter::lastChunk())->toBe("0\r\n\r\n");
});

it('names framings', function (): void {
    expect(Framing::none()->kind)->toBe(FramingKind::None)
        ->and(Framing::chunked()->kind)->toBe(FramingKind::Chunked)
        ->and(Framing::untilClose()->kind)->toBe(FramingKind::UntilClose)
        ->and(Framing::length(7)->length)->toBe(7);
});

it('sends a path that starts with an empty segment as written', function (RequestInterface $request, string $line): void {
    expect(RequestWriter::head($request, false))->toStartWith($line);
})->with([
    'empty first segment' => [new Request('GET', 'https://bucket.example//report.csv'), "GET //report.csv HTTP/1.1\r\n"],
    'with a query' => [new Request('GET', 'https://bucket.example//a//b?x=1#f'), "GET //a//b?x=1 HTTP/1.1\r\n"],
    'with a port and credentials' => [new Request('GET', 'http://u:p@bucket.example:8080///x'), "GET ///x HTTP/1.1\r\n"],
    'an ordinary path' => [new Request('GET', 'https://bucket.example/a//b'), "GET /a//b HTTP/1.1\r\n"],
    'a target the caller set' => [new Request('GET', 'https://bucket.example//report.csv')->withRequestTarget('/other'), "GET /other HTTP/1.1\r\n"],
    'an asterisk' => [new Request('OPTIONS', 'https://bucket.example//x')->withRequestTarget('*'), "OPTIONS * HTTP/1.1\r\n"],
    'a URI without authority' => [new Request('GET', new Uri()->withPath('//x')), "GET /x HTTP/1.1\r\n"],
]);
