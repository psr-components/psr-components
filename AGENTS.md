# Guidance for coding agents

## What this repository is

The psr-components monorepo (`github.com/psr-components/psr-components`). Each directory in `packages/` is one Composer package. Each package with code implements a PSR, with two exceptions: `async`, a Fiber runtime with structured concurrency, and `dns`, a non-blocking DNS resolver whose interfaces are a candidate for a PSR.

After every check passes on a push to `main` or a tag, CI splits each published package into the read-only repository `github.com/psr-components/<name>`, which Packagist reads. Change code here, never in a split repository.

The CI Coverage job checks the Clover report with Coverlint. The `Coverage report` workflow (`coverage-report.yml`) publishes the badge, pull request comments and a per-file report to the `coverlint` branch.

Design specifications and plans are in `docs/superpowers/`, which is git-ignored.

## Commands

Run each command from the repository root with PHP 8.5 and Vale. `mise.toml` pins both: run `mise trust && mise install` once per checkout.

- `composer check` - every check CI runs: manifests, validator, documentation, linters, and tests
- `composer docs` - Vale (`composer docs:lint`), relative links and anchors (`composer docs:links`), and that the generated files are current
- `composer docs:llms` - regenerate `llms.txt`, `llms-full.txt` and each package's Laravel Boost guidelines (`resources/boost/guidelines/core.blade.php`); run it and commit the result after a change to a README, a docs file, or a public signature
- `php tools/bin/docs links --external` - also check external URLs; CI does this weekly
- `composer test` - Pest; risky tests, warnings, and deprecations fail
- `composer test:coverage` - Pest with coverage; requires 100% and pcov or Xdebug, and writes `build/coverage/clover.xml`
- `composer lint` - PHPStan (max, strict rules), Psalm (level 1), Rector and php-cs-fixer, as dry runs
- `composer lint:composer` - `composer validate --strict` and `composer normalize --dry-run` on every manifest
- `composer lint:fix` - normalize every manifest, then apply Rector and php-cs-fixer
- `composer monorepo:validate` - check every package and extension against the packaging rules
- `vendor/bin/pest packages/clock/tests/SystemClockTest.php --filter="name"` - one test

