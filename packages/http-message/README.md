# psr-components/http-message

**A fast, strictly validated PSR-7 implementation for PHP 8.5: immutable messages, strict headers, and PHP's native URI parser.**

Every SDK builds requests and reads responses, and most bugs in that code are quiet ones: a `with` call whose result was thrown away, a header value carrying a line break into the request, a URI that parses differently in two places. This package makes those mistakes loud. Messages are immutable, every `with` method warns when you drop its result, headers that could split a request are rejected when you set them, and URIs go through PHP 8.5's own RFC 3986 parser. It passes the official PSR-7 integration suite, and CI benchmarks it against nyholm/psr7 and guzzlehttp/psr7 on every change.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/http-message
```

Requires PHP 8.5 or newer, for the native `Uri\Rfc3986\Uri` parser. The package has one dependency, `psr/http-message`, and declares `psr/http-message-implementation`, so libraries that ask for "any PSR-7 implementation" accept it.

## Quickstart

Build a request with `new`. A string body becomes a stream, and the `Host` header comes from the URI:

```php
use PsrComponents\Http\Message\Request;

$request = new Request(
    'POST',
    'https://api.example.com/v1/users',
    ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
    json_encode(['name' => 'Ada'], JSON_THROW_ON_ERROR),
);

$request = $request->withHeader('Authorization', 'Bearer secret-token');

echo $request->getHeaderLine('Host');
```

Read a response the same way, whichever PSR-18 client returned it:

```php
use PsrComponents\Http\Message\Response;

$response = new Response(201, ['Content-Type' => 'application/json'], '{"id":42}');

if ($response->getStatusCode() === 201) {
    $user = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
}
```

## Core concepts

### Immutable messages

`Request`, `Response`, `ServerRequest` and `Uri` are immutable. Their state is private, and every `with` method returns a changed copy and leaves the original alone, so a message you pass to a function comes back exactly as it went in. They aren't declared `readonly`, because PHP copies a `readonly` object with clone-with, which on Linux costs about 40% more than a plain clone.

The `with` methods carry PHP 8.5's `#[\NoDiscard]` attribute. Calling `$request->withHeader('Accept', 'text/html');` as a statement on its own does nothing, because the copy is thrown away, and PHP now warns you about it. Assign the result, or cast it to `(void)` when you really mean to drop it.

All three messages read headers with `getHeaders()`, `hasHeader()`, `getHeader()` and `getHeaderLine()`, and change them with `withHeader()`, `withAddedHeader()` and `withoutHeader()`. The body is `getBody()` and `withBody()`, and the protocol is `getProtocolVersion()` and `withProtocolVersion()`. Requests add `getMethod()`, `getUri()`, `getRequestTarget()` and their `with` methods.

A `Request` takes a method, a URI, and optional headers, body, and protocol version. A `Response` takes a status code and fills in the standard reason phrase; `getStatusCode()`, `getReasonPhrase()` and `withStatus()` read and change both.

Requests, server requests, responses and URIs can be serialized, for example into a cache, and unserializing checks every value again, as the constructors and `with` methods do. A tampered payload throws the exception they would, such as `InvalidHeader` for a header value with a line break, and a payload of the wrong shape throws `Error`. A body survives serialization only while it's a string: once written to, or when it wraps a resource, it doesn't. An `UploadedFile` built from a stream serializes and is checked the same way. One that stands for a file on disk, as every upload `ServerRequest::fromGlobals()` reads does, throws `Exception` when serialized, because PHP deletes the file when the request ends and a path in a payload can't be trusted, and a payload that names a path throws `Error` when unserialized.

### Strict headers

Header names must be RFC 9110 tokens, and values may not contain control characters. Carriage returns, line feeds, and NUL bytes are rejected everywhere a header can come from: the constructor, `withHeader()`, `withAddedHeader()` and the `Host` taken from a URI, and `ServerRequest::fromGlobals()` leaves such a field out. A value that could smuggle a second header into a request never gets stored. Values are trimmed of surrounding spaces and tabs, and integers and floats are accepted and turned into strings.

