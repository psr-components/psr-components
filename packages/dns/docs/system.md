# The system resolver

`Resolver::system()` resolves as the machine it runs on does. Where the system has a resolver service it can reach without blocking, it asks that service, and otherwise it is the package's own client, configured from `/etc/resolv.conf` and the hosts file. This page covers what it asks on each system and when it falls back, the two files it reads, where its two numbers come from, timeouts and clocks, forks and nested runtimes, and zones.

## Where an answer comes from

`Resolver::system()` chooses once, when it is called, by the system PHP reports and by whether the service's socket is there:

| System                                | `resolve()`, `query()` and `reverse()`                                                                                                                 |
| ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------ |
| macOS, with mDNSResponder's socket    | mDNSResponder, at `/var/run/mDNSResponder` or the path in `DNSSD_UDS_PATH`, as Apple's own client reads it                                             |
| Linux, with systemd-resolved's socket | systemd-resolved, at `/run/systemd/resolve/io.systemd.Resolve`; `query()` needs systemd 256 or later, and before that goes to the package's own client |
| Any other system, or no socket        | the package's own client, configured from `resolv.conf` and the hosts file                                                                             |
| Windows                               | `SystemUnsupported`                                                                                                                                    |

`new Resolver(servers: ...)` always uses the package's own client, with the servers, search list and hosts option it is given, and reads no `resolv.conf`.

Before any of them, a name that is already an IP address is returned in its canonical text, and a name under `onion` is never looked up (RFC 7686): `resolve()` throws `NameNotFound` and `query()` returns `[]`. `localhost` and the names under `invalid` go to the service, which answers them itself. The package's own client answers them by rule, without asking anyone: `localhost` and every name under it are `127.0.0.1` and `::1`, and a name under `invalid` has nothing.

**mDNSResponder.** One connection to its socket for each request. `resolve()` asks for both families in one request; when IPv4 has an address and IPv6 has none 50 ms later, it ends the request by closing its connection and returns IPv4 alone. `query()` and `reverse()` send a record request, `reverse()` for the PTR records of the address's `in-addr.arpa` or `ip6.arpa` name. mDNSResponder says "no such record" alike of a name that does not exist and of one without that type, so the `exists` of its events is `true` when a record arrived and `null` otherwise.

**systemd-resolved.** One connection to its socket for each call, over its Varlink interface. `resolve()` calls `ResolveHostname` once for each family, at the same time, and when the IPv4 call has returned addresses and the IPv6 call has not returned 50 ms later, it ends the IPv6 call by closing its connection and returns IPv4 alone. `reverse()` calls `ResolveAddress` and `query()` calls `ResolveRecord`. Its answers "no such name" and "no such record" both mean that nothing is there, and `exists` tells them apart, `false` for the first and `true` for the second; `QueryTimedOut` is `LookupTimedOut` and its other errors are `LookupFailed`. A systemd-resolved without `ResolveRecord` sends every `query()` of that resolver to the package's own client from then on, with one `notice` in the log, and still resolves and names.

At most 32 requests are at a service at once for one resolver, and the others wait their turn. What a service answers is never cached by the package: the service keeps its own cache and knows when the network changes. Its answers reach the events and the log with `Source::System` and the path of its socket as the server.

### When it falls back

A service that cannot be used is not an answer. That covers a socket that is gone or refuses the connection, a service whose backlog is full, which refuses a connect at once, a connection it ends before its reply is complete, and bytes outside its protocol: a reply of the wrong version, length or shape, or a refusal of the request itself. The lookup then goes to the package's own client, configured from `resolv.conf` and the hosts file, one `notice` is logged, and the service is left alone for 30 seconds by the resolver's clock, after which it is asked again.

Whatever the service answers within its protocol is an answer, and none of it falls back. A name it does not know is `NameNotFound` from `resolve()` and `[]` from `query()`. Its failure, or a record it hands over that cannot be read, is that lookup's `LookupFailed`. A service that accepts the request and says nothing until the time is up is `LookupTimedOut`. The next lookup asks the service again.

## The two files

The package's own client reads two files, with ordinary reads that block for some microseconds on a file the kernel has cached. They are the only blocking calls in the package.

- **`/etc/resolv.conf`** (`Resolver::system()` only): up to three `nameserver` lines with an IP address, the `search` or `domain` line, and the options `ndots` (at most 15), `timeout` (1 to 30 seconds), `attempts` (1 to 5) and `rotate`, as glibc reads them. `LOCALDOMAIN` replaces the search list and `RES_OPTIONS` adds options after the file's. A file with no server, or no file, means `127.0.0.1` and `::1` on port 53, which is what glibc and Go assume.
- **`/etc/hosts`** (both, unless `new Resolver()` is given `hosts: false`): every address the file lists for a name, of both families and with any zone, matched without regard to letter case or a trailing dot; `reverse()` returns every name the file lists for the address that is a valid host name. Text after `#` is a comment, and a line whose first word is not an IP address is skipped.