A php.ini that sets `openssl.cafile` or `openssl.capath` (Homebrew's does) makes the trust tests fail. Run Pest with both empty: `php -d openssl.cafile= -d openssl.capath= vendor/bin/pest`.

The commands below are not part of `composer check`.

### Fuzzing

`composer fuzz -- <target> <seconds>` runs php-fuzzer on one target, from the seeds in `tools/fuzz/corpus`. It fails on a crash and prints the inputs that cause it. Each target is `tools/fuzz/<target>.php`, which shows what the target checks: `hpack`, `frames`, `link`, `chunked`, `uri`, `tls13`, `x509`, `quic-packets`, `quic-frames`, `quic-parameters`, `quic-connection`, `qpack`, `h3-frames`, `alt-svc`, `client-hello` and `dns-message`.

`php tools/fuzz/seeds.php <target>` regenerates the seeds of each target except `hpack`, `frames`, `link`, `chunked` and `uri`. For `quic-packets` it regenerates only the sealed `coalesced` and `short` seeds.

CI runs each target for 60 seconds on every change and for 30 minutes weekly.

### QUIC interop

`composer interop:runner -- [--client=php|psr_http] [--servers=quic-go,quiche,ngtcp2] [--cases=<list>]` runs the pinned QUIC Interop Runner against pinned server images. By default it uses quic-go and every expected case (`Plan::expected()` in `tools/src/InteropRunner`). It fails unless each expected case passes against each server, and names each case that did not.

- It needs Docker with the compose plugin, Python 3, and tshark 4.5 or newer.
- It builds the client image `psr-components-interop:local` from `tools/interop-runner/`. It checks out the Runner, with a Python virtual environment, into `build/interop-runner`.
- The logs of each case are in `build/interop-runner/logs/<server>_psr-components/<case>/`. Each run replaces the logs of the run before.
- `--client=psr_http` builds `psr-components-interop-ext:local` instead. There the extension is built with `--enable-psr-http-interop`, which writes the TLS key log the Runner needs. It runs only the `http3` case: any other `--cases` is a usage error. Its logs are in `build/interop-runner/logs/<server>_psr-components-ext/http3/`.

### Vendored ngtcp2

Both commands need `gh`.

- `php tools/bin/ngtcp2 update <version> [<sha256>]` downloads that release and replaces `extensions/http/vendor/ngtcp2` with the files the extension compiles. It writes `VERSION` (the version and the SHA-256 of the tarball) and `SOURCES`. Never edit the vendored files by hand. It exits 1 before it extracts when `<sha256>` differs from the hash of the tarball, or when the version is the vendored one and the hash differs from the one in `VERSION`. It refuses a release tree with symbolic links.
- `php tools/bin/ngtcp2 check` exits 1 for a newer release, or for an advisory whose fix is newer than the vendored version or has no fixed version it can read. It exits 2 when it cannot read the releases or the advisories in full. CI runs it weekly.

### The `psr_http` extension

Build it:

```sh
cd extensions/http && mise exec -- phpize && ./configure --with-php-config="$(mise exec -- which php-config)" && make -j8
```

On macOS, prefix `./configure` with `PKG_CONFIG_PATH="$(brew --prefix openssl@3)/lib/pkgconfig"`, or with the OpenSSL that `php -i` names: the module must link the libssl that PHP links.

Then `make test` runs the phpt tests. From the root, this command runs the whole suite with the extension loaded, and the QUIC conformance tests then run each case on both transports:

```sh
mise exec -- php -d extension=$PWD/extensions/http/modules/psr_http.so -d memory_limit=1G -d openssl.cafile= -d openssl.capath= vendor/bin/pest
```

- `composer check` does not build or load the extension. CI's `Extension` jobs build it with `.github/actions/build-extension`, which fails when the module and PHP link different libssl copies. They run the phpt tests and the whole suite on Linux and macOS, PHP 8.5 and 8.6, and NTS and ZTS.
- The macOS rows are the workflow `extension-macos.yml`. It runs on a push to `main` and on manual dispatch, not on pull requests. Before you merge a change to the extension, run `gh workflow run extension-macos.yml --ref <branch>` and read the result.
- LeakSanitizer reports nothing after a PHP Fiber has run, so Pest cannot find the extension's leaks. `extensions/http/tests/013-lifetime-leaks.phpt` finds them: it drives connections from a process without Fibers against the QUIC test server in another process. It skips without the root `vendor/`.

The sanitizer row runs on Linux only. Run it locally in Docker, on `php:8.5-cli` with `libssl-dev` installed, as `tools/bench/Dockerfile` does:

1. Build with `CFLAGS="-g -O1 -fno-omit-frame-pointer -fsanitize=address,undefined -fno-sanitize-recover=undefined"`.
2. Write this wrapper, which puts only PHP under the sanitizers and not the tools of make:

   ```sh
   #!/bin/sh
   LD_PRELOAD=$(gcc -print-file-name=libasan.so) USE_ZEND_ALLOC=0 ZEND_DONT_UNLOAD_MODULES=1 ASAN_OPTIONS=detect_leaks=1:abort_on_error=1 UBSAN_OPTIONS=print_stacktrace=1:halt_on_error=1 exec php "$@"
   ```

3. Run `make test` with `TEST_PHP_ARGS="-p <wrapper>"`.
4. Run Pest with the same variables and `detect_leaks=0`.

### Benchmarks

Run a benchmark with nothing else competing for CPU or disk: no other build, test run, PHP process, or container. First stop the PHP processes and containers that are not part of the run.

- `composer bench` runs phpbench on each package and its competitors, then compares (`tools/bin/bench compare`). It fails when the `psr-components` variant takes more than 1.10x the time of the fastest competitor that `tools/bin/bench` lists in `GATES`, on any subject not in `REPORTED_ONLY`. It also fails when a gated subject has no `psr-components` result or no competitor result. It reports the `REPORTED_ONLY` subjects and the other psr-components variants (resilient, lazy, nested, plans) without gating.
  - The subject of 1,000 TCP connections does not run on macOS. The comparison leaves out a subject that did not run, so only Linux gates it. Except on macOS, the comparison fails when the report has other `TcpBench` subjects and not that one.
  - On Linux, the dns lookup benchmarks pin their process to one CPU with `taskset`, and fail when they cannot.
  - The HTTP/3 subjects run only where `caddy` is on `PATH` and libcurl has HTTP/3. They are gated when the `psr_http` extension is loaded, and reported otherwise. `--http3=gated|reported` overrides that. An explicit `--http3=gated` also fails when an HTTP/3 subject is missing or has no `psr-components` result.
- `composer bench:linux` runs the same in the image `psr-components-bench:local` and compares with `--http3=gated`. CI gates on it, so run it before you push a performance change.
  - [docs/benchmarks.md](docs/benchmarks.md) describes the image. [CONTRIBUTING.md](CONTRIBUTING.md#benchmarks) lists its ini directories and the ones this command uses.
  - To profile, run `php -d extension=excimer tools/bench/profile.php` in the image. It prints the wall time, the CPU time and where the CPU samples fall for each HTTP/3 subject. Add `-d opcache.enable_cli=1` to profile what the benchmarks run.
- `composer bench:linux:jit` runs the same with the tracing JIT (`phpbench.jit.json`). CI reports it without gating.

### PHP 8.6

`mise.toml` does not install PHP 8.6. Run the async tests on it in Docker, where `PollDriver` runs on the real `Io\Poll`:

```sh
docker run --rm -v "$PWD":/app -w /app php:8.6-cli php vendor/bin/pest packages/async/tests --teamcity
```

- The image has no `mbstring`, which the default printer of Pest needs, hence `--teamcity`.
- The image has no `pcntl`, so the fork and signal tests skip. CI's PHP 8.6 row runs them.
- For the dns tests, use `packages/dns/tests`. To run both directories together, add `-d memory_limit=1G` after `php`.
- A `PhpUnitIntegrationTest` fails there, because the PHPUnit process it starts needs `mbstring`.
- On PHP 8.5, a stand-in over `stream_select()` (`packages/async/tests/Support/Poll`) takes the place of `Io\Poll`. Its `Context::$kqueue` makes it treat a regular file as kqueue does.
- The tests that forge ICMP messages and UDP checksums need root on Linux with ext-sockets, and skip elsewhere. This command runs them:

  ```sh
  docker run --rm -v "$PWD":/app -w /app php:8.6-cli sh -c 'docker-php-ext-install sockets && php vendor/bin/pest packages/async/tests/Net --teamcity --filter="forged ICMP|fails its checksum"'
  ```

## Layout

- `packages/<name>/` - `src/`, `tests/`, `composer.json`, `README.md`, optional `docs/*.md`, the generated `resources/boost/guidelines/core.blade.php` in a package with code, licences, and the workflow that closes pull requests on the split repository
- `packages/all/` - the `psr-components/all` metapackage: a manifest that requires every published package, a README, and the standard files
- `extensions/<dir>/` - a PHP extension package (`"type": "php-ext"`): `composer.json` named `psr-components/ext-<dir>`, `config.m4`, `php_psr_<dir>.h`, `README.md`, `tests/*.phpt`, licences and vendored libraries under `vendor/`; `extensions/http/` is `psr_http`
- `tools/` - repository tooling (`tools/src`, `tools/tests`, `tools/bin`, `tools/templates`)
- `docs/benchmarks.md` - the benchmark results
- `docs/superpowers/` - design specifications and plans, git-ignored

The root `composer.json` installs each package from a path repository, as a symlink in `vendor/`, and owns all dev tooling. A new package needs a `"psr-components/<name>": "@dev"` entry in the root `require-dev` and a testsuite in `phpunit.xml.dist`. The validator enforces both. A metapackage (`"type": "metapackage"`) has no code, autoload, or testsuite.

## Publishing a package

A package is published when `.github/workflows/split.yml` has a job for it. After every check passes on a push, CI's `split` job calls that workflow. Each of its jobs calls `.github/workflows/split-package.yml` with the name of one package and one key, so a runner holds only the key of the package it pushes. Never read a secret through a computed name (`secrets[...]`), because GitHub then gives the runner every secret.

Each split repository has its own write deploy key. The private half is the monorepo secret `SPLIT_KEY_<NAME>` (upper case, hyphens as underscores), which the job of the package passes as `key`.

To publish a new package:

1. Create the empty repository `psr-components/<name>` with issues and wiki off.
2. Generate an ed25519 key pair.
3. Add the public key to that repository as a deploy key with write access.
4. Store the private key as the secret.
5. Add the job to `split.yml`.
6. Add the package to `packages/all/composer.json`. The validator requires `all` to list exactly the packages that have a split job.
7. Submit the repository to Packagist.
8. Set the repository's description to the `description` in the package's `composer.json`, and its topics to the `keywords` plus `php`.
9. Protect `main` as the other package repositories do, and add the `Immutable tags` ruleset.

The `Immutable tags` ruleset blocks the update and the deletion of every tag. The organization attaches its `GitHub recommended` security configuration to each new repository.

Tag a release only after every package in it is on Packagist.

An extension in `extensions/<dir>/` is published the same way, with these differences:

- Its split job is named `ext-<dir>` and passes `path: extensions/<dir>`. The split repository is `psr-components/ext-<dir>`.
- The key secret is `SPLIT_KEY_EXT_<DIR>`.
- `packages/all` does not require it, because PIE installs an extension. The validator ignores `ext-*` jobs when it checks `all`.

## Rules every package follows

- PHP `^8.5`. Licence `["MIT", "Apache-2.0"]`, with `LICENSE-MIT` and `LICENSE-APACHE` identical to the root copies.
- Runtime `require` keys are only `php`, `ext-*`, `psr/*` and sibling `psr-components/*`.
- Public signatures use PSR interfaces, never the classes of another package. The one exception is the interfaces of dns (`ResolverInterface`, `RecordInterface`, `ResolverExceptionInterface` and `NameNotFoundExceptionInterface`): dns and its siblings may use them in signatures, as `Client`'s `resolver` does.
- One PSR-4 root per package under `PsrComponents\\`. No two packages share one.
- Lockstep versions: every `composer.json` has `"extra": {"branch-alias": {"dev-main": "0.11.x-dev"}}`, sibling constraints are `^0.11`, and `packages/all` requires its packages at `~0.11.0`. A release bumps all three in every manifest. `VERSIONING.md` defines what a release may change. `SECURITY.md` is the vulnerability policy.
- Only the latest major of each `psr/*` package.
- README `##` sections are Installation, Quickstart (required with `src/`), Usage (optional), Testing (required with `src/Testing`, optional otherwise) and Errors (required with `src/Exceptions`, absent otherwise), in that order, with no others. The Errors table has exactly the columns Exception | Thrown when and names every class in `src/Exceptions`. The validator enforces both. Put in-depth topics in `packages/<name>/docs/*.md`.
- `declare(strict_types=1)`, `final` classes, `#[\\Override]` on implemented methods, and native types on everything public. No code comments. PHPDoc only for types that native syntax cannot express.
- Exceptions are precise per package, carry typed `readonly` context, and say what to do next. No Result types.
- Fakes live in the package under `Testing` and run the same conformance tests as the real classes. Fake assertions throw `AssertionError` subclasses, which PHPUnit reports as failures, and count as assertions when PHPUnit is loaded.
- Default branch `main`. Release tags have no `v` prefix. All packages release together with one version.

An extension in `extensions/<dir>/` follows the licence, lockstep version and no-comment rules. The rules about `src/`, PSR-4, the README section list, the root `require-dev` entry and the testsuite do not apply. Its own rules:

- `"type": "php-ext"`, with `php-ext.extension-name` `psr_<dir>`.
- `require` only `php` and `ext-*`, and no `autoload`.
- `config.m4`, a README with an `## Installation` section, at least one `tests/*.phpt`, and a `VERSION` file in every directory under `vendor/`.
- `php_psr_<dir>.h` defines `PHP_PSR_<DIR>_VERSION` as the root's `extra.branch-alias.dev-main`, so a release bumps it too.
- Never patch a vendored library. A fix lands upstream and arrives with the next release, through `tools/bin/ngtcp2 update` for ngtcp2.

## Documentation

These rules apply to every Markdown file a developer reads, this file included.

- Each word must help the reader. Remove the rest.
- Write what the reader must know or do. Leave out history, rationale, internals and measurements, or link to them.
- State each fact once. Link to it from other places.
- Use one term for one thing in every file.
- Where it fits, write Simplified Technical English (ASD-STE100): active voice, simple tenses, one instruction in each sentence, at most 20 words in an instruction and 25 in a description, and at most three nouns in a row.
- `CHANGELOG.md` follows Keep a Changelog. `Unreleased` is the difference from the last release, with one sentence for each change: no history of the work, no benchmark numbers and no entry for a package without changes.
