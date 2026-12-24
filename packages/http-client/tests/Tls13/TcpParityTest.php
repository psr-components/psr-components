<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Http\Client\Internal\TlsContext;
use PsrComponents\Http\Client\Tests\Support\Certificates;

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
    'trust-store root strength' => 'CertificateValidator checks the key size and signature hash of the certificates the server sends, not of the roots it finds in the trust store',
];

/**
 * @param array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: PsrComponents\Http\Client\Tls, env: array<string, string>} $case
 * @return array{bool, string}
 */
function parityValidatorOutcome(array $case): array
{
    try {
        new CertificateValidator($case['tls'])->validate($case['chain'], $case['host']);

        return [true, 'accepted'];
    } catch (HandshakeFailure $failure) {
        return [false, $failure->getMessage()];
    }
}

/**
 * @param array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: PsrComponents\Http\Client\Tls, env: array<string, string>} $case
 * @return array{bool, string}
 */
function parityTcpOutcome(array $case): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => [
        'local_cert' => $case['chainFile'],
        'local_pk' => $case['keyFile'],
        'verify_peer' => false,
        'security_level' => 0,
    ]]));
    $name = $server === false ? false : stream_socket_get_name($server, false);

    if ($server === false || $name === false) {
        throw new RuntimeException('The parity test server did not start: ' . $message);
    }

    $options = TlsContext::options($case['tls'], trim($case['host'], '[]'));
    $client = stream_socket_client('tcp://' . $name, $code, $message, 5, STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $options]));
    $peer = stream_socket_accept($server, 5);

    if ($client === false || $peer === false) {
        throw new RuntimeException('The parity test client did not connect: ' . $message);
    }

    stream_set_blocking($client, false);
    stream_set_blocking($peer, false);
    $accepted = 0;
    $served = 0;
    $reason = '';

    for ($attempt = 0; $attempt < 5_000 && $accepted === 0; ++$attempt) {
        [$accepted, $warning] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($client, true, (int) $options['crypto_method']));
        $reason = $warning ?? $reason;

        if ($served === 0) {
            [$served] = Quietly::run(static fn(): bool|int => stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER));
        }

        usleep(100);
    }

    fclose($client);
    fclose($peer);
    fclose($server);
    OpenSslErrors::drain();

    return [$accepted === true, $accepted === true ? 'accepted' : $reason];
}

function parityTcpAcceptsWeakKeys(): bool
{
    static $accepts = null;

    if ($accepts === null) {
        $case = Certificates::validation()['1024-bit RSA leaf'];
        [$accepts] = Certificates::withEnvironment($case['env'], static fn(): array => parityTcpOutcome($case));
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
    [[$quic, $quicReason], [$tcp, $tcpReason]] = Certificates::withEnvironment($case['env'], static fn(): array => [parityValidatorOutcome($case), parityTcpOutcome($case)]);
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
