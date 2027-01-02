# HTTP/3

`Client` speaks HTTP/3 over QUIC written in PHP, and needs only ext-openssl. The `http3` option takes an `Http3` case:

| Case               | Behaviour                                                                                                             |
| ------------------ | --------------------------------------------------------------------------------------------------------------------- |
| `Http3::Off`       | Every request goes over TCP. The default.                                                                             |
| `Http3::Negotiate` | An origin moves to HTTP/3 once it advertises it, and [falls back to TCP](#the-race-and-the-fallback) when QUIC fails. |
| `Http3::Only`      | Every `https://` request goes over HTTP/3. An `http://` request throws `RequestError`.                                |

```php
use PsrComponents\Http\Client\Client;
use PsrComponents\Http\Client\Http3;

$client = new Client(http3: Http3::Negotiate, altSvc: $cache);
```

Responses over HTTP/3 report protocol version `3`.

## How negotiation finds HTTP/3

The first request to an origin goes over TCP. The client reads the `Alt-Svc` header (RFC 7838) of every `https://` response, each redirect hop included, for the origin that sent it. It remembers an `h3` alternative when:

- the protocol is exactly `h3`, not a draft version such as `h3-29`;
- the alternative is on the origin's own host and port.

`ma` sets how long the client remembers the alternative, in seconds: one day without it, and at most 30 days. The client ignores `persist` and unknown parameters, and reads only the first 16 alternatives.

A valid header replaces what the client knew about the origin. A header without a usable `h3` alternative, `Alt-Svc: clear` and `ma=0` each make the client forget `h3` for that origin, and open connections carry on. The client ignores a header that is malformed, or longer than 4 KiB once its lines are joined.

## The race and the fallback

A request reuses a pooled connection to its origin, whichever protocol it speaks. To open a new connection to an origin that advertised `h3`, the client races:

1. It starts QUIC.
2. If QUIC has not connected after 250 ms, it starts TCP as well.
3. The first to connect carries the request, and the client closes the other.

Concurrent requests to the same origin share one race and one connection. The client looks the host up once, as [Connections](connections.md) describes, and `connectTimeout` covers the lookup and both attempts.

A failed QUIC handshake never fails the request: the request goes over TCP, and only TCP's errors reach you.

The client marks an origin as broken for 5 minutes, and opens new connections to it over TCP without the wait, when:

- the QUIC handshake fails before the server answers: no reply (even when the request's own timeout ends the wait), a TLS or certificate failure, version negotiation, or no `h3` in ALPN;
- TCP wins the race while QUIC has heard nothing from the server;
- the first request on a fresh HTTP/3 connection fails with a network error before its response headers arrive, whatever the cause, its own timeout included. That request, and any others on the connection, fail with their own errors, and the connection takes no new requests.

A failure after the headers arrive does not mark the origin, and neither does a server that refuses the request before processing it. The client never relaxes certificate checks.

## Sharing what the client learns

Without `altSvc`, the client keeps what it learns in memory, for up to 256 origins, until the process ends. To share it across processes, pass any PSR-16 cache as `altSvc`, such as APCu or Redis behind a PSR-16 adapter.

The client stores each origin under the key `psr_components.alt_svc.` followed by the SHA-1 of the origin, with a time to live. It writes only when HTTP/3 becomes usable or unusable for the origin, or when less than half of the advertised lifetime remains.

The client does not trust the cache. It treats a value of any other shape as absent, and on an exception from the cache it carries on from memory. At worst, a foreign value makes the client try HTTP/3 on the same host and port, where certificate checks still apply.

`altSvc` with `Http3::Off` or `Http3::Only` is accepted and ignored.

## Requiring HTTP/3

`Http3::Only` opens QUIC for every `https://` request. It has no fallback and never reads `Alt-Svc`. It looks the host up and connects as [Connections](connections.md) describes.

## Failures and what to do

- `NetworkFailure::Connect` under `Http3::Only`: the server did not answer on UDP. Often a firewall or network blocks UDP port 443, or the server does not speak HTTP/3. Allow UDP on that port, or use `Http3::Negotiate` or `Http3::Off`.
- `NetworkFailure::Tls` under `Http3::Only`: the server's certificate failed verification over QUIC. Fix the certificate, or pass a `Tls` that trusts it.
- `InvalidOption` from the constructor under `Http3::Only`: this PHP cannot run QUIC. The message names the fix, either an OpenSSL 3 build of PHP or, on Windows, a CA bundle through `new Tls(caFile: ...)` or `openssl.cafile`.
- `NetworkError` from the first request on a new HTTP/3 connection under `Negotiate`: the QUIC handshake worked, but the response headers never came. Often a network lets the handshake through and then drops UDP. Send the request again if it is safe to repeat: the client now uses TCP for that origin.
- Slow requests under `Negotiate` on a network that drops UDP: a new connection waits up to 250 ms for QUIC before TCP starts. A silent attempt marks the origin as broken, so new connections skip the wait for 5 minutes. `Http3::Off` removes the wait.

## Faster HTTP/3 with the psr_http extension

The optional `psr_http` extension runs the QUIC transport in C, on a bundled copy of [ngtcp2](https://github.com/ngtcp2/ngtcp2) and the OpenSSL that PHP links. HTTP/3, QPACK, certificate checks and the exceptions stay the library's, so code that uses `Client` doesn't change. [Benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http3) has the measured difference.

Install it as the [extension's README](https://github.com/psr-components/psr-components/blob/main/extensions/http/README.md#installation) describes. There is nothing to configure: while PHP has the extension loaded, every HTTP/3 connection uses it. `php --ri psr_http` shows whether it is loaded. To go back to the PHP transport, remove the `extension=psr_http` line from PHP's configuration.

Each release of the client works with one version of the extension's QUIC API, which `php --ri psr_http` shows as `QUIC API version`. When the two differ, HTTP/3 runs on the PHP transport, and the first QUIC connection in each process raises one `E_USER_WARNING`. If an error handler throws that warning as an exception, the client catches it and writes the same line to PHP's error log:

```text
The psr_http extension speaks QUIC API version 1 and this psr-components/http-client needs version 2, so HTTP/3 runs on the PHP transport. Update whichever is older so they match: "pie install psr-components/ext-http" or "composer update psr-components/http-client".
```

With the extension loaded, a caller can observe these differences:

- After a server's UDP port closes, the extension fails the connection as unreachable within two retransmission timeouts, even on an idle connection. The PHP transport notices on the connection's next use or at its idle timeout.
- A server that selects an ALPN protocol the client didn't offer fails the handshake with TLS alert `DecodeError` and OpenSSL's reason, instead of `NoApplicationProtocol` and the advice to set `Http3::Off`.
- When a server breaks the protocol, the message gives ngtcp2's short reason instead of the PHP transport's detail.
- The extension keeps stream data in memory that PHP's `memory_limit` does not count. Received data that the client has not read takes up to 16 MiB per connection, plus 16 KiB per open stream and 1 MiB of spare buffers. Written data that the server has not acknowledged takes up to 1 MiB per connection, as on the PHP transport.

## Limits of this version

- QUIC connects to the first address the `resolver` returns for the host, where TCP tries every address.
- On PHP 8.5, and on Windows on every PHP version, an HTTP/3 connection whose UDP socket is numbered 1,024 or higher fails on either transport. With `Http3::Negotiate` the request then goes over TCP.
- Datagrams are 1,200 bytes.
- There is no 0-RTT, no connection migration, and no proxy.
- Alternatives on another host or port are ignored.
- Packets aren't paced, with or without the extension: each send writes up to a congestion window at once.
- Windows needs a CA bundle, through `Tls::caFile` or `openssl.cafile`, because the QUIC handshake cannot read the Windows certificate store.
- A PHP whose OpenSSL lacks what QUIC needs keeps `Negotiate` on TCP without an error, and makes `Only` throw `InvalidOption`.
- Over HTTP/3, the client checks the key size and signature hash only of the certificates the server sends. Unlike over TCP, it does not check a root or intermediate that OpenSSL takes from the trust store, so keep certificates with weak keys or SHA-1 signatures out of `Tls::caFile` and `Tls::caPath`.
- Over HTTP/3, a certificate chain may have up to 100 intermediates. Over TCP, PHP stops at 9.
- Over HTTP/3, certificates are held to fixed floors whatever the system's OpenSSL configuration says: 2,048-bit RSA and DSA keys, 256-bit elliptic-curve keys, and no SHA-1 or MD5 signatures. A host whose OpenSSL is set to a security level higher than 2 applies that level over TCP only.
- No third party has audited the HTTP/3 code (the TLS 1.3 handshake, certificate validation, QUIC, HTTP/3 and the extension). The [security policy](https://github.com/psr-components/psr-components/blob/main/SECURITY.md) describes its review. `http3: Http3::Off` keeps the client on TCP, where PHP's OpenSSL does the TLS.
