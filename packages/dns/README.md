# psr-components/dns

A non-blocking DNS resolver for PHP 8.5. It turns a host name into the addresses to try, answers a query for any record type and names an address, and it suspends only the task that asks, never the process. `Resolver::system()` asks the machine's own service where there is one, mDNSResponder on macOS and systemd-resolved on Linux, so it answers as the rest of the machine does; elsewhere, and for servers you name, it is a DNS client of its own over UDP and TCP, with a cache. [Its benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#dns) compare it with amphp/dns and react/dns.

## Installation

```bash
composer require psr-components/dns
```

A name outside ASCII, such as `bücher.example`, needs ext-intl, which converts it to its `xn--` form in lower case. Without ext-intl such a name throws `InvalidName`, and its `xn--` form works as any other name.

## Quickstart

```php
use PsrComponents\Dns\{Resolver, Type};

$addresses = Resolver::system()->resolve('example.com');

$dns = new Resolver(servers: ['192.0.2.53', '[2001:db8::53]:5353']);

foreach ($dns->query('example.com', Type::Mx) as $mx) {
    echo $mx->preference, ' ', $mx->exchange, "\n";
}
```

`resolve()` returns addresses to connect to, best first, not every address the name has: at least one IP address, sorted by RFC 6724 with the two families interleaved, which is the list `Tcp::connect()` of `psr-components/async` takes for its RFC 8305 attempts. It asks for both families at once, and when IPv4 has answered with an address and IPv6 has not answered 50 ms later, it returns the IPv4 addresses alone, as RFC 8305 says, ends the IPv6 question and asks it again at the next call. It takes at most 64 addresses of each family, the first the answer gives, since a client tries a handful and ordering thousands would hold up every task of the process; `query()` returns every record. `new Resolver(servers: ...)` asks only the servers it is given, each an IP address with an optional port, never a name.

## Usage

- **Three calls.** `resolve($name)` returns the addresses to connect to for a name, of both families, or of IPv4 alone when IPv6 has not answered 50 ms after IPv4 answered with an address. The package's own client looks in the hosts file and then asks its servers, through the search list, and a system service applies its own. A name that is already an IP address comes back in its canonical text without a question, and a name with no address throws `NameNotFound`. `query($name, $type)` takes a `Type` or any number from 0 to 65,535 (`ResolverInterface::query()` takes the number only, so through the interface pass `Type::Mx->value`) and returns the records of that type for exactly that name, after following aliases, with no hosts file and no search list (`Type::Cname` and `Type::Any` follow no alias, and from name servers return only the records the name itself owns); it returns `[]` both for a name that does not exist and for one without that type. `reverse($address)` returns the host names of an address, keeping only those that are valid host names, and drops a zone from the address it is given; `query()` with `Type::Ptr` returns every PTR record as it is.
- **Two timeouts.** `serverTimeout` (5 seconds by default) is how long one server has for one try, in real time, and `attempts` (2) is how many times the list of servers is gone through. A call's `timeout` bounds the whole call on the runtime's clock and throws `LookupTimedOut` when it passes. Each is a finite number of seconds greater than 0 and at most 86,400. A scope's timeout or cancellation around a call passes through as async's `TimedOut` or `Cancelled`; no other exception of async's leaves a lookup.
- **What went wrong.** `NameNotFound` means the name has nothing, `LookupFailed` that no server answered usefully (a failure, a refusal, nonsense, or a server that cannot be reached), and `LookupTimedOut` that nobody answered. The last two carry `tries`, what each server did in each try, in order.
- **The cache.** Answers of the package's own client are kept in memory for their TTL, and in a PSR-16 cache when `cache` is given, so processes share them. What a system service answers is not cached by the package. [Caching](docs/caching.md) gives the lifetimes and the key, and says what is never shared.
- **Logs and events.** A PSR-3 `logger` hears each question at `debug`, a `warning` when a server is set aside for staying silent or for being unreachable, and a `notice` when a system service cannot be used and the package's own client takes over. A PSR-14 dispatcher given as `events` receives `Events\QuestionAnswered` or `Events\QuestionFailed` for each question put to a source, with its `source`, `server`, `seconds` and, for an answer, `exists`, which tells "no such name" from "nothing of that type" where the source can.
- **Closing.** `close()` closes the resolver's sockets. A lookup it cuts off, and every later call, throws `ResolverClosed`.
- **Tasks and runtimes.** One resolver serves every task of a program and may be kept from one runtime to the next; every call also works outside a runtime and returns once it is complete. A runtime nested inside a task of another needs a resolver of its own, and a fork belongs between lookups, not inside one: [the system resolver](docs/system.md#runtimes-and-forks) says why.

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

The resolver asks for `db.corp.example` and then `db`, each for both families at once. A server that answers "no such name" for both is an answer, and the search goes on; a server that fails ends the lookup with `LookupFailed`, and no other suffix is tried. [The system resolver](docs/system.md) covers what `Resolver::system()` asks on each system and when it falls back, the two files it reads, forks and nested runtimes, and zones; [Records](docs/records.md) lists every record class and how to build one.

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

`FakeResolver` implements `ResolverInterface` and nothing more, so code that takes the interface can be tested with it: it has no `timeout` argument and no `reverse()`. `returns()` answers `resolve()`, `records()` answers `query()` and `fails()` makes both throw what it is given. A name it was not told of is `NameNotFound` from `resolve()` and `[]` from `query()`, as with the real resolver, and an IP address comes back from `resolve()` in its canonical text. Names match without regard to letter case or a trailing dot. `resolved()` and `queried()` return the calls it recorded, and `reset()` forgets them and keeps what it was told. A failed `assertResolved()`, `assertQueried()` or `assertNothingAsked()` throws `Testing\AssertionFailed`, an `AssertionError`; a list of addresses that is empty or holds something other than an IP address, or a record of the wrong type, throws `Testing\InvalidExpectation`.

## Errors

| Exception           | Thrown when                                                                                                                                                           |
| ------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `NameNotFound`      | `resolve()` found no address for the name, or `reverse()` no name for the address; carries `name`                                                                     |
| `LookupFailed`      | no server answered usefully (failure, refusal, nonsense, or a server that cannot be reached); carries `name`, `type` and `tries`, what each server did                                 |
| `LookupTimedOut`    | no answer arrived: every try stayed silent, or the call's `timeout` passed; carries `name`, `type`, `seconds` and `tries`                                             |
| `InvalidName`       | the name cannot be a DNS name, or is outside ASCII and ext-intl is not loaded; `reason` says which                                                                    |
| `InvalidOption`     | a constructor, call or record builder argument is wrong (a server that is not an address, a type out of range, an address `reverse()` cannot read); `option` names it |
| `SystemUnsupported` | `Resolver::system()` on a system whose configuration the package cannot read (Windows); says to pass `servers`                                                        |
| `ResolverClosed`    | a lookup on, or cut off by, a closed resolver                                                                                                                         |

`NameNotFound` implements `NameNotFoundExceptionInterface`, and all seven implement `ResolverExceptionInterface`. `InvalidName` and `InvalidOption` extend `InvalidArgumentException`, and the rest extend `RuntimeException`.

---

Part of [psr-components](https://github.com/psr-components/psr-components) · [Changelog](https://github.com/psr-components/psr-components/blob/main/CHANGELOG.md) · [Coverage](https://github.com/psr-components/psr-components/blob/coverlint/tree/packages/dns/README.md) · Dual-licensed under [MIT](LICENSE-MIT) or [Apache-2.0](LICENSE-APACHE).
