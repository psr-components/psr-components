@verbatim
## psr-components/async

A Fiber runtime for PHP 8.5 with structured concurrency. Tasks live in scopes, a scope waits for every task in it, and canceling or timing out a scope unwinds all of them. It runs on `stream_select`, or on PHP 8.6's `Io\Poll` where available, and needs no extension.

### Quickstart

<code-snippet name="Quickstart" lang="php">
use PsrComponents\Async\Scope;

[$user, $orders] = Scope::all([
    fn() => $api->user(7),
    fn() => $api->orders(7),
]);
</code-snippet>

`Scope::all()` runs every closure at once and returns their values keyed like the input. The first one to throw cancels the rest and its exception comes out unchanged.

### Best practices

- Catch the specific exceptions in `PsrComponents\Async\Exceptions`; each message says what went wrong and what to do next.
@endverbatim
