# psr-components/link

**PSR-13 links for PHP 8.5, with an RFC 8288 `Link` header parser and writer.** The parser never throws on what a server sends, and the writer's output always parses back.

- **Pagination in one call.** `Links::from($response, $base)->href('next')` reads every `Link` header of a PSR-7 message and resolves relative hrefs against the base URI.
- **A link you build cannot inject a header.** `Link` throws `InvalidLink` for anything a header cannot carry.
- **Fast.** It parses GitHub's four pagination links in 1.91 μs, against 2.38 μs for symfony/web-link, and writes five links in 1.72 μs, against 1.92 μs ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#link)).

## Installation

```bash
composer require psr-components/link
```

## Quickstart

```php
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;

$next = Links::from($apiResponse, 'https://api.example.com/issues')->href('next');

$response = new Links(
    new Link('/app.css', 'preload', ['as' => 'style']),
    new Link('/app.js', 'modulepreload'),
)->addTo($response);
```

`Links::from()` reads every `Link` header of a PSR-7 message, a header string or a list of lines, and resolves relative hrefs against the base URI. `href()` returns `null` when no link has that relation. `addTo()` adds `Link: </app.css>; rel="preload"; as="style", </app.js>; rel="modulepreload"`.

## Usage

- `InvalidLink` covers a line break, NUL byte or invalid UTF-8 in the href or a value.
- Unserializing a `Link` checks every value again, so a tampered cache payload throws instead of producing a bad link.
- `Links::from()` skips a link it can't read and keeps the rest. Its only exception is `InvalidBaseUri`, for a base without a scheme.
- Registered relations are lower-cased (`Next` becomes `next`). A relation containing `:` is a URI and is kept and compared exactly.
- An attribute value is a string, `Stringable`, int, finite float, bool, or a list of those. `true` writes a bare attribute such as `crossorigin`, `false` leaves it out and a list repeats it. Non-ASCII values are written as `title*=UTF-8''...`, and the parser decodes them back into `title`.
- `Link` and `Links` are immutable: every `with` method returns a copy and carries `#[\NoDiscard]`, as does `addTo()`.

## Errors

| Exception         | Thrown when                                                                                        |
| ----------------- | -------------------------------------------------------------------------------------------------- |
| `InvalidLink`     | a relation, attribute name, or value can't be written in a `Link` header                           |
| `InvalidBaseUri`  | `Links::from()` gets a base URI without a scheme                                                   |
| `LinkNotWritable` | writing meets a templated link, a link without a relation, or an invalid link from another library |

`InvalidLink` and `InvalidBaseUri` extend `InvalidArgumentException`, and `LinkNotWritable` extends `LogicException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/link/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
