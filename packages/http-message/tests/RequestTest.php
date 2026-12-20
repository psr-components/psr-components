<?php

declare(strict_types=1);

use Psr\Http\Message\MessageInterface;
use PsrComponents\Http\Message\Exceptions\InvalidHeader;
use PsrComponents\Http\Message\Exceptions\InvalidMethod;
use PsrComponents\Http\Message\Exceptions\InvalidProtocolVersion;
use PsrComponents\Http\Message\Exceptions\InvalidRequestTarget;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\Tests\Fixtures\ForeignUri;
use PsrComponents\Http\Message\Uri;

it('puts Host first, with a non-default port', function (): void {
    $request = new Request('GET', 'http://example.com:8080/x', ['Accept' => 'text/html']);

    expect(array_keys($request->getHeaders()))->toBe(['Host', 'Accept'])
        ->and($request->getHeaderLine('Host'))->toBe('example.com:8080');
});

it('takes Host from the URI only when the URI has a host', function (string $class): void {
    expect(new $class('GET', 'https://Example.COM:8443/a')->getHeaders())->toBe(['Host' => ['example.com:8443']])
        ->and(new $class('GET', 'https://example.com:443/a')->getHeaders())->toBe(['Host' => ['example.com']])
        ->and(new $class('GET', '/a')->getHeaders())->toBe([])
        ->and(new $class('GET', '/a')->hasHeader('Host'))->toBeFalse()
        ->and(new $class('GET', 'http://h/')->getHeaderLine('host'))->toBe('h');
})->with([Request::class, ServerRequest::class]);

it('validates the Host a URI from another library gives', function (string $class): void {
    expect(new $class('GET', new ForeignUri(' h.test ', 8080))->getHeaders())->toBe(['Host' => ['h.test :8080']])
        ->and(new $class('GET', new ForeignUri(' h.test '))->getHeaders())->toBe(['Host' => ['h.test']])
        ->and(new $class('GET', new ForeignUri(''))->getHeaders())->toBe([])
        ->and(fn() => new $class('GET', new ForeignUri("evil\r\nX-Injected: y")))->toThrow(InvalidHeader::class)
        ->and(fn() => new $class('GET', new ForeignUri("evil\0")))->toThrow(InvalidHeader::class)
        ->and(fn() => new $class('GET', new ForeignUri("evil\r\nX-Injected: y"), ['Accept' => 'text/html']))->toThrow(InvalidHeader::class);
})->with([Request::class, ServerRequest::class]);

it('accepts any token as a method, case-sensitively', function (string $class): void {
    expect(new $class('PROPFIND', '/')->getMethod())->toBe('PROPFIND')
        ->and(new $class('get', '/')->getMethod())->toBe('get')
        ->and(new $class('PATCH', '/')->getMethod())->toBe('PATCH')
        ->and(fn() => new $class('GE T', '/'))->toThrow(InvalidMethod::class, '"GE T" is not a valid HTTP method; use a token such as GET or POST.')
        ->and(fn() => new $class('', '/'))->toThrow(InvalidMethod::class);
})->with([Request::class, ServerRequest::class]);

it('validates the protocol version of every kind of request', function (string $class): void {
    expect(new $class('GET', '/', [], '', '2')->getProtocolVersion())->toBe('2')
        ->and(new $class('GET', '/', [], '', '1.0')->getProtocolVersion())->toBe('1.0')
        ->and(new $class('GET', '/')->getProtocolVersion())->toBe('1.1')
        ->and(fn() => new $class('GET', '/', [], '', 'x'))->toThrow(InvalidProtocolVersion::class, '"x" is not a valid HTTP protocol version; use a version such as "1.1" or "2".');
})->with([Request::class, ServerRequest::class]);

it('keeps a Host header it was given', function (): void {
    expect(new Request('GET', 'http://example.com/', ['host' => 'other.test'])->getHeaders())->toBe(['host' => ['other.test']]);
});

it('follows the PSR-7 Host rules in withUri()', function (): void {
    $request = new Request('GET', 'http://example.com/');

    expect($request->withUri(new Uri('http://other.test'), true)->getHeaderLine('Host'))->toBe('example.com')
        ->and($request->withUri(new Uri('http://other.test:81'))->getHeaderLine('Host'))->toBe('other.test:81')
        ->and($request->withUri(new Uri('/path'))->getHeaderLine('Host'))->toBe('example.com')
        ->and(new Request('GET', '/')->withUri(new Uri('http://new.test'), true)->getHeaderLine('Host'))->toBe('new.test');
});

it('builds the request target from the URI', function (): void {
    expect(new Request('GET', 'http://h/a?b=1')->getRequestTarget())->toBe('/a?b=1')
        ->and(new Request('GET', 'http://h')->getRequestTarget())->toBe('/')
        ->and(new Request('OPTIONS', '/')->withRequestTarget('*')->getRequestTarget())->toBe('*');
});

it('rejects a request target with whitespace', function (): void {
    expect(fn() => new Request('GET', '/')->withRequestTarget('/a b'))->toThrow(InvalidRequestTarget::class, 'A request target must be visible ASCII with no whitespace; got "/a b".');

    try {
        (void) new Request('GET', '/')->withRequestTarget("/\r\n");
    } catch (InvalidRequestTarget $exception) {
        expect($exception->target)->toBe("/\r\n")->and($exception->getMessage())->toBe('A request target must be visible ASCII with no whitespace; got "/\r\n".');
    }
});

it('rejects control and non-ASCII bytes in a request target', function (string $target): void {
    expect(fn() => new Request('GET', '/')->withRequestTarget($target))->toThrow(InvalidRequestTarget::class);
})->with(['NUL' => ["/a\0b"], 'DEL' => ["/a\x7Fb"], 'non-ASCII' => ["/caf\xC3\xA9"], 'empty' => ['']]);

