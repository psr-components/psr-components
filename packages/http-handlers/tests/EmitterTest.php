<?php

declare(strict_types=1);

require_once __DIR__ . '/Sapi.php';

use PsrComponents\Http\Handlers\Emitter;
use PsrComponents\Http\Handlers\Exceptions\HeadersAlreadySent;
use PsrComponents\Http\Handlers\Exceptions\InvalidChunkSize;
use PsrComponents\Http\Handlers\Exceptions\InvalidResponse;
use PsrComponents\Http\Handlers\Tests\Fixtures\OneWayStream;
use PsrComponents\Http\Handlers\Tests\Fixtures\Sapi;
use PsrComponents\Http\Message\Response;

beforeEach(fn() => Sapi::reset());

function emitted(Psr\Http\Message\ResponseInterface $response, ?Emitter $emitter = null): string
{
    ob_start();

    try {
        ($emitter ?? new Emitter())->emit($response);
    } finally {
        $output = (string) ob_get_clean();
    }

    return $output;
}

it('sends headers in order and the status line last', function (): void {
    emitted(new Response(201, ['Content-Type' => 'application/json', 'X-Trace' => ['a', 'b'], 'Set-Cookie' => ['one=1', 'two=2']], '{}'));

    expect(Sapi::of('header'))->toBe([
        ['header', 'Content-Type: application/json', true, 0],
        ['header', 'X-Trace: a', true, 0],
        ['header', 'X-Trace: b', false, 0],
        ['header', 'Set-Cookie: one=1', false, 0],
        ['header', 'Set-Cookie: two=2', false, 0],
        ['header', 'HTTP/1.1 201 Created', true, 201],
    ]);
});

it('omits an empty reason phrase', function (): void {
    emitted(new Response(299)->withProtocolVersion('1.0'));

    expect(Sapi::of('header'))->toBe([['header', 'HTTP/1.0 299', true, 299]]);
});

it('sends an HTTP/1.1 status line for HTTP/2 and later', function (string $version): void {
    emitted(new Response(200)->withProtocolVersion($version));

    expect(Sapi::of('header'))->toBe([['header', 'HTTP/1.1 200 OK', true, 200]]);
})->with(['2', '3']);

it('refuses a header PHP would not send, before sending anything', function (string $name, string $value): void {
    $response = $this->createStub(Psr\Http\Message\ResponseInterface::class);
    $response->method('getHeaders')->willReturn(['X-Fine' => ['yes'], $name => [$value]]);
    $response->method('getStatusCode')->willReturn(200);

    try {
        emitted($response);
        $this->fail('Expected InvalidResponse.');
    } catch (InvalidResponse $exception) {
        expect($exception->response)->toBe($response)
            ->and($exception->getMessage())->toContain('Nothing was sent')
            ->and($exception->reason)->toContain('header')
            ->and(Sapi::$calls)->toBe([]);
    }
})->with([
    'line feed in a value' => ['X-Evil', "a\nSet-Cookie: x=1"],
    'carriage return in a value' => ['X-Evil', "a\rb"],
    'NUL in a value' => ['X-Evil', "a\0b"],
    'line feed in a name' => ["X-Evil\nX-More", 'a'],
    'colon in a name' => ['Set-Cookie: a=b; X', 'value'],
    'space in a name' => ['X Evil', 'a'],
    'empty name' => ['', 'a'],
]);

it('names the header whose name is not a token', function (): void {
    $response = $this->createStub(Psr\Http\Message\ResponseInterface::class);
    $response->method('getHeaders')->willReturn(['Set-Cookie: a=b; X' => ['value']]);
    $response->method('getStatusCode')->willReturn(200);

    expect(fn() => emitted($response))->toThrow(InvalidResponse::class, 'the header name "Set-Cookie: a=b; X" is not a token')
        ->and(Sapi::$calls)->toBe([]);
});

it('refuses a Status header, which CGI and FPM read as the status, before sending anything', function (string $name): void {
    $response = new Response(200, ['X-Fine' => 'yes', $name => '302 Found', 'Location' => 'https://elsewhere.example/']);

    try {
        emitted($response);
        $this->fail('Expected InvalidResponse.');
    } catch (InvalidResponse $exception) {
        expect($exception->response)->toBe($response)
            ->and($exception->reason)->toContain(sprintf('the %s header', $name))
            ->and($exception->getMessage())->toContain('Nothing was sent')
            ->and(Sapi::$calls)->toBe([]);
    }
})->with(['Status', 'status', 'STATUS']);

it('refuses a reason phrase PHP would not send, before sending anything', function (string $reason): void {
    $response = $this->createStub(Psr\Http\Message\ResponseInterface::class);
    $response->method('getHeaders')->willReturn(['X-Fine' => ['yes']]);
    $response->method('getStatusCode')->willReturn(403);
    $response->method('getReasonPhrase')->willReturn($reason);

    try {
        emitted($response);
        $this->fail('Expected InvalidResponse.');
    } catch (InvalidResponse $exception) {
        expect($exception->response)->toBe($response)
            ->and($exception->getMessage())->toContain('the reason phrase "' . addcslashes($reason, "\0..\37\177") . '" holds a control character')
            ->and(Sapi::$calls)->toBe([]);
    }
})->with([
    'line feed' => ["Forbidden\r\nX-Evil: 1"],
    'NUL' => ["Forbidden\0"],
    'DEL' => ["Forbidden\x7F"],
    'escape' => ["\e[31mForbidden"],
]);