Names are case-insensitive for lookups and keep the spelling you gave them in `getHeaders()`. A `Request` built with a URI that has a host puts `Host` first, as HTTP/1.1 asks, unless you pass your own.

### Streams

`Stream` holds a string body as a plain string until something writes to it, so building and reading a response costs no file handles. A message with no body creates its empty stream when `getBody()` is first called, so copies made before that each get their own. The first write moves the body into `php://temp`, which keeps up to 2 MiB in memory and moves to a temporary file beyond that, keeping your position.

It reads with `read()`, `getContents()` and `eof()`, writes with `write()`, moves with `seek()`, `rewind()` and `tell()`, reports `getSize()`, `getMetadata()`, `isReadable()`, `isWritable()` and `isSeekable()`, and lets go of its resource with `detach()` or `close()`. Pass a stream resource to the constructor to wrap one you opened yourself. `getSize()` knows the size of a string body, a file, a `php://temp` or `php://memory` stream, and a stream from a userland stream wrapper, such as vfsStream or an S3 wrapper, that reports a regular file; for a pipe, a `compress.zlib://` stream, a socket, or any other stream whose length isn't known in advance it returns `null`, so an HTTP client sends the body chunked. A stream whose resource other code has closed reports itself as neither readable, writable nor seekable.

```php
use PsrComponents\Http\Message\Response;
use PsrComponents\Http\Message\Stream;

$body = new Stream();
$body->write('{"ok":');
$body->write('true}');

$response = new Response(200, ['Content-Type' => 'application/json'], $body);
```

A failed read, write or seek throws `StreamFailed` instead of raising a PHP warning. Casting a stream to a string never throws, as PSR-7 requires; it returns an empty string when the stream can't be read.

### URIs

`Uri` parses with PHP 8.5's native RFC 3986 parser, the same one `Uri\Rfc3986\Uri` uses, so a URI means the same thing here as it does to PHP. A common absolute URI, such as `https://api.example.com/v1/users?page=2`, is read with one anchored regular expression instead, which accepts only a scheme, an optional user info, a registered name or IPv4 host, an optional port, and a path, query and fragment made of the characters RFC 3986 allows in each, so the native parser would read it the same way; a fuzz target in CI checks that the two always agree. Characters a URI can never contain, such as spaces, are escaped first, so a space becomes `%20`. The getters `getScheme()`, `getAuthority()`, `getUserInfo()`, `getHost()`, `getPort()`, `getPath()`, `getQuery()` and `getFragment()` return each part as written, still escaped and never normalised, except that the scheme and host are in lowercase and a scheme's default port reads as `null`. `withScheme()`, `withUserInfo()`, `withHost()`, `withPort()`, `withPath()`, `withQuery()` and `withFragment()` validate what they're given and escape only what needs it, never escaping an existing `%20` twice.

Hosts must be ASCII. Convert an international domain name with `idn_to_ascii()` from the intl extension before you build the URI, so `café.example` becomes `xn--caf-dma.example`; a non-ASCII host, raw or escaped, throws `InvalidUri` saying so. IPv6 zone IDs such as `[fe80::1%25eth0]` aren't supported, because PHP's parser rejects them. An `http`, `https`, `ws` or `wss` URI with `//` but no host, such as `https:///v1`, throws `InvalidUri`, because those schemes need a host.

`getPath()` turns a leading `//` into `/` when the URI has a host, and so does `getRequestTarget()`, as PSR-7's integration tests require, while `(string) $uri` keeps the path as written. psr-components/http-client sends such a path as written.

```php
use PsrComponents\Http\Message\Uri;

$uri = new Uri('https://api.example.com/v1/users?page=2');
$next = $uri->withQuery('page=3');

echo $next;
```

### Server requests

