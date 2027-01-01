# Benchmarks

Each package is measured against the most widely used implementations of its PSR with [phpbench](https://github.com/phpbench/phpbench), in the pinned `php:8.5-cli` Docker image with OPcache on, the JIT off, assertions compiled out, and APCu, `psr_http` and ext-sockets enabled. The image has two more ini directories, `no-sockets.d`, which leaves ext-sockets out, and `php-path-no-sockets.d`, which leaves out both `psr_http` and ext-sockets; sections that measure without ext-sockets say so. Each section names the run its figures come from, and figures a section marks `assertions on` were measured before the benchmarks compiled assertions out and have not been measured again. CI runs the same benchmarks on every change and fails one that makes psr-components take more than 1.10 times the fastest competitor's time on a gated row. Rows that compare different work are reported without gating, and each section says why.

Run them with `composer bench:linux`, or `composer bench:linux:jit` for the tracing JIT, which CI reports without gating.

## `http-message`

The suite benchmarks six common operations against nyholm/psr7, the fastest widely used implementation, and guzzlehttp/psr7 on the same machine. CI runs them in a pinned `php:8.5-cli` Docker image with OPcache on, the JIT off, and assertions compiled out, compares each implementation's fastest iteration, and fails any change that makes psr-components more than 10% slower than the faster of nyholm and guzzle on any of them. The JIT moves these ratios in both directions, by up to about 20%: with the tracing JIT, building a request measured between 2% and 13% slower than nyholm across our runs, and the other operations stayed level or faster. CI reports a tracing-JIT run on every change but doesn't fail on it. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20:

| Operation                          | psr-components | Nyholm  | Guzzle  |
| ---------------------------------- | -------------- | ------- | ------- |
| Build a request with three headers | 1.22 μs        | 1.39 μs | 3.95 μs |
| `withHeader()`                     | 0.25 μs        | 0.26 μs | 0.46 μs |
| Parse a full URI                   | 0.40 μs        | 0.63 μs | 3.54 μs |
| Parse a URI with `%20` escapes     | 0.40 μs        | 0.51 μs | 2.42 μs |
| Build a response with a 1 KB body  | 0.61 μs        | 1.01 μs | 2.13 μs |
| Read a 64 KB body as a string      | 0.13 μs        | 1.35 μs | 1.98 μs |

## `http-factory`

The benchmarks compare each method with nyholm/psr7's `Psr17Factory`, the fastest widely used implementation, and guzzlehttp/psr7's `HttpFactory`. CI fails a change that makes psr-components take more than 1.10 times the faster of Nyholm's and Guzzle's times on any row except opening a file, which it reports without gating: `createStreamFromFile()` checks the path with one `stat()` call so it can refuse a directory, where Nyholm opens the directory and fails on the first read. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20:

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

The benchmarks compare `Client`, alone and inside `Client::resilient()`, with Guzzle 8.8 and Symfony HttpClient 8.2 (both on ext-curl, through their PSR-18 clients) against a local keep-alive server, each reusing one client so connections stay open. The HTTP/2 rows run over TLS against nghttpd from nghttp2; Guzzle asks for HTTP/2 with `'version' => 2.0` and Symfony negotiates it itself. CI fails a change that makes `Client` take more than 1.10 times the faster of Guzzle and Symfony on any row, and reports the resilient column without gating. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions off, Linux on Apple silicon), on 2026-12-27:

| Operation                           | psr-components | psr-components, resilient | Guzzle  | Symfony |
| ----------------------------------- | -------------- | ------------------------- | ------- | ------- |
| GET with a 1 KiB response           | 22 μs          | 23 μs                     | 45 μs   | 54 μs   |
| POST a 64 KiB body                  | 46 μs          | 46 μs                     | 85 μs   | 83 μs   |
| GET with a 1 MiB response           | 192 μs         | 190 μs                    | 249 μs  | 547 μs  |
| 20 GETs at once, 1 KiB each         | 502 μs         | 520 μs                    | 894 μs  | 675 μs  |
| GET with a 1 KiB response, HTTP/2   | 83 μs          | 82 μs                     | 106 μs  | 114 μs  |
| 20 GETs at once, 1 KiB each, HTTP/2 | 490 μs         | 500 μs                    | 1017 μs | 747 μs  |

