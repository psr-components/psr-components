<?php

declare(strict_types=1);

namespace PsrComponents\Async\Tests\Support;

use OpenSSLCertificateSigningRequest;
use RuntimeException;

final class Certificates
{
    private const string FFDHE2048 = <<<'PEM'
        -----BEGIN DH PARAMETERS-----
        MIIBCAKCAQEA//////////+t+FRYortKmq/cViAnPTzx2LnFg84tNpWp4TZBFGQz
        +8yTnc4kmz75fS/jY2MMddj2gbICrsRhetPfHtXV/WVhJDP1H18GbtCFY2VVPe0a
        87VXE15/V8k1mE8McODmi3fipona8+/och3xWKE2rec1MKzKT0g6eXq8CrGCsyT7
        YdEIqUuyyOP7uWrat2DX9GgdT0Kj3jlN9K5W7edjcrsZCwenyO4KbXCeAvzhzffi
        7MA0BM0oNC9hkXL+nOmFg/+OTxIy7vKBg8P+OxtMb61zO7X8vC7CIAXFjvGDfRaD
        ssbzSibBsu/6iGtCOGEoXJf//////////wIBAg==
        -----END DH PARAMETERS-----

        PEM;

    /** @var list<string> */
    private static array $files = [];

    private static ?string $dhParameters = null;

    private function __construct(public readonly string $chain, public readonly string $key, public readonly string $both) {}

    /**
     * @param list<string> $names
     * @param list<string> $addresses
     */
    public static function issue(array $names, array $addresses = [], bool $rsa = false): self
    {
        $alternatives = implode(',', [...array_map(static fn(string $name): string => "DNS:{$name}", $names), ...array_map(static fn(string $address): string => "IP:{$address}", $addresses)]);
        $config = self::file("[req]\ndistinguished_name = names\n[names]\n[extensions]\nsubjectAltName = {$alternatives}\n");
        $options = ['config' => $config, 'digest_alg' => 'sha384'];
        $key = openssl_pkey_new($rsa ? ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048, 'config' => $config] : ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1', 'config' => $config]);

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

    public static function named(string $commonName): self
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
        $public = $key === false ? false : openssl_pkey_get_details($key);

        if ($key === false || $public === false || !is_string($public['key'] ?? null)) {
            throw new RuntimeException('Cannot make a key: ' . openssl_error_string());
        }

        $algorithm = self::der(0x30, "\x06\x08\x2a\x86\x48\xce\x3d\x04\x03\x03");
        $name = self::der(0x30, self::der(0x31, self::der(0x30, "\x06\x03\x55\x04\x03" . self::der(0x0c, $commonName))));
        $validity = self::der(0x30, self::der(0x17, gmdate('ymdHis', time() - 3_600) . 'Z') . self::der(0x17, gmdate('ymdHis', time() + 86_400) . 'Z'));
        $body = self::der(0x30, "\xa0\x03\x02\x01\x02\x02\x01\x01" . $algorithm . $name . $validity . $name . (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $public['key']), true));

        if (!openssl_sign($body, $signature, $key, OPENSSL_ALGO_SHA384) || !is_string($signature) || !openssl_pkey_export($key, $private) || !is_string($private)) {
            throw new RuntimeException('Cannot make a certificate: ' . openssl_error_string());
        }

        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode(self::der(0x30, $body . $algorithm . self::der(0x03, "\0" . $signature))), 64) . "-----END CERTIFICATE-----\n";

        return new self(self::file($pem), self::file($private), self::file($pem . $private));
    }

    public static function dhParameters(): string
    {
        return self::$dhParameters ??= self::file(self::FFDHE2048);
    }

    public function encrypted(string $passphrase): string
    {
        $key = openssl_pkey_get_private((string) file_get_contents($this->key));

        if ($key === false || !openssl_pkey_export($key, $pem, $passphrase) || !is_string($pem)) {
            throw new RuntimeException('Cannot encrypt a key: ' . openssl_error_string());
        }

        return self::file($pem);
    }

    private static function der(int $tag, string $body): string
    {
        $length = strlen($body);

        return chr($tag) . ($length < 128 ? chr($length) : chr(0x80 | strlen(ltrim(pack('N', $length), "\0"))) . ltrim(pack('N', $length), "\0")) . $body;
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
