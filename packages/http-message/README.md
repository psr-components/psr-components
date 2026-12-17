# psr-components/http-message

**A fast, strictly validated PSR-7 implementation for PHP 8.5.**

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

## Installation

```bash
composer require psr-components/http-message
```

## Quickstart

```php
use PsrComponents\Http\Message\Uri;

$uri = new Uri('https://api.example.com/v1/users?page=2');
$next = $uri->withQuery('page=3');
```

## Core concepts

`Uri` parses with PHP's native RFC 3986 parser. Its getters `getScheme()`, `getAuthority()`, `getUserInfo()`, `getHost()`, `getPort()`, `getPath()`, `getQuery()` and `getFragment()` return the components as written, and `withScheme()`, `withUserInfo()`, `withHost()`, `withPort()`, `withPath()`, `withQuery()` and `withFragment()` return a changed copy.

`Stream` holds a string body as a plain string until something writes to it, then moves it to memory and, past 2 MB, to a temporary file. It reads with `read()`, `getContents()` and `eof()`, writes with `write()`, moves with `seek()`, `rewind()` and `tell()`, reports `getSize()`, `getMetadata()`, `isReadable()`, `isWritable()` and `isSeekable()`, and lets go of its resource with `detach()` or `close()`.

`Request` and `Response` are immutable: every `with` method returns a changed copy. A `Request` takes a method, a URI and optional headers, body and protocol version, and adds a `Host` header from the URI. A `Response` takes a status code and fills in the standard reason phrase; `getStatusCode()`, `getReasonPhrase()` and `withStatus()` read and change both.

## Errors

`InvalidUri` is thrown for a URI or URI component that is not valid. The rejected text is on `$exception->value`, and `$exception->component` names the part that was wrong, such as `port`, or `URI` for the whole string.

`StreamFailed` is thrown when a stream operation cannot run, for example after `detach()`; `$exception->operation` names the operation. `InvalidStream` is thrown when a `Stream` gets something other than a string or a stream resource; `$exception->type` names what it got.

`InvalidHeader` is thrown for a header name or value HTTP does not allow, such as one containing a line break; `$exception->name` and `$exception->value` hold what was rejected. `InvalidMethod` (`$exception->method`), `InvalidRequestTarget` (`$exception->target`), `InvalidProtocolVersion` (`$exception->version`), `InvalidStatusCode` (`$exception->status`) and `InvalidReasonPhrase` (`$exception->reason`) are thrown for the matching part of a message.

## Next steps

Read the [PSR-7 specification](https://www.php-fig.org/psr/psr-7/).
