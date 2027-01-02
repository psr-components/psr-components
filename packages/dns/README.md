# psr-components/dns

**A non-blocking DNS resolver for PHP 8.5 that asks the system's own service.** It resolves a host name to the addresses to try, queries any record type, and finds the host names of an address. A lookup suspends only the task that asks, never the process.

- **The machine's answer.** `Resolver::system()` asks mDNSResponder on macOS and systemd-resolved on Linux. On other systems, and for servers you name, the package's own client asks over UDP and TCP and caches the answers.
- **Addresses in the order to try them.** `resolve()` sorts by RFC 6724 with IPv4 and IPv6 interleaved, and does not hold an IPv4 answer more than 50 ms for IPv6 (RFC 8305).
- **Fast.** An A lookup of a new name takes 27 μs, against 32 μs for react/dns and 59 μs for amphp/dns. 500 at once take 12 ms, against 16 ms and 33 ms ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#dns)).
- **Failures that say what happened.** `LookupFailed` and `LookupTimedOut` carry `tries`: what each server did in each try, in order.
- **A fake for tests.** `FakeResolver` answers with the addresses and records you give it, and asserts on what your code asked.

## Installation

```bash
composer require psr-components/dns
```

A name outside ASCII, such as `bücher.example`, needs ext-intl, which converts it to its `xn--` form in lower case. Without ext-intl, such a name throws `InvalidName`, and its `xn--` form still works.

## Quickstart

```php
use PsrComponents\Dns\{Resolver, Type};

$addresses = Resolver::system()->resolve('example.com');

$dns = new Resolver(servers: ['192.0.2.53', '[2001:db8::53]:5353']);

foreach ($dns->query('example.com', Type::Mx) as $mx) {
    echo $mx->preference, ' ', $mx->exchange, "\n";
}
```

`resolve()` returns the addresses to connect to, best first, not every address of the name. `Tcp::connect()` of `psr-components/async` takes that list. `new Resolver(servers: ...)` asks only the servers you give it, each an IP address with an optional port.

## Usage