it('validates the method', function (): void {
    expect(fn() => new Request('GET /', '/'))->toThrow(InvalidMethod::class, '"GET /" is not a valid HTTP method; use a token such as GET or POST.')
        ->and(fn() => new Request('GET', '/')->withMethod(''))->toThrow(InvalidMethod::class);

    try {
        new Request("GET\n", '/');
    } catch (InvalidMethod $exception) {
        expect($exception->method)->toBe("GET\n");
    }
});

it('validates the protocol version', function (): void {
    expect(fn() => new Request('GET', '/', [], '', '1.1.1'))->toThrow(InvalidProtocolVersion::class, '"1.1.1" is not a valid HTTP protocol version; use a version such as "1.1" or "2".')
        ->and(new Request('GET', '/', [], '', '2')->getProtocolVersion())->toBe('2');

    try {
        (void) new Request('GET', '/')->withProtocolVersion('x');
    } catch (InvalidProtocolVersion $exception) {
        expect($exception->version)->toBe('x');
    }
});

it('wraps a string body in a Stream and accepts a stream', function (): void {
    $stream = new Stream('given');

    expect((string) new Request('POST', '/', [], 'payload')->getBody())->toBe('payload')
        ->and(new Request('POST', '/', [], $stream)->getBody())->toBe($stream)
        ->and(new Request('POST', '/')->withBody($stream)->getBody())->toBe($stream);
});

it('never changes the original', function (): void {
    $request = new Request('GET', 'http://h/', ['A' => 'b']);
    (void) $request->withMethod('POST')->withHeader('C', 'd')->withoutHeader('A')->withRequestTarget('*')->withUri(new Uri('http://x/'))->withProtocolVersion('2')->withBody(new Stream('x'));

    expect($request->getMethod())->toBe('GET')
        ->and($request->getHeaders())->toBe(['Host' => ['h'], 'A' => ['b']])
        ->and($request->getRequestTarget())->toBe('/')
        ->and((string) $request->getUri())->toBe('http://h/')
        ->and($request->getProtocolVersion())->toBe('1.1')
        ->and((string) $request->getBody())->toBe('');
});

it('creates an empty body on first read, so copies made before then get their own', function (MessageInterface $message): void {
    $before = $message->withHeader('X', 'y');
    $body = $message->getBody();
    $after = $message->withHeader('X', 'z');
    $body->write('a');

    expect($message->getBody())->toBe($body)
        ->and($after->getBody())->toBe($body)
        ->and((string) $before->getBody())->toBe('')
        ->and($before->getBody())->not->toBe($body);
})->with([
    'request' => fn(): MessageInterface => new Request('GET', '/'),
    'response' => fn(): MessageInterface => new Response(),
    'server request' => fn(): MessageInterface => new ServerRequest('GET', '/'),
]);

it('replaces an empty Host header even when asked to preserve the host', function (): void {
    $request = new Request('GET', '/', ['Host' => ''])->withUri(new Uri('http://b.example:8080/x'), true);

    expect($request->getHeaderLine('Host'))->toBe('b.example:8080')
        ->and($request->getHeaders())->toBe(['Host' => ['b.example:8080']]);
});

it('survives serialization and checks what it unserializes', function (): void {
    $request = new Request('PATCH', 'https://example.com:8443/a?b=1', ['X-A' => ['a', 'b']], 'body', '2')->withRequestTarget('/target');
    $copy = unserialize(serialize($request));
    $tampered = static fn(string $from, string $to): string => str_replace(sprintf('s:%d:"%s"', strlen($from), $from), sprintf('s:%d:"%s"', strlen($to), $to), serialize($request));

    expect($copy)->toEqual($request)
        ->and($copy->getHeaders())->toBe($request->getHeaders())
        ->and($copy->getRequestTarget())->toBe('/target')
        ->and((string) $copy->getUri())->toBe('https://example.com:8443/a?b=1')
        ->and((string) $copy->getBody())->toBe('body')
        ->and(unserialize(serialize(new Request('GET', '/x')))->getRequestTarget())->toBe('/x')
        ->and(fn(): mixed => unserialize($tampered('b', "\r\nb")))->toThrow(PsrComponents\Http\Message\Exceptions\InvalidHeader::class)
        ->and(fn(): mixed => unserialize($tampered('PATCH', 'PA TCH')))->toThrow(InvalidMethod::class)
        ->and(fn(): mixed => unserialize($tampered('/target', '/tar get')))->toThrow(InvalidRequestTarget::class)
        ->and(fn(): mixed => unserialize($tampered('2', 'two')))->toThrow(InvalidProtocolVersion::class)
        ->and(fn(): mixed => unserialize('O:' . strlen(Request::class) . ':"' . Request::class . '":0:{}'))->toThrow(Error::class, 'Invalid serialization data for PsrComponents\Http\Message\Request object')
        ->and(fn(): mixed => unserialize($tampered('/target', '')))->toThrow(InvalidRequestTarget::class);
});

it('refuses a serialized request whose URI or body is not one', function (): void {
    $serialized = serialize(new Request('GET', 'https://example.com/'));
    $uri = serialize(new Uri('https://example.com/'));

    expect(fn(): mixed => unserialize(str_replace($uri, 's:3:"uri";', $serialized)))->toThrow(Error::class, 'Invalid serialization data')
        ->and(fn(): mixed => unserialize(str_replace('s:4:"body";N;', 's:4:"body";s:1:"x";', $serialized)))->toThrow(Error::class, 'Invalid serialization data');
});