`ServerRequest` is a request plus what the server knows about it. Its constructor takes the same arguments as `Request`, in the same order, then the server params: `new ServerRequest('GET', '/', ['Accept' => 'text/html'], serverParams: $_SERVER)`. `ServerRequest::fromGlobals()` builds one from `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE` and `$_FILES`, or from arrays you pass in their place. It reads the scheme from `HTTPS` and the host from the `Host` header, falling back to `SERVER_NAME` and `SERVER_PORT`, and never trusts `X-Forwarded-*` headers, which any client can send. A `Host` header or server name that isn't a valid host never makes it throw: it moves on to the next source, and with none left the URI has no host. The raw values stay in `getServerParams()`. Behind a proxy you trust, read those headers yourself and call `withUri()`. The parsed body is `$_POST` only for a form `POST`, and nested `$_FILES` arrays become the same nesting of `UploadedFile` objects. An entry in a `$files` array you pass must be a `$_FILES` entry, with `tmp_name` and `error`, or an `UploadedFileInterface`.

Read the parts with `getServerParams()`, `getQueryParams()`, `getCookieParams()`, `getParsedBody()`, `getUploadedFiles()`, `getAttributes()` and `getAttribute()`, and change them with `withQueryParams()`, `withCookieParams()`, `withParsedBody()`, `withUploadedFiles()`, `withAttribute()` and `withoutAttribute()`.

Each upload is an `UploadedFile`. `getStream()` reads it, `moveTo()` moves it once, and `getError()`, `getClientFilename()` and `getClientMediaType()` describe it. Under a web server `moveTo()` uses `move_uploaded_file()`, which refuses anything PHP did not receive as an upload; under the CLI, where long-running servers such as RoadRunner live, it renames the file. That means under the CLI `moveTo()` trusts the path it was given, so never build an `UploadedFile` from a path a client sent you.

### Performance

The suite benchmarks six common operations against nyholm/psr7, the fastest widely used implementation, and guzzlehttp/psr7 on the same machine. CI runs them in a pinned `php:8.5-cli` Docker image with OPcache on and the JIT off, compares each implementation's fastest iteration, and fails any change that makes psr-components more than 10% slower than the faster of nyholm and guzzle on any of them. The JIT moves these ratios in both directions, by up to about 20%: with the tracing JIT, building a request measured between 2% and 13% slower than nyholm across our runs, and the other operations stayed level or faster. CI reports a tracing-JIT run on every change but doesn't fail on it. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Operation | psr-components | Nyholm | Guzzle |
|---|---|---|---|
| Build a request with three headers | 1.22 μs | 1.39 μs | 3.95 μs |
| `withHeader()` | 0.25 μs | 0.26 μs | 0.46 μs |
| Parse a full URI | 0.40 μs | 0.63 μs | 3.54 μs |
| Parse a URI with `%20` escapes | 0.40 μs | 0.51 μs | 2.42 μs |
| Build a response with a 1 KB body | 0.61 μs | 1.01 μs | 2.13 μs |
| Read a 64 KB body as a string | 0.13 μs | 1.35 μs | 1.98 μs |

## Testing

This package has no fakes, because it doesn't need any: messages are plain values with no I/O, so the real classes are the best test doubles. Build the request your code expects and assert on the one it returns.

```php
use PsrComponents\Http\Message\Request;

it('adds the API version header', function (): void {
    $request = new ApiVersionMiddleware('2026-12-01')->prepare(new Request('GET', 'https://api.example.com/users'));

    expect($request->getHeaderLine('Api-Version'))->toBe('2026-12-01');
});
```

Code that starts from a server request takes explicit arrays in tests. `fromGlobals()` reads a superglobal only for an argument you leave out, so pass all five to keep a test away from the real ones:

```php
use PsrComponents\Http\Message\ServerRequest;

it('reads the tenant from the host', function (): void {
    $request = ServerRequest::fromGlobals(
        server: ['HTTP_HOST' => 'acme.example.com', 'REQUEST_URI' => '/dashboard'],
        query: [],
        body: [],
        cookies: [],
        files: [],
    );

    expect(TenantResolver::fromRequest($request))->toBe('acme');
});
```

