# HTTP/3

`Client` speaks HTTP/3 over QUIC, written in PHP, with nothing to install beyond ext-openssl. It is off by default. The `http3` option takes an `Http3` case:

| Case               | Behaviour                                                                                                                                                                        |
| ------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `Http3::Off`       | Every request goes over TCP, as before. The default.                                                                                                                             |
| `Http3::Negotiate` | An origin moves to HTTP/3 once it advertises it, and falls back to TCP when the QUIC handshake fails, or after a request on a fresh HTTP/3 connection fails before its response. |
| `Http3::Only`      | Every `https://` request goes over HTTP/3. An `http://` request throws `RequestError`.                                                                                           |

```php
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http3;

$client = new Client(http3: Http3::Negotiate, altSvc: $cache);
```

Responses over HTTP/3 report protocol version `3`.

## How negotiation finds HTTP/3

The first request to an origin goes over TCP, because the client does not yet know that the origin speaks HTTP/3. The client reads the `Alt-Svc` header of every `https://` response (RFC 7838) and remembers an `h3` alternative when:

- the protocol is exactly `h3`. Draft versions such as `h3-29` never count.
- the alternative is on the origin's own host and port. An alternative on another host or port is ignored.

`ma` sets how long the alternative is remembered, in seconds. Without it the client remembers for one day, and it never remembers for more than 30 days. `persist` and unknown parameters are ignored, and only the first 16 alternatives are read.

A valid `Alt-Svc` header replaces what the client knew about the origin. A header without a usable `h3` alternative, `Alt-Svc: clear` and `ma=0` all make the client forget `h3` for that origin. Connections already open carry on. A header that is malformed, or longer than 4 KiB once its lines are joined, is ignored whole and changes nothing. Every redirect hop teaches for its own origin.

## The race and the fallback

A request that finds a pooled connection to its origin reuses it, over whichever protocol it speaks, before anything new opens. Only when the client has to open a new connection to an origin that advertised `h3` does it race:

1. It starts QUIC.
2. If QUIC has not connected after 250 ms, it starts TCP as well.
3. The first to connect carries the request, and the other is closed.

Concurrent requests to the same origin share one race and one connection.

The client looks the host up once, through its `resolver` and under the same host rules as TCP, before either attempt starts, and both attempts share one deadline: `connectTimeout` covers the lookup, the QUIC handshake, and TCP's connect and TLS handshake. QUIC connects to the first address the lookup returns, and TCP tries every one.

A failed QUIC handshake never fails the request: the request goes over TCP without a word, and only TCP's own errors reach you. A failure after the handshake is different. When the first request on a fresh HTTP/3 connection fails with a network error before its response headers arrive, that request, and any others already on the connection, fail with their own errors. The connection takes no new requests, and later connections to the origin use TCP.

The client marks the origin as broken for 5 minutes, and new connections go straight to TCP without waiting, when:

- the QUIC handshake fails before the server answers: no reply, even when the request's own timeout ends the wait, a TLS or certificate failure, version negotiation, or no `h3` in ALPN.
- TCP wins the race while QUIC has heard nothing from the server.
- the first request on a fresh HTTP/3 connection fails with a network error before its response headers arrive, whatever the cause, its own timeout included. A failure after the headers arrive does not mark the origin, and neither does a server that refuses the request before processing it.

Certificate checks are never relaxed: an HTTP/3 endpoint whose certificate the client rejects is marked broken, and the request goes over TCP.

## Sharing what the client learns

Without `altSvc` the client keeps what it learns in memory, for up to 256 origins, and forgets it when the process ends. Pass any PSR-16 cache, such as APCu or Redis behind a PSR-16 adapter, to share it across processes:

```php
$client = new Client(http3: Http3::Negotiate, altSvc: $cache);
```

Each origin is stored under the key `psr_components.alt_svc.` followed by the SHA-1 of the origin, as a small array of two Unix timestamps with a time to live that matches them. The client writes only when whether HTTP/3 is usable changes, or when less than half of the advertised lifetime remains, so a busy origin does not write on every response.

The cache is never trusted: a value of any other shape is treated as absent, a time further ahead than the client ever writes is cut back to that limit, and an exception from the cache is swallowed and the client carries on from memory. At worst a foreign value makes the client try HTTP/3 on the same host and port, where certificate checks still apply.

`altSvc` with `Http3::Off` or `Http3::Only` is accepted and ignored.

## Requiring HTTP/3

`Http3::Only` opens QUIC for every `https://` request and has no fallback. It never reads `Alt-Svc`. It looks the host up through the client's `resolver`, under the same host rules as TCP and inside `connectTimeout`, and connects to the first address the lookup returns.

## Failures and what to do

- `NetworkError` with `NetworkFailure::Connect` under `Http3::Only`: the server did not answer on UDP, often because a firewall or network blocks UDP port 443, or because the server does not speak HTTP/3. Allow UDP on that port, or use `Http3::Negotiate` or `Http3::Off`.
- `NetworkFailure::Tls` under `Http3::Only`: the server's certificate failed verification over QUIC. Fix the certificate, or pass a `Tls` that trusts it.
- `InvalidOption` from the constructor under `Http3::Only`: this PHP cannot run QUIC. The message names the fix, either an OpenSSL 3 build of PHP or, on Windows, a CA bundle through `new Tls(caFile: ...)` or `openssl.cafile`.
- `NetworkError` from the first request on a new HTTP/3 connection under `Negotiate`: the QUIC handshake worked, but the response headers never came, often because a network lets the handshake through and then drops UDP. Send the request again if it is safe to repeat; the client now uses TCP for that origin.
- Requests that are slower than expected under `Negotiate` on a network that drops UDP: when QUIC to an origin that advertised `h3` is silent or slow, a new connection waits up to 250 ms before TCP starts. A silent attempt marks the origin, so for the next 5 minutes new connections skip the wait.

