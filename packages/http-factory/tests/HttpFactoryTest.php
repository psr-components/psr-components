<?php

declare(strict_types=1);

use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use PsrComponents\Http\Factory\Exceptions\FileNotOpened;
use PsrComponents\Http\Factory\Exceptions\InvalidFileMode;
use PsrComponents\Http\Factory\Exceptions\InvalidResource;
use PsrComponents\Http\Factory\Exceptions\InvalidUriType;
use PsrComponents\Http\Factory\HttpFactory;
use PsrComponents\Http\Message\Exceptions\InvalidMethod;
use PsrComponents\Http\Message\Exceptions\InvalidReasonPhrase;
use PsrComponents\Http\Message\Exceptions\InvalidStatusCode;
use PsrComponents\Http\Message\Exceptions\InvalidUploadedFile;
use PsrComponents\Http\Message\Exceptions\InvalidUri;
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Http\Message\Stream;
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

it('builds every response afresh, so no two share a body or headers', function (): void {
    $factory = new HttpFactory();
    $first = $factory->createResponse();
    $first->getBody()->write('first');
    $changed = $first->withHeader('X-A', 'b')->withProtocolVersion('2');
    $second = $factory->createResponse(201);

    expect((string) $first->getBody())->toBe('first')
        ->and((string) $second->getBody())->toBe('')
        ->and($second->getBody())->not->toBe($first->getBody())
        ->and($second->getHeaders())->toBe([])
        ->and($second->getProtocolVersion())->toBe('1.1')
        ->and($second->getStatusCode())->toBe(201)
        ->and($second->getReasonPhrase())->toBe('Created')
        ->and($changed->getHeaderLine('X-A'))->toBe('b')
        ->and($factory->createResponse()->getStatusCode())->toBe(200)
        ->and($factory->createResponse()->getReasonPhrase())->toBe('OK');
});

