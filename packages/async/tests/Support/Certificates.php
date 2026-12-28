<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use OpenSSLCertificateSigningRequest;
use RuntimeException;

final class Certificates
{
    /** @var list<string> */
    private static array $files = [];

    private function __construct(public readonly string $chain, public readonly string $key, public readonly string $both) {}

    /**
     * @param list<string> $names
     * @param list<string> $addresses
     */
    public static function issue(array $names, array $addresses = []): self
    {
        $alternatives = implode(',', [...array_map(static fn(string $name): string => "DNS:{$name}", $names), ...array_map(static fn(string $address): string => "IP:{$address}", $addresses)]);
        $config = self::file("[req]\ndistinguished_name = names\n[names]\n[extensions]\nsubjectAltName = {$alternatives}\n");
        $options = ['config' => $config, 'digest_alg' => 'sha384'];
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => $config]);

        if ($key === false) {
            throw new RuntimeException('Cannot make a key: ' . openssl_error_string());
        }

        $request = openssl_csr_new(['commonName' => $names[0] ?? $addresses[0] ?? 'psr-components'], $key, $options + ['req_extensions' => 'extensions']);

        if (!$request instanceof OpenSSLCertificateSigningRequest) {
            throw new RuntimeException('Cannot make a certificate request: ' . openssl_error_string());
        }

        $certificate = openssl_csr_sign($request, null, $key, 1, $options + ['x509_extensions' => 'extensions'], random_int(1, PHP_INT_MAX));

        if ($certificate === false || !openssl_x509_export($certificate, $pem) || !openssl_pkey_export($key, $private, null, ['config' => $config])) {
            throw new RuntimeException('Cannot make a certificate: ' . openssl_error_string());
        }

        return new self(self::file($pem), self::file($private), self::file($pem . $private));
    }

    private static function file(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'psr-async-certificate-');

        if ($path === false || file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot write a certificate file.');
        }

        if (self::$files === []) {
            register_shutdown_function(static function (): void {
                foreach (self::$files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            });
        }

        self::$files[] = $path;

        return $path;
    }
}
