# psr-components/dns

A non-blocking DNS resolver for PHP 8.5. It turns a host name into the addresses to try, answers a query for any record type and names an address, and it suspends only the task that asks, never the process.

## Installation

```bash
composer require psr-components/dns
```

## Quickstart

```php
use PsrComponents\Dns\ResolverInterface;

function connectTo(ResolverInterface $resolver, string $host, int $port)
{
    $address = $resolver->resolve($host)[0];

    return stream_socket_client(str_contains($address, ':') ? "tcp://[$address]:$port" : "tcp://$address:$port");
}
```

## Testing

```php
use PsrComponents\Dns\Testing\FakeResolver;

$resolver = new FakeResolver();
$resolver->returns('example.com', ['192.0.2.1']);

expect(connectTo($resolver, 'example.com', 80))->not->toBeNull();
$resolver->assertResolved('example.com');
```

`returns()` answers `resolve()`, `records()` answers `query()` and `fails()` makes both throw what it is given. A name it was not told of is `NameNotFound` from `resolve()` and `[]` from `query()`, as with the real resolver. Names match without regard to letter case or a trailing dot. A failed `assertResolved()`, `assertQueried()` or `assertNothingAsked()` throws `Testing\AssertionFailed`, an `AssertionError`; a list of addresses that is empty or holds no IP address, or a record of the wrong type, throws `Testing\InvalidExpectation`.

## Errors

| Exception | Thrown when |
| --- | --- |
| `NameNotFound` | `resolve()` found no address for the name, or `reverse()` no name for the address; carries `name` |
| `LookupFailed` | at least one server answered and none usefully (failure, refusal, nonsense); carries `name`, `type` and `tries`, what each server did |
| `LookupTimedOut` | no answer arrived: every try stayed silent, or the call's `timeout` passed; carries `name`, `type`, `seconds` and `tries` |
| `InvalidName` | the name cannot be a DNS name, or is outside ASCII and ext-intl is not loaded; `reason` says which |
| `InvalidOption` | a constructor or call argument is wrong (a server that is not an address, a type out of range, an address `reverse()` cannot read); `option` names it |
| `SystemUnsupported` | `Resolver::system()` on a system whose configuration the package cannot read (Windows); says to pass `servers` |
| `ResolverClosed` | a lookup on, or cut off by, a closed resolver |

`NameNotFound` implements `NameNotFoundExceptionInterface`, and all seven implement `ResolverExceptionInterface`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/dns/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