- **`resolve($name)`** returns at most the first 64 addresses of each family, sorted by RFC 6724 with the two families interleaved. When IPv4 has answered with an address and IPv6 has not answered 50 ms later, it returns the IPv4 addresses alone (RFC 8305). The next call asks IPv6 again. The package's own client looks in the hosts file, then asks its servers through the search list. A system service applies its own hosts file and search list. An IP address returns in its canonical text, with no lookup. A name with no address throws `NameNotFound`.
- **`query($name, $type)`** returns every record of that type for exactly that name, after it follows aliases. It uses no hosts file and no search list. `$type` is a `Type` or a number from 0 to 65,535. `ResolverInterface::query()` takes only the number, such as `Type::Mx->value`. `Type::Cname` and `Type::Any` follow no alias, and from name servers return only the records the name itself owns. A name that does not exist, or has no record of that type, returns `[]`.
- **`reverse($address)`** returns the valid host names of an address. `query()` with `Type::Ptr` returns every PTR record unchanged.
- **Timeouts.** `serverTimeout`, 5 seconds by default, bounds one try at one server. `attempts`, 2 by default, is how many times the resolver goes through its servers. The `timeout` of a call bounds the whole call and throws `LookupTimedOut` when it passes. Each timeout is a finite number of seconds, greater than 0 and at most 86,400. [Timeouts and clocks](docs/system.md#timeouts-and-clocks) says which clock measures each. A scope's timeout or cancellation around a call passes through as async's `TimedOut` or `Cancelled`. No other async exception leaves a lookup.
- **The cache.** The package's own client keeps answers for their TTL, in memory and in the PSR-16 cache you pass as `cache`. See [Caching](docs/caching.md).
- **Logs and events.** A PSR-3 `logger` gets each question at `debug`. It gets a `warning` when the resolver puts a silent or unreachable server after the others, and a `notice` when the package's own client takes over from a system service. A PSR-14 dispatcher passed as `events` receives `Events\QuestionAnswered` or `Events\QuestionFailed` for each question put to a source, with its `source`, `server` and `seconds`. An answer also has `exists`, which tells "no such name" from "nothing of that type" where the source can.
- **Closing.** `close()` closes the resolver's sockets. A lookup it cuts off, and every later call, throws `ResolverClosed`.
- **Tasks and runtimes.** Share one resolver among the tasks of a program. Give a nested runtime a resolver of its own, and fork between lookups, not during one. See [Runtimes and forks](docs/system.md#runtimes-and-forks).

```php
use PsrComponents\Dns\Exceptions\{LookupFailed, LookupTimedOut, NameNotFound};
use PsrComponents\Dns\Resolver;

$dns = new Resolver(servers: ['192.0.2.53'], search: ['corp.example'], serverTimeout: 2, logger: $logger);

try {
    $addresses = $dns->resolve('db', timeout: 5);
} catch (NameNotFound) {
    $addresses = [];
} catch (LookupFailed | LookupTimedOut $failed) {
    foreach ($failed->tries as $try) {
        $logger->warning('{server}: {outcome}', $try);
    }

    throw $failed;
}
```

The resolver asks for `db.corp.example` and then `db`, each for both families at once. When a server answers "no such name" for both, the search goes on. When a server fails, the lookup ends with `LookupFailed` and tries no other suffix.

[The system resolver](docs/system.md) covers what `Resolver::system()` asks on each system, the files it reads, and zones. [Records](docs/records.md) lists every record class and how to build one.

## Testing

```php
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Dns\Testing\FakeResolver;

function primaryAddress(ResolverInterface $resolver, string $host): string
{
    $addresses = $resolver->resolve($host);
    $ipv4 = array_filter($addresses, static fn(string $address): bool => !str_contains($address, ':'));

    return $ipv4 === [] ? $addresses[0] : reset($ipv4);
}

$resolver = new FakeResolver();
$resolver->returns('db.example.com', ['2001:db8::7', '192.0.2.7']);

expect(primaryAddress($resolver, 'db.example.com'))->toBe('192.0.2.7');
$resolver->assertResolved('db.example.com');
```

`FakeResolver` implements only `ResolverInterface`: it has no `timeout` argument and no `reverse()`.

- `returns()` answers `resolve()`, `records()` answers `query()`, and `fails()` makes both throw the exception you give it.
- A name it was not told of throws `NameNotFound` from `resolve()` and returns `[]` from `query()`. `resolve()` returns an IP address in its canonical text.
- Names match without regard to letter case or a trailing dot.
- `resolved()` and `queried()` return the recorded calls. `reset()` forgets the calls and keeps the answers.
- A failed `assertResolved()`, `assertQueried()` or `assertNothingAsked()` throws `Testing\AssertionFailed`, an `AssertionError`.
- A list of addresses that is empty or holds something other than an IP address throws `Testing\InvalidExpectation`. So does a record of the wrong type.

## Errors

| Exception           | Thrown when                                                                                                                        |
| ------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `NameNotFound`      | `resolve()` found no address for the name, or `reverse()` no name for the address; carries `name`                                  |
| `LookupFailed`      | no server answered usefully (failure, refusal, nonsense, or an unreachable server); carries `name`, `type` and `tries`             |
| `LookupTimedOut`    | every try stayed silent, or the call's `timeout` passed; carries `name`, `type`, `seconds` and `tries`                             |
| `InvalidName`       | the name cannot be a DNS name, or is outside ASCII and ext-intl is not loaded; `reason` says which                                 |
| `InvalidOption`     | an argument is wrong (a server that is not an address, a type out of range, an address `reverse()` cannot read); `option` names it |
| `SystemUnsupported` | `Resolver::system()` runs on Windows; pass `servers` to `new Resolver()`                                                           |
| `ResolverClosed`    | a lookup on, or cut off by, a closed resolver                                                                                      |

`tries` lists what each server did in each try, in order. `NameNotFound` implements `NameNotFoundExceptionInterface`, and all seven implement `ResolverExceptionInterface`. `InvalidName` and `InvalidOption` extend `InvalidArgumentException`, and the rest extend `RuntimeException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/dns/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
