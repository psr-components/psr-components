<?php

declare(strict_types=1);

use Psr\Http\Message\RequestInterface;
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Tests\Fixtures\UnsizedStream;
use PsrComponents\Http\Client\Tests\Support\Reply;
use PsrComponents\Http\Client\Tests\Support\TestServer;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Stream;

afterEach(fn() => TestServer::stopAll());

function okReply(string $body = 'hello', string $extra = ''): Reply
{
    return Reply::with("HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n{$extra}\r\n{$body}");
}

function bodyOf(string $raw): string
{
    return substr($raw, strpos($raw, "\r\n\r\n") + 4);
}

it('sends a request and returns the response', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 201 Created\r\nContent-Type: text/plain\r\nX-Trace: a\r\nContent-Length: 5\r\n\r\nhello")]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri('/users?page=2')));

    expect($response->getStatusCode())->toBe(201)
        ->and($response->getReasonPhrase())->toBe('Created')
        ->and($response->getProtocolVersion())->toBe('1.1')
        ->and($response->getHeaderLine('content-type'))->toBe('text/plain')
        ->and((string) $response->getBody())->toBe('hello')
        ->and($server->received())->toBe(["GET /users?page=2 HTTP/1.1\r\nHost: 127.0.0.1:{$server->port()}\r\nUser-Agent: psr-components/http-client\r\n" . (extension_loaded('zlib') ? "Accept-Encoding: gzip, deflate\r\n" : '') . "\r\n"]);
});

it('keeps a field name that only looks like a number, in the request and in the response', function (string $name): void {
    $server = TestServer::start([[okReply('hello', "{$name}: x\r\n")]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri(), [$name => 'sent']));

    expect($response->getHeader($name))->toBe(['x'])
        ->and((string) $response->getBody())->toBe('hello')
        ->and($server->received()[0])->toContain("\r\n{$name}: sent\r\n");
})->with(['007', '-1', '+1', '9223372036854775808']);

it('keeps a field name made of digits, in the request and in the response', function (): void {
    $server = TestServer::start([[okReply('hello', "123: x\r\n0: y\r\n")]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri(), ['123' => 'sent']));

    expect($response->getHeader('123'))->toBe(['x'])
        ->and($response->getHeader('0'))->toBe(['y'])
        ->and(array_keys($response->getHeaders()))->toBe(['Content-Length', 123, 0])
        ->and($server->received()[0])->toContain("\r\n123: sent\r\n");
});

it('returns error statuses instead of throwing', function (int $status): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 {$status} Nope\r\nContent-Length: 4\r\n\r\nnope")]]);

    expect(new Client()->sendRequest(new Request('GET', $server->uri()))->getStatusCode())->toBe($status);
})->with([400, 404, 500, 503]);

