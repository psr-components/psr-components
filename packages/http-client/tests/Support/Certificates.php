<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use RuntimeException;

final class Certificates
{
    /** @var array{caFile: string, certFile: string, keyFile: string, defaultCertFile: string, defaultKeyFile: string}|null */
    private static ?array $authority = null;

    /** @return array{caFile: string, certFile: string, keyFile: string, defaultCertFile: string, defaultKeyFile: string} */
    public static function authority(): array
    {
        if (self::$authority !== null) {
            return self::$authority;
        }

        $directory = sys_get_temp_dir() . '/psr-components-http-client/tls-' . getmypid();

        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);
        }

        $config = $directory . '/openssl.cnf';
        file_put_contents($config, implode("\n", [
            '[req]',
            'distinguished_name = dn',
            '[dn]',
            '[authority]',
            'basicConstraints = critical, CA:TRUE',
            'keyUsage = critical, keyCertSign, cRLSign',
            '[leaf]',
            'basicConstraints = CA:FALSE',
            'subjectAltName = DNS:localhost',
            'extendedKeyUsage = serverAuth',
            '',
        ]));

        $caKey = self::key($config);
        $caCertificate = self::sign(['commonName' => 'psr-components test authority'], $caKey, null, $caKey, $config, 'authority', 1);
        $leafKey = self::key($config);
        $leaf = self::sign(['commonName' => 'localhost'], $leafKey, $caCertificate, $caKey, $config, 'leaf', 2);
        $defaultKey = self::key($config);
        $default = self::sign(['commonName' => 'default'], $defaultKey, null, $defaultKey, $config, 'leaf', 3);

        $files = [
            'caFile' => $directory . '/ca.pem',
            'certFile' => $directory . '/localhost.pem',
            'keyFile' => $directory . '/localhost.key',
            'defaultCertFile' => $directory . '/default.pem',
            'defaultKeyFile' => $directory . '/default.key',
        ];

        openssl_x509_export_to_file($caCertificate, $files['caFile']);
        openssl_x509_export_to_file($leaf, $files['certFile']);
        openssl_pkey_export_to_file($leafKey, $files['keyFile'], null, ['config' => $config]);
        openssl_x509_export_to_file($default, $files['defaultCertFile']);
        openssl_pkey_export_to_file($defaultKey, $files['defaultKeyFile'], null, ['config' => $config]);

        return self::$authority = $files;
    }

    private static function key(string $config): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]);

        if ($key === false) {
            throw new RuntimeException('OpenSSL could not create a key: ' . openssl_error_string());
        }

        return $key;
    }

    /** @param array<string, string> $subject */
    private static function sign(array $subject, OpenSSLAsymmetricKey $key, ?OpenSSLCertificate $issuer, OpenSSLAsymmetricKey $issuerKey, string $config, string $extensions, int $serial): OpenSSLCertificate
    {
        $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => $extensions];
        $request = openssl_csr_new($subject, $key, $options);

        if (!is_object($request)) {
            throw new RuntimeException('OpenSSL could not create a signing request: ' . openssl_error_string());
        }

        $certificate = openssl_csr_sign($request, $issuer, $issuerKey, 1, $options, $serial);

        if ($certificate === false) {
            throw new RuntimeException('OpenSSL could not sign a certificate: ' . openssl_error_string());
        }

        return $certificate;
    }
}
