# HTTP/3

`Client` speaks HTTP/3 over QUIC, written in PHP, with nothing to install beyond ext-openssl. It is off by default. The `http3` option takes an `Http3` case:

| Case | Behaviour |
| --- | --- |
| `Http3::Off` | Every request goes over TCP, as before. The default. |
| `Http3::Negotiate` | An origin moves to HTTP/3 once it advertises it, and falls back to TCP when the QUIC handshake fails, or after a request on a fresh HTTP/3 connection fails before its response. |
| `Http3::Only` | Every `https://` request goes over HTTP/3. An `http://` request throws `RequestError`. |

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

`Http3::Only` opens QUIC for every `https://` request and has no fallback. It never reads `Alt-Svc`.

## Failures and what to do

- `NetworkError` with `NetworkFailure::Connect` under `Http3::Only`: the server did not answer on UDP, often because a firewall or network blocks UDP port 443, or because the server does not speak HTTP/3. Allow UDP on that port, or use `Http3::Negotiate` or `Http3::Off`.
- `NetworkFailure::Tls` under `Http3::Only`: the server's certificate failed verification over QUIC. Fix the certificate, or pass a `Tls` that trusts it.
- `InvalidOption` from the constructor under `Http3::Only`: this PHP cannot run QUIC. The message names the fix, either an OpenSSL 3 build of PHP or, on Windows, a CA bundle through `new Tls(caFile: ...)` or `openssl.cafile`.
- `NetworkError` from the first request on a new HTTP/3 connection under `Negotiate`: the QUIC handshake worked, but the response headers never came, often because a network lets the handshake through and then drops UDP. Send the request again if it is safe to repeat; the client now uses TCP for that origin.
- Requests that are slower than expected under `Negotiate` on a network that drops UDP: when QUIC to an origin that advertised `h3` is silent or slow, a new connection waits up to 250 ms before TCP starts. A silent attempt marks the origin, so for the next 5 minutes new connections skip the wait.

Pass `Http3::Off` to turn HTTP/3 off altogether.

## Limits of this version

- QUIC uses the first address the host name resolves to.
- Datagrams are 1,200 bytes.
- There is no 0-RTT and no connection migration.
- There are no proxies.
- Alternatives on another host or port are ignored.
- Windows needs a CA bundle, through `Tls::caFile` or `openssl.cafile`, because the QUIC handshake cannot read the Windows certificate store.
- A PHP whose OpenSSL lacks what QUIC needs keeps `Negotiate` on TCP without an error, and makes `Only` throw `InvalidOption`.
