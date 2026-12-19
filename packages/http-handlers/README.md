# psr-components/http-handlers

A PSR-15 middleware pipeline.

## Installation

```bash
composer require psr-components/http-handlers
```

## Quickstart

`Pipeline::handle()` runs middleware in order, then its fallback. `Pipeline::pipe()` appends, and `Pipeline::process()` nests a pipeline inside another.

## Core concepts

To be written.

## Testing

To be written.

## Errors

`RequestNotHandled` carries `RequestNotHandled::$request`. `InvalidMiddleware` carries `InvalidMiddleware::$position`, `InvalidMiddleware::$entry` and `InvalidMiddleware::$reason`.

## Next steps

To be written.
