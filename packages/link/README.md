# psr-components/link

PSR-13 links.

## Installation

```bash
composer require psr-components/link
```

## Quickstart

`Links` has `Links::getLinks()`, `Links::getLinksByRel()`, `Links::withLink()`, `Links::withoutLink()`, `Links::first()`, `Links::href()`, `Links::getIterator()` and `Links::count()`. `Links::from()` parses, `Links::__toString()` writes and `Links::addTo()` adds.

## Core concepts

`Link` has `Link::getHref()`, `Link::isTemplated()`, `Link::getRels()`, `Link::getAttributes()`, `Link::withHref()`, `Link::withRel()`, `Link::withoutRel()`, `Link::withAttribute()` and `Link::withoutAttribute()`.

## Testing

To be written.

## Errors

`InvalidLink` carries `InvalidLink::$reason` and `InvalidLink::$attribute`. `InvalidBaseUri` carries `InvalidBaseUri::$base`. `UnserializableLink` carries `UnserializableLink::$link` and `UnserializableLink::$reason`.

## Next steps

To be written.
