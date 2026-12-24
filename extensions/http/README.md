# psr-components/ext-http

The optional `psr_http` extension makes [psr-components/http-client](https://github.com/psr-components/http-client) faster. Its first module takes over the QUIC connection under HTTP/3, built on a bundled copy of [ngtcp2](https://github.com/ngtcp2/ngtcp2) and the OpenSSL your PHP already uses. Without it, the client does all of its work in PHP.

## Installation

Install it with [PIE](https://github.com/php/pie):

```bash
pie install psr-components/ext-http
```

It builds on 64-bit Linux and macOS, for PHP 8.5 and 8.6, thread-safe or not. There is no Windows build, and configuration stops on a 32-bit target, such as the 386 and arm/v7 PHP images.

The build needs OpenSSL 3.5 or newer, found through `pkg-config`, and it must be the same OpenSSL that your PHP links, because two copies of OpenSSL in one process can clash: `php -i | grep 'OpenSSL Library'` shows which one that is. When `pkg-config` finds another copy, set `PKG_CONFIG_PATH` to the `lib/pkgconfig` directory of the right one, for example `PKG_CONFIG_PATH="$(brew --prefix openssl@4)/lib/pkgconfig" pie install psr-components/ext-http` for a Homebrew PHP that links `openssl@4`. The extension refuses to load, with a warning, when the OpenSSL it finds at run time is older than 3.5.

Check that PHP loaded it:

```bash
php --ri psr_http
```

## Usage

There is nothing to configure. When the extension is loaded, `http-client` uses it for HTTP/3; remove it to go back to the PHP transport. Its classes are not a public API: call the client, not the extension. [Faster HTTP/3 with the psr_http extension](https://github.com/psr-components/psr-components/blob/main/packages/http-client/docs/http3.md#faster-http3-with-the-psr_http-extension) covers what changes, what to do when the extension and the client disagree on a version, and the measured difference.

The extension had an internal security review before 1.0, with the rest of the HTTP/3 code. No third party has audited it; the [security policy](https://github.com/psr-components/psr-components/blob/main/SECURITY.md) says what is in scope.

## Bundled ngtcp2

The extension compiles ngtcp2 1.27.0 from `vendor/ngtcp2`, unpatched; `vendor/ngtcp2/VERSION` holds the version and the SHA-256 of the release tarball it came from. A weekly CI job fails when ngtcp2 publishes a newer release or a security advisory that affects this version, and the update ships in a release of this extension. Report a vulnerability as the [security policy](https://github.com/psr-components/psr-components/blob/main/SECURITY.md) says.
