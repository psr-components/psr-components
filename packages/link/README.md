# psr-components/link

**PSR-13 links for PHP 8.5, with a fast, forgiving RFC 8288 `Link` header parser and a writer whose output always parses back.**

`Link` and `Links` implement PSR-13's evolvable link and link provider interfaces. `Links::from()` reads the `Link` header of any PSR-7 message, or a header string, and `Links::addTo()` writes links onto a response. Values that can't travel in a header, such as a line break in a title, are refused when you build the link rather than when the response goes out.

It's part of [psr-components](https://github.com/psr-components/psr-components), a suite of lightning-fast PSR implementations for modern PHP applications.

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/link
```

Requires PHP 8.5 or newer. The package depends on `psr/link` and `psr/http-message`, and declares `psr/link-implementation`, so libraries that ask for "any PSR-13 implementation" accept it. It uses `psr/http-message` for the interfaces only, so it works with any PSR-7 implementation; the examples use [psr-components/http-message](https://github.com/psr-components/http-message).

## Quickstart

Follow an API's pagination until there is no next page:

```php
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Message\Request;
use PsrComponents\Link\Links;

$client = new Client();
$url = 'https://api.github.com/repos/php/php-src/issues?per_page=100';

while ($url !== null) {
    $response = $client->sendRequest(new Request('GET', $url));
    $issues = json_decode((string) $response->getBody(), true);
    $url = Links::from($response, $url)->href('next');
}
```

`Links::from()` reads every `Link` header line of the response and resolves relative links against the URL you pass. `Links::href()` returns the target of the first link with that relation, or `null`.

Tell the browser what to fetch early:

```php
use PsrComponents\Http\Message\Response;
use PsrComponents\Link\Link;
use PsrComponents\Link\Links;

$response = new Links(
    new Link('/app.css', 'preload', ['as' => 'style']),
    new Link('/app.js', 'modulepreload'),
)->addTo(new Response(200));
```

The response gets `Link: </app.css>; rel="preload"; as="style", </app.js>; rel="modulepreload"`.

## Core concepts

### Links

A `Link` has a target, its relations, and its attributes: `new Link($href, $rel, $attributes)`, where `$rel` is one relation or a list. `Link::getHref()`, `Link::getRels()` and `Link::getAttributes()` read them back. `Link::withHref()`, `Link::withRel()`, `Link::withoutRel()`, `Link::withAttribute()` and `Link::withoutAttribute()` return a changed copy and leave the original as it was, and PHP warns when a call throws the copy away: like `Links::withLink()`, `Links::withoutLink()` and `Links::addTo()`, they carry PHP 8.5's `#[\NoDiscard]` attribute. The href and attribute values can be `Stringable`, such as a PSR-7 `UriInterface`; they're cast to strings once, when the link is built.

`Link::isTemplated()` is `true` when the href holds a URI template expression such as `/users/{id}`.

The constructor and every `with` method check their input and throw `InvalidLink` for anything a `Link` header can't carry: an empty relation, or one with whitespace, a quote, a comma, or a semicolon; an attribute name that isn't an HTTP token, is `rel`, or ends in `*`; a line break, NUL byte, or invalid UTF-8 in the href or a value; and a value of an unsupported type or a float that isn't finite. A link you build can always be written.

`Link` and `Links` behave as readonly classes: calling the constructor of one that already exists throws `Error`, as changing a readonly property does. Both can be serialized, for example into a cache, and unserializing checks every value again, so a tampered payload throws `InvalidLink` rather than producing a link that would inject a header.

### Relations

Registered relations such as `next` and `preload` are case-insensitive, so they're stored in lower case: `new Link('/', 'Next')` has the relation `next`. Extension relations are URIs and are compared exactly: a relation containing `:`, such as `https://example.com/rels/Author`, is kept as you gave it. Every lookup applies the same rule, including on links from other PSR-13 libraries. Adding a relation a link already has changes nothing.

### Attributes

An attribute value is a string, an int, a finite float, a bool, or a list of those. `true` means the attribute is present without a value, as in `crossorigin`; `false` leaves it out of the header. A list repeats the attribute, as `hreflang` sometimes is. Attributes keep the order you set them in, and setting one again replaces its value in place.

### Link sets

`Links` holds links in the order you add them. `Links::getLinks()` returns them all and `Links::getLinksByRel()` those with a relation. `Links::first()` returns the first link with a relation and `Links::href()` its target, both `null` when there is none. `Links` is countable with `Links::count()` and iterable through `Links::getIterator()`, which returns an `Iterator`.

`Links::withLink()` ignores a link object that's already in the set. `Links::withoutLink()` removes that object and every link equal to it. Two links are equal when they would write the same header: the same encoded href, the same relations in any order, and the same attributes in any order, with names compared case-insensitively.

### Reading headers

`Links::from()` takes a header string, a list of header lines, or a PSR-7 message, and never throws on what a server sends. It follows RFC 8288:

