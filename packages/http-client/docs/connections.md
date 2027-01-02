# Connections

A request with no pooled connection to its origin opens one. The client looks the host up through its `resolver`, unless the host is an IP address. `connectTimeout` covers the lookup, the connect, and the TLS handshake together.

TCP tries every address the lookup returns, each attempt 250 ms after the one before. HTTP/3 connects to the first address. A connect that no address accepts fails with `NetworkFailure::Connect`. Its message lists up to eight of the addresses tried, with what each answered, and counts the rest.

## Hosts

These rules apply to the host of every request and every redirect, on TCP, TLS and HTTP/3. A host that breaks them fails with `NetworkFailure::Resolve` before a lookup.

- A name is ASCII. Convert an international domain name with `idn_to_ascii()` before you send it.
- An IPv4 address is four decimal numbers, as `192.0.2.1`. Any other host whose last label is a number fails, such as `127.1`, `0x7f.0.0.1` or `192.0.2.010`. A trailing dot does not change that.
- An IPv6 address is in brackets, as `[2001:db8::1]`. A TLS connection to it sends no server name and checks the certificate against the address.
- Any other host with a bracket fails, such as the IPvFuture literal `[v1.example]`, `[example.com]`, `[192.0.2.1]`, or a bracket without its pair.
- An IPv6 address can carry a zone of 1 to 32 letters, digits, dots, hyphens, and underscores. Write it after `%25`, as RFC 6874 does in a URI, or after a bare `%`: `[fe80::1%25en0]` and `[fe80::1%en0]` both connect through `en0`. `%25` with no valid zone after it is read as a bare `%` before the zone `25…`. The certificate is checked against the address without its zone. A URI of `psr-components/http-message` holds no zone, so a zoned host comes from another PSR-7 implementation.
- A host with a control character or a space fails. A request that carries one throws `RequestError` before it is sent. A host from another PSR-7 implementation that reaches the connection fails with `NetworkFailure::Resolve`.

A port is 1 to 65535. Any other port fails with `NetworkFailure::Connect` before a socket opens.

A `NetworkError` message that quotes a host shows every byte outside printable ASCII as `\xNN` and cuts a long host short.

## Lookups on Windows

By default every `Client` of the process shares one `Resolver::system()`. On Windows the default is PHP's own blocking lookup, which CI does not test and which finds IPv6 addresses only with ext-sockets loaded.

## Limits

- On PHP 8.5, and on Windows on every PHP version, the client waits on sockets with `stream_select()`, which cannot watch a descriptor numbered 1,024 or higher. A request on such a socket throws `NetworkError`.
- A response whose connection is reset before it is complete fails with `NetworkFailure::Closed`, also when its body runs to the close of the connection.