When nothing fails, the decorators cost less than the run-to-run noise. The batch row sends with `Client::concurrently()`, Guzzle's `sendAsync()` and Symfony's own `HttpClient`, each with its default limit per host; with no network latency to overlap, it measures each library's cost per request in a batch.

### A GET on a new connection

The new-connection row sends the 1 KiB GET with `Connection: close` to `127.0.0.1`, so in every column each revolution opens one new TCP connection, sends the request, reads the response, and closes the connection. The host is an IP address, so no lookup runs and the row measures opening the connection. `Client` closes the connection after a request that carries `Connection: close`. libcurl keeps the connection open whatever the request says, so the Guzzle and Symfony columns each use a client of their own made with `CURLOPT_FORBID_REUSE`. A copy of the benchmark server that counts what it accepts showed one new connection for each revolution in every column. CI reports the row without gating until its spread across CI's runners is known. Fastest-iteration times from one run of the benchmark image built from `tools/bench/Dockerfile` (PHP 8.5.13, OPcache, JIT off, assertions off, Linux on Apple silicon), on 2026-12-31:

| Operation                                     | psr-components | psr-components, resilient | Guzzle | Symfony |
| --------------------------------------------- | -------------- | ------------------------- | ------ | ------- |
| GET with a 1 KiB response on a new connection | 63 μs          | 63 μs                     | 71 μs  | 81 μs   |

In that run the slowest of the five iterations took 71 μs for psr-components, 66 μs for the resilient client, 72 μs for Guzzle and 85 μs for Symfony, 2.3% to 12.2% slower than the fastest.

### HTTP/3

The HTTP/3 rows run against Caddy 2.11.9 (quic-go) inside the benchmark image, over loopback with the server's own 1,452-byte datagram cap. The server is Caddy and not nginx because nginx on loopback probes the 65,536-byte loopback MTU and sends jumbo datagrams, which hides the cost of each packet that a real network has. Guzzle asks for HTTP/3 with `'version' => 3.0` and Symfony with `'http_version' => '3.0'`, both through libcurl's HTTP/3. The `psr-components` column is `Client` with `Http3::Only` and the [`psr_http` extension](../extensions/http/README.md) loaded, which runs the QUIC transport in C. CI fails a change that makes it take more than 1.10 times the faster of Guzzle and Symfony on any of the three rows. The rows appear only where the image's libcurl has HTTP/3 and `caddy` is on `PATH`. Fastest-iteration times from one run of the benchmark image built from `tools/bench/Dockerfile` (PHP 8.5.13, OPcache, JIT off, assertions off, Linux on Apple silicon), on 2026-12-27:

| Operation                   | psr-components | Guzzle  | Symfony |
| --------------------------- | -------------- | ------- | ------- |
| GET with a 1 KiB response   | 195 μs         | 201 μs  | 212 μs  |
| GET with a 1 MiB response   | 1301 μs        | 1481 μs | 1811 μs |
| 20 GETs at once, 1 KiB each | 1088 μs        | 1604 μs | 1383 μs |