## Errors

Input that PSR-7 forbids throws an `InvalidArgumentException` subclass, and a stream or upload that can't do what you asked throws a `RuntimeException` subclass, exactly where PSR-7 says each is thrown. Every exception carries what it rejected and says what to do instead. The package throws the exceptions in `PsrComponents\Http\Message\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidHeader` | `InvalidArgumentException` | a header name or value HTTP doesn't allow, such as one containing a line break | `InvalidHeader::$name`; `InvalidHeader::$value`, the rejected value, when there is one; `InvalidHeader::$type`, the type of a value that isn't a string or a number |
| `InvalidUri` | `InvalidArgumentException` | a URI or URI part isn't valid | `InvalidUri::$value`, the rejected text; `InvalidUri::$component`, the part that was wrong, such as `port`, or `URI` for the whole string; `InvalidUri::$reason`, what is wrong with a part |
| `InvalidMethod` | `InvalidArgumentException` | a method isn't a valid token | `InvalidMethod::$method` |
| `InvalidRequestTarget` | `InvalidArgumentException` | a request target isn't valid | `InvalidRequestTarget::$target` |
| `InvalidProtocolVersion` | `InvalidArgumentException` | a protocol version isn't valid | `InvalidProtocolVersion::$version` |
| `InvalidStatusCode` | `InvalidArgumentException` | a status code isn't valid | `InvalidStatusCode::$status` |
| `InvalidReasonPhrase` | `InvalidArgumentException` | a reason phrase isn't valid | `InvalidReasonPhrase::$phrase` |
| `InvalidStream` | `InvalidArgumentException` | a `Stream` gets something other than a string or a stream resource | `InvalidStream::$type`, what it got |
| `StreamFailed` | `RuntimeException` | a stream operation can't run, for example after `detach()` | `StreamFailed::$operation`, the operation; `StreamFailed::$reason`, why it failed |
| `InvalidParsedBody` | `InvalidArgumentException` | a parsed body isn't null, an array, or an object | `InvalidParsedBody::$type` |
| `InvalidUploadedFile` | `InvalidArgumentException` | an upload error code is unknown, a `moveTo()` target is empty, uploaded files aren't `UploadedFileInterface`, or a `$files` entry has no `error` field | `InvalidUploadedFile::$given`, what was rejected; `InvalidUploadedFile::$reason`, why |
| `UploadedFileMoveFailed` | `RuntimeException` | an upload was already moved, failed before it reached PHP, or can't be moved | `UploadedFileMoveFailed::$target`, the target path when there is one; `UploadedFileMoveFailed::$reason`, why |

Every exception lives in `PsrComponents\Http\Message\Exceptions`. Credentials in a rejected URI are replaced with `***` and control characters are escaped in `InvalidUri`'s message, so logging it is safe.

`ServerRequest::fromGlobals()` validates what the client sent like any other input. A header field HTTP doesn't allow, such as one whose value has a control character, is left out of the request, so one bad header can't fail the request before your error handling runs; its raw value stays in `getServerParams()`. A method that isn't a token throws `InvalidMethod`: the client sent a bad request, not your server failing, so catch it where you call `fromGlobals()` and answer 400.

```php
use PsrComponents\Http\Message\Exceptions\InvalidHeader;
use PsrComponents\Http\Message\Request;

try {
    $request = new Request('GET', 'https://api.example.com/', ['X-Trace' => $_GET['trace'] ?? '']);
} catch (InvalidHeader $exception) {
    error_log("Dropping a bad trace header: {$exception->getMessage()}");
    $request = new Request('GET', 'https://api.example.com/');
}
```

## Next steps

- Read the [PSR-7 specification](https://www.php-fig.org/psr/psr-7/) for the full interface contract.
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
