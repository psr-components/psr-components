# Guidance for coding agents

This file provides guidance to coding agents when working with code in this repository.

## What this repository is

The psr-components monorepo (`github.com/psr-components/psr-components`). Each directory in `packages/` is one Composer package. After every check passes on a push to `main` or a tag, CI splits every published package into the read-only repository `github.com/psr-components/<name>`, which Packagist reads. Changes land here, never in a split repository.

CI's Coverage job checks the Clover report with Coverlint, and the `Coverage report` workflow (`coverage-report.yml`) publishes the badge, pull request comments and a per-file report to the `coverlint` branch.

The design specification and implementation plans live in `docs/superpowers/`, which is git-ignored: they exist only in the maintainer's working copy.

## Commands

Run everything from the repository root with PHP 8.5 and Vale (`mise.toml` pins both; run `mise trust && mise install` once per checkout).

- `composer check` - manifest checks, validator, documentation checks, linters and tests; CI runs the same
- `composer docs` - documentation checks: the Vale prose linter (`composer docs:lint`), relative links and anchors (`composer docs:links`), and whether `llms.txt`, `llms-full.txt` and the Laravel Boost guidelines are current
- `composer docs:llms` - regenerate `llms.txt` and `llms-full.txt` (each package's README, `docs/*.md` and an API reference generated from `src/`) and each package's Laravel Boost guidelines (`resources/boost/guidelines/core.blade.php`, from its README); commit them after any change to a README, a docs file, or a public signature
- `php tools/bin/docs links --external` - also check external URLs (CI does this weekly)
- `composer test` - Pest, failing on risky tests, warnings, and deprecations
- `composer test:coverage` - Pest with coverage, requires 100% (needs pcov or Xdebug) and writes a Clover report to `build/coverage/clover.xml`
- `composer lint` - PHPStan (max, strict rules), Psalm (level 1), Rector and php-cs-fixer (dry runs)
- `composer lint:composer` - `composer validate --strict` and `composer normalize --dry-run` on the root and every package manifest
- `composer lint:fix` - normalize every manifest, then apply Rector and php-cs-fixer
- `composer monorepo:validate` - check every package against the suite's packaging rules
- `composer fuzz -- <hpack|frames|link|chunked|uri|tls13|x509|quic-packets|quic-frames|quic-parameters|qpack|h3-frames|alt-svc> <seconds>` - run php-fuzzer on the HTTP/2 HPACK or frame decoder, the Link header parser, the HTTP/1.1 chunked decoder, the URI parser (checking that `Uri`'s regular-expression fast path and its RFC 3986 parser agree), the TLS 1.3 client handshake (checking that handshake bytes fed in pieces give the same events as fed a message at a time) or the TLS 1.3 certificate validator's subjectAltName reader (checking that it rejects a certificate or reads the DNS names and IP addresses `openssl_x509_parse()` reports), the QUIC packet splitter and opener (checking that every packet it splits peeks as a known type and that no input escapes as anything but a `ProtocolError`), the QUIC frame codec (checking that re-encoding parsed frames gives the same bytes) or the QUIC transport parameter parser (checking that only `TRANSPORT_PARAMETER_ERROR` escapes and that a parsed set re-encodes to an equal one), the QPACK field section decoder and instruction readers (checking that decoded fields survive `Encoder` and `Decoder` unchanged) or the HTTP/3 frame reader (checking that frames read in pieces equal frames read whole and that every non-DATA frame re-encodes to a frame that reads back the same, and to the bytes it came from when its header is minimally encoded) or the `Alt-Svc` header parser (checking that no input escapes as anything but a parsed advertisement or null and that a parsed advertisement re-serialises to one that parses equal) for that long, from the seeds in `tools/fuzz/corpus`; fails on a crash and prints the inputs that cause it; `php tools/fuzz/seeds.php <tls13|x509|quic-packets|quic-frames|quic-parameters|qpack|h3-frames|alt-svc>` regenerates the seeds of those targets (for `quic-packets`, only the sealed `coalesced` and `short` seeds); CI runs each target in its own job for 60 seconds on every change and 30 minutes weekly; not part of `composer check`
- `composer interop:runner -- [--servers=quic-go,quiche,ngtcp2] [--cases=<list>]` - build the client image `psr-components-interop:local` from `tools/interop-runner/` and run the pinned QUIC Interop Runner against pinned server images, by default quic-go and every expected case (`Plan::expected()` in `tools/src/InteropRunner`); checks out the Runner with a Python virtual environment into `build/interop-runner` and leaves each case's logs in `build/interop-runner/logs/<server>_psr-components/<case>/`; fails unless every expected case succeeds against every server and names each that did not; needs Docker with its compose plugin, Python 3, and tshark 4.5 or newer; not part of `composer check`
- `php tools/bin/ngtcp2 update <version> [<sha256>]` - download that ngtcp2 release with `gh`, hash the tarball and replace `extensions/http/vendor/ngtcp2` with what the extension compiles (never edit those files by hand), writing `VERSION` (the version and the SHA-256 of the tarball) and `SOURCES`; exits 1 before extracting when the optional `<sha256>` differs from the tarball's hash, or when the version is the one already vendored and the hash differs from the one in `VERSION` (a replaced release asset); refuses a release tree with symbolic links; `php tools/bin/ngtcp2 check` prints, and exits 1 for, a newer release, or an advisory that names a fix newer than the vendored version or no fixed version it can read, and exits 2 when the releases or advisories cannot be fetched or read in full (CI runs it weekly); both need `gh`
- `composer bench` - phpbench against nyholm/psr7 and guzzlehttp/psr7 (http-message and http-factory), monolog (log), symfony/event-dispatcher (event-dispatcher), guzzlehttp/guzzle and symfony/http-client (http-client), relay/relay and laminas-stratigility (http-handlers), symfony/web-link and fig/link-util (link), symfony/dependency-injection, php-di/php-di, illuminate/container and league/container (container), symfony/cache (cache and simple-cache), and symfony/clock (clock), and over HTTP/3 against Guzzle and symfony/http-client on libcurl, with Caddy as the server (http-client); fails when the `psr-components` variant takes more than 1.10x the fastest of the competitors `tools/bin/bench` lists in `GATES` for its benchmark namespace, which covers every namespace, on any subject except those it names in `REPORTED_ONLY` (the APCu hit on an item with an expiry, `createStreamFromFile()`, link building, the container's graph build and request scope, the `FakeClock` subjects, `sleep(0)` and the HTTP/3 subjects, which run only where `caddy` is on `PATH` and libcurl has HTTP/3) (`tools/bin/bench compare`); a gated subject without a psr-components result or any competitor's fails; other psr-components variants (resilient, lazy, nested, plans) and `REPORTED_ONLY` subjects are reported without gating; not part of `composer check`
- `composer bench:linux` - the same benchmarks in the image `psr-components-bench:local`, built from `tools/bench/Dockerfile` on the pinned `php:8.5-cli` image with nghttpd, APCu and the pinned Caddy binary (the HTTP/3 server) with OPcache on and the JIT off; this is what CI gates on, so run it before pushing a performance change
- `composer bench:linux:jit` - the same with the tracing JIT (`phpbench.jit.json`); CI reports it without gating
- Single test: `vendor/bin/pest packages/clock/tests/SystemClockTest.php --filter="name"`

## Layout

- `packages/<name>/` - `src/`, `tests/`, `composer.json`, `README.md`, optional `docs/*.md` for topics too long for the README, the generated `resources/boost/guidelines/core.blade.php` in a package with code, licences and the workflow that closes pull requests on the split repository
- `packages/all/` - the `psr-components/all` metapackage: a manifest that requires every published package, a README and the standard files; no code or tests
- `tools/` - repository tooling (`tools/src`, `tools/tests`, `tools/bin`, `tools/templates`)
- `docs/benchmarks.md` - benchmark results the READMEs link to
- `docs/superpowers/` - design specs and plans, git-ignored and local to the maintainer's working copy

The root `composer.json` installs every package from a path repository (symlinked into `vendor/`) and owns all dev tooling. A new package needs a `"psr-components/<name>": "@dev"` entry in root `require-dev` and a testsuite in `phpunit.xml.dist`; the validator enforces both. A metapackage (`"type": "metapackage"`) has no code, autoload, or testsuite.

## Publishing a package

A package is published when its directory is listed in the `split` job matrix of `.github/workflows/ci.yml`. Each split repository has its own write deploy key; the private half is the monorepo secret `SPLIT_KEY_<NAME>` (upper case, hyphens as underscores), named in the matrix entry's `key`. To publish a new package: create the empty repository `psr-components/<name>` with issues and wiki turned off, generate an ed25519 key pair, add the public key to that repository as a deploy key with write access, store the private key as the secret, add the matrix entry, add the package to `packages/all/composer.json` (the validator requires `all` to list exactly the packages in the matrix), and submit the repository to Packagist. Tag a release only once every package in it is on Packagist.

## Rules every package follows

- PHP `^8.5`; licence `["MIT", "Apache-2.0"]` with `LICENSE-MIT` and `LICENSE-APACHE` identical to the root copies.
- Runtime `require` keys only `php`, `ext-*`, `psr/*` and sibling `psr-components/*`. Public signatures use PSR interfaces, never another package's classes.
- One PSR-4 root per package under `PsrComponents\\`; no two packages share one.
- Lockstep versions: every `composer.json` has `"extra": {"branch-alias": {"dev-main": "0.11.x-dev"}}`; sibling constraints are `^0.11`, and `packages/all` requires its packages at `~0.11.0`. A release bumps all three in every manifest. `VERSIONING.md` defines what a release may change; `SECURITY.md` is the vulnerability policy.
- Only the latest major of each `psr/*` package.
- README `##` sections, in order, are Installation, Quickstart (required with `src/`), Usage (optional), Testing (required with `src/Testing`, optional otherwise), Errors (required with `src/Exceptions`, absent otherwise); no others. The Errors table has exactly the columns Exception | Thrown when and names every class in `src/Exceptions`; the validator enforces both. Keep READMEs lean and put in-depth topics in `packages/<name>/docs/*.md`.
- `declare(strict_types=1)`, `final` classes, `#[\\Override]` on implemented methods, native types on everything public. No code comments; PHPDoc only for types native syntax cannot express.
- Exceptions are precise per package, carry typed `readonly` context, and say what to do next. No Result types.
- Fakes live in the package under `Testing` and run the same conformance tests as the real classes. Fake assertions throw `AssertionError` subclasses, which PHPUnit reports as failures, and count as assertions when PHPUnit is loaded.
- Default branch `main`; release tags have no `v` prefix; all packages release together with one version.
