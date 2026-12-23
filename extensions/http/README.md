# psr-components/ext-http

The optional `psr_http` extension makes [psr-components/http-client](https://github.com/psr-components/http-client) faster. Its first module takes over the QUIC connection under HTTP/3, built on a bundled copy of [ngtcp2](https://github.com/ngtcp2/ngtcp2) and the OpenSSL your PHP already uses. Without it, the client does all of its work in PHP.

## Installation

Install it with [PIE](https://github.com/php/pie) on Linux or macOS:

```bash
pie install psr-components/ext-http
```

The build needs OpenSSL 3.5 or newer, found through `pkg-config`, and it must be the same OpenSSL that your PHP links: `php -i | grep 'OpenSSL Library'` shows which one that is. When `pkg-config` finds another copy, set `PKG_CONFIG_PATH` to the `lib/pkgconfig` directory of the right one, for example `PKG_CONFIG_PATH="$(brew --prefix openssl@4)/lib/pkgconfig" pie install psr-components/ext-http` for a Homebrew PHP that links `openssl@4`. The extension refuses to load, with a warning, when the OpenSSL it finds at run time is older than 3.5.

Check that PHP loaded it:

```bash
php --ri psr_http
```

## Usage

There is nothing to configure. When the extension is loaded, `http-client` uses it for HTTP/3; remove it to go back to the PHP transport. Its classes are not a public API: call the client, not the extension.
