# psr-components/ext-http

**HTTP/3 in C for [psr-components/http-client](https://github.com/psr-components/http-client).** The optional `psr_http` extension runs the client's QUIC transport on a bundled copy of [ngtcp2](https://github.com/ngtcp2/ngtcp2) and the OpenSSL that your PHP links.

- **Nothing to change.** While PHP has the extension loaded, the client uses it for HTTP/3.
- **Faster than libcurl's HTTP/3.** A GET with a 1 MiB response takes 1.3 ms, against 1.5 ms for Guzzle and 1.8 ms for Symfony HttpClient on libcurl, and 8.2 ms on the client's PHP transport ([benchmarks](https://github.com/psr-components/psr-components/blob/main/docs/benchmarks.md#http3)).

## Installation

Install it with [PIE](https://github.com/php/pie):

```bash
pie install psr-components/ext-http
```

It builds on 64-bit Linux and macOS, for PHP 8.5 and 8.6, thread-safe or not. There is no Windows build, and configuration stops on a 32-bit target, such as the 386 and arm/v7 PHP images.

The build needs OpenSSL 3.5 or newer, found through `pkg-config`. It must be the OpenSSL that your PHP links, which `php -i | grep 'OpenSSL Library'` shows. When `pkg-config` finds another copy, set `PKG_CONFIG_PATH` to the `lib/pkgconfig` directory of the right one. For a Homebrew PHP that links `openssl@4`, run `PKG_CONFIG_PATH="$(brew --prefix openssl@4)/lib/pkgconfig" pie install psr-components/ext-http`.

The extension refuses to load, with a warning, when the OpenSSL it finds at run time is older than 3.5. Check that PHP loaded it:

```bash
php --ri psr_http
```

## Usage

There is nothing to configure. Its classes are not a public API: call the client, not the extension.

[Faster HTTP/3 with the psr_http extension](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/http3.md#faster-http3-with-the-psr_http-extension) says what changes, how to go back to the PHP transport, and what to do when the extension and the client disagree on a version.

No third party has audited the extension. The [security policy](https://github.com/psr-components/psr-components/blob/main/SECURITY.md) describes its review and says what is in scope.

## Bundled ngtcp2

The extension compiles ngtcp2 1.27.0 from `vendor/ngtcp2`, unpatched. `vendor/ngtcp2/VERSION` holds the version and the SHA-256 of its release tarball. A newer ngtcp2 ships in a release of this extension. Report a vulnerability as the [security policy](https://github.com/psr-components/psr-components/blob/main/SECURITY.md) says.
