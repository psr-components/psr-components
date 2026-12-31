<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support;

use Closure;
use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Http\Client\Tls;
use RuntimeException;

final class Certificates
{
    private const string RSA_PSS = "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x0a";

    /** @var list<string> */
    private static array $directories = [];

    /** @var array{caFile: string, certFile: string, keyFile: string, ipCertFile: string, ipKeyFile: string, defaultCertFile: string, defaultKeyFile: string}|null */
    private static ?array $authority = null;

    /** @param array{caFile: string, certFile: string, keyFile: string, ipCertFile: string, ipKeyFile: string, defaultCertFile: string, defaultKeyFile: string} $authority */
    public static function useAuthority(array $authority): void
    {
        self::$authority = $authority;
    }

    /** @return array{caFile: string, certFile: string, keyFile: string, ipCertFile: string, ipKeyFile: string, defaultCertFile: string, defaultKeyFile: string} */
    public static function authority(): array
    {
        if (self::$authority !== null) {
            return self::$authority;
        }

        $directory = self::directory('tls');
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
            '[ipLeaf]',
            'basicConstraints = CA:FALSE',
            'subjectAltName = DNS:localhost, IP:127.0.0.1, IP:fe80::1',
            'extendedKeyUsage = serverAuth',
            '',
        ]));

        $caKey = self::key($config);
        $caCertificate = self::sign(['commonName' => 'psr-components test authority'], $caKey, null, $caKey, $config, 'authority', 1);
        $leafKey = self::key($config);
        $leaf = self::sign(['commonName' => 'localhost'], $leafKey, $caCertificate, $caKey, $config, 'leaf', 2);
        $ipLeafKey = self::key($config);
        $ipLeaf = self::sign(['commonName' => 'localhost'], $ipLeafKey, $caCertificate, $caKey, $config, 'ipLeaf', 4);
        $defaultKey = self::key($config);
        $default = self::sign(['commonName' => 'default'], $defaultKey, null, $defaultKey, $config, 'leaf', 3);

        $files = [
            'caFile' => $directory . '/ca.pem',
            'certFile' => $directory . '/localhost.pem',
            'keyFile' => $directory . '/localhost.key',
            'ipCertFile' => $directory . '/localhost-ip.pem',
            'ipKeyFile' => $directory . '/localhost-ip.key',
            'defaultCertFile' => $directory . '/default.pem',
            'defaultKeyFile' => $directory . '/default.key',
        ];

        openssl_x509_export_to_file($caCertificate, $files['caFile']);
        openssl_x509_export_to_file($leaf, $files['certFile']);
        openssl_pkey_export_to_file($leafKey, $files['keyFile'], null, ['config' => $config]);
        openssl_x509_export_to_file($ipLeaf, $files['ipCertFile']);
        openssl_pkey_export_to_file($ipLeafKey, $files['ipKeyFile'], null, ['config' => $config]);
        openssl_x509_export_to_file($default, $files['defaultCertFile']);
        openssl_pkey_export_to_file($defaultKey, $files['defaultKeyFile'], null, ['config' => $config]);

        return self::$authority = $files;
    }

    /** @var array<string, array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: Tls, env: array<string, string>}>|null */
    private static ?array $validation = null;

    /**
     * @return array<string, array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: Tls, env: array<string, string>}>
     */
    public static function validation(): array
    {
        if (self::$validation !== null) {
            return self::$validation;
        }

        $directory = self::directory('validation');
        $leaves = [
            'localhost' => ['DNS:localhost', 'serverAuth'],
            'clientAuth' => ['DNS:localhost', 'clientAuth'],
            'commonName' => [null, 'serverAuth'],
            'wildcard' => ['DNS:*.example.test', 'serverAuth'],
            'twoLabelWildcard' => ['DNS:*.test', 'serverAuth'],
            'partialWildcard' => ['DNS:f*.example.test', 'serverAuth'],
            'trailingDot' => ['DNS:localhost.', 'serverAuth'],
            'ipAddresses' => ['IP:127.0.0.1, IP:::1', 'serverAuth'],
            'ipAsName' => ['DNS:127.0.0.1', 'serverAuth'],
            'allowedName' => ['DNS:allowed.example', 'serverAuth'],
            'bankName' => ['DNS:bank.example', 'serverAuth'],
            'indefiniteNames' => [self::rawExtension("\x30\x80" . self::dnsName('allowed.example') . "\x00\x00" . self::dnsName('bank.example')), 'serverAuth'],
            'trailingNames' => [self::rawExtension("\x30\x11" . self::dnsName('allowed.example') . self::dnsName('bank.example')), 'serverAuth'],
            'truncatedNames' => [self::rawExtension("\x30\x82\x00"), 'serverAuth'],
            'overlongNames' => [self::rawExtension("\x30\x20" . self::dnsName('allowed.example') . self::dnsName('bank.example')), 'serverAuth'],
            'nulName' => [self::rawExtension(self::wrap(0x30, self::dnsName("localhost\x00.evil.test"))), 'serverAuth'],
            'utf8Name' => [self::rawExtension(self::wrap(0x30, self::dnsName("b\xc3\xbccher.test"))), 'serverAuth'],
            'latin1Name' => [self::rawExtension(self::wrap(0x30, self::dnsName("b\xfccher.test"))), 'serverAuth'],
            'utf8Wildcard' => [self::rawExtension(self::wrap(0x30, self::dnsName("*.b\xc3\xbccher.test"))), 'serverAuth'],
        ];
        $lines = ['[req]', 'distinguished_name = dn', '[dn]', '[authority]', 'basicConstraints = critical, CA:TRUE', 'keyUsage = critical, keyCertSign, cRLSign', '[constrained]', 'basicConstraints = critical, CA:TRUE', 'keyUsage = critical, keyCertSign, cRLSign', 'nameConstraints = critical, permitted;DNS:allowed.example'];

        foreach ($leaves as $section => [$names, $usage]) {
            $lines = [...$lines, "[{$section}]", 'basicConstraints = CA:FALSE', 'extendedKeyUsage = ' . $usage, ...($names === null ? [] : ['subjectAltName = ' . $names])];
        }

        $config = $directory . '/openssl.cnf';
        file_put_contents($config, implode("\n", [...$lines, '']));

        $serial = 100;
        $rootKey = self::key($config);
        $root = self::sign(['commonName' => 'psr-components validation root'], $rootKey, null, $rootKey, $config, 'authority', ++$serial);
        $firstKey = self::key($config);
        $first = self::sign(['commonName' => 'psr-components validation intermediate one'], $firstKey, $root, $rootKey, $config, 'authority', ++$serial);
        $secondKey = self::key($config);
        $second = self::sign(['commonName' => 'psr-components validation intermediate two'], $secondKey, $first, $firstKey, $config, 'authority', ++$serial);
        $unknownKey = self::key($config);
        $unknown = self::sign(['commonName' => 'psr-components unknown root'], $unknownKey, null, $unknownKey, $config, 'authority', ++$serial);
        $unrelatedKey = self::key($config);
        $unrelated = self::sign(['commonName' => 'psr-components unrelated authority'], $unrelatedKey, null, $unrelatedKey, $config, 'authority', ++$serial);

        $sha1Key = self::key($config);
        $sha1 = self::sign(['commonName' => 'psr-components SHA-1 intermediate'], $sha1Key, $root, $rootKey, $config, 'authority', ++$serial, 'sha1');
        $weakKey = self::rsaKey($config, 1024);
        $weak = self::sign(['commonName' => 'psr-components 1024-bit intermediate'], $weakKey, $root, $rootKey, $config, 'authority', ++$serial);
        $sha1RootKey = self::key($config);
        $sha1Root = self::sign(['commonName' => 'psr-components SHA-1 root'], $sha1RootKey, null, $sha1RootKey, $config, 'authority', ++$serial, 'sha1');

        $impostorKey = self::key($config);
        $impostor = self::sign(['commonName' => 'psr-components self-issued intermediate'], $impostorKey, null, $impostorKey, $config, 'authority', ++$serial);
        $selfIssuedKey = self::key($config);
        $selfIssued = self::sign(['commonName' => 'psr-components self-issued intermediate'], $selfIssuedKey, $impostor, $impostorKey, $config, 'authority', ++$serial, 'sha1');
        $rsaKey = self::rsaKey($config, 2048);
        $rsaIntermediate = self::sign(['commonName' => 'psr-components RSA intermediate'], $rsaKey, $root, $rootKey, $config, 'authority', ++$serial);
        $constrainedKey = self::key($config);
        $constrained = self::sign(['commonName' => 'psr-components name-constrained intermediate'], $constrainedKey, $root, $rootKey, $config, 'constrained', ++$serial);

        $leaf = static function (string $section, OpenSSLCertificate $issuer, OpenSSLAsymmetricKey $issuerKey, ?OpenSSLAsymmetricKey $key = null) use ($config, &$serial): array {
            $key ??= self::key($config);
            $commonName = $section === 'commonName' ? 'localhost' : 'psr-components validation leaf';

            return [self::sign(['commonName' => $commonName], $key, $issuer, $issuerKey, $config, $section, ++$serial), $key];
        };

        $files = [
            'root' => $directory . '/root.pem',
            'unknown' => $directory . '/unknown.pem',
            'sha1Root' => $directory . '/sha1-root.pem',
            'rootDirectory' => $directory . '/root-hashes',
            'unknownDirectory' => $directory . '/unknown-hashes',
            'missingFile' => $directory . '/missing.pem',
            'missingDirectory' => $directory . '/missing',
        ];
        openssl_x509_export_to_file($root, $files['root']);
        openssl_x509_export_to_file($unknown, $files['unknown']);
        openssl_x509_export_to_file($sha1Root, $files['sha1Root']);
        self::hashDirectory($files['rootDirectory'], $root);
        self::hashDirectory($files['unknownDirectory'], $unknown);

        $trusted = new Tls(caFile: $files['root']);
        $cases = [];
        $case = static function (string $name, array $chain, OpenSSLAsymmetricKey $key, string $host = 'localhost', ?Tls $tls = null, array $env = []) use ($directory, $config, $trusted, &$cases): void {
            $chain = array_map(static fn(OpenSSLCertificate|string $certificate): string => is_string($certificate) ? $certificate : self::der($certificate), $chain);
            $slug = substr(hash('sha256', $name), 0, 16);
            $chainFile = $directory . '/' . $slug . '.chain.pem';
            $keyFile = $directory . '/' . $slug . '.key';
            file_put_contents($chainFile, implode('', array_map(self::pem(...), $chain)));
            openssl_pkey_export_to_file($key, $keyFile, null, ['config' => $config]);
            $cases[$name] = ['chain' => array_values($chain), 'chainFile' => $chainFile, 'keyFile' => $keyFile, 'host' => $host, 'tls' => $tls ?? $trusted, 'env' => $env];
        };

        [$fromRoot, $fromRootKey] = $leaf('localhost', $root, $rootKey);
        [$fromFirst, $fromFirstKey] = $leaf('localhost', $first, $firstKey);
        [$fromSecond, $fromSecondKey] = $leaf('localhost', $second, $secondKey);
        [$fromUnknown, $fromUnknownKey] = $leaf('localhost', $unknown, $unknownKey);
        $now = time();

        $case('leaf from the root', [$fromRoot], $fromRootKey);
        $case('leaf from an intermediate', [$fromFirst, $first], $fromFirstKey);
        $case('intermediates out of order', [$fromSecond, $first, $second], $fromSecondKey);
        $case('an extra unrelated certificate', [$fromFirst, $first, $unrelated], $fromFirstKey);
        $case('the root included', [$fromFirst, $first, $root], $fromFirstKey);
        $case('expired', [self::redate($fromRoot, $rootKey, $now - 172_800, $now - 86_400)], $fromRootKey);
        $case('not yet valid', [self::redate($fromRoot, $rootKey, $now + 86_400, $now + 172_800)], $fromRootKey);
        [$certificate, $key] = $leaf('clientAuth', $root, $rootKey);
        $case('clientAuth only', [$certificate], $key);
        $case('unknown root', [$fromUnknown], $fromUnknownKey);
        [$certificate, $key] = $leaf('commonName', $root, $rootKey);
        $case('common name only', [$certificate], $key);
        [$certificate, $key] = $leaf('wildcard', $root, $rootKey);
        $case('wildcard leftmost', [$certificate], $key, 'www.example.test');
        [$certificate, $key] = $leaf('wildcard', $root, $rootKey);
        $case('wildcard over two labels', [$certificate], $key, 'a.b.example.test');
        [$certificate, $key] = $leaf('twoLabelWildcard', $root, $rootKey);
        $case('wildcard on a two-label name', [$certificate], $key, 'www.test');
        [$certificate, $key] = $leaf('partialWildcard', $root, $rootKey);
        $case('partial wildcard', [$certificate], $key, 'foo.example.test');
        $case('uppercase host', [$fromRoot], $fromRootKey, 'LocalHost');
        $case('trailing-dot host', [$fromRoot], $fromRootKey, 'localhost.');
        [$certificate, $key] = $leaf('trailingDot', $root, $rootKey);
        $case('trailing-dot name', [$certificate], $key);
        [$certificate, $key] = $leaf('ipAddresses', $root, $rootKey);
        $case('IPv4 host', [$certificate], $key, '127.0.0.1');
        [$certificate, $key] = $leaf('ipAddresses', $root, $rootKey);
        $case('bracketed IPv6 host', [$certificate], $key, '[::1]');
        [$certificate, $key] = $leaf('ipAsName', $root, $rootKey);
        $case('IP host against a DNS name', [$certificate], $key, '127.0.0.1');
        [$certificate, $key] = $leaf('localhost', $root, $rootKey, self::rsaKey($config, 1024));
        $case('1024-bit RSA leaf', [$certificate], $key);
        $case('insecure', [$fromUnknown], $fromUnknownKey, 'elsewhere.test', Tls::insecure());
        $case('no trust store', [$fromRoot], $fromRootKey, 'localhost', new Tls(), ['SSL_CERT_FILE' => $files['missingFile'], 'SSL_CERT_DIR' => $files['missingDirectory']]);
        $case('system trust from SSL_CERT_FILE', [$fromUnknown], $fromUnknownKey, 'localhost', new Tls(), ['SSL_CERT_FILE' => $files['unknown'], 'SSL_CERT_DIR' => $files['missingDirectory']]);
        $case('system trust from SSL_CERT_DIR', [$fromUnknown], $fromUnknownKey, 'localhost', new Tls(), ['SSL_CERT_FILE' => $files['missingFile'], 'SSL_CERT_DIR' => $files['unknownDirectory']]);
        $case('caPath', [$fromRoot], $fromRootKey, 'localhost', new Tls(caPath: $files['rootDirectory']));
        $case('caFile ignores the default directory', [$fromUnknown], $fromUnknownKey, 'localhost', $trusted, ['SSL_CERT_FILE' => $files['missingFile'], 'SSL_CERT_DIR' => $files['unknownDirectory']]);
        [$certificate, $key] = $leaf('localhost', $sha1, $sha1Key);
        $case('SHA-1 intermediate', [$certificate, $sha1], $key);
        [$certificate, $key] = $leaf('localhost', $weak, $weakKey);
        $case('1024-bit intermediate', [$certificate, $weak], $key);
        [$certificate, $key] = $leaf('localhost', $sha1Root, $sha1RootKey);
        $case('SHA-1 root included', [$certificate, $sha1Root], $key, 'localhost', new Tls(caFile: $files['sha1Root']));
        [$certificate, $key] = $leaf('localhost', $selfIssued, $selfIssuedKey);
        $case('self-issued SHA-1 intermediate', [$certificate, $selfIssued], $key);
        $case('caPath ignores the default file', [$fromUnknown], $fromUnknownKey, 'localhost', new Tls(caPath: $files['rootDirectory']), ['SSL_CERT_FILE' => $files['unknown'], 'SSL_CERT_DIR' => $files['missingDirectory']]);
        [$certificate, $key] = $leaf('localhost', $rsaIntermediate, $rsaKey);
        $case('RSA-PSS SHA-256 leaf', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('sha256'), OPENSSL_ALGO_SHA256), $rsaIntermediate], $key);
        $case('RSA-PSS SHA-1 leaf', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm(null), OPENSSL_ALGO_SHA1), $rsaIntermediate], $key);
        $case('RSA-PSS SHA-1 leaf with explicit parameters', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('sha1'), OPENSSL_ALGO_SHA1), $rsaIntermediate], $key);
        $case('RSA-PSS MD5 leaf', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('md5'), OPENSSL_ALGO_MD5), $rsaIntermediate], $key);
        $case('expired intermediate', [$fromFirst, self::redate($first, $rootKey, $now - 172_800, $now - 86_400)], $fromFirstKey);
        $case('an expired unrelated extra certificate', [$fromFirst, $first, self::redate($unrelated, $unrelatedKey, $now - 172_800, $now - 86_400)], $fromFirstKey);
        [$certificate, $key] = $leaf('allowedName', $constrained, $constrainedKey);
        $case('name-constrained leaf', [$certificate, $constrained], $key, 'allowed.example');
        [$certificate, $key] = $leaf('bankName', $constrained, $constrainedKey);
        $case('name constraint violated', [$certificate, $constrained], $key, 'bank.example');
        [$certificate, $key] = $leaf('indefiniteNames', $constrained, $constrainedKey);
        $case('indefinite-length subjectAltName', [$certificate, $constrained], $key, 'bank.example');
        $case('indefinite-length subjectAltName for its permitted name', [$certificate, $constrained], $key, 'allowed.example');
        [$certificate, $key] = $leaf('trailingNames', $constrained, $constrainedKey);
        $case('subjectAltName with trailing bytes', [$certificate, $constrained], $key, 'bank.example');
        [$certificate, $key] = $leaf('truncatedNames', $constrained, $constrainedKey);
        $case('subjectAltName with a truncated length', [$certificate, $constrained], $key, 'bank.example');
        [$certificate, $key] = $leaf('overlongNames', $constrained, $constrainedKey);
        $case('subjectAltName longer than its extension', [$certificate, $constrained], $key, 'bank.example');
        [$certificate, $key] = $leaf('allowedName', $constrained, $constrainedKey);
        $smuggled = self::wrap(0x24, self::wrap(0x04, self::wrap(0x30, self::dnsName('allowed.example')) . self::dnsName('bank.example')));
        $case('subjectAltName in a constructed OCTET STRING under a name-constrained CA', [self::withExtensionValue(self::der($certificate), $constrainedKey, $smuggled), $constrained], $key, 'bank.example');
        [$certificate, $key] = $leaf('nulName', $root, $rootKey);
        $case('a name with a NUL after the host', [$certificate], $key);
        [$certificate, $key] = $leaf('utf8Name', $root, $rootKey);
        $case('a UTF-8 name for a host of the same bytes', [$certificate], $key, "b\xc3\xbccher.test");
        [$certificate, $key] = $leaf('latin1Name', $root, $rootKey);
        $case('a Latin-1 name for a host of the same bytes', [$certificate], $key, "b\xfccher.test");
        [$certificate, $key] = $leaf('utf8Wildcard', $root, $rootKey);
        $case('a UTF-8 wildcard name', [$certificate], $key, "a.b\xc3\xbccher.test");
        [$certificate, $key] = $leaf('utf8Name', $root, $rootKey);
        $case('a UTF-8 name for a host that differs in case', [$certificate], $key, "B\xc3\xbccher.test");

        foreach ([[1024, 'sha512', 62, OPENSSL_ALGO_SHA512], [512, 'sha256', 30, OPENSSL_ALGO_SHA256], [2048, 'sha256', 32, OPENSSL_ALGO_SHA256]] as [$bits, $hash, $saltLength, $digest]) {
            $pssKey = self::rsaKey($config, $bits);
            $plain = self::sign(['commonName' => sprintf('psr-components %d-bit RSA-PSS intermediate', $bits)], $pssKey, $root, $rootKey, $config, 'authority', ++$serial);
            [$certificate, $key] = $leaf('localhost', $plain, $pssKey);
            $case(sprintf('%d-bit RSA-PSS intermediate', $bits), [self::resign(self::der($certificate), $pssKey, self::rsaPssAlgorithm($hash, $saltLength), $digest), self::withRsaPssKeyUnder(self::der($plain), $rootKey)], $key);
        }

        [$certificate, $key] = $leaf('localhost', $rsaIntermediate, $rsaKey);
        $case('RSA-RIPEMD160 leaf', [self::resign(self::der($certificate), $rsaKey, self::wrap(0x30, "\x06\x06\x2b\x24\x03\x03\x01\x02\x05\x00"), OPENSSL_ALGO_RMD160, OPENSSL_PKCS1_PADDING), $rsaIntermediate], $key);
        $case('RSA-PSS leaf with SHA-1 named by sha1WithRSAEncryption', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('sha1WithRSAEncryption'), OPENSSL_ALGO_SHA1), $rsaIntermediate], $key);
        $case('RSA-PSS leaf with SHA-1 named by sha1WithRSA', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('sha1WithRSA'), OPENSSL_ALGO_SHA1), $rsaIntermediate], $key);
        $case('RSA-PSS leaf with MD5 named by md5WithRSAEncryption', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('md5WithRSAEncryption'), OPENSSL_ALGO_MD5), $rsaIntermediate], $key);
        $case('RSA-PSS RIPEMD-160 leaf', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('ripemd160'), OPENSSL_ALGO_RMD160), $rsaIntermediate], $key);
        $case('RSA-PSS SHA-224 leaf', [self::resign(self::der($certificate), $rsaKey, self::rsaPssAlgorithm('sha224'), OPENSSL_ALGO_SHA224), $rsaIntermediate], $key);
        $edwardsKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519, 'config' => $config]);

        if ($edwardsKey === false) {
            throw new RuntimeException('OpenSSL could not create an Ed25519 key: ' . openssl_error_string());
        }

        $case('Ed25519 leaf', [self::sign(['commonName' => 'psr-components validation leaf'], $edwardsKey, $root, $rootKey, $config, 'localhost', ++$serial, 'sha256', 'null')], $edwardsKey);

        OpenSslErrors::drain();

        return self::$validation = $cases;
    }

    /** @var array<string, array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: Tls, env: array<string, string>}>|null */
    private static ?array $laxer = null;

    /**
     * @return array<string, array{chain: list<string>, chainFile: string, keyFile: string, host: string, tls: Tls, env: array<string, string>}>
     */
    public static function laxer(): array
    {
        if (self::$laxer !== null) {
            return self::$laxer;
        }

        $directory = self::directory('laxer');
        $config = $directory . '/openssl.cnf';
        file_put_contents($config, implode("\n", ['[req]', 'distinguished_name = dn', '[dn]', '[authority]', 'basicConstraints = critical, CA:TRUE', 'keyUsage = critical, keyCertSign, cRLSign', '[leaf]', 'basicConstraints = CA:FALSE', 'subjectAltName = DNS:localhost', 'extendedKeyUsage = serverAuth', '']));
        $level = $directory . '/security-level-3.cnf';
        file_put_contents($level, implode("\n", ['openssl_conf = openssl_init', '[openssl_init]', 'ssl_conf = ssl_sect', '[ssl_sect]', 'system_default = system_default_sect', '[system_default_sect]', 'CipherString = DEFAULT:@SECLEVEL=3', '']));

        $serial = 500;
        $rootKey = self::key($config);
        $root = self::sign(['commonName' => 'psr-components laxer root'], $rootKey, null, $rootKey, $config, 'authority', ++$serial);
        $rootFile = $directory . '/root.pem';
        openssl_x509_export_to_file($root, $rootFile);
        $cases = [];
        $case = static function (string $name, array $chain, OpenSSLAsymmetricKey $key, string $caFile, array $env = []) use ($directory, $config, &$cases): void {
            $chain = array_map(self::der(...), $chain);
            $slug = substr(hash('sha256', $name), 0, 16);
            $chainFile = $directory . '/' . $slug . '.chain.pem';
            $keyFile = $directory . '/' . $slug . '.key';
            file_put_contents($chainFile, implode('', array_map(self::pem(...), $chain)));
            openssl_pkey_export_to_file($key, $keyFile, null, ['config' => $config]);
            $cases[$name] = ['chain' => array_values($chain), 'chainFile' => $chainFile, 'keyFile' => $keyFile, 'host' => 'localhost', 'tls' => new Tls(caFile: $caFile), 'env' => $env];
        };

        $weakKey = self::rsaKey($config, 1024);
        $weak = self::sign(['commonName' => 'psr-components laxer 1024-bit intermediate'], $weakKey, $root, $rootKey, $config, 'authority', ++$serial);
        $storeFile = $directory . '/root-and-1024-bit-intermediate.pem';
        file_put_contents($storeFile, self::pem(self::der($root)) . self::pem(self::der($weak)));
        $leafKey = self::key($config);
        $case('trust-store certificate strength', [self::sign(['commonName' => 'psr-components laxer leaf'], $leafKey, $weak, $weakKey, $config, 'leaf', ++$serial)], $leafKey, $storeFile);

        [$issuer, $issuerKey, $intermediates] = [$root, $rootKey, []];

        for ($depth = 1; $depth <= 9; ++$depth) {
            $key = self::key($config);
            $issuer = self::sign(['commonName' => 'psr-components laxer intermediate ' . $depth], $key, $issuer, $issuerKey, $config, 'authority', ++$serial);
            $issuerKey = $key;
            array_unshift($intermediates, $issuer);
        }

        $leafKey = self::key($config);
        $case('chain depth above 9', [self::sign(['commonName' => 'psr-components laxer leaf'], $leafKey, $issuer, $issuerKey, $config, 'leaf', ++$serial), ...$intermediates], $leafKey, $rootFile);

        $leafKey = self::rsaKey($config, 2048);
        $case('OpenSSL security level above 2', [self::sign(['commonName' => 'psr-components laxer leaf'], $leafKey, $root, $rootKey, $config, 'leaf', ++$serial)], $leafKey, $rootFile, ['OPENSSL_CONF' => $level]);

        OpenSslErrors::drain();

        return self::$laxer = $cases;
    }

    public static function directory(string $name): string
    {
        $directory = sys_get_temp_dir() . '/psr-components-http-client/' . $name . '-' . getmypid();

        if (!is_dir($directory)) {
            mkdir($directory, 0o700, true);

            if (self::$directories === []) {
                $pid = getmypid();
                register_shutdown_function(static function () use ($pid): void {
                    if (getmypid() === $pid) {
                        array_map(self::remove(...), self::$directories);
                    }
                });
            }

            self::$directories[] = $directory;
        }

        return $directory;
    }

    public static function withSubjectAltName(string $value): string
    {
        $config = self::directory('subject-alt-name') . '/openssl.cnf';
        file_put_contents($config, implode("\n", ['[req]', 'distinguished_name = dn', '[dn]', '[leaf]', 'subjectAltName = ' . self::rawExtension($value), '']));
        $key = self::key($config);

        return self::der(self::sign(['commonName' => 'psr-components subjectAltName leaf'], $key, null, $key, $config, 'leaf', 1));
    }

    public static function dnsName(string $name): string
    {
        return "\x82" . chr(strlen($name)) . $name;
    }

    /**
     * @template T
     * @param array<string, string> $env
     * @param Closure(): T $call
     * @return T
     */
    public static function withEnvironment(array $env, Closure $call): mixed
    {
        $previous = [];

        foreach ($env as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        try {
            return $call();
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public static function der(OpenSSLCertificate $certificate): string
    {
        openssl_x509_export($certificate, $pem);

        return (string) base64_decode((string) preg_replace('/-----[A-Z ]+-----|\s/', '', (string) $pem), true);
    }

    public static function pem(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
    }

    public static function rsaPssAlgorithm(?string $hash, ?int $saltLength = null): string
    {
        $sha1 = "\x06\x05\x2b\x0e\x03\x02\x1a";
        $md5 = "\x06\x08\x2a\x86\x48\x86\xf7\x0d\x02\x05";
        $parameters = match ($hash) {
            null => '',
            'sha1' => self::pssParameters($sha1, 20),
            'md5' => self::pssParameters($md5, 16),
            'sha224' => self::pssParameters("\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x04", 28),
            'sha256' => self::pssParameters("\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x01", $saltLength ?? 32),
            'sha512' => self::pssParameters("\x06\x09\x60\x86\x48\x01\x65\x03\x04\x02\x03", $saltLength ?? 64),
            'ripemd160' => self::pssParameters("\x06\x05\x2b\x24\x03\x02\x01", 20),
            'sha1WithRSAEncryption' => self::pssParameters("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x05", 20, $sha1),
            'sha1WithRSA' => self::pssParameters("\x06\x05\x2b\x0e\x03\x02\x1d", 20, $sha1),
            'md5WithRSAEncryption' => self::pssParameters("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x04", 16, $md5),
            default => throw new RuntimeException('No RSA-PSS parameters for ' . $hash),
        };

        return self::wrap(0x30, self::RSA_PSS . self::wrap(0x30, $parameters));
    }

    public static function resign(string $der, OpenSSLAsymmetricKey $issuerKey, string $algorithm, int $digest, int $padding = OPENSSL_PKCS1_PSS_PADDING): string
    {
        [$tbs] = self::children($der);
        $fields = self::children($tbs);
        $fields[2] = $algorithm;
        $tbs = self::wrap(0x30, implode('', $fields));

        if (!openssl_sign($tbs, $signature, $issuerKey, $digest, $padding) || !is_string($signature)) {
            throw new RuntimeException('Could not re-sign a test certificate: ' . openssl_error_string());
        }

        return self::wrap(0x30, $tbs . $algorithm . self::wrap(0x03, "\x00" . $signature));
    }

    public static function withRsaPssKey(): string
    {
        $config = self::directory('rsa-pss-key') . '/openssl.cnf';
        file_put_contents($config, implode("\n", ['[req]', 'distinguished_name = dn', '[dn]', '[leaf]', 'subjectAltName = DNS:leaf.test', '']));
        $key = self::rsaKey($config, 2048);
        [$tbs, $algorithm, $signature] = self::children(self::der(self::sign(['commonName' => 'psr-components RSA-PSS key'], $key, null, $key, $config, 'leaf', 1)));
        $fields = self::children($tbs);
        [, $subjectPublicKey] = self::children($fields[6]);
        $fields[6] = self::wrap(0x30, self::wrap(0x30, self::RSA_PSS) . $subjectPublicKey);

        return self::wrap(0x30, self::wrap(0x30, implode('', $fields)) . $algorithm . $signature);
    }

    public static function withRsaPssKeyUnder(string $der, OpenSSLAsymmetricKey $issuerKey): string
    {
        [$tbs, $algorithm] = self::children($der);
        $fields = self::children($tbs);
        [, $subjectPublicKey] = self::children($fields[6]);
        $fields[6] = self::wrap(0x30, self::wrap(0x30, self::RSA_PSS) . $subjectPublicKey);
        $tbs = self::wrap(0x30, implode('', $fields));

        if (!openssl_sign($tbs, $signed, $issuerKey, OPENSSL_ALGO_SHA256) || !is_string($signed)) {
            throw new RuntimeException('Could not re-sign a test certificate: ' . openssl_error_string());
        }

        return self::wrap(0x30, $tbs . $algorithm . self::wrap(0x03, "\x00" . $signed));
    }

    public static function withExtensionValue(string $der, ?OpenSSLAsymmetricKey $issuerKey, string $extnValue): string
    {
        [$tbs, $algorithm, $signature] = self::children($der);
        $fields = self::children($tbs);
        $last = count($fields) - 1;
        [$sequence] = self::children($fields[$last]);
        $extensions = array_map(static function (string $extension) use ($extnValue): string {
            $parts = self::children($extension);

            if ($parts[0] !== "\x06\x03\x55\x1d\x11") {
                return $extension;
            }

            $parts[count($parts) - 1] = $extnValue;

            return self::wrap(0x30, implode('', $parts));
        }, self::children($sequence));
        $fields[$last] = self::wrap(0xa3, self::wrap(0x30, implode('', $extensions)));
        $tbs = self::wrap(0x30, implode('', $fields));

        if ($issuerKey === null) {
            return self::wrap(0x30, $tbs . $algorithm . $signature);
        }

        if (!openssl_sign($tbs, $signed, $issuerKey, OPENSSL_ALGO_SHA256) || !is_string($signed)) {
            throw new RuntimeException('Could not re-sign a test certificate: ' . openssl_error_string());
        }

        return self::wrap(0x30, $tbs . $algorithm . self::wrap(0x03, "\x00" . $signed));
    }

    public static function withLongFormExtensionsLength(string $der): string
    {
        [$tbs, $algorithm, $signature] = self::children($der);
        $fields = self::children($tbs);
        $last = count($fields) - 1;
        [$start, $end] = self::element($fields[$last], 0);

        if ($fields[$last][0] !== "\xa3" || $end - $start >= 0x80) {
            throw new RuntimeException('The test certificate has no short extensions block to lengthen.');
        }

        $fields[$last] = "\xa3\x81" . chr($end - $start) . substr($fields[$last], $start);

        return self::wrap(0x30, self::wrap(0x30, implode('', $fields)) . $algorithm . $signature);
    }

    private static function pssParameters(string $hash, int $saltLength, ?string $maskHash = null): string
    {
        $mask = self::wrap(0x30, ($maskHash ?? $hash) . "\x05\x00");

        return self::wrap(0xa0, self::wrap(0x30, $hash . "\x05\x00")) . self::wrap(0xa1, self::wrap(0x30, "\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x08" . $mask)) . self::wrap(0xa2, "\x02\x01" . chr($saltLength));
    }

    /** @return list<string> */
    private static function children(string $der): array
    {
        [$offset, $end] = self::element($der, 0);
        $children = [];

        while ($offset < $end) {
            [, $next] = self::element($der, $offset);
            $children[] = substr($der, $offset, $next - $offset);
            $offset = $next;
        }

        return $children;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::remove($path . '/' . $entry);
            }

            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    private static function rawExtension(string $value): string
    {
        return 'DER:' . implode(':', str_split(bin2hex($value), 2));
    }

    private static function hashDirectory(string $directory, OpenSSLCertificate $certificate): void
    {
        if (!is_dir($directory)) {
            mkdir($directory, 0o700);
        }

        $parsed = openssl_x509_parse($certificate);
        openssl_x509_export_to_file($certificate, $directory . '/' . ($parsed === false ? '' : $parsed['hash']) . '.0');
    }

    private static function redate(OpenSSLCertificate $certificate, OpenSSLAsymmetricKey $issuerKey, int $notBefore, int $notAfter): string
    {
        $der = self::der($certificate);
        $parsed = openssl_x509_parse($certificate);
        [$tbsStart] = self::element($der, 0);
        [, $tbsEnd] = self::element($der, $tbsStart);
        [, $algorithmEnd] = self::element($der, $tbsEnd);
        $tbs = substr($der, $tbsStart, $tbsEnd - $tbsStart);
        $from = "\x17\x0d" . ($parsed === false ? '' : $parsed['validFrom']);
        $to = "\x17\x0d" . ($parsed === false ? '' : $parsed['validTo']);

        if (substr_count($tbs, $from) !== 1 || substr_count($tbs, $to) !== 1) {
            throw new RuntimeException('Could not find the validity of a test certificate.');
        }

        $tbs = strtr($tbs, [$from => "\x17\x0d" . gmdate('ymdHis', $notBefore) . 'Z', $to => "\x17\x0d" . gmdate('ymdHis', $notAfter) . 'Z']);

        if (!openssl_sign($tbs, $signature, $issuerKey, OPENSSL_ALGO_SHA256) || !is_string($signature)) {
            throw new RuntimeException('Could not re-sign a test certificate: ' . openssl_error_string());
        }

        return self::wrap(0x30, $tbs . substr($der, $tbsEnd, $algorithmEnd - $tbsEnd) . self::wrap(0x03, "\x00" . $signature));
    }

    /** @return array{int, int} */
    private static function element(string $der, int $offset): array
    {
        $length = ord($der[$offset + 1]);
        $start = $offset + 2;

        if ($length >= 0x80) {
            $bytes = $length & 0x7F;
            $length = (int) hexdec(bin2hex(substr($der, $start, $bytes)));
            $start += $bytes;
        }

        return [$start, $start + $length];
    }

    public static function wrap(int $tag, string $content): string
    {
        $length = strlen($content);
        $encoded = $length < 0x80 ? chr($length) : chr(0x80 | strlen(ltrim(pack('N', $length), "\x00"))) . ltrim(pack('N', $length), "\x00");

        return chr($tag) . $encoded . $content;
    }

    private static function rsaKey(string $config, int $bits): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits, 'config' => $config]);

        if ($key === false) {
            throw new RuntimeException('OpenSSL could not create a key: ' . openssl_error_string());
        }

        return $key;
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
    private static function sign(array $subject, OpenSSLAsymmetricKey $key, ?OpenSSLCertificate $issuer, OpenSSLAsymmetricKey $issuerKey, string $config, string $extensions, int $serial, string $digest = 'sha256', ?string $requestDigest = null): OpenSSLCertificate
    {
        $options = ['config' => $config, 'digest_alg' => $digest, 'x509_extensions' => $extensions];
        $request = openssl_csr_new($subject, $key, ['digest_alg' => $requestDigest ?? $digest] + $options);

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
