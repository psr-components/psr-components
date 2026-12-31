# Connections

A request that finds no pooled connection to its origin opens one. The client looks the host up through its `resolver`, unless the host is an IP address, and `connectTimeout` covers the lookup, the connect, and the TLS handshake together. A TCP connection tries every address the lookup returns, each attempt 250 ms after the one before, and the first to connect carries the request. HTTP/3 connects to the first address. A connect that no address accepts fails with `NetworkFailure::Connect`, and its message lists up to eight of the addresses tried, with what each answered, and counts the rest.

## Hosts

The client reads the host of every request, and of every redirect it follows, by the same rules on TCP, TLS and HTTP/3, and fails a host it can't read with `NetworkFailure::Resolve` before it asks the resolver:

- A name is looked up through the `resolver`. It is ASCII: a host outside ASCII fails, and `idn_to_ascii()` converts an international domain name to the ASCII form to send.
- An IPv4 address is written as four decimal numbers, as `192.0.2.1`. A host whose last label is a number, such as `127.1`, `0x7f.0.0.1` or `192.0.2.010`, fails, since some systems read it as an address and others as a name. A trailing dot does not change that.
- An IPv6 address is written in brackets, as `[2001:db8::1]`, and a TLS connection to it sends no server name and checks the certificate against the address.
- Brackets hold only an IPv6 address. Any other host with a bracket fails, such as the IPvFuture literal `[v1.example]`, `[example.com]`, `[192.0.2.1]`, or a bracket without its pair.
- An IPv6 address can carry a zone, 1 to 32 letters, digits, dots, hyphens and underscores, after `%25`, as RFC 6874 writes it in a URI, or after a bare `%`: `[fe80::1%25en0]` and `[fe80::1%en0]` both connect through `en0`. The certificate is checked against the address without its zone. `%25` with no valid zone after it is read as a bare `%` before the zone `25…`. A URI of `psr-components/http-message` holds no zone, so a zoned host comes from another PSR-7 implementation.
- A host that holds a control character or a space fails. A request carrying one throws `RequestError` before it is sent, and a host from another PSR-7 implementation that reaches the connection fails with `NetworkFailure::Resolve`.

A port is 1 to 65535, and any other fails with `NetworkFailure::Connect` before a socket opens. A `NetworkError` message that quotes a host shows every byte outside printable ASCII as `\xNN` and cuts a long host short.
