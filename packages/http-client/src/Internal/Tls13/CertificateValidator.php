<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use OpenSSLCertificate;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final readonly class CertificateValidator
{
    private const string ANCHOR = <<<'PEM'
        -----BEGIN CERTIFICATE-----
        MIIBmDCCAT6gAwIBAgIBATAKBggqhkjOPQQDAjBCMUAwPgYDVQQDDDdwc3ItY29t
        cG9uZW50cyBwbGFjZWhvbGRlciBhbmNob3Igd2l0aG91dCBhIHByaXZhdGUga2V5
        MCAXDTI2MTIyMTAzMTg0NFoYDzIxMjYxMTI3MDMxODQ0WjBCMUAwPgYDVQQDDDdw
        c3ItY29tcG9uZW50cyBwbGFjZWhvbGRlciBhbmNob3Igd2l0aG91dCBhIHByaXZh
        dGUga2V5MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEPV0FX49C4UjuqnYGUAPx
        g7qadrofUUAzEgKwWiuFZQYtx64mOWelRT9SlREMZ/KyKxAwbxigEkBk/GZXegvK
        fKMjMCEwDwYDVR0TAQH/BAUwAwEB/zAOBgNVHQ8BAf8EBAMCAgQwCgYIKoZIzj0E
        AwIDSAAwRQIgRnboZ8aUOtYMoIbmSxdcvRii5VMnLtp/YrQWxruKnQoCIQDHkeOR
        p1kRNIia+QVF5de9bVqTuLGdb1OKRuN8ZftRHA==
        -----END CERTIFICATE-----
        PEM;

    private const string SUBJECT_ALT_NAME = "\x06\x03\x55\x1d\x11";

    private const int MINIMUM_RSA_BITS = 2048;

    public function __construct(private Tls $tls) {}

    /** @param list<string> $chainDer */
    public function validate(array $chainDer, string $host): void
    {
        if (!$this->tls->verify) {
            return;
        }

        $store = TrustStore::for($this->tls) ?? throw new HandshakeFailure(Alert::UnknownCa, 'there are no trusted certificate authorities to check the server certificate against: this system has no CA bundle that OpenSSL can find. Pass new Tls(caFile: …) with the path of a PEM file of trusted certificates');
        $certificates = array_map(self::certificate(...), $chainDer);
        $leaf = $certificates[0] ?? throw new HandshakeFailure(Alert::BadCertificate, 'the server sent no certificate');

        self::checkKey($leaf);
        self::checkChain($leaf, $chainDer, $store);
        self::checkHost($chainDer[0], $host);
    }

    private static function certificate(string $der): OpenSSLCertificate
    {
        $pem = self::pem($der);
        [$certificate] = Quietly::run(static fn(): false|OpenSSLCertificate => openssl_x509_read($pem));
        $exported = $certificate !== false && openssl_x509_export($certificate, $roundTrip) && $roundTrip === $pem;
        self::drainErrors();

        if ($certificate === false || !$exported) {
            throw new HandshakeFailure(Alert::BadCertificate, 'the server sent a certificate that is not a DER-encoded X.509 certificate, or one with bytes after it');
        }

        return $certificate;
    }

    private static function checkKey(OpenSSLCertificate $leaf): void
    {
        $key = openssl_pkey_get_public($leaf);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        self::drainErrors();

        $bits = $details !== false && $details['type'] === OPENSSL_KEYTYPE_RSA && \is_int($details['bits']) ? $details['bits'] : self::MINIMUM_RSA_BITS;

        if ($bits < self::MINIMUM_RSA_BITS) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate has a %d-bit RSA key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $bits, self::MINIMUM_RSA_BITS));
        }
    }

    /**
     * @param list<string> $chainDer
     * @param array{files: list<string>, dirs: list<string>} $store
     */
    private static function checkChain(OpenSSLCertificate $leaf, array $chainDer, array $store): void
    {
        $untrusted = self::created(tempnam(sys_get_temp_dir(), 'psr-tls13-'), 'a temporary file in ' . sys_get_temp_dir());
        $directory = $untrusted . '.trust';
        $anchor = $directory . '/anchor.pem';

        try {
            chmod($untrusted, 0o600);
            file_put_contents($untrusted, implode('', array_map(self::pem(...), $chainDer)));
            self::created(Quietly::run(static fn(): false|string => mkdir($directory, 0o700) ? $directory : false)[0], 'the temporary directory ' . $directory);
            file_put_contents($anchor, self::ANCHOR);
            self::drainErrors();
            [$verified, $warning] = Quietly::run(static fn(): bool|int => openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, [...$store['files'], $anchor, ...$store['dirs'], $directory], $untrusted));
            $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...self::errors()];
        } finally {
            unlink($untrusted);
            if (is_file($anchor)) {
                unlink($anchor);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        if ($verified !== true) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate chain did not verify against the trusted certificate authorities (%s). Check that the certificate is current and issued for TLS servers, that the server sends its intermediate certificates, and that its root is trusted, or pass new Tls(caFile: …)', $reasons === [] ? 'OpenSSL gave no reason' : implode('; ', $reasons)));
        }
    }

    private static function created(false|string $path, string $what): string
    {
        return $path === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not create %s to check the server certificate chain. Make the temporary directory writable', $what)) : $path;
    }

    private static function checkHost(string $leafDer, string $host): void
    {
        $names = self::subjectAltNames($leafDer);
        $address = inet_pton(trim($host, '[]'));
        $expected = strtolower($host);

        foreach ($names as [$tag, $value]) {
            if ($address !== false ? $tag === 0x87 && $value === $address : $tag === 0x82 && self::dnsMatches(strtolower($value), $expected)) {
                return;
            }
        }

        $listed = array_map(static fn(array $name): string => $name[0] === 0x82 ? 'DNS:' . $name[1] : 'IP:' . self::address($name[1]), $names);

        throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate is not valid for %s; it lists %s. Connect with a host name or IP address the certificate lists', $host, $listed === [] ? 'no subjectAltName entries' : implode(', ', $listed)));
    }

    private static function dnsMatches(string $name, string $host): bool
    {
        $pattern = \strlen($name) > 1 && str_ends_with($name, '.') ? substr($name, 0, -1) : $name;

        if ($pattern === $host) {
            return true;
        }

        $dot = strpos($host, '.');

        return str_starts_with($pattern, '*.') && substr_count($pattern, '.') >= 2 && $dot !== false && $dot > 0 && substr($pattern, 1) === substr($host, $dot);
    }

    /** @return list<array{int, string}> */
    private static function subjectAltNames(string $der): array
    {
        [, $certificate] = self::element($der, 0);
        [, $tbs] = self::element($certificate, 0);
        $names = [];

        foreach (self::elements($tbs) as [$tag, $field]) {
            if ($tag !== 0xA3) {
                continue;
            }

            [, $extensions] = self::element($field, 0);

            foreach (self::elements($extensions) as [, $extension]) {
                $parts = self::elements($extension);

                if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
                    [, $value] = $parts[\count($parts) - 1];
                    [, $generalNames] = self::element($value, 0);
                    $names = [...$names, ...array_filter(self::elements($generalNames), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87)];
                }
            }
        }

        return $names;
    }

    private static function address(string $bytes): string
    {
        $text = inet_ntop($bytes);

        return $text === false ? bin2hex($bytes) : $text;
    }

    /** @return list<array{int, string}> */
    private static function elements(string $der): array
    {
        $elements = [];

        for ($offset = 0; $offset < \strlen($der); $offset = $next) {
            [$tag, $content, $next] = self::element($der, $offset);
            $elements[] = [$tag, $content];
        }

        return $elements;
    }

    /** @return array{int, string, int} */
    private static function element(string $der, int $offset): array
    {
        $length = \ord(substr($der, $offset + 1, 1)[0]);
        $start = $offset + 2;

        if ($length > 0x80) {
            $size = $length & 0x7F;
            $length = (int) hexdec(bin2hex(substr($der, $start, $size)));
            $start += $size;
        }

        return [\ord(substr($der, $offset, 1)[0]), substr($der, $start, $length), $start + $length];
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    /** @return list<string> */
    private static function errors(): array
    {
        $errors = [];

        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return $errors;
    }

    private static function drainErrors(): void
    {
        while (openssl_error_string() !== false) {
        }
    }
}