it('sends a header value another library returns as an int', function (): void {
    $response = $this->createStub(Psr\Http\Message\ResponseInterface::class);
    $response->method('getHeaders')->willReturn(['X-Count' => [3]]);
    $response->method('getStatusCode')->willReturn(204);
    $response->method('getProtocolVersion')->willReturn('1.1');
    $response->method('getReasonPhrase')->willReturn('No Content');
    emitted($response);

    expect(Sapi::of('header'))->toBe([
        ['header', 'X-Count: 3', true, 0],
        ['header', 'HTTP/1.1 204 No Content', true, 204],
    ]);
});

it('sends a reason phrase with tabs and non-ASCII bytes', function (): void {
    $response = $this->createStub(Psr\Http\Message\ResponseInterface::class);
    $response->method('getHeaders')->willReturn([]);
    $response->method('getStatusCode')->willReturn(204);
    $response->method('getProtocolVersion')->willReturn('1.1');
    $response->method('getReasonPhrase')->willReturn("Kein\tInhalt \xC3\xBC");
    emitted($response);

    expect(Sapi::of('header'))->toBe([['header', "HTTP/1.1 204 Kein\tInhalt \xC3\xBC", true, 204]]);
});

it('refuses a body it cannot read, before sending anything', function (): void {
    $stream = new OneWayStream('x');
    $stream->readable = false;

    expect(fn() => emitted(new Response(200, body: $stream)))->toThrow(InvalidResponse::class, 'body is not readable')
        ->and(Sapi::$calls)->toBe([]);
});

it('sends a 204 even when its body is unreadable', function (): void {
    $stream = new OneWayStream('');
    $stream->readable = false;
    emitted(new Response(204, body: $stream));

    expect(Sapi::of('header'))->toBe([['header', 'HTTP/1.1 204 No Content', true, 204]]);
});

it('sends no body for 1xx, 204 and 304', function (int $status): void {
    expect(emitted(new Response($status, body: 'ignored')))->toBe('')
        ->and(Sapi::of('flush'))->toBe([]);
})->with([103, 204, 304]);

it('streams the body in chunks and rewinds a seekable stream', function (): void {
    $body = str_repeat('a', 8192) . str_repeat('b', 8192) . str_repeat('c', 4096);
    $response = new Response(200, body: $body);
    $response->getBody()->getContents();

    expect(emitted($response))->toBe($body)
        ->and(array_map(static fn(array $call): int => strlen((string) $call[1]), Sapi::of('flush')))->toBe([8192, 16384, 20480]);
});

it('honours the chunk size', function (): void {
    expect(emitted(new Response(200, body: 'abcdefg'), new Emitter(3)))->toBe('abcdefg')
        ->and(count(Sapi::of('flush')))->toBe(3);
});

it('streams a non-seekable body from its current position', function (): void {
    $stream = new OneWayStream('skip-keep');
    $stream->read(5);

    expect(emitted(new Response(body: $stream)))->toBe('keep');
});

it('throws HeadersAlreadySent when headers were sent', function (): void {
    Sapi::$sentFile = '/app/public/index.php';
    Sapi::$sentLine = 12;

    try {
        emitted(new Response());
        $this->fail('Expected HeadersAlreadySent.');
    } catch (HeadersAlreadySent $exception) {
        expect($exception->outputFile)->toBe('/app/public/index.php')
            ->and($exception->outputLine)->toBe(12)
            ->and($exception->getMessage())->toContain('/app/public/index.php:12')
            ->and(Sapi::$calls)->toBe([]);
    }
});

it('throws when an output buffer holds content', function (): void {
    Sapi::$buffers = [Sapi::buffer('default output handler', 0), Sapi::buffer('default output handler', 17)];

    try {
        emitted(new Response(body: 'x'));
        $this->fail('Expected HeadersAlreadySent.');
    } catch (HeadersAlreadySent $exception) {
        expect($exception->outputFile)->toBeNull()
            ->and($exception->outputLine)->toBeNull()
            ->and($exception->getMessage())->toContain('17 bytes')
            ->and(Sapi::$calls)->toBe([]);
    }
});

it('closes empty plain buffers before the body and keeps the rest', function (): void {
    Sapi::$buffers = [Sapi::buffer('zlib output compression', 0, removable: false), Sapi::buffer('ob_gzhandler', 0), Sapi::buffer('default output handler', 0), Sapi::buffer('default output handler', 0)];

    expect(emitted(new Response(body: 'x')))->toBe('x')
        ->and(Sapi::of('ob_end_clean'))->toBe([['ob_end_clean', 'default output handler'], ['ob_end_clean', 'default output handler']])
        ->and(Sapi::$buffers)->toHaveCount(2);
});

it('keeps buffers when there is no body to send', function (): void {
    Sapi::$buffers = [Sapi::buffer('default output handler', 0)];
    emitted(new Response(204));

    expect(Sapi::of('ob_end_clean'))->toBe([]);
});

it('rejects a non-positive chunk size', function (int $size): void {
    expect(fn() => new Emitter($size))->toThrow(InvalidChunkSize::class, (string) $size);
})->with([0, -1]);

it('keeps reading when a stream has nothing available yet', function (): void {
    $stream = new OneWayStream('late');
    $stream->stalls = 2;

    expect(emitted(new Response(body: $stream)))->toBe('late')
        ->and(Sapi::of('flush'))->toHaveCount(1);
});

it('stops when a stream times out before its end', function (): void {
    $stream = new OneWayStream('never');
    $stream->stalls = PHP_INT_MAX;
    $stream->timedOut = true;

    expect(emitted(new Response(body: $stream)))->toBe('')
        ->and($stream->reads)->toBe(1);
});