Pass `Http3::Off` to turn HTTP/3 off altogether.

## Faster HTTP/3 with the psr_http extension

The optional `psr_http` extension runs the QUIC transport in C, on a bundled copy of [ngtcp2](https://github.com/ngtcp2/ngtcp2) and the OpenSSL that PHP links. HTTP/3, QPACK, certificate checks and the exceptions stay the library's, so code that uses `Client` doesn't change.

Install it with [PIE](https://github.com/php/pie) on 64-bit Linux or macOS, with OpenSSL 3.5 or newer:

```bash
pie install psr-components/ext-http
```

The [extension's README](https://github.com/psr-components/psr-components/blob/main/extensions/http/README.md) lists what the build needs. There is nothing to configure: `php --ri psr_http` shows whether PHP loaded it, and while it is loaded every HTTP/3 connection uses it. To go back to the PHP transport, remove the `extension=psr_http` line from PHP's configuration.

Each release of the client works with one version of the extension's QUIC API, which `php --ri psr_http` shows as `QUIC API version`. When the two differ, the first QUIC connection in each process raises one `E_USER_WARNING`, and HTTP/3 keeps working on the PHP transport. If an error handler throws that warning as an exception, the client catches it and writes the same line to PHP's error log instead:

```text
The psr_http extension speaks QUIC API version 1 and this psr-components/http-client needs version 2, so HTTP/3 runs on the PHP transport. Update whichever is older so they match: "pie install psr-components/ext-http" or "composer update psr-components/http-client".
```

In the benchmark image on 2026-12-27, against Caddy 2.11.9 over loopback, a GET with a 1 MiB response took 1,301 μs with the extension and 8,369 μs on the PHP transport, a GET with a 1 KiB response 195 μs and 262 μs, and 20 GETs at once 1,088 μs and 2,399 μs. [Benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http3) has the setup and Guzzle's and Symfony's times.

With the extension loaded, a caller can observe these differences:

- It notices a server whose UDP port has closed within two retransmission timeouts, even on an idle connection, and fails the connection as unreachable. The PHP transport notices on the connection's next use or at its idle timeout. Once the network has reported the port unreachable, an acknowledgement the extension sends with a PING counts as an unanswered probe, so after one lost reply it can fail the connection after one retransmission timeout of silence, where the PHP transport probes once more.
- A server that selects an ALPN protocol the client didn't offer fails the handshake with TLS alert `DecodeError` and OpenSSL's reason, instead of `NoApplicationProtocol` and the advice to set `Http3::Off`.
- When a server breaks the protocol, the message gives ngtcp2's short reason instead of the PHP transport's detail.
- The extension keeps stream data in memory that PHP's `memory_limit` does not count. What it has received and the client has not yet read is bounded by the receive window the client advertises: 16 MiB per connection, plus up to 16 KiB per open stream and 1 MiB of spare buffers. What the client has written and the server has not acknowledged, such as a request body, is at most 1 MiB per connection, as on the PHP transport: the rest of a body waits for acknowledgements, whatever flow-control window the server grants.

## Limits of this version

- QUIC connects to the first address the client's `resolver` returns for the host, where TCP tries every address.
- On PHP 8.5, and on Windows on every PHP version, an HTTP/3 connection whose UDP socket is numbered 1,024 or higher fails on either transport, because the client waits on it with `stream_select()`. With `Http3::Negotiate` the request then goes over TCP. PHP 8.6 lifts this limit on both transports, except on Windows.
- Datagrams are 1,200 bytes.
- There is no 0-RTT and no connection migration.
- There are no proxies.
- Packets aren't paced, with or without the extension: each send writes up to a congestion window at once.
- Alternatives on another host or port are ignored.
- Windows needs a CA bundle, through `Tls::caFile` or `openssl.cafile`, because the QUIC handshake cannot read the Windows certificate store.
- A PHP whose OpenSSL lacks what QUIC needs keeps `Negotiate` on TCP without an error, and makes `Only` throw `InvalidOption`.
- Over HTTP/3, the key size and signature hash of a certificate are checked only for the certificates the server sends. A root or intermediate that OpenSSL takes from the trust store isn't checked, as it is over TCP, so keep certificates with weak keys or SHA-1 signatures out of `Tls::caFile` and `Tls::caPath`.
- Over HTTP/3, a certificate chain may have up to 100 intermediates. Over TCP, PHP stops at 9.
- Over HTTP/3, certificates are held to fixed floors whatever the system's OpenSSL configuration says: 2,048-bit RSA and DSA keys, 256-bit elliptic-curve keys, and no SHA-1 or MD5 signatures. A host whose OpenSSL is set to a security level higher than 2 applies that level over TCP only.
- The HTTP/3 code (the TLS 1.3 handshake, certificate validation, QUIC, HTTP/3 and the extension) had an internal security review before 1.0, and every finding was fixed or is in this list. No third party has audited it. `http3: Http3::Off` keeps the client on TCP, where PHP's OpenSSL does the TLS.
