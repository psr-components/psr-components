# Security policy

## Reporting a vulnerability

Open [a private security advisory](https://github.com/psr-components/psr-components/security/advisories/new) on the monorepo. Don't open a public issue or pull request. A package repository is a read-only copy. A report opened there reaches us too, and we move it to the monorepo.

Include:

- the package and version
- what an attacker controls
- what the attacker can achieve
- the smallest code that shows it, ideally a failing test

We then:

1. confirm that we received the report
2. work on a fix with you in the private advisory
3. agree on a disclosure date with you
4. credit you in the advisory, unless you'd rather not be named

## Scope

In scope are every package in `packages/` and the `psr_http` extension in `extensions/http`, with the copy of ngtcp2 it bundles. Report a vulnerability in ngtcp2 itself to [the ngtcp2 project](https://github.com/ngtcp2/ngtcp2/blob/main/SECURITY.md) and to us. A weekly CI job checks for ngtcp2 releases and for advisories that affect the bundled version.

The HTTP/3 code (the TLS 1.3 handshake, certificate validation, QUIC, HTTP/3 and the `psr_http` extension) had an internal security review before 1.0. Every finding is fixed or listed under [Limits of this version](packages/http-client/docs/http3.md#limits-of-this-version). No third party has audited the code.

## Supported versions

Security fixes go into the latest release. [VERSIONING.md](VERSIONING.md) says what each release promises.
