<?php

declare(strict_types=1);

use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Stream;
use PsrComponents\Http\Message\UploadedFile;

it('ignores X-Forwarded headers when building the URI', function (): void {
    $request = ServerRequest::fromGlobals(server: [
        'HTTP_HOST' => 'example.com',
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'evil.test',
        'HTTP_X_FORWARDED_PORT' => '8443',
        'REQUEST_URI' => '/a?b=1',
    ]);

    expect((string) $request->getUri())->toBe('http://example.com/a?b=1');
});

it('defaults to GET and HTTP/1.1', function (): void {
    $request = ServerRequest::fromGlobals(server: ['SERVER_PROTOCOL' => 'garbage']);

    expect($request->getMethod())->toBe('GET')
        ->and($request->getProtocolVersion())->toBe('1.1')
        ->and(ServerRequest::fromGlobals(server: ['SERVER_PROTOCOL' => 'HTTP/2', 'REQUEST_METHOD' => 'PATCH'])->getProtocolVersion())->toBe('2');
});

it('reads an IPv6 host with a port', function (): void {
    $uri = ServerRequest::fromGlobals(server: ['HTTP_HOST' => '[::1]:8080', 'HTTPS' => 'on'])->getUri();

    expect($uri->getHost())->toBe('[::1]')
        ->and($uri->getPort())->toBe(8080)
        ->and($uri->getScheme())->toBe('https');
});

it('treats HTTPS=off as plain HTTP', function (): void {
    expect(ServerRequest::fromGlobals(server: ['HTTP_HOST' => 'h', 'HTTPS' => 'off'])->getUri()->getScheme())->toBe('http');
});

it('falls back to SERVER_NAME, SERVER_PORT and QUERY_STRING', function (): void {
    $request = ServerRequest::fromGlobals(server: ['SERVER_NAME' => 'internal.test', 'SERVER_PORT' => '8443', 'HTTPS' => 'on', 'QUERY_STRING' => 'x=1']);

    expect((string) $request->getUri())->toBe('https://internal.test:8443?x=1')
        ->and($request->getRequestTarget())->toBe('/?x=1');
});

it('takes only the path and query from an absolute-form request URI', function (): void {
    $uri = ServerRequest::fromGlobals(server: ['HTTP_HOST' => 'h', 'REQUEST_URI' => 'http://other.test/x?y=1'])->getUri();

    expect((string) $uri)->toBe('http://h/x?y=1');
});

it('falls back past a Host header or server name that is not a host', function (array $server, string $uri): void {
    $request = ServerRequest::fromGlobals(server: $server + ['REQUEST_URI' => '/a']);

    expect((string) $request->getUri())->toBe($uri);
})->with([
    'path in Host' => [['HTTP_HOST' => 'good.test/evil'], 'http:/a'],
    'userinfo in Host' => [['HTTP_HOST' => 'evil.test@good.test'], 'http:/a'],
    'port out of range' => [['HTTP_HOST' => 'h:99999', 'SERVER_NAME' => 'example.com', 'SERVER_PORT' => '8080'], 'http://example.com:8080/a'],
    'port not a number' => [['HTTP_HOST' => 'h:port', 'SERVER_NAME' => 'example.com'], 'http://example.com/a'],
    'unclosed IPv6' => [['HTTP_HOST' => '[::1'], 'http:/a'],
    'regex server name' => [['HTTP_HOST' => '[::1', 'SERVER_NAME' => '~^(?<sub>.+)\.example\.com$'], 'http:/a'],
    'server name without Host' => [['SERVER_NAME' => '~^.+$', 'SERVER_PORT' => '80'], 'http:/a'],
    'server port out of range' => [['SERVER_NAME' => 'example.com', 'SERVER_PORT' => '99999'], 'http:/a'],
]);

it('keeps the rejected Host value in the server params', function (): void {
    $request = ServerRequest::fromGlobals(server: ['HTTP_HOST' => 'h:99999']);

    expect($request->getServerParams()['HTTP_HOST'])->toBe('h:99999')
        ->and($request->getUri()->getHost())->toBe('');
});

it('turns HTTP_ variables into headers', function (): void {
    $request = ServerRequest::fromGlobals(server: ['HTTP_ACCEPT_LANGUAGE' => 'en', 'CONTENT_TYPE' => 'text/plain', 'CONTENT_LENGTH' => '3', 'SERVER_NAME' => 'h']);

    expect($request->getHeaders())->toBe(['Host' => ['h'], 'Accept-Language' => ['en'], 'Content-Type' => ['text/plain'], 'Content-Length' => ['3']]);
});

it('parses the body only for form posts', function (string $method, string $type, ?array $expected): void {
    $request = ServerRequest::fromGlobals(server: ['REQUEST_METHOD' => $method, 'CONTENT_TYPE' => $type], body: ['a' => '1']);

    expect($request->getParsedBody())->toBe($expected);
})->with([
    'urlencoded post' => ['POST', 'application/x-www-form-urlencoded; charset=UTF-8', ['a' => '1']],
    'multipart post' => ['POST', 'multipart/form-data; boundary=x', ['a' => '1']],
    'json post' => ['POST', 'application/json', null],
    'form put' => ['PUT', 'application/x-www-form-urlencoded', null],
]);