Each file is looked at no more than once in 5 seconds by the resolver's clock, and read again when its modification time or its size has changed; a file that is missing reads as empty. A lookup after `resolv.conf` is rewritten goes to the new servers, and when the servers change the memory cache is emptied, as [Caching](caching.md#scope) says.

## The two numbers

`serverTimeout` and `attempts` of `Resolver::system()` come from its arguments, then from `resolv.conf` and `RES_OPTIONS`, then from the defaults: 5 seconds for `serverTimeout` and 2 for `attempts`. `new Resolver()` takes them as arguments, with the same defaults.

The package's own client gives each server `serverTimeout` for each try and goes through the list of servers `attempts` times, so a lookup that nobody answers takes `attempts` × servers × `serverTimeout`, and that product is the `seconds` of its `LookupTimedOut`. A server that stayed silent or that the network reported unreachable is asked after the others for 30 seconds by the resolver's clock, with one `warning` in the log for either reason. A service gets one deadline for each request, its `serverTimeout`, read from the arguments or `resolv.conf` as each request starts, and `attempts` does not apply to it.

## Timeouts and clocks

Three clocks are at work, and each decides something else.

- **Real time** bounds every socket operation, so `serverTimeout` is real seconds under any clock, a `FakeClock` included.
- **The runtime's clock** bounds a scope, so a call's `timeout` follows it: under a virtual clock it passes in virtual time.
- **The resolver's PSR-20 clock**, the `clock` argument and the system's otherwise, decides how long an answer is cached, the 30 seconds a silent server or an unusable service is left alone, the 10 seconds an idle TCP connection is kept, and the 5 seconds between looks at a file. The resolver reads it and never waits on it, so a test advances a `FakeClock` to move past any of them.

## A server with nothing listening

The system reports a refused port to the socket a query was sent on, and the client reads that report: it asks the next server at once, and asks that one after the others for 30 seconds, with one `warning`. A lookup whose only server refuses throws `LookupFailed` in milliseconds, with no pause between tries, as glibc's and Go's resolvers do. A server that is silent for its whole `serverTimeout` still costs it, and a lookup that only silent servers meet throws `LookupTimedOut`.

The report is not authenticated. Forging one costs a guess at the query's source port for each try, since each try sends from a socket of its own. Where another server is left, it gains that this lookup asks that server at once and that every lookup of the resolver asks the reported one after the others for 30 seconds. Where none is, the lookup fails with `LookupFailed`. Nothing false is ever answered, and a failure whose every try found its server could not be reached is not remembered, so the next lookup asks again. Async's [sockets documentation](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/sockets.md#limits) describes the false report a socket can give at its first receive, the only one most tries make, or without ext-sockets.

## Runtimes and forks

Every call works inside a task, where it suspends only that task, and outside any runtime, where it runs on async's default runtime and returns once it is complete. One resolver is meant to be shared by every task of a program, which is what lets it send a question several tasks ask once and keep its TCP connections, and it may be kept from one runtime to the next.

A runtime started inside a task of another stops the outer one until it ends. A lookup in the inner runtime that waits behind a task of the outer one, for a question that task already has in flight or for one of the 32 turns at the servers that the outer runtime's tasks hold, can never be served, and the run ends in async's `Deadlock`. This holds in a forked child too. Give a nested runtime a resolver of its own.

A resolver made before a fork, or in the child, works in the child: it notices the new process and gives the child connections of its own, leaving those it inherited open for the parent. Fork between lookups, not during one. A task that was in the middle of a lookup at the fork is copied into the child with PHP's Fibers and finishes there on a socket it shares with the parent, so the reply can reach either process, and `close()` in the child does not interrupt it. A stream the child opens for itself, outside this package, is under async's own rules for [forking](https://github.com/psr-components/psr-components/blob/main/packages/async/docs/drivers.md#forking).

## Windows

`Resolver::system()` throws `SystemUnsupported` on Windows, whose configuration the package cannot read: pass the servers to `new Resolver()` instead. Its hosts option reads `/etc/hosts`, which Windows does not have, so the Windows hosts file is not read.

## Zones

A link-local IPv6 address needs its zone, the interface it is reached through.

- A server may carry one: `'fe80::53%en0'`, or `'[fe80::53%en0]:5353'` with a port. A zone is 1 to 32 characters long, and each of them is a letter, a digit or one of the three marks `.`, `_` and `-`.
- `resolve()` of an address with a zone returns it with that zone, and the hosts file keeps the zone of the addresses it lists.
- From both services, a link-local IPv6 address carries the index of its interface as its zone, as in `fe80::1%4`, in what `resolve()` returns and in an `Aaaa` record's `address`.
- `reverse()` drops the zone from the address it is given and asks for the names of the address alone.
