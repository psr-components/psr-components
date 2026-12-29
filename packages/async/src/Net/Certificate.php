<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Exceptions\MissingExtension;
use PsrComponents\Async\Internal\Extensions;
use PsrComponents\Async\Internal\Warnings;
use SensitiveParameter;
use SensitiveParameterValue;

final readonly class Certificate
{
    /**
     * @internal
     *
     * @var SensitiveParameterValue<?string>
     */
    public SensitiveParameterValue $passphrase;

    public function __construct(public string $chainFile, public string $keyFile, #[SensitiveParameter] ?string $passphrase = null)
    {
        if (Extensions::missing('openssl')) {
            throw new MissingExtension('openssl');
        }

        $chain = self::contents('chainFile', $chainFile);
        $key = self::contents('keyFile', $keyFile);
        [$certificate] = Warnings::collect(static fn(): OpenSSLCertificate|false => openssl_x509_read($chain));

        if (!$certificate instanceof OpenSSLCertificate) {
            throw new InvalidOption('chainFile', sprintf("must hold PEM certificates, the server's own first, and %s holds none", $chainFile));
        }

        Warnings::start();

        try {
            $private = openssl_pkey_get_private($key, $passphrase);
        } finally {
            Warnings::stop();
        }

        if (!$private instanceof OpenSSLAsymmetricKey) {
            throw preg_match('/ENCRYPTED/', $key) === 1
                ? new InvalidOption('passphrase', sprintf('does not open the encrypted key in %s; pass the passphrase it was encrypted with', $keyFile))
                : new InvalidOption('keyFile', sprintf('must hold a PEM private key, and %s holds none', $keyFile));
        }

        if (!openssl_x509_check_private_key($certificate, $private)) {
            throw new InvalidOption('keyFile', sprintf('must hold the key of the first certificate in %s, and %s holds another', $chainFile, $keyFile));
        }

        $this->passphrase = new SensitiveParameterValue($passphrase);
    }

    private static function contents(string $option, string $path): string
    {
        $contents = false;

        if (is_file($path)) {
            Warnings::start();

            try {
                $contents = file_get_contents($path);
            } finally {
                Warnings::stop();
            }
        }

        return $contents !== false ? $contents : throw new InvalidOption($option, sprintf('must name a PEM file this process can read, not %s', var_export($path, true)));
    }
}