it('reads no body where none can follow', function (string $method, string $head): void {
    $server = TestServer::start([[Reply::with($head), Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n")]]);
    $client = new Client(timeout: 2);
    $response = $client->sendRequest(new Request($method, $server->uri()));

    expect((string) $response->getBody())->toBe('');
})->with([
    'HEAD' => ['HEAD', "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\n"],
    '204' => ['GET', "HTTP/1.1 204 No Content\r\nContent-Length: 5\r\n\r\n"],
    '304' => ['GET', "HTTP/1.1 304 Not Modified\r\nContent-Length: 5\r\n\r\n"],
]);

it('reads every body framing', function (string $bytes, string $body): void {
    $server = TestServer::start([[Reply::with($bytes)]]);

    expect((string) new Client()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe($body);
})->with([
    'length' => ["HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhello", 'hello'],
    'chunked' => ["HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n6\r\n world\r\n0\r\n\r\n", 'hello world'],
]);

it('reads a response written one byte at a time', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhello\r\n0\r\n\r\n")->slowly(1)]]);

    expect((string) new Client()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('hello');
});

it('reads to the end when the server closes after a body without length', function (int $bytesPerWrite): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\n\r\nto the end")->slowly($bytesPerWrite, 2_000)->thenClose()]]);

    expect((string) new Client()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('to the end');
})->with(['at once' => 0, 'in pieces' => 5]);

it('ignores bytes after the body', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nokEXTRA")]]);

    expect((string) new Client()->sendRequest(new Request('GET', $server->uri()))->getBody())->toBe('ok');
});

it('skips interim responses', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 103 Early Hints\r\nLink: </a.css>\r\n\r\nHTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok")]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri()));

    expect($response->getStatusCode())->toBe(200)
        ->and($response->hasHeader('Link'))->toBeFalse()
        ->and((string) $response->getBody())->toBe('ok');
});

it('sends the body after 100 Continue', function (): void {
    $server = TestServer::start([[okReply()->continueFirst()]]);
    $response = new Client()->sendRequest(new Request('PUT', $server->uri(), ['Expect' => '100-continue'], 'payload'));

    expect($response->getStatusCode())->toBe(200)
        ->and(bodyOf($server->received()[0]))->toBe('payload');
});

it('does not send the body when the server answers before continuing', function (): void {
    $server = TestServer::start([[Reply::afterHead("HTTP/1.1 417 Expectation Failed\r\nContent-Length: 0\r\n\r\n")]]);
    $response = new Client()->sendRequest(new Request('PUT', $server->uri(), ['Expect' => '100-continue'], 'payload'));

    expect($response->getStatusCode())->toBe(417)
        ->and(bodyOf($server->received()[0]))->toBe('');
});

it('sends the body after a second when the server says nothing', function (): void {
    $server = TestServer::start([[okReply()]]);
    $started = hrtime(true);
    $response = new Client()->sendRequest(new Request('PUT', $server->uri(), ['Expect' => '100-continue'], 'payload'));
    $elapsed = (hrtime(true) - $started) / 1e9;

    expect($response->getStatusCode())->toBe(200)
        ->and(bodyOf($server->received()[0]))->toBe('payload')
        ->and($elapsed)->toBeGreaterThan(0.9)->toBeLessThan(3.0);
});

it('sends bodies whole and leaves the request untouched', function (Closure $make, string $framing): void {
    $server = TestServer::start([[okReply()]]);
    $made = $make();
    $request = $made->withUri(new \PsrComponents\Http\Message\Uri($server->uri()));
    $headers = $request->getHeaders();
    $position = $request->getBody()->tell();
    new Client()->sendRequest($request);
    $raw = $server->received()[0];

    expect($raw)->toContain($framing)
        ->and($request->getHeaders())->toBe($headers)
        ->and($request->getBody()->tell())->toBe($request->getBody()->isSeekable() ? $position : 7);

    if (str_starts_with($framing, 'Content-Length')) {
        expect(bodyOf($raw))->toBe('payload');
    } else {
        expect(bodyOf($raw))->toBe("7\r\npayload\r\n0\r\n\r\n");
    }
})->with([
    'seekable, already read' => [function (): RequestInterface {
        $body = new Stream('payload');
        $body->getContents();

        return new Request('POST', 'http://placeholder/', [], $body);
    }, 'Content-Length'],
    'not seekable' => [fn(): RequestInterface => new Request('POST', 'http://placeholder/', [], new UnsizedStream('payload')), 'Transfer-Encoding: chunked'],
    'a pipe' => [fn(): RequestInterface => new Request('POST', 'http://placeholder/', [], new Stream(popen('printf payload', 'r'))), 'Transfer-Encoding: chunked'],
    'a foreign pipe reporting no bytes' => [fn(): RequestInterface => new Request('POST', 'http://placeholder/', [], new UnsizedStream('payload', 0)), 'Transfer-Encoding: chunked'],
    'a foreign body reporting a negative size' => [fn(): RequestInterface => new Request('POST', 'http://placeholder/', [], new UnsizedStream('payload', -1)), 'Transfer-Encoding: chunked'],
    'a foreign pipe reporting no bytes, with a length' => [fn(): RequestInterface => new Request('POST', 'http://placeholder/', ['Content-Length' => '7'], new UnsizedStream('payload', 0)), 'Content-Length: 7'],
]);

it('sends a foreign pipe reporting no bytes as an empty body on a method without one', function (string $method): void {
    $server = TestServer::start([[okReply()]]);
    new Client()->sendRequest(new Request($method, $server->uri('/x'), [], new UnsizedStream('payload', 0)));
    $raw = $server->received()[0];

    expect(strtok($raw, "\r"))->toBe("{$method} /x HTTP/1.1")
        ->and($raw)->not->toContain('Transfer-Encoding')->not->toContain('Content-Length')
        ->and(bodyOf($raw))->toBe('');
})->with(['GET', 'HEAD', 'OPTIONS', 'TRACE']);

it('sends a path that starts with an empty segment as written', function (): void {
    $server = TestServer::start([[okReply()]]);
    new Client()->sendRequest(new Request('GET', $server->uri('//report.csv?x=1')));

    expect($server->received()[0])->toStartWith("GET //report.csv?x=1 HTTP/1.1\r\n");
});

it('keeps large binary bodies intact in both directions', function (bool $chunked): void {
    $payload = str_repeat("\r\n\r\n\0" . random_bytes(1_019), 3_072);
    $response = $chunked
        ? "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n" . implode('', array_map(static fn(string $piece): string => dechex(strlen($piece)) . "\r\n{$piece}\r\n", str_split($payload, 100_000))) . "0\r\n\r\n"
        : "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($payload) . "\r\n\r\n" . $payload;
    $server = TestServer::start([[Reply::with($response)]]);
    $body = $chunked ? new UnsizedStream($payload) : new Stream($payload);
    $received = new Client()->sendRequest(new Request('POST', $server->uri(), [], $body))->getBody();
    $sent = bodyOf($server->received()[0]);

    expect($received->tell())->toBe(0)
        ->and($received->isSeekable())->toBeTrue()
        ->and(sha1((string) $received))->toBe(sha1($payload))
        ->and($sent)->toContain($chunked ? '' : "\r\n\r\n\0");

    if (!$chunked) {
        expect(sha1($sent))->toBe(sha1($payload));
    } else {
        $decoder = new \PsrComponents\Http\Client\Internal\Http1\ChunkedDecoder();

        expect(sha1($decoder->feed($sent)))->toBe(sha1($payload))->and($decoder->done())->toBeTrue();
    }
})->with(['length' => false, 'chunked' => true]);

it('keeps repeated and unusual response headers', function (): void {
    $server = TestServer::start([[Reply::with("HTTP/1.1 200 OK\r\nSet-Cookie: a=1\r\nset-cookie: b=2\r\nX-Name: caf\xe9\r\nContent-Length: 0\r\n\r\n")]]);
    $response = new Client()->sendRequest(new Request('GET', $server->uri()));

    expect($response->getHeader('SET-COOKIE'))->toBe(['a=1', 'b=2'])
        ->and(array_keys($response->getHeaders()))->toContain('Set-Cookie')
        ->and($response->getHeaderLine('x-name'))->toBe("caf\xe9");
});
