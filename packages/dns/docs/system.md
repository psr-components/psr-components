# The system resolver

`Resolver::system()` resolves as the machine does. It asks the system's resolver service where it can reach one without blocking. Otherwise it uses the package's own client, configured from `/etc/resolv.conf` and the hosts file.

## Where an answer comes from

`Resolver::system()` chooses once, when you call it, by the system PHP reports and by whether the service's socket is there:

| System                                | `resolve()`, `query()` and `reverse()`                                     |
| ------------------------------------- | -------------------------------------------------------------------------- |
| macOS, with mDNSResponder's socket    | mDNSResponder, at `/var/run/mDNSResponder` or the path in `DNSSD_UDS_PATH` |
| Linux, with systemd-resolved's socket | systemd-resolved, at `/run/systemd/resolve/io.systemd.Resolve`             |
| Any other system, or no socket        | the package's own client                                                   |
| Windows                               | `SystemUnsupported`                                                        |

`query()` needs systemd 256 or later. On an older systemd, the resolver logs one `notice` and sends every `query()` to the package's own client.

`new Resolver(servers: ...)` always uses the package's own client. It takes the servers, search list and hosts option from its arguments, and reads no `resolv.conf`.

Two kinds of name are special:

- A name under `onion` is never looked up (RFC 7686): `resolve()` throws `NameNotFound` and `query()` returns `[]`.
- `localhost` and the names under `invalid` go to the service, which answers them itself. The package's own client answers them by rule: `localhost` and every name under it are `127.0.0.1` and `::1`, and a name under `invalid` has nothing.

With a service:

- One resolver has at most 32 requests at the service at once. The others wait their turn.
- The package [never caches](caching.md) its answers.
- Events and logs carry `Source::System`, with the path of the socket as the server.
- From mDNSResponder, the `exists` of an event is `true` when a record arrived and `null` otherwise. From systemd-resolved, "no such name" gives `false` and "nothing of that type" gives `true`.

### When it falls back

A lookup goes to the package's own client when the service:

- has no socket, or refuses the connection, as a service with a full backlog does
- ends the connection before its reply is complete
- sends bytes outside its protocol: a reply of the wrong version, length or shape, or a refusal of the request itself

The resolver then logs one `notice` and leaves the service alone for 30 seconds.

An answer within the service's protocol never falls back, and the next lookup asks the service again:

- A name the service does not know throws `NameNotFound` from `resolve()` and returns `[]` from `query()`.
- A failure of the service, or a record from it that cannot be read, throws `LookupFailed`.
- A service that accepts the request and says nothing until the time is up throws `LookupTimedOut`. So does the `QueryTimedOut` of systemd-resolved.

## The two files

The package's own client reads two files with ordinary reads, the only blocking calls in the package.

- **`/etc/resolv.conf`** (`Resolver::system()` only): up to three `nameserver` lines with an IP address, the `search` or `domain` line, and the options `ndots` (at most 15), `timeout` (1 to 30 seconds), `attempts` (1 to 5) and `rotate`, as glibc reads them. `LOCALDOMAIN` replaces the search list and `RES_OPTIONS` adds options after the file's. A file with no server, or no file, means `127.0.0.1` and `::1` on port 53.
- **`/etc/hosts`** (both, unless `new Resolver()` gets `hosts: false`): every address the file lists for a name, in both families, with any zone. Names match without regard to letter case or a trailing dot. `reverse()` returns every valid host name the file lists for the address. Text after `#` is a comment, and a line whose first word is not an IP address is skipped.

The client looks at each file at most once in 5 seconds, and reads it again when its modification time or size has changed. A missing file reads as empty. When the servers in `resolv.conf` change, [the cache follows](caching.md#scope).

## The two numbers

`Resolver::system()` takes `serverTimeout` and `attempts` from its arguments, then from `resolv.conf` and `RES_OPTIONS`, then from the [defaults](../README.md#usage). `new Resolver()` takes them as arguments.

- **The package's own client** gives each server `serverTimeout` for each try and goes through the list of servers `attempts` times. A lookup that nobody answers takes `attempts` × servers × `serverTimeout`, the `seconds` of its `LookupTimedOut`. For 30 seconds, the client asks a silent or unreachable server after the others, with one `warning` in the log.
- **A service** gets one deadline for each request: `serverTimeout`, read from the arguments or `resolv.conf` as the request starts. `attempts` does not apply to it.

## Timeouts and clocks

Three clocks apply:

- **Real time** bounds every socket operation, so `serverTimeout` is real seconds under any clock, a `FakeClock` included.
- **The runtime's clock** bounds a scope, so the `timeout` of a call follows it: under a virtual clock it passes in virtual time.
- **The resolver's PSR-20 clock** is the `clock` argument, or the system clock. It decides how long an answer is cached, the 30 seconds a silent server or an unusable service is left alone, the 10 seconds an idle TCP connection is kept, and the 5 seconds between looks at a file. The resolver reads this clock and never waits on it, so a test advances a `FakeClock` to move past any of them.

## A server with nothing listening

A server whose port refuses a query is unreachable, and the client asks the next server at once. A lookup whose only server refuses throws `LookupFailed` with no pause between tries. A silent server still costs its whole `serverTimeout`, and a lookup that meets only silent servers throws `LookupTimedOut`.

The system's report of a refused port is not authenticated. A forger must guess the source port of each try. A forged report acts as a real one, and never makes the resolver answer something false. The resolver [does not keep](caching.md#how-long-an-answer-is-kept) a failure whose every try found its server unreachable, so the next lookup asks again. Async's [sockets documentation](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/sockets.md#limits) describes the false report a socket can give at its first receive, or without ext-sockets.

## Runtimes and forks

Outside any runtime, a call runs on async's default runtime and returns once it is complete. Share one resolver among every task of a program: it sends a question that several tasks ask only once, and keeps its TCP connections. You can keep a resolver from one runtime to the next.

Give a nested runtime a resolver of its own, in a forked child too. A runtime started inside a task stops the outer runtime until it ends. A lookup in the inner runtime that waits behind a task of the outer runtime is never served, and the run ends in async's `Deadlock`. The lookup waits when that task has the same question in flight, or when the outer tasks hold all 32 turns at the servers.

Fork between lookups, not during one. A resolver made before a fork, or in the child, works in the child. The child gets connections of its own, and the inherited ones stay open for the parent. A lookup in progress at the fork also finishes in the child, on a socket it shares with the parent. Its reply can reach either process, and `close()` in the child does not interrupt it. Async's rules for [forking](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/backends.md#forking) cover a stream the child opens outside this package.

## Windows

On Windows, `Resolver::system()` throws `SystemUnsupported`: pass the servers to `new Resolver()`. The `hosts` option reads `/etc/hosts`, so the Windows hosts file is not read.

## Zones

A link-local IPv6 address needs its zone, the interface it is reached through.

- A server can carry a zone: `'fe80::53%en0'`, or `'[fe80::53%en0]:5353'` with a port. A zone has 1 to 32 characters, each a letter, a digit, `.`, `_` or `-`.
- `resolve()` returns an address that has a zone with that zone.
- From both services, a link-local IPv6 address carries the index of its interface as its zone, as in `fe80::1%4`. This applies to what `resolve()` returns and to the `address` of an `Aaaa` record.
- `reverse()` drops the zone from its address and asks for the names of the address alone.
