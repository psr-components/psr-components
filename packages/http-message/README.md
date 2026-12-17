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

## Errors

`InvalidUri` is thrown for a URI or URI component that is not valid. The rejected text is on `$exception->value`, and `$exception->component` names the part that was wrong, such as `port`, or `URI` for the whole string.

## Next steps

Read the [PSR-7 specification](https://www.php-fig.org/psr/psr-7/).