- Commas and semicolons inside quoted values and inside `<>` don't split anything, and escaped characters in quoted values are unescaped.
- Only the first `rel` counts. `rev` is kept as an ordinary attribute.
- Parameter names are lower-cased. A parameter without a value becomes `true`, and a repeated one becomes a list.
- An encoded parameter such as `title*=UTF-8''n%C3%A4chstes%20Kapitel` is decoded into `title` and wins over a plain `title`. Only UTF-8 is decoded; any other character set, broken encoding, line break, or NUL byte drops the encoded value.
- Characters a URI can't contain, such as spaces and non-ASCII letters, are escaped in the href with `%` and their hexadecimal code. A parsed link is never templated, because its braces are encoded.
- A link without a relation is skipped. A link that can't be read is skipped up to the next comma outside quotes, and the links after it are still read, so a comma inside a quoted value never starts a link. A quote that never closes ends that header line, as it does for a strict parser, and the links before it are kept. Each header line is read on its own, so a broken line never affects the others.

Given a base URI, relative hrefs are resolved against it following RFC 3986. A base without a scheme throws `InvalidBaseUri`, the only exception `Links::from()` throws. The `anchor` attribute is left as it was sent.

Parsing takes time proportional to the header's length, whatever it contains: 100 KB of stray brackets, quotes, or parameters parses in milliseconds, and a megabyte of parameters or escapes, past what PHP's regular expressions handle, still parses completely.

### Writing headers

`(string) $links` calls `Links::__toString()`, which writes each link as `<href>; rel="a b"` followed by its attributes in order. String values are quoted and escaped; ints and floats are written as they are. A value holding any character other than printable ASCII or a tab is written in the encoded form, as `title*=UTF-8''…`, along with the rest of that attribute's values. The href is escaped the same way where it needs to be.

`Links::addTo()` adds one `Link` header line to a message and returns the same kind of message; an empty set returns the message unchanged.

A templated link and a link without a relation can't be written, and throw `LinkNotWritable`. Links from other PSR-13 libraries are checked by the same rules as `Link`, and break the same way. What `Links::from()` returns can always be written back, so forwarding a header from another server never throws, and the result parses back to the same links.

### Performance

Well-formed headers are parsed with two regular expressions, and only a malformed link falls back to a character-by-character scanner. Relations and attribute names that have already been checked are remembered, and a link's href and string attribute values are checked together, so building a link usually costs one regular expression. Writing checks a link's attribute values for characters that need encoding in one pass too. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, Linux on Apple silicon), on 2026-12-20:

| Implementation | Parse | Write | Build |
| --- | --- | --- | --- |
| psr-components | 1.91 μs | 1.72 μs | 2.01 μs |
| symfony/web-link | 2.38 μs | 1.92 μs | 1.83 μs |
| fig/link-util | none | none | 2.36 μs |

Parse reads GitHub's four pagination links and finds `next`. Write writes five links with two relations and a title each. Build adds those five links to a set.

Build measures validation as well as building. `Link` checks the href, every relation and every attribute as it's built; symfony/web-link checks none of them, and its writer passes a line break in an href straight into the header. CI fails a change that makes psr-components take more than 1.10 times the faster competitor's time on Parse or Write, and reports Build without gating. Run `composer bench` in the monorepo to measure on your own machine.

## Testing

Links are values, so tests build them directly and compare what matters, such as `Links::href()` or the written header:

```php
use PsrComponents\Http\Message\ServerRequest;
use PsrComponents\Link\Links;

it('links to the next page', function (): void {
    $response = new ListOrders()->handle(new ServerRequest('GET', '/orders?page=1'));

    expect(Links::from($response)->href('next'))->toBe('/orders?page=2');
});
```

The parser is fuzzed in the monorepo on every change: each input must parse without throwing, write back to the same links, and give the same links through the fast path and the scanner.

## Errors

Each exception carries its context in `readonly` properties and says what to do next. The package throws the exceptions in `PsrComponents\Link\Exceptions` itself, so their constructors are marked `@internal` and aren't part of the public API.

| Exception | Extends | Thrown when | Context |
| --- | --- | --- | --- |
| `InvalidLink` | `InvalidArgumentException` | a `Link` gets a relation, attribute name, or value a `Link` header can't carry | `InvalidLink::$attribute`, `InvalidLink::$reason` |
| `InvalidBaseUri` | `InvalidArgumentException` | `Links::from()` gets a base URI without a scheme | `InvalidBaseUri::$base` |
| `LinkNotWritable` | `LogicException` | writing meets a templated link, a link without a relation, or a link from another library that breaks the rules | `LinkNotWritable::$link`, `LinkNotWritable::$reason` |

`InvalidLink::$attribute` names the attribute at fault, and is `null` when the href or a relation is.

## Next steps

- Read the [PSR-13 specification](https://www.php-fig.org/psr/psr-13/) for the full interface contract, and [RFC 8288](https://www.rfc-editor.org/rfc/rfc8288) for the header format.
- Send requests and read responses with [psr-components/http-client](https://github.com/psr-components/http-client).
- Build messages with [psr-components/http-message](https://github.com/psr-components/http-message).
- Read the [psr-components overview](https://github.com/psr-components/psr-components) for the rest of the suite.
- Read the [changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) for what each release changed.
- Report problems or ask questions in the [monorepo issue tracker](https://github.com/psr-components/psr-components/issues), and report a security vulnerability privately as the [security policy](https://github.com/psr-components/psr-components/security/policy) describes.

---

Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE), at your option.
