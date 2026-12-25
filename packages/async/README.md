# psr-components/async

A Fiber runtime for PHP 8.5 with structured concurrency. Tasks live in scopes, a scope waits for every task in it, and canceling or timing out a scope unwinds all of them. It runs on `stream_select`, or on PHP 8.6's `Io\Poll` where available, and needs no extension.

## Installation

```bash
composer require psr-components/async
```

## Quickstart

```php
use PsrComponents\Async\Scope;

[$user, $orders] = Scope::all([
    fn() => $api->user(7),
    fn() => $api->orders(7),
]);
```

`Scope::all()` runs every closure at once and returns their values keyed like the input. The first one to throw cancels the rest and its exception comes out unchanged.

## Errors

| Exception | Thrown when |
|---|---|
| `Cancelled` | A task reaches a suspension point inside a canceled scope, or awaits a task that was canceled. It extends `Error`, so `catch (Exception)` lets it through |
| `TimedOut` | A scope's `timeout` interrupted its work; carries `seconds` |
| `ChannelClosed` | A send to a closed channel, or a receive from a closed and empty one |
| `ScopeClosed` | `spawn()` on a scope that has already returned |
| `Deadlock` | Every task is waiting and nothing can wake any of them; names where they wait |
| `ForeignSuspension` | Code inside a task suspended its Fiber itself, so the runtime cannot resume it |
| `DescriptorLimit` | The `stream_select` driver is asked to watch a descriptor numbered 1,024 or higher; run PHP 8.6 or install `psr_async` |
| `FiberLimit` | The process cannot start another Fiber |
| `InvalidOption` | An argument is out of range; names the option |

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/async/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
