# Contributing

Thanks for helping. A few things are different from a single-package repository.

## Where changes go

Everything is developed here, in the monorepo. Each directory in `packages/` is published to its own read-only repository (`github.com/psr-components/<name>`), and pull requests opened there are closed automatically with a pointer back here.

## Getting set up

```bash
mise trust && mise install
composer install
composer check
```

`mise.toml` pins PHP 8.5, the oldest version the suite supports, and Vale, the prose linter. `composer check` runs everything CI runs: `composer validate` and `composer normalize` on every manifest, the monorepo validator, the documentation checks, PHPStan, Psalm, Rector, php-cs-fixer and the tests. `composer test:coverage` needs pcov or Xdebug, requires 100% line coverage, and writes a Clover report to `build/coverage/clover.xml`, which CI checks with Coverlint.

`llms-full.txt` holds every package README, the package's `docs/*.md` files and an API reference generated from its `src/`, and each package with code ships Laravel Boost guidelines in `resources/boost/guidelines/core.blade.php`, generated from its README. After changing a README, a docs file or a public signature, run `composer docs:llms` and commit the regenerated `llms.txt`, `llms-full.txt` and guidelines; `composer check` fails until you do. The documentation checks (Vale, links and PHP examples) cover the root Markdown files, `docs/*.md`, every package README and `packages/*/docs/*.md`. The weekly Links workflow checks external URLs, which `composer check` skips so it never depends on the network; run it locally with `php tools/bin/docs links --external`.

## Benchmarks

`composer bench` runs the phpbench suite in `benchmarks/` against each package's competitors on the same machine, then compares each implementation's fastest iteration, which noise on a shared runner can only slow down. `GATES` in `tools/bin/bench` lists the competitors for each benchmark namespace: nyholm/psr7 and guzzlehttp/psr7 for http-message and http-factory, symfony/cache for cache and simple-cache, symfony/event-dispatcher for event-dispatcher, monolog for log, relay/relay and laminas-stratigility for http-handlers, symfony/http-client and Guzzle over a local keep-alive server for http-client, symfony/web-link and fig/link-util for link, symfony/clock for clock, and symfony/dependency-injection, php-di/php-di (compiled and not), illuminate/container and league/container for container. It fails when psr-components takes more than 1.10 times the fastest competitor's time on any benchmark in those namespaces. Only the `psr-components` variant is gated; other variants, such as `psr-components-resilient`, `psr-components-lazy` or `psr-components-plans`, are reported. A gated benchmark that lacks a psr-components result, or a result from every one of its competitors, fails too, so a benchmark can't leave the gate unnoticed. A report with no benchmarks in a gated namespace gates nothing and says so. Some benchmarks are reported, not gated, and `tools/bin/bench` names each in `REPORTED_ONLY` with its reason: an APCu read of an item with an expiry (`ApcuBench::benchApcuHitTtl`), because `ApcuPool` keeps the exact expiry in each record and checks it on the pool's clock, where symfony/cache stores the bare value and leaves expiry to APCu; opening a file through the factory (`FactoryBench::benchCreateStreamFromFile`), because `HttpFactory` checks the path with one `stat()` call to refuse a directory, where nyholm/psr7 opens it and fails on the first read; building links (`BuildBench::benchBuild`), because symfony/web-link and fig/link-util validate nothing, so the benchmark includes the cost of validation; building the container's graph (`ContainerBench::benchBuildGraph`), because Symfony and PHP-DI compile one container class for the whole app, until the plans close that gap; opening a request scope and building a scoped service in it (`ContainerBench::benchRequestScope`), because Symfony and PHP-DI build a non-shared service on each call with no scope, where psr-components opens a scope and keeps the service for its lifetime; a GET on a new connection (`ClientBench::benchSmallGetNewConnection`), because opening a connection each revolution is reported until its spread across CI's runners is known; the `FakeClock` benchmarks, because test doubles' speed matters only in tests; and `SystemClock::sleep(0)` (`ClockBench::benchSleepZero`), because both clocks return in about 27 ns, too close to the timer's resolution for a stable ratio. CI runs it on every pull request; comparing against competitors on the same runner cancels out the runner's own speed. If a change trips the limit, profile and fix the slow path rather than raising the limit or adding to `REPORTED_ONLY`.

CI gates on `composer bench:linux`, which runs the suite in a pinned `php:8.5-cli` Docker image with OPcache on, the JIT off, and APCu, `psr_http` and ext-sockets enabled, so CI and your machine measure the same build. The image has two more ini directories, `no-sockets.d`, which leaves ext-sockets out, and `php-path-no-sockets.d`, which leaves out both `psr_http` and ext-sockets, and `composer bench:linux` uses neither. macOS timings can differ from it by more than the limit, so run `composer bench:linux` before pushing a change that could affect performance. `composer bench:linux:jit` runs the same suite with the tracing JIT (`phpbench.jit.json`); CI reports it on every change without failing on it.

## Rules the validator enforces

`composer monorepo:validate` fails when a package breaks the suite's packaging rules: its name, the dual licence and identical licence files, the PHP 8.5 floor, runtime dependencies limited to `php`, `ext-*`, `psr/*` and sibling packages, one PSR-4 namespace under `PsrComponents\`, the shared version, and registration in the root `composer.json` and `phpunit.xml.dist`.

A package with `"type": "metapackage"`, such as `psr-components/all`, holds no code: it has no `autoload`, `src/` or testsuite, and must require exactly the packages published through the `split` matrix in `.github/workflows/ci.yml`. When you publish a new package, add it to `packages/all/composer.json` in the same change.

It also checks each package README. Its level-2 sections are Installation, Quickstart, Usage, Testing and Errors, in that order, and no others. Quickstart is required in every package with code, Usage is optional, Testing is required when the package has `src/Testing/` and optional otherwise, and Errors is required when it has `src/Exceptions/` and not allowed otherwise. The Errors section's table has exactly the columns Exception and Thrown when, and names every class in `src/Exceptions/` by its short name. A topic too long for the README goes in `packages/<name>/docs/`, which the split repository publishes with the package and `llms-full.txt` includes.

## Releases

All packages release together with one version number; [VERSIONING.md](VERSIONING.md) says what each kind of release may change. A release goes through a `release/X.Y.Z` pull request that:

- moves the `Unreleased` section of `CHANGELOG.md` under the new version, listing packages without changes, and adds the version's compare link at the end of the file, pointing `Unreleased` at the comparison from the new tag to `main`;
- for a new minor or major version, sets `extra.branch-alias.dev-main` to `X.Y.x-dev` in the root and every package manifest, sibling constraints to `^X.Y`, and the constraints in `packages/all/composer.json` to `~X.Y.0` (`composer monorepo:validate` checks all three);
- for a major version, adds the upgrade notes to `UPGRADE.md`.

After it merges, tag the merged commit on `origin/main` with an annotated tag with no `v` prefix (`1.2.0`). CI runs every check on the tag and, once they pass, pushes it to every published package repository. Tag only once every package in the release is on Packagist, or `psr-components/all` can't be installed at that version.
