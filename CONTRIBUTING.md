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

`mise.toml` pins PHP 8.5, the oldest version the suite supports, and Vale, the prose linter. `composer check` runs everything CI runs: `composer validate` and `composer normalize` on every manifest, the monorepo validator, the documentation checks, PHPStan, Psalm, Rector, php-cs-fixer and the tests. `composer test:coverage` needs pcov or Xdebug and requires 100% line coverage.

After changing a README, run `composer docs:llms` and commit the regenerated `llms.txt` and `llms-full.txt`; `composer check` fails until you do. The weekly Links workflow checks external URLs, which `composer check` skips so it never depends on the network; run it locally with `php tools/bin/docs links --external`.

## Benchmarks

`composer bench` runs the phpbench suite in `benchmarks/` against nyholm/psr7 and guzzlehttp/psr7 on the same machine, then compares each implementation's fastest iteration, which noise on a shared runner can only slow down. It fails when psr-components takes more than 1.10 times nyholm's time on any benchmark that has a nyholm result, or more than 1.10 times symfony/cache's time on any cache or simple-cache benchmark. A cache or simple-cache benchmark that lacks a psr-components or a symfony/cache result fails too, so a benchmark can't leave the gate unnoticed. A report with no cache or simple-cache benchmarks at all, such as one from a run filtered with phpbench's `--filter`, skips the symfony/cache gate and says so, but the nyholm gate still needs at least one http-message benchmark, so a filtered run must keep one. Two benchmarks are reported, not gated, and `tools/bin/bench` names them in `REPORTED_ONLY`: an APCu read of an item with an expiry (`ApcuBench::benchApcuHitTtl`), because `ApcuPool` keeps the exact expiry in each record and checks it on the pool's clock, where symfony/cache stores the bare value and leaves expiry to APCu, and opening a file through the factory (`FactoryBench::benchCreateStreamFromFile`), because `HttpFactory` checks the path with one `stat()` call to refuse a directory, where nyholm/psr7 opens it and fails on the first read. The log benchmarks compare against monolog, the event-dispatcher benchmarks against symfony/event-dispatcher, the http-client benchmarks against Guzzle and symfony/http-client over a local keep-alive server, the http-handlers benchmarks against relay/relay and laminas-stratigility, the link benchmarks against symfony/web-link and fig/link-util, the container benchmarks against symfony/dependency-injection, php-di/php-di, illuminate/container and league/container, and the clock benchmarks against symfony/clock; all seven are reported, not gated. CI runs it on every pull request; comparing against nyholm and symfony/cache on the same runner cancels out the runner's own speed. If a change trips the limit, profile and fix the slow path rather than raising the limit or adding to `REPORTED_ONLY`.

CI gates on `composer bench:linux`, which runs the suite in a pinned `php:8.5-cli` Docker image with OPcache on and the JIT off, so CI and your machine measure the same build. macOS timings can differ from it by more than the limit, so run `composer bench:linux` before pushing a change that could affect performance. `composer bench:linux:jit` runs the same suite with the tracing JIT (`phpbench.jit.json`); CI reports it on every change without failing on it.

## Rules the validator enforces

`composer monorepo:validate` fails when a package breaks the suite's packaging rules: its name, the dual licence and identical licence files, the PHP 8.5 floor, runtime dependencies limited to `php`, `ext-*`, `psr/*` and sibling packages, one PSR-4 namespace under `PsrComponents\`, the shared version, and registration in the root `composer.json` and `phpunit.xml.dist`.

A package with `"type": "metapackage"`, such as `psr-components/all`, holds no code: it has no `autoload`, `src/` or testsuite, and must require exactly the packages published through the `split` matrix in `.github/workflows/ci.yml`. When you publish a new package, add it to `packages/all/composer.json` in the same change.

It also checks each package README. The level-2 sections must include, in order, Installation, Quickstart, Core concepts, Testing (when the package has `src/Testing/`), Errors (when it has `src/Exceptions/`) and Next steps, and the Errors section's table has the columns Exception, Extends, Thrown when and Context, with each PSR exception interface under Extends and each property written as `Class::$property`. The README must name every public class, interface, method, constant and property outside `Internal` namespaces, so nothing reaches users undocumented. When two classes in a package share a short name, the README names each by its namespace within the package, such as `Testing\InvalidTime`.

## Releases

All packages release together with one version number; [VERSIONING.md](VERSIONING.md) says what each kind of release may change. A release goes through a `release/X.Y.Z` pull request that:

- moves the `Unreleased` section of `CHANGELOG.md` under the new version, listing packages without changes, and adds the version's compare link at the end of the file, pointing `Unreleased` at the comparison from the new tag to `main`;
- for a new minor or major version, sets `extra.branch-alias.dev-main` to `X.Y.x-dev` in the root and every package manifest, sibling constraints to `^X.Y`, and the constraints in `packages/all/composer.json` to `~X.Y.0` (`composer monorepo:validate` checks all three);
- for a major version, adds the upgrade notes to `UPGRADE.md`.

After it merges, tag the merged commit on `origin/main` with an annotated tag with no `v` prefix (`1.2.0`). CI runs every check on the tag and, once they pass, pushes it to every published package repository. Tag only once every package in the release is on Packagist, or `psr-components/all` can't be installed at that version.