it('passes query and cookie parameters through', function (): void {
    $request = ServerRequest::fromGlobals(server: [], query: ['q' => '1'], cookies: ['c' => '2']);

    expect($request->getQueryParams())->toBe(['q' => '1'])
        ->and($request->getCookieParams())->toBe(['c' => '2'])
        ->and($request->getServerParams())->toBe([]);
});

it('normalises nested $_FILES into a tree of UploadedFile', function (): void {
    $files = ServerRequest::fromGlobals(server: [], files: [
        'avatar' => ['name' => 'me.png', 'type' => 'image/png', 'tmp_name' => '/tmp/php1', 'error' => UPLOAD_ERR_OK, 'size' => 10, 'full_path' => 'me.png'],
        'docs' => [
            'name' => ['a' => ['b' => 'cv.pdf', 'c' => '']],
            'type' => ['a' => ['b' => 'application/pdf', 'c' => '']],
            'tmp_name' => ['a' => ['b' => '/tmp/php2', 'c' => '']],
            'error' => ['a' => ['b' => UPLOAD_ERR_OK, 'c' => UPLOAD_ERR_NO_FILE]],
            'size' => ['a' => ['b' => 20, 'c' => 0]],
        ],
    ])->getUploadedFiles();

    expect($files['avatar'])->toBeInstanceOf(UploadedFile::class)
        ->and($files['avatar']->getClientFilename())->toBe('me.png')
        ->and($files['avatar']->getSize())->toBe(10)
        ->and($files['docs']['a']['b']->getClientFilename())->toBe('cv.pdf')
        ->and($files['docs']['a']['b']->getClientMediaType())->toBe('application/pdf')
        ->and($files['docs']['a']['b']->getSize())->toBe(20)
        ->and($files['docs']['a']['c']->getError())->toBe(UPLOAD_ERR_NO_FILE);
});

it('reads the superglobals when given nothing', function (): void {
    $saved = [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES];
    $_SERVER = ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'g.test', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
    $_GET = ['q' => 'g'];
    $_POST = ['p' => 'g'];
    $_COOKIE = ['c' => 'g'];
    $_FILES = [];

    try {
        $request = ServerRequest::fromGlobals();
    } finally {
        [$_SERVER, $_GET, $_POST, $_COOKIE, $_FILES] = $saved;
    }

    expect((string) $request->getUri())->toBe('http://g.test')
        ->and($request->getQueryParams())->toBe(['q' => 'g'])
        ->and($request->getParsedBody())->toBe(['p' => 'g'])
        ->and($request->getCookieParams())->toBe(['c' => 'g'])
        ->and($request->getUploadedFiles())->toBe([])
        ->and($request->getBody()->getMetadata('uri'))->toBe('php://input');
});


it('rejects $files entries that are not uploads', function (array $files, string $message): void {
    expect(fn() => ServerRequest::fromGlobals(server: [], files: $files))->toThrow(InvalidUploadedFile::class, $message);
})->with([
    'a string' => [['raw' => 'junk'], 'Uploaded files must be a tree of UploadedFileInterface; got string at "raw".'],
    'nested junk' => [['a' => ['b' => 1]], 'Uploaded files must be a tree of UploadedFileInterface; got int at "a.b".'],
    'no error field' => [['f' => ['tmp_name' => '/tmp/x', 'name' => 'x']], 'An uploaded file entry needs an "error" field, as $_FILES has; pass UPLOAD_ERR_OK for a successful upload.'],
]);

it('accepts UploadedFileInterface instances in $files', function (): void {
    $file = new UploadedFile(new Stream('x'), 1);

    expect(ServerRequest::fromGlobals(server: [], files: ['f' => $file, 'g' => ['h' => $file]])->getUploadedFiles())->toBe(['f' => $file, 'g' => ['h' => $file]]);
});

it('skips a header field it cannot hold instead of failing the request', function (): void {
    $request = ServerRequest::fromGlobals(server: ['HTTP_HOST' => 'example.com', 'HTTP_X_BAD' => "a\x01", 'HTTP_X_DEL' => "a\x7f", 'HTTP_X_EVIL' => "a\r\nEvil: 1", 'HTTP_X_GOOD' => 'fine']);

    expect($request->hasHeader('X-Bad'))->toBeFalse()
        ->and($request->hasHeader('X-Del'))->toBeFalse()
        ->and($request->hasHeader('X-Evil'))->toBeFalse()
        ->and($request->hasHeader('Evil'))->toBeFalse()
        ->and($request->getHeaderLine('X-Good'))->toBe('fine')
        ->and($request->getServerParams()['HTTP_X_BAD'])->toBe("a\x01");
});
