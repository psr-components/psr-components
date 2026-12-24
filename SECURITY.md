# Security policy

## Reporting a vulnerability

Report vulnerabilities privately through GitHub: open [a private security advisory](https://github.com/psr-components/psr-components/security/advisories/new) on the monorepo. Don't open a public issue or pull request, and don't report through a package repository, since those are read-only copies.

Include the package and version, what an attacker controls, what they can achieve, and the smallest code that shows it. A failing test is ideal.

We'll confirm we've received the report, work on a fix with you in the private advisory, agree on a disclosure date, and credit you in the advisory unless you'd rather not be named.

## Scope

Every package in `packages/` is in scope, and so is the `psr_http` extension in `extensions/http`, including the copy of ngtcp2 it bundles. Report a vulnerability in ngtcp2 itself both to [the ngtcp2 project](https://github.com/ngtcp2/ngtcp2/blob/main/SECURITY.md) and to us, so that a fixed extension follows the fixed ngtcp2. A weekly CI job checks for ngtcp2 releases and for advisories that affect the bundled version.

The HTTP/3 code (the TLS 1.3 handshake, certificate validation, QUIC, HTTP/3 and the `psr_http` extension) had an internal security review before 1.0. Every finding was fixed or is listed under [Limits of this version](packages/http-client/docs/http3.md#limits-of-this-version). No third party has audited it.

## Supported versions

Security fixes go into the latest release. See [VERSIONING.md](VERSIONING.md) for what each release promises.
