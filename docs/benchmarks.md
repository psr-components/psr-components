# Benchmarks

[phpbench](https://github.com/phpbench/phpbench) measures each package against the most widely used implementations of its PSR. Run the benchmarks with `composer bench:linux`, with `composer bench:linux:jit` for the tracing JIT, or with `composer bench` on your own machine.

CI runs the same benchmarks on every change. It fails a change that makes psr-components take more than 1.10 times the fastest competitor's time on a gated row. A section names what CI reports without gating, and CI gates every other comparison with a competitor. CI reports the tracing JIT without gating.

Unless a section says otherwise:

- A figure is the fastest iteration of one run in the benchmark image, on Linux on Apple silicon.
- The benchmark image is built from `tools/bench/Dockerfile` on the pinned `php:8.5-cli` Docker image. It runs PHP 8.5.13 with OPcache on, the JIT off, assertions compiled out, and APCu, `psr_http` and ext-sockets enabled.
- A run marked `assertions on` came before the benchmarks compiled assertions out. Its figures have not been measured again.
- `none` marks a library with no variant for the row.

## `http-message`

The competitors are nyholm/psr7, the fastest widely used implementation, and guzzlehttp/psr7.

Times from the run of 2026-12-20, assertions on:

| Operation                          | psr-components | Nyholm  | Guzzle  |
| ---------------------------------- | -------------- | ------- | ------- |
| Build a request with three headers | 1.22 μs        | 1.39 μs | 3.95 μs |
| `withHeader()`                     | 0.25 μs        | 0.26 μs | 0.46 μs |
| Parse a full URI                   | 0.40 μs        | 0.63 μs | 3.54 μs |
| Parse a URI with `%20` escapes     | 0.40 μs        | 0.51 μs | 2.42 μs |
| Build a response with a 1 KB body  | 0.61 μs        | 1.01 μs | 2.13 μs |
| Read a 64 KB body as a string      | 0.13 μs        | 1.35 μs | 1.98 μs |

The tracing JIT moves these ratios by up to about 20%, in both directions. With it, building a request measured 2% to 13% slower than Nyholm across runs, and the other operations stayed level or faster.

## `http-factory`

The competitors are nyholm/psr7's `Psr17Factory`, the fastest widely used implementation, and guzzlehttp/psr7's `HttpFactory`. CI reports `createStreamFromFile()` without gating: it checks the path with one `stat()` call to refuse a directory, where Nyholm opens the directory and fails on the first read.

Times from the run of 2026-12-20, assertions on:

| Operation                                     | psr-components | Nyholm  | Guzzle  |
| --------------------------------------------- | -------------- | ------- | ------- |
| `createRequest()` from a URI string           | 0.65 μs        | 0.87 μs | 2.71 μs |
| `createRequest()` from a `UriInterface`       | 0.35 μs        | 0.43 μs | 0.66 μs |
| `createResponse()`                            | 0.09 μs        | 0.15 μs | 0.21 μs |
| `createStream()` with 1 KB of JSON            | 0.08 μs        | 0.47 μs | 1.06 μs |
| `createStreamFromFile()`, then `close()`      | 2.38 μs        | 2.02 μs | 2.80 μs |
| `createUri()`                                 | 0.35 μs        | 0.41 μs | 1.99 μs |
| `createServerRequest()` with 18 server params | 0.69 μs        | 0.97 μs | 3.15 μs |

## `http-client`

The benchmarks compare `Client`, alone and inside `Client::resilient()`, with Guzzle 8.8 and Symfony HttpClient 8.2, both on ext-curl through their PSR-18 clients. Each reuses one client against a local keep-alive server, so connections stay open. The HTTP/2 rows run over TLS against nghttpd from nghttp2. Guzzle asks for HTTP/2 with `'version' => 2.0`, and Symfony negotiates it itself. CI reports the resilient column without gating.

Times from the run of 2026-12-27:

| Operation                           | psr-components | psr-components, resilient | Guzzle  | Symfony |
| ----------------------------------- | -------------- | ------------------------- | ------- | ------- |
| GET with a 1 KiB response           | 22 μs          | 23 μs                     | 45 μs   | 54 μs   |
| POST a 64 KiB body                  | 46 μs          | 46 μs                     | 85 μs   | 83 μs   |
| GET with a 1 MiB response           | 192 μs         | 190 μs                    | 249 μs  | 547 μs  |
| 20 GETs at once, 1 KiB each         | 502 μs         | 520 μs                    | 894 μs  | 675 μs  |
| GET with a 1 KiB response, HTTP/2   | 83 μs          | 82 μs                     | 106 μs  | 114 μs  |
| 20 GETs at once, 1 KiB each, HTTP/2 | 490 μs         | 500 μs                    | 1017 μs | 747 μs  |

When nothing fails, the decorators cost less than the run-to-run noise. The rows of 20 GETs send with `Client::concurrently()`, Guzzle's `sendAsync()` and Symfony's own `HttpClient`, each with its default limit per host. With no network latency to overlap, they measure each library's cost per request in a batch.

### A GET on a new connection

The row sends the 1 KiB GET with `Connection: close` to `127.0.0.1`. In every column, each revolution opens one TCP connection, sends the request, reads the response, and closes the connection. The host is an IP address, so no lookup runs.

`Client` closes the connection after such a request. libcurl keeps it open whatever the request says, so Guzzle and Symfony each use a client made with `CURLOPT_FORBID_REUSE`. A copy of the benchmark server that counts what it accepts showed one new connection for each revolution in every column.

CI reports the row without gating until its spread across CI's runners is known.

Times from the run of 2026-12-31:

| Operation                                     | psr-components | psr-components, resilient | Guzzle | Symfony |
| --------------------------------------------- | -------------- | ------------------------- | ------ | ------- |
| GET with a 1 KiB response on a new connection | 63 μs          | 63 μs                     | 71 μs  | 81 μs   |

The slowest of that run's five iterations took 71 μs for psr-components, 66 μs for the resilient client, 72 μs for Guzzle and 85 μs for Symfony. That is 2.3% to 12.2% slower than the fastest.

### HTTP/3

The HTTP/3 rows run against Caddy 2.11.9 (quic-go) over loopback, with the server's own 1,452-byte datagram cap. The server is not nginx, which on loopback probes the 65,536-byte MTU and sends jumbo datagrams. That hides the cost each packet has on a real network.

Guzzle asks for HTTP/3 with `'version' => 3.0` and Symfony with `'http_version' => '3.0'`, both through libcurl's HTTP/3. The psr-components column is `Client` with `Http3::Only` and the [`psr_http` extension](../extensions/http/README.md), which runs the QUIC transport in C. The rows run only where the image's libcurl has HTTP/3 and `caddy` is on `PATH`.

Times from the run of 2026-12-27:

| Operation                   | psr-components | Guzzle  | Symfony |
| --------------------------- | -------------- | ------- | ------- |
| GET with a 1 KiB response   | 195 μs         | 201 μs  | 212 μs  |
| GET with a 1 MiB response   | 1301 μs        | 1481 μs | 1811 μs |
| 20 GETs at once, 1 KiB each | 1088 μs        | 1604 μs | 1383 μs |

Without the extension, `Client` runs QUIC in PHP. After the gated run, `composer bench:linux` measures the HTTP/3 rows again on that transport, and CI reports them without gating. Each figure is the median of the fastest iterations of nine runs with ext-sockets loaded, on 2027-01-01 ([against the tree before QUIC on async's UDP socket](#against-the-tree-before-quic-on-asyncs-udp-socket)):

| Operation                   | psr-components, PHP transport | Guzzle  | Symfony |
| --------------------------- | ----------------------------- | ------- | ------- |
| GET with a 1 KiB response   | 261 μs                        | 198 μs  | 210 μs  |
| GET with a 1 MiB response   | 8156 μs                       | 1479 μs | 1790 μs |
| 20 GETs at once, 1 KiB each | 2384 μs                       | 1587 μs | 1325 μs |

### Against the tree before async's sockets

`Client` opens and reads its TCP connections through `psr-components/async` and resolves host names through `psr-components/dns`. Nine pairs of runs on 2026-12-31 compared the tree with that change (After) with the tree before it, ffb040d1 (Before), taking turns between the two.

- Each figure is the median of the nine runs' fastest iterations.
- The spread is the gap between the slowest and the fastest of the nine Before runs, as a share of their median.
- A row is within the rule when After is at most Before times one plus the larger of 2% and the spread.

| Operation                                          | Before  | Spread | After   | After / before | Rule   |
| -------------------------------------------------- | ------- | ------ | ------- | -------------- | ------ |
| GET with a 1 KiB response                          | 22.3 μs | 3.5%   | 24.2 μs | 1.086          | over   |
| GET with a 1 KiB response, resilient               | 22.7 μs | 1.3%   | 24.2 μs | 1.068          | over   |
| POST a 64 KiB body                                 | 44.7 μs | 2.3%   | 48.9 μs | 1.095          | over   |
| POST a 64 KiB body, resilient                      | 45.1 μs | 3.3%   | 49.0 μs | 1.086          | over   |
| GET with a 1 MiB response                          | 188 μs  | 2.2%   | 200 μs  | 1.064          | over   |
| GET with a 1 MiB response, resilient               | 187 μs  | 1.9%   | 201 μs  | 1.074          | over   |
| 20 GETs at once, 1 KiB each                        | 493 μs  | 1.9%   | 529 μs  | 1.073          | over   |
| 20 GETs at once, 1 KiB each, resilient             | 501 μs  | 1.8%   | 541 μs  | 1.080          | over   |
| GET with a 1 KiB response, HTTP/2                  | 81.2 μs | 5.4%   | 84.1 μs | 1.036          | within |
| GET with a 1 KiB response, HTTP/2, resilient       | 82.6 μs | 14.2%  | 85.2 μs | 1.032          | within |
| 20 GETs at once, 1 KiB each, HTTP/2                | 478 μs  | 2.1%   | 513 μs  | 1.072          | over   |
| 20 GETs at once, 1 KiB each, HTTP/2, resilient     | 487 μs  | 1.5%   | 520 μs  | 1.067          | over   |
| GET with a 1 KiB response, HTTP/3                  | 185 μs  | 6.7%   | 187 μs  | 1.011          | within |
| GET with a 1 KiB response, HTTP/3, PHP transport   | 259 μs  | 1.9%   | 259 μs  | 1.002          | within |
| GET with a 1 MiB response, HTTP/3                  | 1268 μs | 4.4%   | 1287 μs | 1.015          | within |
| GET with a 1 MiB response, HTTP/3, PHP transport   | 8245 μs | 1.3%   | 8313 μs | 1.008          | within |
| 20 GETs at once, 1 KiB each, HTTP/3                | 1088 μs | 2.4%   | 1091 μs | 1.003          | within |
| 20 GETs at once, 1 KiB each, HTTP/3, PHP transport | 2357 μs | 1.8%   | 2366 μs | 1.004          | within |

The HTTP/1.1 and HTTP/2 rows cost 3% to 9% more, because each read and write passes through async's connection layer. 10 of the 12 are over the rule: 6% to 9% slower, which is 4.1% to 7.0% more than the rule allows. The two HTTP/2 rows of a GET with a 1 KiB response are 3.2% and 3.6% slower and within the rule, which their spread widens. The HTTP/3 rows are within the rule.

Every gated row still passes against the competitors. In the run of 2026-12-31, `Client` took these multiples of the faster competitor's time:

- HTTP/1.1: 0.54 for a GET with a 1 KiB response, 0.59 for a POST of 64 KiB, 0.80 for a GET with a 1 MiB response and 0.83 for 20 GETs at once
- HTTP/2: 0.87 and 0.69
- HTTP/3: 1.08, 0.85 and 0.81

### Against the tree before QUIC on async's UDP socket

The PHP QUIC transport sends and receives its datagrams on `Net\Udp` of `psr-components/async`. Where ext-sockets is loaded, `Net\Udp` reads a connected socket through it from the socket's second receive. Nine pairs of runs on 2027-01-01 compared the tree with that change, ae88bd00 (After), with the tree before it, 7d2aeea9 (Before), taking turns between the two. The figures, the spread, and the rule are those of [the section before](#against-the-tree-before-asyncs-sockets).

A row marked no ext-sockets measures the path a PHP build without ext-sockets takes. It ran with an [ini directory](../CONTRIBUTING.md#benchmarks) that leaves ext-sockets out: `php-path-no-sockets.d` for the PHP transport and `no-sockets.d` for the rest. Every other row ran with ext-sockets loaded.

| Operation                                                          | Before   | Spread | After    | After / before | Rule   |
| ------------------------------------------------------------------ | -------- | ------ | -------- | -------------- | ------ |
| GET with a 1 KiB response, HTTP/3                                  | 189 μs   | 6.0%   | 190 μs   | 1.010          | within |
| GET with a 1 MiB response, HTTP/3                                  | 1287 μs  | 2.7%   | 1280 μs  | 0.995          | within |
| 20 GETs at once, 1 KiB each, HTTP/3                                | 1084 μs  | 2.3%   | 1089 μs  | 1.004          | within |
| GET with a 1 KiB response, HTTP/3, PHP transport                   | 258 μs   | 2.3%   | 261 μs   | 1.014          | within |
| GET with a 1 MiB response, HTTP/3, PHP transport                   | 8261 μs  | 1.2%   | 8156 μs  | 0.987          | within |
| 20 GETs at once, 1 KiB each, HTTP/3, PHP transport                 | 2363 μs  | 1.7%   | 2384 μs  | 1.009          | within |
| GET with a 1 KiB response, HTTP/3, PHP transport, no ext-sockets   | 259 μs   | 2.0%   | 264 μs   | 1.017          | within |
| GET with a 1 MiB response, HTTP/3, PHP transport, no ext-sockets   | 8272 μs  | 1.6%   | 8524 μs  | 1.031          | over   |
| 20 GETs at once, 1 KiB each, HTTP/3, PHP transport, no ext-sockets | 2375 μs  | 1.4%   | 2401 μs  | 1.011          | within |
| 1,000 echoes over UDP                                              | 5791 μs  | 6.1%   | 5848 μs  | 1.010          | within |
| 1,000 echoes over UDP, no ext-sockets                              | 5716 μs  | 4.4%   | 5871 μs  | 1.027          | within |
| An A lookup of a new name                                          | 27.7 μs  | 3.2%   | 27.1 μs  | 0.980          | within |
| `resolve()` of a new name                                          | 67.4 μs  | 2.1%   | 66.5 μs  | 0.987          | within |
| An A lookup the cache answers                                      | 1.76 μs  | 2.0%   | 1.76 μs  | 1.001          | within |
| 500 A lookups of new names at once                                 | 12455 μs | 3.2%   | 12301 μs | 0.988          | within |
| An A lookup of a new name, no ext-sockets                          | 27.7 μs  | 1.9%   | 27.1 μs  | 0.979          | within |
| `resolve()` of a new name, no ext-sockets                          | 67.3 μs  | 2.6%   | 66.7 μs  | 0.992          | within |
| An A lookup the cache answers, no ext-sockets                      | 1.75 μs  | 4.3%   | 1.76 μs  | 1.006          | within |
| 500 A lookups of new names at once, no ext-sockets                 | 12521 μs | 5.5%   | 12439 μs | 0.993          | within |

Every row but one is within the rule.

- With ext-sockets, the PHP transport takes 0.99 to 1.01 of the time it took before.
- The UDP echo and the lookups take at most 2.7% more on either path.
- The rows with the extension are unchanged, since that transport never uses `Net\Udp`.
- Without ext-sockets, a GET with a 1 MiB response on the PHP transport is over the rule. It is 3.1% slower (8,524 μs against 8,272 μs), against the 2% the rule allows. The other two rows without ext-sockets are 1.7% and 1.1% slower, within the rule.

On the row over the rule, both trees make the same two system calls for each datagram: a `stream_select()` that waits for nothing and a `stream_socket_recvfrom()`. An Excimer profile of the row in each tree puts the difference in the PHP frames that lead to them. Of a request:

- Before, the whole receive took 781 μs to 1,016 μs.
- After, the runtime's read of the stream, `StreamOperations::receive()`, took 907 μs to 1,076 μs. The two ranges overlap, so the profiles do not separate them.
- After, the transport's receive took 1,101 μs to 1,215 μs. Each of the about 800 datagrams of a request passes through `UdpDatagrams`, `Udp::receive()`, the runtime's internal interface for socket operations and its backend.

Every gated row still passes against the competitors in the run that follows.

## `http-handlers`

Each run passes a request through ten pass-through middleware and a fallback. A pipeline listed directly inside another has its entries copied into the outer chain when the outer one is built, so nesting costs nothing per request. CI reports the nested and container ID rows without gating.

Times from the run of 2026-12-19, assertions on:

| Implementation                             | Time per request |
| ------------------------------------------ | ---------------- |
| psr-components                             | 0.49 μs          |
| psr-components, nested in another pipeline | 0.51 μs          |
| psr-components, every entry a container ID | 1.20 μs          |
| relay/relay                                | 1.16 μs          |
| laminas-stratigility                       | 1.41 μs          |

## `container`

The Build column builds a 50-service graph from scratch, as PHP-FPM does on each request. The Request scope column gets a request's service: psr-components and Illuminate open a scope and build a scoped `Request` that the scope keeps for its lifetime. Symfony, PHP-DI and League have no scopes, so they build a non-shared `Request` on each call.

The plan file sits behind a release link, at `app/current/var/cache/plans.php` where `current` points to `releases/1`.

Times from the run of 2026-12-20, assertions on:

| Container                   | Build  | Request scope | `get()` of a built service |
| --------------------------- | ------ | ------------- | -------------------------- |
| psr-components, plan file   | 21 μs  | 0.44 μs       | 0.03 μs                    |
| psr-components, plans class | 13 μs  | 0.44 μs       | 0.03 μs                    |
| psr-components, runtime     | 69 μs  | 0.44 μs       | 0.03 μs                    |
| Symfony, compiled           | 7 μs   | 0.16 μs       | 0.04 μs                    |
| PHP-DI, compiled            | 15 μs  | 0.80 μs       | 0.04 μs                    |
| PHP-DI                      | 107 μs | 1.15 μs       | 0.04 μs                    |
| Illuminate                  | 112 μs | 1.32 μs       | 0.11 μs                    |
| League                      | 202 μs | 2.87 μs       | 0.81 μs                    |

Symfony and PHP-DI compile one container class for the whole app, where `writePlans()` generates code only for the services it plans. Most of the gap between the plan file and the plans class is the plan file's ownership checks.

From its second scope on, with or without plans, the container builds a scoped service whose constructor takes only services straight from the dependencies it found the first time. The three psr-components rows therefore take about the same time in the Request scope column.

CI gates only the runtime container's `get()` of a built service. It reports Build and the plan rows without gating until the plans close the gap with compiled containers, and Request scope because the containers do different work in it.

## `cache`

The benchmarks compare each pool with its symfony/cache 8.2 counterpart, reading or writing a small array: `MemoryPool` with `ArrayAdapter`, `ApcuPool` with `ApcuAdapter`, `FilesystemPool` with `FilesystemAdapter`, and the tagged read with a `TagAwareAdapter` over an `ArrayAdapter`. A row that ends in "with an expiry" uses an item that expires in an hour.

CI reports the APCu hit with an expiry without gating: `ApcuPool` keeps the exact expiry in each APCu record and checks it against the pool's clock, where `ApcuAdapter` stores the bare value and leaves expiry to APCu.

Times from the run of 2026-12-20, assertions on:

| Operation                                               | psr-components | Symfony |
| ------------------------------------------------------- | -------------- | ------- |
| `getItem()` hit in memory                               | 0.19 μs        | 0.23 μs |
| `getItem()` hit in memory, with an expiry               | 0.22 μs        | 0.25 μs |
| `getItem()` miss and `save()` in memory                 | 0.79 μs        | 1.00 μs |
| `getItem()` miss and `save()` in memory, with an expiry | 0.88 μs        | 1.10 μs |
| `Cache::get()` hit in memory                            | 0.22 μs        | 0.33 μs |
| `Cache::get()` hit in memory, with an expiry            | 0.32 μs        | 0.36 μs |
| `getItem()` hit on a tagged item in memory              | 0.43 μs        | 0.89 μs |
| `getItem()` hit in APCu                                 | 0.44 μs        | 0.47 μs |
| `getItem()` hit in APCu, with an expiry                 | 0.69 μs        | 0.47 μs |
| `getItem()` hit on the filesystem                       | 3.49 μs        | 3.67 μs |

## `simple-cache`

The benchmarks compare `SimpleCache` with symfony/cache 8.2's `Psr16Cache`. Each reads or writes a small array, over `MemoryPool` and `ArrayAdapter` unless the operation names another store: `ApcuPool` and `ApcuAdapter` in APCu, and `FilesystemPool` and `FilesystemAdapter` on the filesystem. A row that ends in "with a TTL" uses a value that expires in an hour.

Times from the run of 2026-12-20, assertions on, and for `setMultiple()` from a run on 2026-12-23:

| Operation                     | psr-components | Symfony |
| ----------------------------- | -------------- | ------- |
| `get()` hit                   | 0.19 μs        | 0.26 μs |
| `get()` hit, with a TTL       | 0.22 μs        | 0.29 μs |
| `get()` miss                  | 0.17 μs        | 0.24 μs |
| `set()`                       | 0.48 μs        | 0.90 μs |
| `set()`, with a TTL           | 0.50 μs        | 0.96 μs |
| `getMultiple()` of ten keys   | 2.53 μs        | 2.97 μs |
| `setMultiple()` of ten keys   | 5.14 μs        | 9.50 μs |
| `get()` hit in APCu           | 0.41 μs        | 0.50 μs |
| `get()` hit on the filesystem | 3.43 μs        | 3.67 μs |

## `log`

The benchmarks compare `Logger` with monolog's `StreamHandler` and `PsrLogMessageProcessor`, writing to `/dev/null` with one placeholder and one context value.

Times from the run of 2026-12-17, assertions on:

| Operation                             | psr-components | Monolog |
| ------------------------------------- | -------------- | ------- |
| Write a line record                   | 1.80 μs        | 3.19 μs |
| Write a JSON record                   | 1.66 μs        | 2.84 μs |
| Drop a record below the minimum level | 0.15 μs        | 0.52 μs |

## `event-dispatcher`

The benchmarks compare `EventDispatcher` with symfony/event-dispatcher, dispatching a fresh event each time.

Times from the run of 2026-12-20, assertions on:

| Operation                                                            | psr-components | Symfony |
| -------------------------------------------------------------------- | -------------- | ------- |
| Dispatch with no listeners                                           | 0.07 μs        | 0.08 μs |
| Dispatch an event nobody listens to, with listeners for other events | 0.07 μs        | 0.08 μs |
| Dispatch to one listener                                             | 0.11 μs        | 0.12 μs |
| Dispatch to ten listeners with mixed priorities                      | 0.32 μs        | 0.35 μs |

Over a `ListenerProvider`, `EventDispatcher` reads the listeners the provider has cached for an event class, without a call through the PSR-14 interface. It returns the event at once when no listener matches. It asks any other PSR-14 provider on every dispatch.

## `link`

Parse reads GitHub's four pagination links and finds `next`. Write writes five links with two relations and a title each. Build adds those five links to a set.

CI reports Build without gating, because Build measures validation as well as building: `Link` checks the href, every relation and every attribute as it's built, and symfony/web-link checks none of them.

Times from the run of 2026-12-20, assertions on:

| Implementation   | Parse   | Write   | Build   |
| ---------------- | ------- | ------- | ------- |
| psr-components   | 1.91 μs | 1.72 μs | 2.01 μs |
| symfony/web-link | 2.38 μs | 1.92 μs | 1.83 μs |
| fig/link-util    | none    | none    | 2.36 μs |

## `clock`

The benchmarks compare each clock with its symfony/clock 8.2 counterpart, both in UTC: `SystemClock` with `NativeClock`, and `FakeClock` with `MockClock`. CI reports two kinds of row without gating:

- `sleep(0)`, because both clocks return in about 27 ns, too close to the timer's resolution for a stable ratio
- the fake rows, because test doubles' speed matters only in tests

Times from the run of 2026-12-20, assertions on:

| Operation                                                                                    | psr-components | Symfony |
| -------------------------------------------------------------------------------------------- | -------------- | ------- |
| `now()`                                                                                      | 0.15 μs        | 0.22 μs |
| `now()`, formatted as RFC 3339                                                               | 0.34 μs        | 0.42 μs |
| `sleep(0)`                                                                                   | 0.03 μs        | 0.03 μs |
| `now()` on the fake                                                                          | 0.04 μs        | 0.07 μs |
| `sleep(0.25)` on the fake                                                                    | 0.35 μs        | 0.39 μs |
| Moving the fake an hour forward: `advance(new DateInterval('PT1H'))` and `modify('+1 hour')` | 0.16 μs        | 0.29 μs |

## `async`

The benchmarks compare the runtime with Revolt 1.1, AMPHP 3.1 on Revolt, and ReactPHP's event loop 1.6 with `react/async` 4.3, in the React column. Each does the same work through its own API. On PHP 8.5 all four wait on sockets with `stream_select()`, through the runtime's `Select` backend, Revolt's `StreamSelectDriver` and ReactPHP's `StreamSelectLoop`.

CI reports three rows without gating, for the reasons below the table: setting and clearing timeouts, starting a loop, and a connect whose first address is dead.

Times from the run of 2026-12-28, except three rows:

- 1,000 round trips while 500 idle sockets are watched: one run on 2026-12-30
- 1,000 TCP connections: a later run on 2026-12-30
- 1,000 echoes over UDP: one run on 2027-01-01, in the image that loads ext-sockets

| Operation                                                  | psr-components | Revolt    | AMPHP     | React     |
| ---------------------------------------------------------- | -------------- | --------- | --------- | --------- |
| Setting and clearing 10,000 timeouts                       | 5607 μs        | 4253 μs   | 7091 μs   | 2884 μs   |
| 1,000 tasks sleeping 0 to 999 μs each                      | 4139 μs        | 8395 μs   | 12050 μs  | 9107 μs   |
| Spawning and joining 1,000 tasks                           | 732 μs         | none      | 2708 μs   | 5331 μs   |
| Starting a loop and running two tasks that each yield once | 17.1 μs        | 32.1 μs   | 42.0 μs   | 20.6 μs   |
| Passing 10,000 values back and forth between two tasks     | 7631 μs        | none      | 14854 μs  | none      |
| 1,000 one-byte round trips over a socket pair              | 3441 μs        | 5000 μs   | none      | 6949 μs   |
| 1,000 round trips with a timeout on each wait              | 4459 μs        | 6333 μs   | none      | 8312 μs   |
| 1,000 round trips while 500 idle sockets are watched       | 60033 μs       | 64732 μs  | none      | 67193 μs  |
| 100 tasks yielding 1,000 times each                        | 25694 μs       | 105813 μs | 106222 μs | 242204 μs |
| 10,000 hand-offs on a condition with a timeout             | 7974 μs        | 9911 μs   | 25725 μs  | none      |
| 1,000 echoes over TCP                                      | 6704 μs        | none      | 10451 μs  | 7805 μs   |
| 64 MiB one way over TCP                                    | 6422 μs        | none      | 59787 μs  | 13409 μs  |
| 1,000 TCP connections                                      | 20875 μs       | none      | 34815 μs  | 26679 μs  |
| A connect whose first address is dead                      | 251125 μs      | none      | 251654 μs | 100354 μs |
| 1,000 echoes over TLS                                      | 10217 μs       | none      | 14936 μs  | 11400 μs  |
| 1,000 echoes over UDP                                      | 6009 μs        | none      | 8855 μs   | 6116 μs   |

The row of timeouts opens 10,000 scopes with a 10-second timeout whose bodies return at once. Each timeout is set and cleared with no suspension in between, and the deadline never reaches the timer heap. ReactPHP's and Revolt's variants set and cancel a bare timer, where a scope with a timeout also builds the `Scope` its body receives, calls the body, and tracks cancellation. In this run psr-components took 1.94 times ReactPHP's time, 1.32 times Revolt's and 0.79 times AMPHP's.

The runtime runs its main task in a Fiber, so starting a loop makes three Fibers where ReactPHP's variant makes two. Making Fibers is most of the row, so the ratio follows what a Fiber costs on the machine. AMPHP's variant calls `EventLoop::run()` a second time after its futures have resolved, which is about 9 μs of its 42.0 μs. Without that call, Revolt refuses the new driver the variant sets at the start of the next revolution.

The rows with a timeout give each wait 5 seconds. Revolt's variants arm a delay callback beside the wait and ReactPHP's add a timer, and both take it out of their loop once the wait ends.

On the row with 500 idle sockets, each library parks one Fiber on each idle socket and cancels it at the end. The runtime spawns a task per socket, Revolt's variant suspends a callback's Fiber on a watcher, and ReactPHP's variant awaits a promise in an `async()` function.

The row with 100 tasks yielding 1,000 times each runs one warm-up revolution before it is measured. Every other row runs the 2 that `phpbench.json` sets as `runner.warmup`.

The socket rows run over loopback, with Nagle's algorithm turned off on every TCP connection.

- An echo row sends a message of 1,024 bytes, or a datagram of 1,200 bytes over UDP, waits until all of it has come back, and sends the next, 1,000 times. The other end writes back whatever it reads.
  - The runtime's variants run that other end as a task in the sender's scope, with `Connection::read()` and `Connection::write()`, or with `Udp::receiveFrom()` and `Udp::send()` on two bound sockets.
  - AMPHP's variants run it in `async()` and send from the benchmark's own code, with the same calls of its socket API and two bound UDP sockets.
  - ReactPHP's variants work through events. The far end writes back each `data` or `message` event. The sender sends the next message once a whole echo has arrived, and stops the loop after the last. The sending UDP socket is a connected one from `react/datagram`'s `createClient()`.
- The TLS echo follows a handshake in which the client verifies a P-384 certificate for `localhost`. Every variant negotiates TLS 1.3.
- The 64 MiB row writes 64 KiB chunks to a reader that counts until it has them all. ReactPHP's variant writes until `write()` returns false and goes on at its `drain` event.
- The row of 1,000 connections connects, accepts and closes both ends of one connection before it opens the next.

The connect whose first address is dead gives each library two addresses for one port. The first is a listener with a backlog of 1 whose queue the benchmark has filled, so that the kernel ignores the connect. The second is a listener on another address. Each library gets the dead address in the place it tries first. The row's time is the wait before the second attempt, and each library waits a different interval:

- The runtime gets the dead address as the first of a list. It starts the second attempt 250 ms after the first, as RFC 8305 recommends.
- AMPHP gets it from a resolver that answers 127.0.0.1 before ::1. Its variant gives each attempt a connect timeout of 250 ms.
- ReactPHP gets it from a resolver whose IPv6 answer, which it tries first, is the dead ::1. It starts its next attempt after 100 ms.

On PHP 8.6 the runtime and Revolt's `IoPollDriver` wait with `Io\Poll`, AMPHP runs on that Revolt driver, and ReactPHP keeps its `StreamSelectLoop`. CI does not benchmark PHP 8.6, and applies the gate on PHP 8.5 only. The figures for PHP 8.6 come from runs by hand of `docker run --rm -v "$PWD":/app -w /app php:8.6-cli php -d opcache.enable_cli=1 -d zend.assertions=-1 vendor/bin/phpbench run benchmarks/Async --report=aggregate` in the `php:8.6-cli` image (PHP 8.6.0, OPcache, JIT off, assertions off).

The command ran several times, the latest on 2026-12-27. Those runs came before the socket rows. In the latest, every gated row but the one with 500 idle sockets took 0.79 times the fastest competitor's time or less. On that row, psr-components took 0.84 to 0.87 times Revolt's time and 0.22 times ReactPHP's across three runs, and 0.84 times Revolt's in the latest, 15.6 ms against 18.6 ms.

The socket rows ran once on PHP 8.6, on 2026-12-28, with the same command and `--filter='TcpBench|TlsBench|UdpBench'`. ReactPHP was the fastest competitor on each echo. psr-components took these multiples of ReactPHP's time:

- 1,000 echoes over TCP: 1.01 (8208 μs against 8144 μs)
- 1,000 echoes over TLS: 1.13 (13099 μs against 11635 μs), over the 1.10 that the gate allows
- 1,000 echoes over UDP: 1.20 (7767 μs against 6477 μs), also over it
- 64 MiB one way over TCP: 0.48
- 1,000 TCP connections: 0.88

On 2026-12-28, two cheaper ways for a socket operation to wait on `Io\Poll` after the system says it would block were measured on PHP 8.6. Each was measured against the commit before it, in five runs on each system that alternated between the two commits. The runs used the preceding command in the `php:8.6-cli` image on Linux, and Homebrew's PHP 8.6.0 on macOS.

- Each figure is the median of five runs of the mode phpbench reports.
- The spread is the highest minus the lowest of the baseline's five runs.
- A candidate was kept only on two conditions. On Linux, its median beat the baseline's on at least one gated row by more than the spread. On either system, no gated row rose by more than the spread.
- macOS has no variant of the row that makes TCP connections.
- A macOS run that printed no report was run again. In it, the reported-only row that tries a second address could not fill its listener's queue.

The first candidate skips the look for plaintext that OpenSSL has decrypted and `Io\Poll` cannot see when the wait follows an empty read, which has proved there is none. It was kept. On Linux it took 376 μs off 1,000 echoes over TCP and 1,657 μs off 1,000 echoes over TLS. No row rose by more than its spread on either system.

| Operation                                              | Linux before | Linux after | Linux spread | macOS before | macOS after | macOS spread |
| ------------------------------------------------------ | ------------ | ----------- | ------------ | ------------ | ----------- | ------------ |
| 1,000 tasks sleeping 0 to 999 μs each                  | 6522 μs      | 6565 μs     | 239 μs       | 4882 μs      | 4851 μs     | 259 μs       |
| Spawning and joining 1,000 tasks                       | 757 μs       | 757 μs      | 7 μs         | 582 μs       | 584 μs      | 5 μs         |
| Passing 10,000 values back and forth between two tasks | 7791 μs      | 7796 μs     | 35 μs        | 6346 μs      | 6391 μs     | 97 μs        |
| 1,000 one-byte round trips over a socket pair          | 4550 μs      | 4559 μs     | 72 μs        | 3912 μs      | 3922 μs     | 58 μs        |
| 1,000 round trips with a timeout on each wait          | 5519 μs      | 5568 μs     | 57 μs        | 5033 μs      | 4991 μs     | 147 μs       |
| 1,000 round trips while 500 idle sockets are watched   | 15631 μs     | 15800 μs    | 262 μs       | 13829 μs     | 13886 μs    | 203 μs       |
| 100 tasks yielding 1,000 times each                    | 26215 μs     | 26316 μs    | 221 μs       | 24118 μs     | 24206 μs    | 470 μs       |
| 10,000 hand-offs on a condition with a timeout         | 8141 μs      | 8166 μs     | 60 μs        | 6591 μs      | 6566 μs     | 51 μs        |
| 1,000 echoes over TCP                                  | 9249 μs      | 8873 μs     | 145 μs       | 21599 μs     | 21324 μs    | 95 μs        |
| 64 MiB one way over TCP                                | 6719 μs      | 6657 μs     | 131 μs       | 7974 μs      | 7977 μs     | 86 μs        |
| 1,000 TCP connections                                  | 25254 μs     | 25531 μs    | 316 μs       | not run      | not run     | not run      |
| 1,000 echoes over TLS                                  | 15358 μs     | 13701 μs    | 1587 μs      | 19301 μs     | 19028 μs    | 56 μs        |
| 1,000 echoes over UDP                                  | 8351 μs      | 8341 μs     | 196 μs       | 25886 μs     | 25868 μs    | 356 μs       |

The second candidate registered a socket whose waits all follow a would-block once, for reading and writing, edge-triggered, and left it registered until it closed. It was not kept. On Linux it took 350 μs off 1,000 echoes over TLS, against a spread of 321 μs. On macOS, 1,000 one-byte round trips over a socket pair rose 72 μs, against a spread of 37 μs. Its baseline is the first candidate.

| Operation                                              | Linux before | Linux after | Linux spread | macOS before | macOS after | macOS spread |
| ------------------------------------------------------ | ------------ | ----------- | ------------ | ------------ | ----------- | ------------ |
| 1,000 tasks sleeping 0 to 999 μs each                  | 6661 μs      | 6579 μs     | 601 μs       | 4915 μs      | 4915 μs     | 133 μs       |
| Spawning and joining 1,000 tasks                       | 759 μs       | 758 μs      | 18 μs        | 587 μs       | 584 μs      | 11 μs        |
| Passing 10,000 values back and forth between two tasks | 7796 μs      | 7807 μs     | 416 μs       | 6348 μs      | 6379 μs     | 108 μs       |
| 1,000 one-byte round trips over a socket pair          | 4593 μs      | 4585 μs     | 131 μs       | 3937 μs      | 4009 μs     | 37 μs        |
| 1,000 round trips with a timeout on each wait          | 5542 μs      | 5570 μs     | 188 μs       | 5025 μs      | 5011 μs     | 100 μs       |
| 1,000 round trips while 500 idle sockets are watched   | 15630 μs     | 15859 μs    | 488 μs       | 14022 μs     | 13969 μs    | 1641 μs      |
| 100 tasks yielding 1,000 times each                    | 26336 μs     | 26344 μs    | 1315 μs      | 24154 μs     | 24242 μs    | 109 μs       |
| 10,000 hand-offs on a condition with a timeout         | 8201 μs      | 8190 μs     | 70 μs        | 6596 μs      | 6599 μs     | 49 μs        |
| 1,000 echoes over TCP                                  | 8885 μs      | 8689 μs     | 267 μs       | 21303 μs     | 21348 μs    | 73 μs        |
| 64 MiB one way over TCP                                | 6720 μs      | 6770 μs     | 188 μs       | 8001 μs      | 7959 μs     | 70 μs        |
| 1,000 TCP connections                                  | 25799 μs     | 25643 μs    | 560 μs       | not run      | not run     | not run      |
| 1,000 echoes over TLS                                  | 13836 μs     | 13486 μs    | 321 μs       | 19140 μs     | 18726 μs    | 555 μs       |
| 1,000 echoes over UDP                                  | 8346 μs      | 8438 μs     | 254 μs       | 25898 μs     | 25961 μs    | 117 μs       |

## `dns`

The benchmarks compare the resolver with amphp/dns 2.4 (the AMPHP column) and react/dns 1.14 (the React column). Each asks the benchmark's own name server (`benchmarks/Dns/server.php`), which runs in another process and answers over UDP on loopback.

On Linux the benchmark pins its own process to one CPU before it starts that server, which inherits the CPU. With the server woken on another CPU, a lookup's time depends on whether the library reaches its wait before the reply arrives. That is a race, and not the work the row compares.

On the decoding rows, AMPHP decodes with daverandom/libdns 2.1. On the lookup rows:

- A lookup of a new name asks for a name nobody has asked for before, so no cache can answer it. AMPHP's variant turns its resolver's cache off.
- `resolve()` asks for the A and AAAA records of a new name and orders the addresses. ReactPHP has no call that does both.
- The cached lookup asks again for a name whose answer the resolver already holds.
- The row of 500 lookups at once spawns a task for each name in one `Scope::all()`. AMPHP's variant starts each in `async()`, and ReactPHP's starts all 500 promises and awaits them together. The resolver puts at most 32 questions to its servers at once, and AMPHP and ReactPHP have no such limit. The runtime makes a Fiber for each of the 500 tasks the first time, and on every run after reuses the finished Fibers it keeps, up to 512. ReactPHP's promises need none.

Times from the run of 2026-12-29 for the decoding rows, and of 2027-01-01 for the lookups, in the image that loads ext-sockets:

| Operation                                           | psr-components | AMPHP    | React    |
| --------------------------------------------------- | -------------- | -------- | -------- |
| Decoding a reply of 61 bytes with two A records     | 1.61 μs        | 8.60 μs  | 2.73 μs  |
| Decoding a reply of 1,089 bytes with 20 TXT records | 10.1 μs        | 50.7 μs  | 21.8 μs  |
| An A lookup of a new name                           | 27.1 μs        | 59.1 μs  | 31.5 μs  |
| `resolve()` of a new name                           | 66.9 μs        | 143.1 μs | none     |
| An A lookup the cache answers                       | 1.76 μs        | 3.57 μs  | 3.51 μs  |
| 500 A lookups of new names at once                  | 12434 μs       | 33483 μs | 15707 μs |

With the tracing JIT, psr-components took 1.03 times ReactPHP's time on an A lookup of a new name, under the 1.10 that the gate allows without the JIT. On every other row it took less than the faster of the other two. The figures come from runs of `composer bench:linux:jit` on 2026-12-30, the decoding rows from one and the lookups from a later one:

| Operation                                           | psr-components | AMPHP    | React    |
| --------------------------------------------------- | -------------- | -------- | -------- |
| Decoding a reply of 61 bytes with two A records     | 2.71 μs        | 11.3 μs  | 3.95 μs  |
| Decoding a reply of 1,089 bytes with 20 TXT records | 8.79 μs        | 43.8 μs  | 18.1 μs  |
| An A lookup of a new name                           | 76.0 μs        | 139.0 μs | 73.7 μs  |
| `resolve()` of a new name                           | 129.8 μs       | 237.9 μs | none     |
| An A lookup the cache answers                       | 2.96 μs        | 6.81 μs  | 7.06 μs  |
| 500 A lookups of new names at once                  | 11477 μs       | 31085 μs | 14481 μs |

On macOS, `Resolver::system()` asks the Mac's own mDNSResponder. Neither AMPHP nor ReactPHP asks it, and the gate needs a competitor's time on every row it checks, so CI neither runs nor gates it. A script measured it outside the benchmarks, with PHP 8.5.13 on macOS 27.2 on Apple silicon, on 2026-12-29. In two runs, 1,000 calls of `resolve('localhost')` took 96 ms and 112 ms, about 0.1 ms a call. On Linux, `Resolver::system()` asks systemd-resolved, whose time hasn't been measured.
