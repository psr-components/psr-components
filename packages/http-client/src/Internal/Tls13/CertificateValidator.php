<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Quote;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class CertificateValidator
{
    private const string SUBJECT_ALT_NAME = "\x06\x03\x55\x1d\x11";

    private const string RSA_PSS = "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0a";

    private const string SHA1 = "\x2b\x0e\x03\x02\x1a";

    private const array KEYS = [
        "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01" => [2048, 'RSA'],
        self::RSA_PSS => [2048, 'RSA-PSS'],
        "\x2a\x86\x48\xce\x3d\x02\x01" => [256, 'EC'],
        "\x2b\x65\x70" => [0, 'Ed25519'],
        "\x2b\x65\x71" => [0, 'Ed448'],
    ];

    private const array SIGNATURES = [
        "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0b",
        "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0c",
        "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0d",
        "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0e",
        "\x2a\x86\x48\x86\xf7\x0d\x01\x01\x10",
        "\x2a\x86\x48\xce\x3d\x04\x03\x01",
        "\x2a\x86\x48\xce\x3d\x04\x03\x02",
        "\x2a\x86\x48\xce\x3d\x04\x03\x03",
        "\x2a\x86\x48\xce\x3d\x04\x03\x04",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x09",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x0a",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x0b",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x0c",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x0d",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x0e",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x0f",
        "\x60\x86\x48\x01\x65\x03\x04\x03\x10",
        "\x2b\x65\x70",
        "\x2b\x65\x71",
    ];

    private const array PSS_HASHES = [
        "\x60\x86\x48\x01\x65\x03\x04\x02\x01",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x02",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x03",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x04",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x06",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x07",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x08",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x09",
        "\x60\x86\x48\x01\x65\x03\x04\x02\x0a",
    ];

    private const array REFUSED_HASH_NAMES = [
        self::SHA1 => 'SHA-1',
        "\x2a\x86\x48\x86\xf7\x0d\x02\x05" => 'MD5',
        "\x2b\x24\x03\x02\x01" => 'RIPEMD-160',
    ];

    private const string NOT_DER = 'the server certificate is not DER-encoded, so its names and signature algorithm cannot be read reliably. Ask the server operator to reissue the certificate';

    private const string NAMES_NOT_DER = 'the server certificate has a subjectAltName extension that is not valid DER, so its names cannot be trusted. Ask the server operator to reissue the certificate';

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

        foreach ($certificates as $index => $certificate) {
            self::inspect($certificate, $chainDer[$index], $index === 0);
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
        OpenSslErrors::drain();

        if ($certificate === false || !$exported) {
            throw new HandshakeFailure(Alert::BadCertificate, 'the server sent a certificate that is not a DER-encoded X.509 certificate, or one with bytes after it');
        }

        return $certificate;
    }

    private static function inspect(OpenSSLCertificate $certificate, string $der, bool $leaf): void
    {
        [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
        $key = openssl_pkey_get_public($certificate);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        $selfSigned = $key !== false && openssl_x509_verify($certificate, $key) === 1;
        OpenSslErrors::drain();

        $name = \is_array($parsed) && \is_string($parsed['name'] ?? null) ? $parsed['name'] : 'that has no name';
        $signature = \is_array($parsed) && \is_string($parsed['signatureTypeSN'] ?? null) ? $parsed['signatureTypeSN'] : null;
        $from = \is_array($parsed) && \is_int($parsed['validFrom_time_t'] ?? null) ? $parsed['validFrom_time_t'] : null;
        $to = \is_array($parsed) && \is_int($parsed['validTo_time_t'] ?? null) ? $parsed['validTo_time_t'] : null;
        $bits = \is_array($details) && \is_int($details['bits'] ?? null) ? $details['bits'] : null;
        [$keyType, $signatureType, $parameters] = self::algorithms($der);
        [$minimum, $algorithm] = self::KEYS[$keyType] ?? throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a key of a type this client does not accept (%s): it accepts RSA and RSA-PSS keys of 2048 bits or more, EC keys of 256 bits or more, and Ed25519 and Ed448 keys. Ask the server operator for a certificate with one of those', $name, self::dotted($keyType)));

        if ($signature === null || $bits === null) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('could not read the key or the signature algorithm of the server certificate %s, so it cannot be trusted. Ask the server operator for a certificate with an RSA, EC or Ed25519 key', $name));
        }

        if ($bits < $minimum) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s has a %d-bit %s key; this client requires at least %d bits, as it does over TCP. Ask the server operator for a stronger key', $name, $bits, $algorithm, $minimum));
        }

        $refused = $signatureType === self::RSA_PSS ? self::refusedPssHash($parameters) : (\in_array($signatureType, self::SIGNATURES, true) ? null : $signature);

        if (!$selfSigned && $refused !== null) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate %s is signed with %s, which this client does not accept because it is too weak or not an algorithm it knows: it accepts SHA-2 from SHA-224 up, SHA-3, Ed25519 and Ed448. Ask the server operator to reissue it with SHA-256 or stronger', $name, $refused));
        }

        if ($leaf) {
            self::checkDates($name, $from, $to);
        }
    }

    private static function checkDates(string $name, ?int $from, ?int $to): void
    {
        $now = time();

        if ($from !== null && $now < $from) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate %s is not valid until %s UTC. Check that this system's clock is right, or ask the server operator for a certificate that is valid now", $name, gmdate('Y-m-d H:i:s', $from)));
        }

        if ($to !== null && $now > $to) {
            throw new HandshakeFailure(Alert::CertificateExpired, sprintf("the server certificate %s expired on %s UTC. Ask the server operator to renew it, or check that this system's clock is right", $name, gmdate('Y-m-d H:i:s', $to)));
        }
    }

    /** @return array{string, string, string} */
    private static function algorithms(string $der): array
    {
        $certificate = self::elements(self::whole($der, self::NOT_DER)[1], self::NOT_DER);
        $fields = self::elements($certificate[0][1] ?? '', self::NOT_DER);
        $key = self::elements($fields[($fields[0][0] ?? 0) === 0xA0 ? 6 : 5][1] ?? '', self::NOT_DER);
        $signature = self::elements($certificate[1][1] ?? '', self::NOT_DER);

        return [self::elements($key[0][1] ?? '', self::NOT_DER)[0][1] ?? '', $signature[0][1] ?? '', $signature[1][1] ?? ''];
    }

    private static function refusedPssHash(string $parameters): ?string
    {
        $hash = array_first(array_filter(self::elements($parameters, self::NOT_DER), static fn(array $parameter): bool => $parameter[0] === 0xA0))[1] ?? null;
        $oid = $hash === null ? self::SHA1 : (self::elements(self::whole($hash, self::NOT_DER)[1], self::NOT_DER)[0][1] ?? '');

        return \in_array($oid, self::PSS_HASHES, true) ? null : 'RSASSA-PSS with ' . (self::REFUSED_HASH_NAMES[$oid] ?? 'the hash ' . self::dotted($oid));
    }

    private static function dotted(string $oid): string
    {
        $arcs = [];
        $arc = 0;

        foreach (array_map(\ord(...), str_split(substr($oid, 0, 16))) as $byte) {
            $arc = $arc << 7 | $byte & 0x7F;

            if ($byte < 0x80) {
                $arcs[] = $arc;
                $arc = 0;
            }
        }

        $first = min(2, intdiv($arcs[0] ?? 0, 40));

        return implode('.', [$first, ($arcs[0] ?? 0) - 40 * $first, ...\array_slice($arcs, 1)]);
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
            $reasons = [...($warning === null ? [] : [str_replace('openssl_x509_checkpurpose(): ', '', $warning)]), ...OpenSslErrors::drain()];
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
        OpenSslErrors::drain();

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
        OpenSslErrors::drain();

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
        $advice = self::ascii($host) ? 'Connect with a host name or IP address the certificate lists' : 'A host name is matched only when it and the name the certificate lists are ASCII: connect with the xn-- form of an internationalised name';

        throw new HandshakeFailure(Alert::BadCertificate, sprintf('the server certificate is not valid for %s; it lists %s. %s', Quote::text($host), $listed === [] ? 'no subjectAltName entries' : Quote::list($listed), $advice));
    }

    private static function ascii(string $value): bool
    {
        return preg_match('/[^\x21-\x7e]/', $value) !== 1;
    }

    private static function dnsMatches(string $name, string $host): bool
    {
        if (!self::ascii($name) || !self::ascii($host)) {
            return false;
        }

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
        [, $tbs] = self::element(self::whole($der, self::NOT_DER)[1], 0, self::NOT_DER);
        $names = [];

        foreach (self::elements($tbs, self::NOT_DER) as [$tag, $field]) {
            if ($tag !== 0xA3) {
                continue;
            }

            foreach (self::elements(self::whole($field, self::NOT_DER)[1], self::NOT_DER) as [, $extension]) {
                $parts = self::elements($extension, self::NOT_DER);

                if (str_starts_with($extension, self::SUBJECT_ALT_NAME) && $parts !== []) {
                    [$string, $value] = $parts[\count($parts) - 1];
                    [$sequence, $generalNames] = self::whole($value, self::NAMES_NOT_DER);

                    if ($string !== 0x04 || $sequence !== 0x30) {
                        throw new HandshakeFailure(Alert::BadCertificate, self::NAMES_NOT_DER);
                    }

                    $names = [...$names, ...array_values(array_filter(self::elements($generalNames, self::NAMES_NOT_DER), static fn(array $name): bool => $name[0] === 0x82 || $name[0] === 0x87))];
                }
            }
        }

        $read = array_map(self::entry(...), $names);
        $reported = self::reported($certificate);

        if ($reported !== $read) {
            throw new HandshakeFailure(Alert::BadCertificate, sprintf("the server certificate's DNS and IP subjectAltName entries read as %s here but as %s by OpenSSL, so its names cannot be trusted. Ask the server operator to reissue the certificate", self::quoted($read), $reported === null ? 'something it cannot decode' : self::quoted($reported)));
        }

        return $names;
    }

    /** @param array{int, string} $name */
    private static function entry(array $name): string
    {
        [$tag, $value] = $name;

        return $tag === 0x82 ? 'DNS:' . $value : 'IP Address:' . match (\strlen($value)) {
            4 => self::address($value),
            16 => implode(':', array_map(static fn(string $group): string => strtoupper(dechex((int) hexdec($group))), str_split(bin2hex($value), 4))),
            default => sprintf('<invalid length=%d>', \strlen($value)),
        };
    }

    /** @return list<string>|null */
    private static function reported(OpenSSLCertificate $certificate): ?array
    {
        [$parsed] = Quietly::run(static fn(): array|false => openssl_x509_parse($certificate));
        OpenSslErrors::drain();
        $listed = \is_array($parsed) && \is_array($parsed['extensions'] ?? null) ? $parsed['extensions']['subjectAltName'] ?? '' : null;

        if (!\is_string($listed)) {
            return null;
        }

        return array_values(array_filter(explode(', ', $listed), static fn(string $entry): bool => str_starts_with($entry, 'DNS:') || str_starts_with($entry, 'IP Address:')));
    }

    /** @param list<string> $entries */
    private static function quoted(array $entries): string
    {
        return $entries === [] ? 'nothing' : implode(', ', array_map(static fn(string $entry): string => '"' . addcslashes($entry, "\0..\37\"\\\177..\377") . '"', $entries));
    }

    private static function address(string $bytes): string
    {
        $text = inet_ntop($bytes);

        return $text === false ? bin2hex($bytes) : $text;
    }

    /** @return list<array{int, string}> */
    private static function elements(string $der, string $malformed): array
    {
        $elements = [];

        for ($offset = 0; $offset < \strlen($der); $offset = $next) {
            [$tag, $content, $next] = self::element($der, $offset, $malformed);
            $elements[] = [$tag, $content];
        }

        return $elements;
    }

    /** @return array{int, string} */
    private static function whole(string $der, string $malformed): array
    {
        [$tag, $content, $end] = self::element($der, 0, $malformed);

        return $end === \strlen($der) ? [$tag, $content] : throw new HandshakeFailure(Alert::BadCertificate, $malformed);
    }

    /** @return array{int, string, int} */
    private static function element(string $der, int $offset, string $malformed): array
    {
        $header = substr($der, $offset, 2);

        if (\strlen($header) !== 2 || (\ord($header[0]) & 0x1F) === 0x1F) {
            throw new HandshakeFailure(Alert::BadCertificate, $malformed);
        }

        $length = \ord($header[1]);
        $start = $offset + 2;

        if ($length >= 0x80) {
            $size = $length & 0x7F;
            $bytes = substr($der, $start, $size);

            if ($size === 0 || $size > 4 || \strlen($bytes) !== $size || $bytes[0] === "\x00") {
                throw new HandshakeFailure(Alert::BadCertificate, $malformed);
            }

            $length = (int) hexdec(bin2hex($bytes));
            $start += $size;

            if ($length < 0x80) {
                throw new HandshakeFailure(Alert::BadCertificate, $malformed);
            }
        }

        if ($length > \strlen($der) - $start) {
            throw new HandshakeFailure(Alert::BadCertificate, $malformed);
        }

        return [\ord($header[0]), substr($der, $start, $length), $start + $length];
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }
}
