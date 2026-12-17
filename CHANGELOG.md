# Changelog

All notable changes to psr-components are recorded here. Every package shares one version number. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

## 0.1.0 - 2026-12-17

### Added

- `psr-components/clock`: `SystemClock`, the `SleepingClock` interface, and `FakeClock` with `advance()`, `set()`, recorded sleeps and the `assertSlept()`, `assertNotSlept()` and `assertNeverSlept()` assertions. Exceptions: `InvalidDuration`, `InvalidTime`, `InvalidTimezone` and `InvalidExpectation`.
