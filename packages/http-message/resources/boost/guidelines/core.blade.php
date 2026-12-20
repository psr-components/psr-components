@verbatim
## psr-components/http-message

PSR-7 HTTP messages for PHP 8.5. Every `with` method carries `#[\NoDiscard]`, so PHP warns when you drop the copy it returns; a header value with a line break is rejected when you set it; and URIs are parsed by PHP 8.5's native RFC 3986 parser.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Http\Message\Request;
use PsrComponents\Http\Message\Response;

$request = new Request('POST', 'https://api.example.com/users', ['Content-Type' => 'application/json'], '{"name":"Ada"}');
$request = $request->withHeader('Authorization', 'Bearer secret-token');

$response = new Response(201, ['Content-Type' => 'application/json'], '{"id":42}');
$user = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
</code-snippet>

A string body becomes a `Stream`, and the `Host` header comes from the URI.

### Usage

- Header names must be RFC 9110 tokens, and values with a carriage return, line feed or NUL byte throw `InvalidHeader`. Values are trimmed, and integers and floats become strings.
- `Uri` getters return each part as written, still escaped, except that the scheme and host are lowercase and a default port reads as `null`.
- Hosts must be ASCII: convert an international domain name with `idn_to_ascii()` first. IPv6 zone IDs aren't supported.
- A failed stream read, write or seek throws `StreamFailed` instead of raising a warning. `getSize()` returns `null` for pipes, sockets, and other streams of unknown length.
- `ServerRequest::fromGlobals()` builds a request from the superglobals, or from the arrays you pass in their place, so tests pass all five. It never trusts `X-Forwarded-*` headers; behind a proxy you trust, read them yourself and call `withUri()`.
- `fromGlobals()` leaves out a header field HTTP doesn't allow, but throws `InvalidMethod` for a bad method: catch it and answer 400.
- Under the CLI, `UploadedFile::moveTo()` renames the file instead of calling `move_uploaded_file()`, so never build an `UploadedFile` from a path a client sent.

### Best practices

- Type your code against `Psr\Http\Message\RequestInterface`, `Psr\Http\Message\ResponseInterface`, `Psr\Http\Message\ServerRequestInterface`, `Psr\Http\Message\StreamInterface` and `Psr\Http\Message\UriInterface` rather than psr-components classes, so any PSR-7 implementation can replace this one.
- Methods marked `#[\NoDiscard]` return a new instance and leave the original unchanged, so always use their return value.
- Catch the specific exceptions in `PsrComponents\Http\Message\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
