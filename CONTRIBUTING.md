# Contributing

## Where changes go

Send every change to this monorepo. Each directory in `packages/` is published to a read-only repository, `github.com/psr-components/<name>`. A pull request opened there is closed automatically.

## Getting set up

```bash
mise trust && mise install
composer install
composer check
```

`mise.toml` pins PHP 8.5, the oldest version the suite supports, and Vale, the prose linter.

`composer check` runs everything CI runs:

- `composer validate` and `composer normalize` on every manifest
- the monorepo validator
- the documentation checks
- PHPStan, Psalm, Rector and php-cs-fixer
- the tests

`composer test:coverage` needs pcov or Xdebug and requires 100% line coverage. It writes a Clover report to `build/coverage/clover.xml`, which CI checks with Coverlint.

After you change a README, a docs file or a public signature, run `composer docs:llms`. Commit the files it regenerates: `llms.txt`, `llms-full.txt` and each package's Laravel Boost guidelines (`resources/boost/guidelines/core.blade.php`). `composer check` fails until you do.

The documentation checks (Vale, links and PHP examples) cover the root Markdown files, `docs/*.md`, every package README and `packages/*/docs/*.md`. `composer check` skips external URLs, which CI checks weekly. To check them yourself, run `php tools/bin/docs links --external`.

## Benchmarks

`composer bench` runs the phpbench suite in `benchmarks/` against each package's competitors on the same machine. It then compares each implementation's fastest iteration. `GATES` in `tools/bin/bench` lists the competitors for each benchmark namespace.

The comparison fails when:

- the `psr-components` variant takes more than 1.10 times the fastest competitor's time on a gated benchmark
- a gated benchmark has no psr-components result, or no result from any of its competitors

The comparison reports, and does not gate:

- other variants, such as `psr-components-resilient`, `psr-components-lazy` or `psr-components-plans`
- the benchmarks that `REPORTED_ONLY` in `tools/bin/bench` names, each with its reason

A report with no benchmarks in a gated namespace gates nothing and says so.

If a change trips the limit, profile and fix the slow path. Do not raise the limit or add to `REPORTED_ONLY`.

CI gates every pull request on `composer bench:linux`, which runs the suite in the benchmark image that [docs/benchmarks.md](docs/benchmarks.md) describes. macOS timings can differ from the image's by more than the limit. Run `composer bench:linux` before you push a change that could affect performance.

The image has four ini directories in `/usr/local/etc/php/`. To run PHP with another one, set `PHP_INI_SCAN_DIR`.

| Directory               | Leaves out                 |
| ----------------------- | -------------------------- |
| `conf.d`, the default   | nothing                    |
| `php-path.d`            | `psr_http`                 |
| `no-sockets.d`          | ext-sockets                |
| `php-path-no-sockets.d` | `psr_http` and ext-sockets |

`composer bench:linux` gates on `conf.d`. It then runs `Http3Bench` with `php-path.d`, on the PHP transport, and reports it without gating.

`composer bench:linux:jit` runs the same suite with the tracing JIT (`phpbench.jit.json`). CI reports it on every change and does not fail on it.

## Rules the validator enforces

`composer monorepo:validate` fails when a package breaks one of the suite's packaging rules:

- its name
- the dual licence and identical licence files
- the PHP 8.5 floor
- runtime dependencies limited to `php`, `ext-*`, `psr/*` and sibling packages
- one PSR-4 namespace under `PsrComponents\`
- the shared version
- registration in the root `composer.json` and `phpunit.xml.dist`

A package with `"type": "metapackage"`, such as `psr-components/all`, holds no code: it has no `autoload`, `src/` or testsuite. It must require exactly the packages that have a split job in `.github/workflows/split.yml`. When you publish a new package, add it to `packages/all/composer.json` in the same change.

The validator also checks each package README:

- Its level-2 sections are Installation, Quickstart, Usage, Testing and Errors, in that order, and no others.
- Quickstart is required in every package with code.
- Usage is optional.
- Testing is required when the package has `src/Testing/` and optional otherwise.
- Errors is required when the package has `src/Exceptions/` and not allowed otherwise.
- The table in Errors has exactly the columns Exception and Thrown when, and names every class in `src/Exceptions/` by its short name.

Put a topic too long for the README in `packages/<name>/docs/`. The split repository publishes that directory with the package, and `llms-full.txt` includes it.

## Releases

[VERSIONING.md](VERSIONING.md) says what each kind of release may change. Open a `release/X.Y.Z` pull request that makes these changes:

1. In `CHANGELOG.md`, move the `Unreleased` section under the new version. At the end of the file, add the version's compare link and point `Unreleased` at the comparison from the new tag to `main`.
2. For a new minor or major version, set the three values that `composer monorepo:validate` checks:
   - `extra.branch-alias.dev-main` to `X.Y.x-dev` in the root and every package manifest
   - sibling constraints to `^X.Y`
   - the constraints in `packages/all/composer.json` to `~X.Y.0`
3. For a major version, add the upgrade notes to `UPGRADE.md`.

After the pull request merges:

1. Make sure every package in the release is on Packagist. Without one of them, `psr-components/all` can't be installed at that version.
2. Tag the merged commit on `origin/main` with an annotated tag with no `v` prefix, such as `1.2.0`.

CI runs every check on the tag. Once the checks pass, CI pushes the tag to every published package repository.
