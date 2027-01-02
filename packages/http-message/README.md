# psr-components/http-message

**PSR-7 messages for PHP 8.5 that refuse what HTTP does not allow.** Every `with` method carries `#[\NoDiscard]`, so PHP warns when you drop the copy it returns. PHP 8.5's native RFC 3986 parser parses URIs.

- **No header injection.** A header value with a carriage return, a line feed, or a NUL byte throws `InvalidHeader`.
- **Fast.** It parses a full URI in 0.40 μs, against 0.63 μs for nyholm/psr7 and 3.54 μs for guzzlehttp/psr7. It matches or beats both on every benchmarked operation ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http-message)).
- **Failures are exceptions.** A failed stream read, write, or seek throws `StreamFailed` instead of raising a warning.
- **Proxy headers stay untrusted.** `ServerRequest::fromGlobals()` never trusts `X-Forwarded-*` headers.

## Installation

```bash
composer require psr-components/http-message
```

## Quickstart

```php
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

$request = new Request('POST', 'https://api.example.com/users', ['Content-Type' => 'application/json'], '{"name":"Ada"}');
$request = $request->withHeader('Authorization', 'Bearer secret-token');

$response = new Response(201, ['Content-Type' => 'application/json'], '{"id":42}');
$user = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
```

A string body becomes a `Stream`, and the `Host` header comes from the URI.

## Usage

- Header names must be RFC 9110 tokens, and values with a carriage return, line feed or NUL byte throw `InvalidHeader`. Values are trimmed, and integers and floats become strings.
- `Uri` getters return each part as written, still escaped, except that the scheme and host are lowercase and a default port reads as `null`.
- Hosts must be ASCII: convert an international domain name with `idn_to_ascii()` first. IPv6 zone IDs aren't supported.
- `getSize()` returns `null` for pipes, sockets, and other streams of unknown length.
- `ServerRequest::fromGlobals()` builds a request from the superglobals, or from the arrays you pass in their place, so tests pass all five. It never trusts `X-Forwarded-*` headers; behind a proxy you trust, read them yourself and call `withUri()`.
- `fromGlobals()` leaves out a header field HTTP doesn't allow, but throws `InvalidMethod` for a bad method: catch it and answer 400.
- Under the CLI, `UploadedFile::moveTo()` renames the file instead of calling `move_uploaded_file()`, so never build an `UploadedFile` from a path a client sent.

## Errors

| Exception                | Thrown when                                                           |
| ------------------------ | --------------------------------------------------------------------- |
| `InvalidHeader`          | a header name or value HTTP doesn't allow                             |
| `InvalidUri`             | a URI or one of its parts isn't valid                                 |
| `InvalidMethod`          | a method isn't a token                                                |
| `InvalidRequestTarget`   | a request target isn't valid                                          |
| `InvalidProtocolVersion` | a protocol version isn't valid                                        |
| `InvalidStatusCode`      | a status code isn't valid                                             |
| `InvalidReasonPhrase`    | a reason phrase isn't valid                                           |
| `InvalidStream`          | a `Stream` gets neither a string nor a stream resource                |
| `StreamFailed`           | a stream operation fails, for example after `detach()`                |
| `InvalidParsedBody`      | a parsed body isn't null, an array, or an object                      |
| `InvalidUploadedFile`    | an upload error code, `moveTo()` target or `$files` entry isn't valid |
| `UploadedFileMoveFailed` | an upload was already moved, failed to arrive, or can't be moved      |

`StreamFailed` and `UploadedFileMoveFailed` extend `RuntimeException`; the rest extend `InvalidArgumentException`, as PSR-7 expects.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/http-message/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
