<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tests\Support\Parity;

const TCP_PARITY_STRICTER = [
    'common name only',
    'wildcard on a two-label name',
    'partial wildcard',
    'IP host against a DNS name',
    'indefinite-length subjectAltName for its permitted name',
];

const TCP_PARITY_ACCEPTED_BY_BOTH = [
    'leaf from the root',
    'leaf from an intermediate',
    'intermediates out of order',
    'an extra unrelated certificate',
    'the root included',
    'wildcard leftmost',
    'uppercase host',
    'IPv4 host',
    'bracketed IPv6 host',
    'insecure',
    'caPath',
    'system trust from SSL_CERT_FILE',
    'system trust from SSL_CERT_DIR',
    'SHA-1 root included',
    'name-constrained leaf',
    'RSA-PSS SHA-256 leaf',
    'an expired unrelated extra certificate',
    '2048-bit RSA-PSS intermediate',
    'RSA-PSS SHA-224 leaf',
    'Ed25519 leaf',
];

const TCP_PARITY_REJECTED_BY_BOTH = [
    'expired intermediate',
    'RSA-PSS SHA-1 leaf',
    'RSA-PSS SHA-1 leaf with explicit parameters',
    'RSA-PSS MD5 leaf',
    'name constraint violated',
    'indefinite-length subjectAltName',
    'subjectAltName with trailing bytes',
    'subjectAltName with a truncated length',
    'subjectAltName longer than its extension',
    'RSA-RIPEMD160 leaf',
    'RSA-PSS leaf with SHA-1 named by sha1WithRSAEncryption',
    'RSA-PSS leaf with SHA-1 named by sha1WithRSA',
    'RSA-PSS leaf with MD5 named by md5WithRSAEncryption',
    'RSA-PSS RIPEMD-160 leaf',
];

const TCP_PARITY_WEAK_KEYS = [
    '1024-bit RSA leaf',
    '1024-bit intermediate',
    '1024-bit RSA-PSS intermediate',
    '512-bit RSA-PSS intermediate',
];

const TCP_PARITY_LAXER = [
    'RSA-PSS salt length' => 'SignatureVerifier accepts an RSA-PSS CertificateVerify whatever its salt length, because openssl_verify() cannot require one; the TCP path requires a salt as long as the hash',
    'trust-store certificate strength' => 'CertificateValidator checks the key size and signature hash of the certificates the server sends, not of any certificate, root or intermediate, that OpenSSL takes from the trust store',
    'chain depth above 9' => 'openssl_x509_checkpurpose() verifies a chain of up to 100 intermediates and takes no depth; the TCP path stops at ext-openssl\'s verify_depth of 9',
    'OpenSSL security level above 2' => 'CertificateValidator holds certificates to fixed floors (2048-bit RSA and DSA keys, 256-bit EC keys, no SHA-1 or MD5), because ext-openssl does not expose the security level in force; the TCP path follows the system\'s OpenSSL configuration',
];

function parityTcpAcceptsWeakKeys(): bool
{
    static $accepts = null;

    if ($accepts === null) {
        $case = Certificates::validation()['1024-bit RSA leaf'];
        [$accepts] = Certificates::withEnvironment($case['env'], static fn(): array => Parity::tcp($case));
    }

    return $accepts;
}

it('names only cases that exist', function (): void {
    expect(array_diff([...TCP_PARITY_STRICTER, ...TCP_PARITY_ACCEPTED_BY_BOTH, ...TCP_PARITY_REJECTED_BY_BOTH, ...TCP_PARITY_WEAK_KEYS], array_keys(Certificates::validation())))->toBe([]);
});

it('lists as laxer only divergences that no case exercises', function (): void {
    expect(array_intersect(array_keys(TCP_PARITY_LAXER), array_keys(Certificates::validation())))->toBe([]);
});

it('accepts a certificate over QUIC only when the TCP path accepts it', function (string $name): void {
    $case = Certificates::validation()[$name];
    [[$quic, $quicReason], [$tcp, $tcpReason]] = Certificates::withEnvironment($case['env'], static fn(): array => [Parity::validator($case), Parity::tcp($case)]);
    $explanation = sprintf('QUIC: %s; TCP: %s', $quicReason, $tcpReason);

    if (in_array($name, TCP_PARITY_WEAK_KEYS, true)) {
        expect(['quic' => $quic, 'tcp' => $tcp])->toBe(['quic' => false, 'tcp' => parityTcpAcceptsWeakKeys()], $explanation);
    } elseif (in_array($name, TCP_PARITY_STRICTER, true)) {
        expect(['quic' => $quic, 'tcp' => $tcp])->toBe(['quic' => false, 'tcp' => true], $explanation);
    } else {
        expect(['quic' => $quic, 'tcp' => $tcp])->toBe(['quic' => $tcp, 'tcp' => $tcp], $explanation);
    }

    if (in_array($name, TCP_PARITY_ACCEPTED_BY_BOTH, true)) {
        expect(['quic' => $quic, 'tcp' => $tcp])->toBe(['quic' => true, 'tcp' => true], $explanation);
    }

    if (in_array($name, TCP_PARITY_REJECTED_BY_BOTH, true)) {
        expect(['quic' => $quic, 'tcp' => $tcp])->toBe(['quic' => false, 'tcp' => false], $explanation);
    }
})->with(static fn(): array => array_combine(array_keys(Certificates::validation()), array_keys(Certificates::validation())));

it('has a case for every entry of TCP_PARITY_LAXER that a certificate can show', function (): void {
    expect(array_keys(Certificates::laxer()))->toBe(array_values(array_diff(array_keys(TCP_PARITY_LAXER), ['RSA-PSS salt length'])));
});

it('is laxer than TCP only in the ways TCP_PARITY_LAXER names', function (string $name): void {
    $case = Certificates::laxer()[$name];
    [[$quic, $quicReason], [$tcp, $tcpReason]] = $case['env'] === [] ? [Parity::validator($case), Parity::tcp($case)] : Parity::inChildProcess($case);

    if ($tcp && $name === 'trust-store certificate strength' && parityTcpAcceptsWeakKeys()) {
        $this->markTestSkipped('This OpenSSL accepts 1024-bit keys over TCP, so the paths do not differ here.');
    }

    if ($tcp && $name === 'OpenSSL security level above 2') {
        $this->markTestSkipped('This OpenSSL did not apply OPENSSL_CONF in the child process.');
    }

    expect(['quic' => $quic, 'tcp' => $tcp])->toBe(['quic' => true, 'tcp' => false], sprintf('QUIC: %s; TCP: %s', $quicReason, $tcpReason));
})->with(static fn(): array => array_combine(array_keys(Certificates::laxer()), array_keys(Certificates::laxer())));
