# psr-components/container

**A PSR-11 autowiring container for PHP 8.5 with scopes, native lazy objects, an optional plan file, and a fake.**

- [Installation](#installation)
- [Quickstart](#quickstart)
- [Core concepts](#core-concepts)
- [Testing](#testing)
- [Errors](#errors)
- [Next steps](#next-steps)

## Installation

```bash
composer require psr-components/container
```

## Quickstart

`Container` autowires any concrete class: `$container->get(Checkout::class)`, and `$container->has(Checkout::class)` says whether it can.

## Core concepts

To be written.

## Testing

To be written.

## Errors

`NotFound` carries `$id` and `$reason`. `ResolutionFailed` carries `$id`, `$path` and `$reason`. `InvalidDefinition` carries `$id` and `$reason`. `InvalidContainer` carries `$problems`. `PlanFileUnreadable` and `PlanFileNotWritable` carry `$path` and `$reason`.

Tests use `FakeContainer`, which has `resolved()`, `reset()`, `assertResolved()`, `assertNotResolved()` and `assertNothingResolved()`; its failures are `AssertionFailed`, and a negative count is `InvalidExpectation` with `$times`.

`$container->verify($roots)` and `$container->writePlans($path, $roots)` return a `PlanReport` with `$planned` and `$skipped`. `CircularDependency` carries `$cycle`.

Definitions use `Autowire`, with `$class` and `$arguments`, `Scoped` and `Lazy`, each with `$definition`. `$container->scope()` opens a scope, and `$container->with([...])` returns a copy with overrides. With a dispatcher, the container dispatches `ServiceCreated`, with `$id` and `$class`. `ScopeViolation` carries `$shared`, `$scoped` and `$path`.

## Next steps

To be written.