Without the extension, `Client` runs QUIC in PHP. After the gated run, `composer bench:linux` measures the HTTP/3 rows again on that transport and reports them without gating. The medians of the fastest iterations of the nine runs on that transport with ext-sockets loaded, on 2026-12-31 ([against the tree before QUIC on async's UDP socket](#against-the-tree-before-quic-on-asyncs-udp-socket)), were:

| Operation                   | psr-components, PHP transport | Guzzle  | Symfony |
| --------------------------- | ----------------------------- | ------- | ------- |
| GET with a 1 KiB response   | 267 μs                        | 203 μs  | 216 μs  |
| GET with a 1 MiB response   | 8535 μs                       | 1487 μs | 1810 μs |
| 20 GETs at once, 1 KiB each | 2462 μs                       | 1625 μs | 1368 μs |

### Against the tree before async's sockets

`Client` opens and reads its TCP connections through `psr-components/async` and resolves host names through `psr-components/dns`. Nine pairs of runs in the benchmark image built from `tools/bench/Dockerfile` (PHP 8.5.13, OPcache, JIT off, assertions off, Linux on Apple silicon), on 2026-12-31, compared the tree with that change, the After column, with the tree before it, ffb040d1, the Before column, taking turns between the two. Each figure is the median of the nine runs' fastest iterations. The spread is the gap between the slowest and the fastest of the nine runs of ffb040d1, as a share of their median. A row is within the rule when its time after is at most its time before times one plus the larger of 2% and the spread.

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

The HTTP/1.1 and HTTP/2 rows cost 3% to 9% more than the tree before, because each read and write now passes through async's connection layer. 10 of the 12 are over the rule: 6% to 9% slower than the tree before, which is 4.1% to 7.0% more than the rule allows. The two HTTP/2 rows of a GET with a 1 KiB response are 3.2% and 3.6% slower and within the rule, which their spread widens. The HTTP/3 rows are within the rule. Against the competitors every gated row still passes: in the run of 2026-12-31, `Client` took 0.54 times the faster competitor's time for a GET with a 1 KiB response, 0.59 for a POST of 64 KiB, 0.80 for a GET with a 1 MiB response and 0.83 for 20 GETs at once, 0.87 and 0.69 for the two HTTP/2 rows, and 1.08, 0.85 and 0.81 for the three HTTP/3 rows.

### Against the tree before QUIC on async's UDP socket

The PHP QUIC transport sends and receives its datagrams on `Net\Udp` of `psr-components/async`, and `Net\Udp` reads a connected socket through ext-sockets, where it is loaded, from the socket's second receive. Nine pairs of runs in the benchmark image built from `tools/bench/Dockerfile` (PHP 8.5.13, OPcache, JIT off, assertions off, Linux on Apple silicon), on 2026-12-31, compared the tree with that change, the After column, with the tree before it, 7d2aeea9, the Before column, taking turns between the two. Each pair ran the HTTP/3 benchmark with the `psr_http` extension and with ext-sockets, the HTTP/3 benchmark on the PHP transport with and without ext-sockets, and the UDP echo and the dns lookups with and without ext-sockets. A row marked no ext-sockets ran with the image's ini directory that leaves ext-sockets out, `php-path-no-sockets.d` for the PHP transport and `no-sockets.d` for the rest, so it measures the path a PHP build without ext-sockets takes; every other row ran with ext-sockets loaded. Each figure is the median of the nine runs' fastest iterations, and the spread and the rule are those of the section before. Other work on the machine during these runs widened the spreads, to as much as 19.4%.

| Operation                                                          | Before   | Spread | After    | After / before | Rule   |
| ------------------------------------------------------------------ | -------- | ------ | -------- | -------------- | ------ |
| GET with a 1 KiB response, HTTP/3                                  | 195 μs   | 6.3%   | 194 μs   | 0.997          | within |
| GET with a 1 MiB response, HTTP/3                                  | 1312 μs  | 15.6%  | 1300 μs  | 0.991          | within |
| 20 GETs at once, 1 KiB each, HTTP/3                                | 1108 μs  | 3.7%   | 1110 μs  | 1.002          | within |
| GET with a 1 KiB response, HTTP/3, PHP transport                   | 272 μs   | 14.0%  | 267 μs   | 0.982          | within |
| GET with a 1 MiB response, HTTP/3, PHP transport                   | 8706 μs  | 9.3%   | 8535 μs  | 0.980          | within |
| 20 GETs at once, 1 KiB each, HTTP/3, PHP transport                 | 2436 μs  | 8.4%   | 2462 μs  | 1.011          | within |
| GET with a 1 KiB response, HTTP/3, PHP transport, no ext-sockets   | 264 μs   | 3.3%   | 269 μs   | 1.016          | within |
| GET with a 1 MiB response, HTTP/3, PHP transport, no ext-sockets   | 8623 μs  | 3.7%   | 9003 μs  | 1.044          | over   |
| 20 GETs at once, 1 KiB each, HTTP/3, PHP transport, no ext-sockets | 2430 μs  | 2.8%   | 2481 μs  | 1.021          | within |
| 1,000 echoes over UDP                                              | 6116 μs  | 5.0%   | 6242 μs  | 1.021          | within |
| 1,000 echoes over UDP, no ext-sockets                              | 6169 μs  | 7.4%   | 6252 μs  | 1.014          | within |
| An A lookup of a new name                                          | 29.3 μs  | 6.8%   | 29.7 μs  | 1.011          | within |
| `resolve()` of a new name                                          | 73.3 μs  | 11.0%  | 73.9 μs  | 1.008          | within |
| An A lookup the cache answers                                      | 1.87 μs  | 8.9%   | 1.90 μs  | 1.013          | within |
| 500 A lookups of new names at once                                 | 13479 μs | 10.9%  | 13643 μs | 1.012          | within |
| An A lookup of a new name, no ext-sockets                          | 29.1 μs  | 7.3%   | 29.0 μs  | 0.997          | within |
| `resolve()` of a new name, no ext-sockets                          | 72.7 μs  | 5.3%   | 72.7 μs  | 1.000          | within |
| An A lookup the cache answers, no ext-sockets                      | 1.88 μs  | 4.9%   | 1.89 μs  | 1.006          | within |
| 500 A lookups of new names at once, no ext-sockets                 | 13494 μs | 19.4%  | 13414 μs | 0.994          | within |

Every row but one is within the rule. With ext-sockets, the PHP transport takes about the time it took before, 0.98 to 1.01 of it, the UDP echo and the lookups take at most 2.1% more on either path, and with the extension are unchanged, since that transport never uses `Net\Udp`. The row over the rule is a GET with a 1 MiB response on the PHP transport without ext-sockets, 4.4% slower than the tree before in these runs, against 3.7% that its spread allows; in an earlier set of nine pairs on a quiet machine, with the receive path almost as it is now, the same row was 2.9% slower (8,629 μs against 8,388 μs) against 1.9% allowed. So without ext-sockets that row is about 3% slower. Both trees make the same two system calls for each datagram, a `stream_select()` that waits for nothing and a `stream_socket_recvfrom()`; an Excimer profile of the row in each tree puts the difference in the PHP frames that lead to them. The runtime's read of the stream, `StreamOperations::receive()`, took 1,007 μs to 1,041 μs of a request, about what the whole receive took before (912 μs to 999 μs), and the transport's receive took 1,257 μs to 1,370 μs: each of the about 800 datagrams of a request passes through `UdpDatagrams`, `Udp::receive()`, the runtime's internal interface for socket operations and its driver. The other two rows without ext-sockets are 1.6% and 2.1% slower, within the rule. Against the competitors every gated row still passes in the run that follows.

## `http-handlers`

The pipeline builds its chain of handlers once, so handling a request allocates nothing in the pipeline itself. A pipeline listed directly inside another has its entries copied into the outer chain when the outer one is built, so nesting costs nothing per request. Each run passes a request through ten pass-through middleware and a fallback. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-19:

| Implementation                             | Time per request |
| ------------------------------------------ | ---------------- |
| psr-components                             | 0.49 μs          |
| psr-components, nested in another pipeline | 0.51 μs          |
| psr-components, every entry a container ID | 1.20 μs          |
| relay/relay                                | 1.16 μs          |
| laminas-stratigility                       | 1.41 μs          |

CI fails a change that makes the plain pipeline take more than 1.10 times the faster of relay/relay and laminas-stratigility, and reports the nested and container ID rows without gating. Run `composer bench` in the monorepo to measure on your own machine.

## `container`

The benchmarks build a 50-service graph from scratch, as PHP-FPM does on each request, get a request's service, and `get()` a service that's already built. For the request, psr-components and Illuminate open a scope and build a scoped `Request` that the scope keeps for its lifetime; Symfony, PHP-DI and League have no scopes, so they build a non-shared `Request` anew on each call. The plan file sits behind a release link, at `app/current/var/cache/plans.php` where `current` points to `releases/1`. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20:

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

Symfony and PHP-DI compile one container class for the whole app. `writePlans()` generates code as well, but only for the services it plans, from the same definitions that run by reflection in development, and the package's tests run every behaviour both ways. Most of the gap between the plan file and the plans class is the plan file's ownership checks. From its second scope on, the container builds a scoped service whose constructor takes only services straight from the dependencies it found the first time, with or without plans, and with the same cycle checks, errors and events, so the three psr-components rows take about the same time in the Request scope column. CI fails a change that makes the runtime container's `get()` of a built service take more than 1.10 times the fastest competitor's time. It reports Build and the plan rows without gating until the plans close the gap with compiled containers, and Request scope because the containers do different work in it.

## `cache`

The benchmarks compare each pool with its symfony/cache 8.2 counterpart, reading or writing a small array: `MemoryPool` with `ArrayAdapter`, `ApcuPool` with `ApcuAdapter`, `FilesystemPool` with `FilesystemAdapter`, and the tagged read with a `TagAwareAdapter` over an `ArrayAdapter`. Rows that end in "with an expiry" read or write an item that expires in an hour. CI fails a change that makes psr-components take more than 1.10 times Symfony's time on any row except the APCu hit with an expiry, which it reports without gating: `ApcuPool` keeps the exact expiry in each APCu record and checks it against the pool's clock, where `ApcuAdapter` stores the bare value and leaves expiry to APCu. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20:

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

The benchmarks compare `SimpleCache` with symfony/cache 8.2's `Psr16Cache`, reading or writing a small array: over `MemoryPool` and `ArrayAdapter` unless the operation names another store, over `ApcuPool` and `ApcuAdapter` in APCu, and over `FilesystemPool` and `FilesystemAdapter` on the filesystem. Rows that end in "with a TTL" read or write a value that expires in an hour. CI fails a change that makes psr-components take more than 1.10 times Symfony's time on any of them. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20, and for `setMultiple()` from a run on 2026-12-23:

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

The benchmarks compare `Logger` with monolog's `StreamHandler` and `PsrLogMessageProcessor`, writing to `/dev/null` with one placeholder and one context value. CI fails a change that makes psr-components take more than 1.10 times monolog's time on any of them. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-17:

| Operation                             | psr-components | Monolog |
| ------------------------------------- | -------------- | ------- |
| Write a line record                   | 1.80 μs        | 3.19 μs |
| Write a JSON record                   | 1.66 μs        | 2.84 μs |
| Drop a record below the minimum level | 0.15 μs        | 0.52 μs |

## `event-dispatcher`

The benchmarks compare `EventDispatcher` with symfony/event-dispatcher, dispatching a fresh event each time. CI fails a change that makes psr-components take more than 1.10 times Symfony's time on any of them. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20:

| Operation                                                            | psr-components | Symfony |
| -------------------------------------------------------------------- | -------------- | ------- |
| Dispatch with no listeners                                           | 0.07 μs        | 0.08 μs |
| Dispatch an event nobody listens to, with listeners for other events | 0.07 μs        | 0.08 μs |
| Dispatch to one listener                                             | 0.11 μs        | 0.12 μs |
| Dispatch to ten listeners with mixed priorities                      | 0.32 μs        | 0.35 μs |

Over a `ListenerProvider`, `EventDispatcher` reads the listeners the provider has cached for an event class without calling it through the PSR-14 interface, and returns the event at once when no listener matches. Any other PSR-14 provider is asked on every dispatch.

## `link`

Well-formed headers are parsed with two regular expressions, and only a malformed link falls back to a character-by-character scanner. Relations and attribute names that have already been checked are remembered, and a link's href and string attribute values are checked together, so building a link usually costs one regular expression. Writing checks a link's attribute values for characters that need encoding in one pass too. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20:

| Implementation   | Parse   | Write   | Build   |
| ---------------- | ------- | ------- | ------- |
| psr-components   | 1.91 μs | 1.72 μs | 2.01 μs |
| symfony/web-link | 2.38 μs | 1.92 μs | 1.83 μs |
| fig/link-util    | none    | none    | 2.36 μs |

Parse reads GitHub's four pagination links and finds `next`. Write writes five links with two relations and a title each. Build adds those five links to a set.

Build measures validation as well as building. `Link` checks the href, every relation and every attribute as it's built; symfony/web-link checks none of them, and its writer passes a line break in an href straight into the header. CI fails a change that makes psr-components take more than 1.10 times the faster competitor's time on Parse or Write, and reports Build without gating. Run `composer bench` in the monorepo to measure on your own machine.

## `clock`

The benchmarks compare each clock with its symfony/clock 8.2 counterpart, both in UTC: `SystemClock` with `NativeClock`, and `FakeClock` with `MockClock`. CI fails a change that makes `SystemClock` take more than 1.10 times Symfony's time on either `now()` row. It reports `sleep(0)` without gating, because both clocks return in about 27 ns, too close to the timer's resolution for a stable ratio, and the fake rows too, because test doubles' speed matters only in tests. Fastest-iteration times from one run of the `php:8.5-cli` Docker image (PHP 8.5.13, OPcache, JIT off, assertions on, Linux on Apple silicon), on 2026-12-20:

| Operation                                                                                    | psr-components | Symfony |
| -------------------------------------------------------------------------------------------- | -------------- | ------- |
| `now()`                                                                                      | 0.15 μs        | 0.22 μs |
| `now()`, formatted as RFC 3339                                                               | 0.34 μs        | 0.42 μs |
| `sleep(0)`                                                                                   | 0.03 μs        | 0.03 μs |
| `now()` on the fake                                                                          | 0.04 μs        | 0.07 μs |
| `sleep(0.25)` on the fake                                                                    | 0.35 μs        | 0.39 μs |
| Moving the fake an hour forward: `advance(new DateInterval('PT1H'))` and `modify('+1 hour')` | 0.16 μs        | 0.29 μs |

## `async`

The benchmarks compare the runtime with Revolt 1.1, AMPHP 3.1 on Revolt, and ReactPHP's event loop 1.6 with `react/async` 4.3, each doing the same work through its own API, in the column headed React for ReactPHP. A row shows `none` for a library that has no variant for it. On PHP 8.5 all four wait on sockets with `stream_select()`, through the runtime's select driver, Revolt's `StreamSelectDriver` and ReactPHP's `StreamSelectLoop`. CI fails a change that makes psr-components take more than 1.10 times the fastest of the others on any row but three, which it reports without gating: setting and clearing a timeout, starting a loop, and a connect whose first address is dead. The row of timeouts opens 10,000 scopes with a 10-second timeout whose bodies return at once, so each timeout is set and cleared with no suspension in between and the deadline never reaches the timer heap. ReactPHP's and Revolt's variants set and cancel a bare timer, where a scope with a timeout also builds the `Scope` its body receives, calls the body and tracks cancellation: in this run psr-components took 1.94 times ReactPHP's time, 1.32 times Revolt's and 0.79 times AMPHP's. The rows with a timeout give each wait 5 seconds. Revolt's variants arm a delay callback beside the wait and ReactPHP's add a timer, and both take it out of their loop once the wait ends. Fastest-iteration times from one run of the benchmark image built from `tools/bench/Dockerfile` (PHP 8.5.13, OPcache, JIT off, assertions off, Linux on Apple silicon), on 2026-12-28, except the row of 1,000 round trips while 500 idle sockets are watched, which comes from one run on 2026-12-30, the row of 1,000 TCP connections, which comes from a later run that day, and the row of 1,000 echoes over UDP, which comes from one run on 2026-12-31 in the image that loads ext-sockets:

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
| 1,000 echoes over UDP                                      | 6251 μs        | none      | 9172 μs   | 6533 μs   |

On the row with 500 idle sockets, each library parks one Fiber on each idle socket and cancels it at the end: the runtime spawns a task per socket, Revolt's variant suspends a callback's Fiber on a watcher, and ReactPHP's variant awaits a promise in an `async()` function.

On the row that starts a loop and runs two tasks that each yield once, AMPHP's variant calls `EventLoop::run()` a second time after its futures have resolved: without that call, Revolt refuses the new driver the variant sets at the start of the next revolution, with the error `Can't swap the event loop driver while the driver is running`. That second call is about 9 μs of AMPHP's 42.0 μs. CI reports that row without gating, because the runtime runs its main task in a Fiber, so a start makes three Fibers where ReactPHP's variant makes two, and making Fibers is most of the row: the ratio follows what a Fiber costs on the machine. The row with 100 tasks yielding 1,000 times each runs one warm-up revolution before it is measured, where every other row runs the 2 that `phpbench.json` sets as `runner.warmup`.

The socket rows run over loopback, with Nagle's algorithm turned off on every TCP connection. An echo sends a message of 1,024 bytes, or a datagram of 1,200 bytes over UDP, waits until all of it has come back and sends the next, 1,000 times, while the other end writes back whatever it reads. The runtime's variants run that other end as a task in the same scope as the sender, with `Connection::read()` and `Connection::write()`, or with `Udp::receiveFrom()` and `Udp::send()` on two bound sockets. AMPHP's variants run it in `async()` and send from the benchmark's own code, with the same calls of its socket API and two bound UDP sockets. ReactPHP's variants work through events: the far end writes back each `data` or `message` event, the sender sends the next message once a whole echo has arrived and stops the loop after the last, and the sending UDP socket is a connected one from `react/datagram`'s `createClient()`. The TLS echo follows a handshake in which the client verifies a P-384 certificate for `localhost`, and every variant negotiates TLS 1.3. The 64 MiB row writes 64 KiB chunks to a reader that counts until it has them all; ReactPHP's variant writes until `write()` returns false and goes on at its `drain` event. The row of 1,000 connections connects, accepts and closes both ends of one connection before it opens the next.

The connect whose first address is dead gives each library two addresses for one port: first a listener with a backlog of 1 whose queue the benchmark has filled, so that the kernel ignores the connect, then a listener on another address. Each library gets the dead address in the place it tries first: the runtime as the first of a list, AMPHP from a resolver that answers 127.0.0.1 before ::1, and ReactPHP from one whose IPv6 answer, which it tries first, is the dead ::1. CI reports this row without gating, because its time is the wait before the second attempt, and each library waits a different interval: the runtime starts the second attempt 250 ms after the first, as RFC 8305 recommends, AMPHP's variant gives each attempt a connect timeout of 250 ms, and ReactPHP starts its next attempt after 100 ms.

On PHP 8.6 the runtime and Revolt's `IoPollDriver` wait with `Io\Poll`, AMPHP runs on that Revolt driver, and ReactPHP keeps its `StreamSelectLoop`. CI does not benchmark PHP 8.6: the figures for it come from running `docker run --rm -v "$PWD":/app -w /app php:8.6-cli php -d opcache.enable_cli=1 -d zend.assertions=-1 vendor/bin/phpbench run benchmarks/Async --report=aggregate` by hand several times in the `php:8.6-cli` image (PHP 8.6.0, OPcache, JIT off, assertions off), the latest on 2026-12-27. Those runs came before the socket rows. In the latest of them every gated row but the one with 500 idle sockets took 0.79 times the fastest competitor's time or less. On the 1,000 round trips while 500 idle sockets are watched, psr-components took 0.84 to 0.87 times Revolt's time and 0.22 times ReactPHP's across three runs, and 0.84 times Revolt's in the latest, 15.6 ms against 18.6 ms.

The socket rows ran once on PHP 8.6, on 2026-12-28, with the same command and `--filter='TcpBench|TlsBench|UdpBench'`. ReactPHP was the fastest competitor on each echo, and psr-components took 1.01 times its time on 1,000 echoes over TCP (8208 μs against 8144 μs), 1.13 times on 1,000 echoes over TLS (13099 μs against 11635 μs) and 1.20 times on 1,000 echoes over UDP (7767 μs against 6477 μs). The last two are over the 1.10 that the gate allows, which CI applies on PHP 8.5 only. In the same run psr-components took 0.48 times ReactPHP's time on 64 MiB one way over TCP and 0.88 times on 1,000 TCP connections.

On PHP 8.6 two cheaper ways for a socket operation to wait on `Io\Poll` after the system says it would block were measured on 2026-12-28, each against the commit before it, with the preceding command in the `php:8.6-cli` image on Linux and with Homebrew's PHP 8.6.0 on macOS, in five runs on each system that alternated between the two commits. A candidate was kept only if, on Linux, its median beat the baseline's on at least one gated row by more than the spread of the baseline's five runs (the highest minus the lowest), and no gated row rose by more than that spread on either system. Each figure below is the median of five runs of the mode phpbench reports; macOS has no variant of the row that makes TCP connections, and a macOS run in which the reported-only row that tries a second address could not fill its listener's queue, so that phpbench printed no report, was run again.

The first candidate skips the look for plaintext that OpenSSL has decrypted and `Io\Poll` cannot see when the wait follows an empty read, which has proved there is none. It was kept: on Linux it took 376 μs off 1,000 echoes over TCP and 1,657 μs off 1,000 echoes over TLS, and no row rose by more than its spread on either system.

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

The second candidate registered a socket whose waits all follow a would-block once, for reading and writing, edge-triggered, and left it registered until it closed. It was not kept: on Linux it took 350 μs off 1,000 echoes over TLS, against a spread of 321 μs, but on macOS 1,000 one-byte round trips over a socket pair rose 72 μs, against a spread of 37 μs. Its baseline is the first candidate.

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

The benchmarks compare the resolver with amphp/dns 2.4 and react/dns 1.14, in the columns headed AMPHP and React, each asking a name server of the benchmark's own (`benchmarks/Dns/server.php`) that runs in another process and answers over UDP on loopback. On Linux the benchmark pins its own process to one CPU before it starts that server, which inherits the CPU, because with the server woken on another CPU a lookup's time depends on whether the library reaches its wait before the reply arrives, a race and not the work the row compares. A row shows `none` for a library that has no variant for it. CI fails a change that makes psr-components take more than 1.10 times the faster of the other two on any row. The decoding rows read a reply of 61 bytes with two A records and one of 1,089 bytes with 20 TXT records, and AMPHP decodes with daverandom/libdns 2.1. Each lookup of a new name asks for a name nobody has asked for before, so no cache can answer it, and AMPHP's variant turns its resolver's cache off. `resolve()` asks for the A and AAAA records of a new name and orders the addresses, and ReactPHP has no call that does both. The cached lookup asks again for a name whose answer the resolver already holds. The row of 500 lookups at once spawns a task for each name in one `Scope::all()`, where AMPHP's variant starts each in `async()` and ReactPHP's starts all 500 promises and awaits them together; the resolver puts at most 32 questions to its servers at once, and AMPHP and ReactPHP have no such limit. Fastest-iteration times from one run of the benchmark image built from `tools/bench/Dockerfile` (PHP 8.5.13, OPcache, JIT off, assertions off, Linux on Apple silicon), on 2026-12-29 for the decoding rows and on 2026-12-31 for the lookups, in the image that loads ext-sockets:

| Operation                                           | psr-components | AMPHP    | React    |
| --------------------------------------------------- | -------------- | -------- | -------- |
| Decoding a reply of 61 bytes with two A records     | 1.61 μs        | 8.60 μs  | 2.73 μs  |
| Decoding a reply of 1,089 bytes with 20 TXT records | 10.1 μs        | 50.7 μs  | 21.8 μs  |
| An A lookup of a new name                           | 29.7 μs        | 64.1 μs  | 34.2 μs  |
| `resolve()` of a new name                           | 72.4 μs        | 154.7 μs | none     |
| An A lookup the cache answers                       | 1.89 μs        | 3.85 μs  | 3.79 μs  |
| 500 A lookups of new names at once                  | 13743 μs       | 36581 μs | 17601 μs |

On the row of 500 lookups at once, the runtime makes a Fiber for each of the 500 tasks the first time and reuses the finished Fibers it keeps, up to 512, on every run after, where ReactPHP's promises need none.

With the tracing JIT, which CI reports without gating, in runs of `composer bench:linux:jit` on 2026-12-30, the decoding rows from one and the lookups from a later one, psr-components took 1.03 times ReactPHP's time on an A lookup of a new name, under the 1.10 that the gate allows without the JIT, and less than the faster of the other two on every other row:

| Operation                                           | psr-components | AMPHP    | React    |
| --------------------------------------------------- | -------------- | -------- | -------- |
| Decoding a reply of 61 bytes with two A records     | 2.71 μs        | 11.3 μs  | 3.95 μs  |
| Decoding a reply of 1,089 bytes with 20 TXT records | 8.79 μs        | 43.8 μs  | 18.1 μs  |
| An A lookup of a new name                           | 76.0 μs        | 139.0 μs | 73.7 μs  |
| `resolve()` of a new name                           | 129.8 μs       | 237.9 μs | none     |
| An A lookup the cache answers                       | 2.96 μs        | 6.81 μs  | 7.06 μs  |
| 500 A lookups of new names at once                  | 11477 μs       | 31085 μs | 14481 μs |

On macOS, `Resolver::system()` asks the Mac's own mDNSResponder. Neither AMPHP nor ReactPHP asks it, and the gate needs a competitor's time on every row it checks, so a script measured it outside the benchmarks, with PHP 8.5.13 on macOS 27.2 on Apple silicon, on 2026-12-29: 1,000 calls of `resolve('localhost')` took 96 ms and 112 ms in two runs, about 0.1 ms a call. CI neither runs nor gates it. On Linux, `Resolver::system()` asks systemd-resolved, whose time hasn't been measured.
