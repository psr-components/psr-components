<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidParsedBody;
use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\UploadedFile;
use PsrComponents\Http\Message\Uri;

it('keeps what it was built with', function (): void {
    $request = new ServerRequest('POST', 'http://h/p', ['Accept' => 'x'], 'body', '2', ['SERVER_NAME' => 'h']);

    expect($request->getServerParams())->toBe(['SERVER_NAME' => 'h'])
        ->and($request->getHeaders())->toBe(['Host' => ['h'], 'Accept' => ['x']])
        ->and((string) $request->getBody())->toBe('body')
        ->and($request->getProtocolVersion())->toBe('2')
        ->and($request->getMethod())->toBe('POST')
        ->and($request->getRequestTarget())->toBe('/p')
        ->and($request->getCookieParams())->toBe([])
        ->and($request->getQueryParams())->toBe([])
        ->and($request->getUploadedFiles())->toBe([])
        ->and($request->getParsedBody())->toBeNull()
        ->and($request->getAttributes())->toBe([]);
});

it('takes headers third, as Request does', function (): void {
    $request = new ServerRequest('GET', new Uri('https://x.test/'), ['Accept' => 'text/html']);

    expect($request->getHeaderLine('Accept'))->toBe('text/html')
        ->and($request->getServerParams())->toBe([]);
});

it('changes parameters without touching the original', function (): void {
    $request = new ServerRequest('GET', '/');
    $file = new UploadedFile(new Stream('x'), 1);
    $changed = $request->withCookieParams(['c' => '1'])->withQueryParams(['q' => '2'])->withParsedBody(['p' => '3'])
        ->withUploadedFiles(['docs' => [$file]])->withAttribute('a', 4)->withAttribute('b', 5)->withoutAttribute('b');

    expect($changed->getCookieParams())->toBe(['c' => '1'])
        ->and($changed->getQueryParams())->toBe(['q' => '2'])
        ->and($changed->getParsedBody())->toBe(['p' => '3'])
        ->and($changed->getUploadedFiles())->toBe(['docs' => [$file]])
        ->and($changed->getAttributes())->toBe(['a' => 4])
        ->and($changed->getAttribute('a'))->toBe(4)
        ->and($changed->getAttribute('missing', 'default'))->toBe('default')
        ->and($request->getAttributes())->toBe([])
        ->and($request->getParsedBody())->toBeNull();
});

it('rejects a parsed body that is not null, an array or an object', function (): void {
    expect(fn() => new ServerRequest('GET', '/')->withParsedBody(42))->toThrow(InvalidParsedBody::class, 'A parsed body must be null, an array or an object; got int.');

    try {
        (void) new ServerRequest('GET', '/')->withParsedBody('text');
    } catch (InvalidParsedBody $exception) {
        expect($exception->type)->toBe('string');
    }
});

it('rejects uploaded files that are not a tree of UploadedFileInterface', function (): void {
    expect(fn() => new ServerRequest('GET', '/')->withUploadedFiles(['x' => 'not a file']))->toThrow(InvalidUploadedFile::class, 'Uploaded files must be a tree of UploadedFileInterface; got string at "x".')
        ->and(fn() => new ServerRequest('GET', '/')->withUploadedFiles(['a' => ['b' => 1]]))->toThrow(InvalidUploadedFile::class, 'Uploaded files must be a tree of UploadedFileInterface; got int at "a.b".');
});

it('keeps numeric attribute names', function (): void {
    $request = new ServerRequest('GET', '/')->withAttribute('5', 'x')->withAttribute('y', 'z')->withAttribute('1', 'a')->withAttribute('1', 'b');

    expect($request->getAttribute('5'))->toBe('x')
        ->and($request->getAttribute('1'))->toBe('b')
        ->and($request->getAttributes())->toBe([5 => 'x', 'y' => 'z', 1 => 'b']);
});
