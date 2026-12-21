<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class CertificateValidator
{
    private const string SUBJECT_ALT_NAME = "\x06\x03\x55\x1d\x11";

    private const array MINIMUM_BITS = [
        OPENSSL_KEYTYPE_RSA => [2048, 'RSA'],
        OPENSSL_KEYTYPE_DSA => [2048, 'DSA'],
        OPENSSL_KEYTYPE_EC => [256, 'EC'],
    ];

    private static ?OpenSSLCertificate $placeholder = null;

    public function __construct(private readonly Tls $tls) {}

    /** @param list<string> $chainDer */
    public function validate(array $chainDer, string $host): void
    {
        if (!$this->tls->verify) {
            return;
        }

        $store = TrustStore::for($this->tls) ?? throw new HandshakeFailure(Alert::UnknownCa, 'there are no trusted certificate authorities to check the server certificate against: this system has no CA bundle that OpenSSL can find. Pass new Tls(caFile: …) with the path of a PEM file of trusted certificates');
        $certificates = array_map(self::certificate(...), $chainDer);
        $leaf = $certificates[0] ?? throw new HandshakeFailure(Alert::BadCertificate, 'the server sent no certificate');
        $names = self::names($chainDer[0], $leaf);

        foreach ($certificates as $certificate) {
            self::checkStrength($certificate);
        }

        self::checkChain($leaf, $chainDer, $store);
        self::checkHost($names, $host);
    }

    /** @return list<array{int, string}> */
    public static function subjectAltNames(string $der): array
    {
        return self::names($der, self::certificate($der));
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

    private static function checkStrength(OpenSSLCertificate $certificate): void
    {
        [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
        $key = openssl_pkey_get_public($certificate);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $selfSigned = $key !== false && openssl_x509_verify($certificate, $key) === 1;
        self::drainErrors();

        $name = \is_array($parsed) && \is_string($parsed['name'] ?? null) ? $parsed['name'] : 'that has no name';
        $signature = \is_array($parsed) && \is_string($parsed['signatureTypeSN'] ?? null) ? $parsed['signatureTypeSN'] : null;
        $type = \is_array($details) && \is_int($details['type'] ?? null) ? $details['type'] : null;
        $bits = \is_array($details) && \is_int($details['bits'] ?? null) ? $details['bits'] : null;

        if ($signature === null || $type === null || $bits === null) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('could not read the key or the signature algorithm of the server certificate %s, so it cannot be trusted. Ask the server operator for a certificate with an RSA, EC or Ed25519 key', $name));
        }

        [$minimum, $algorithm] = self::MINIMUM_BITS[$type] ?? [0, ''];

        if ($bits < $minimum) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a %d-bit %s key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $name, $bits, $algorithm, $minimum));
        }

        if (!$selfSigned && preg_match('/SHA1|MD[245]/i', $signature) === 1) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s is signed with %s, which is too weak to rely on; this client refuses it, as it does over TCP. Ask the server operator to reissue it with SHA-256 or stronger', $name, $signature));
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
        $anchor = $directory . '/placeholder.pem';
        $config = $directory . '/placeholder.cnf';

        try {
            chmod($untrusted, 0o600);
            $chain = implode('', array_map(self::pem(...), $chainDer));
            self::written(Quietly::run(static fn(): false|int => file_put_contents($untrusted, $chain))[0], $untrusted);
            self::created(Quietly::run(static fn(): false|string => mkdir($directory, 0o700) ? $directory : false)[0], 'the temporary directory ' . $directory);
            $placeholder = self::$placeholder ??= self::placeholder($config);
            self::written(Quietly::run(static fn(): false|int => openssl_x509_export($placeholder, $pem) ? file_put_contents($anchor, $pem) : false)[0], $anchor);
            [$verified, $warning] = Quietly::run(static fn(): bool|int => openssl_x509_checkpurpose($leaf, X509_PURPOSE_SSL_SERVER, [...$store['files'], $anchor, ...$store['dirs'], $directory], $untrusted));
            $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...self::errors()];
        } finally {
            unlink($untrusted);

            foreach ([$anchor, $config] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        if ($verified !== true) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate chain did not verify against the trusted certificate authorities (%s). Check that the certificate is current and issued for TLS servers, that the server sends its intermediate certificates, and that its root is trusted, or pass new Tls(caFile: …)', $reasons === [] ? 'OpenSSL gave no reason' : implode('; ', $reasons)));
        }
    }

    private static function placeholder(string $config): OpenSSLCertificate
    {
        $options = self::configuration($config);

        return self::issue(self::made(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]), 'a placeholder key'), $options);
    }

    /** @return array{config: string, digest_alg: string, x509_extensions: string} */
    private static function configuration(string $config): array
    {
        self::written(Quietly::run(static fn(): false|int => file_put_contents($config, implode("\n", ['[req]', 'distinguished_name = dn', '[dn]', '[placeholder]', 'basicConstraints = critical, CA:FALSE', 'keyUsage = critical, digitalSignature', ''])))[0], $config);

        return ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'placeholder'];
    }

    /** @param array{config: string, digest_alg: string, x509_extensions: string} $options */
    private static function issue(OpenSSLAsymmetricKey $key, array $options): OpenSSLCertificate
    {
        $requestKey = $key;
        $request = self::made(openssl_csr_new(['commonName' => 'psr-components placeholder, trusted for nothing'], $requestKey, $options), 'a placeholder certificate request');
        $certificate = self::made(openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX)), 'a placeholder certificate');
        self::drainErrors();

        return $certificate;
    }

    /**
     * @template T of object
     *
     * @param T|bool $value
     *
     * @return T
     */
    private static function made(bool|object $value, string $what): object
    {
        return \is_object($value) ? $value : throw new HandshakeFailure(Alert::InternalError, sprintf('OpenSSL could not create %s for the certificate check', $what));
    }

    private static function written(bool|int $result, string $path): bool|int
    {
        self::drainErrors();

        return $result === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not write %s to check the server certificate chain. Make the temporary directory writable and give it free space', $path)) : $result;
    }

    private static function created(false|string $path, string $what): string
    {
        return $path === false ? throw new HandshakeFailure(Alert::InternalError, sprintf('could not create %s to check the server certificate chain. Make the temporary directory writable', $what)) : $path;
    }

    /** @param list<array{int, string}> $names */
    private static function checkHost(array $names, string $host): void
    {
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
    private static function names(string $der, OpenSSLCertificate $certificate): array
    {
        [, $tbs] = self::element(self::whole($der)[1], 0);
        $names = [];

        foreach (self::elements($tbs) as [$tag, $field]) {
            if ($tag !== 0xA3) {
                continue;
            }

            foreach (self::elements(self::whole($field)[1]) as [, $extension]) {
                $parts = self::elements($extension);

                if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
                    [, $generalNames] = self::whole($parts[\count($parts) - 1][1]);
                    $names = [...$names, ...array_values(array_filter(self::elements($generalNames), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87))];
                }
            }
        }

        $reported = self::reportedTypes($certificate);

        if ($reported !== array_column($names, 0)) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate lists %d DNS and IP subjectAltName entries, but OpenSSL reads them differently (%s), so its names cannot be trusted. Ask the server operator to reissue the certificate', \count($names), $reported === null ? 'it cannot decode them' : \count($reported) . ' entries'));
        }

        return $names;
    }

    /** @return list<int>|null */
    private static function reportedTypes(OpenSSLCertificate $certificate): ?array
    {
        [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
        self::drainErrors();
        $listed = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions']['subjectAltName'] ?? '' : null;

        if (!\is_string($listed)) {
            return null;
        }

        $types = [];

        foreach (explode(', ', $listed) as $entry) {
            if (str_starts_with($entry, 'DNS:')) {
                $types[] = 0x82;
            } elseif (str_starts_with($entry, 'IP Address:')) {
                $types[] = 0x87;
            }
        }

        return $types;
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

    /** @return array{int, string} */
    private static function whole(string $der): array
    {
        [$tag, $content, $end] = self::element($der, 0);

        return $end === \strlen($der) ? [$tag, $content] : throw self::malformed();
    }

    /** @return array{int, string, int} */
    private static function element(string $der, int $offset): array
    {
        $header = substr($der, $offset, 2);

        if (\strlen($header) !== 2 || (\ord($header[0]) & 0x1F) === 0x1F) {
            throw self::malformed();
        }

        $length = \ord($header[1]);
        $start = $offset + 2;

        if ($length >= 0x80) {
            $size = $length & 0x7F;
            $bytes = substr($der, $start, $size);

            if ($size === 0 || $size > 4 || \strlen($bytes) !== $size || $bytes[0] === "\x00") {
                throw self::malformed();
            }

            $length = (int) hexdec(bin2hex($bytes));
            $start += $size;

            if ($length < 0x80) {
                throw self::malformed();
            }
        }

        if ($length > \strlen($der) - $start) {
            throw self::malformed();
        }

        return [\ord($header[0]), substr($der, $start, $length), $start + $length];
    }

    private static function malformed(): HandshakeFailure
    {
        return new HandshakeFailure(Alert::BadCertificate, 'the server certificate has a subjectAltName extension that is not valid DER, so its names cannot be trusted. Ask the server operator to reissue the certificate');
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