it('fills in or keeps the reason phrase and rejects an invalid status', function (): void {
    $factory = new HttpFactory();

    expect($factory->createResponse(299)->getReasonPhrase())->toBe('')
        ->and($factory->createResponse(404, 'Missing')->getReasonPhrase())->toBe('Missing')
        ->and(fn() => $factory->createResponse(99))->toThrow(InvalidStatusCode::class, '99 is not a valid HTTP status code; use a code from 100 to 599.')
        ->and(fn() => $factory->createResponse(600, 'Custom'))->toThrow(InvalidStatusCode::class, '600 is not a valid HTTP status code; use a code from 100 to 599.')
        ->and(fn() => $factory->createResponse(200, "OK\r\nX: y"))->toThrow(InvalidReasonPhrase::class);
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

function scratchPath(string $name): string
{
    $directory = sys_get_temp_dir() . '/psr-components-http-factory-' . getmypid();

    if (!is_dir($directory)) {
        mkdir($directory);
    }

    $path = "{$directory}/{$name}";

    if (is_file($path)) {
        unlink($path);
    }

    return $path;
}

it('opens a file with any mode PHP accepts', function (string $mode): void {
    $path = scratchPath('mode-' . bin2hex($mode));

    if ($mode[0] !== 'x') {
        file_put_contents($path, 'abc');
    }

    $stream = new HttpFactory()->createStreamFromFile($path, $mode);

    expect($stream)->toBeInstanceOf(Stream::class);
    $stream->close();
})->with(['r', 'rb', 'r+', 'r+b', 'rb+', 'w', 'wb', 'a+', 'x', 'c+', 'rt', 'rbe', 'rn', 'r+n', 'rbn']);

it('rejects a malformed mode', function (string $mode): void {
    $path = scratchPath('invalid-' . bin2hex($mode));

    try {
        new HttpFactory()->createStreamFromFile($path, $mode);
        $this->fail('No exception was thrown.');
    } catch (InvalidFileMode $exception) {
        expect($exception->mode)->toBe($mode)
            ->and($exception->getMessage())->toBe("\"{$mode}\" is not a mode this factory accepts; use r, w, a, x or c, optionally with \"+\" and the flags b, t, e or n.")
            ->and(file_exists($path))->toBeFalse();
    }
})->with(['', 'z', 'rw', 'r++', '+r', 'ww']);

it('fails without a warning when the file cannot be opened', function (Closure $path, string $mode, string $reason): void {
    $filename = $path();

    try {
        new HttpFactory()->createStreamFromFile($filename, $mode);
        $this->fail('No exception was thrown.');
    } catch (FileNotOpened $exception) {
        expect($exception->filename)->toBe($filename)
            ->and($exception->mode)->toBe($mode)
            ->and($exception->getMessage())->toStartWith('Cannot open "' . addcslashes($filename, "\0..\37\177") . "\" with mode \"{$mode}\": ")
            ->and($exception->getMessage())->toContain($reason);
    }
})->with([
    'missing file' => [fn() => scratchPath('missing'), 'r', 'No such file or directory'],
    'empty name' => [fn() => '', 'r', 'the filename is empty'],
    'directory' => [fn() => sys_get_temp_dir(), 'r', 'it is a directory'],
    'missing parent' => [fn() => scratchPath('missing-dir') . '/file', 'w', 'No such file or directory'],
    'null byte' => [fn() => sys_get_temp_dir() . "/a\0b", 'r', 'must not contain any null bytes'],
]);

it('escapes control characters in the file name', function (): void {
    expect(fn() => new HttpFactory()->createStreamFromFile(scratchPath("a\nb")))
        ->toThrow(FileNotOpened::class, 'a\nb');
});

it('takes the size from the stream unless one is given', function (?int $size, int $expected): void {
    $file = new HttpFactory()->createUploadedFile(new Stream('hello'), $size);

    expect($file->getSize())->toBe($expected);
})->with([
    'none' => [null, 5],
    'zero' => [0, 0],
    'larger' => [9, 9],
]);

it('wraps a resource and rejects anything else', function (): void {
    $factory = new HttpFactory();
    $resource = fopen('php://memory', 'r+');

    expect($factory->createStreamFromResource($resource))->toBeInstanceOf(Stream::class)
        ->and(fn() => $factory->createStreamFromResource('x'))->toThrow(InvalidResource::class, 'createStreamFromResource() needs a stream resource; got string. Pass a string to createStream() instead.')
        ->and(fn() => $factory->createStreamFromResource(null))->toThrow(InvalidResource::class, 'got null')
        ->and(fn() => $factory->createStreamFromResource(stream_context_create()))->toThrow(InvalidResource::class, 'got resource (stream-context). Pass a string to createStream() instead.');
});

it('explains a closed resource', function (): void {
    $resource = fopen('php://memory', 'r');
    fclose($resource);

    try {
        new HttpFactory()->createStreamFromResource($resource);
        $this->fail('No exception was thrown.');
    } catch (InvalidResource $exception) {
        expect($exception->type)->toBe('resource (closed)')
            ->and($exception->getMessage())->toBe('createStreamFromResource() got a closed resource; pass it before closing it, or open a new one.');
    }
});

it('lets no warning escape while it checks the path', function (): void {
    set_error_handler(static function (int $level, string $message): never {
        throw new ErrorException($message, 0, $level);
    });

    try {
        expect(fn() => new HttpFactory()->createStreamFromFile('nope://x'))->toThrow(FileNotOpened::class);
    } finally {
        restore_error_handler();
    }
});

it('rejects an unreadable stream for an uploaded file', function (): void {
    $factory = new HttpFactory();
    $stream = $factory->createStreamFromFile(scratchPath('write-only'), 'a');

    expect(fn() => $factory->createUploadedFile($stream))
        ->toThrow(InvalidUploadedFile::class, 'An uploaded file needs a readable stream; open it with a readable mode such as "r" or "r+".');
});

it('reports the first warning PHP gives', function (): void {
    expect(fn() => new HttpFactory()->createStreamFromFile('nope://x'))
        ->toThrow(FileNotOpened::class, 'Cannot open "nope://x" with mode "r": Unable to find the wrapper "nope" - did you forget to enable it when you configured PHP?');

    try {
        new HttpFactory()->createStreamFromFile('nope://x');
    } catch (FileNotOpened $exception) {
        expect($exception->getMessage())->toEndWith('PHP?');
    }
});

it('is readonly', function (): void {
    expect(new ReflectionClass(HttpFactory::class)->isReadOnly())->toBeTrue();
});
