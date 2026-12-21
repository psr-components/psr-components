<?php

declare(strict_types=1);

use PhpFuzzer\Config;
use PsrComponents\Http\Client\Internal\Io\Quietly;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Tools\Fuzz\MutatorWarnings;

require __DIR__ . '/../../vendor/autoload.php';

/** @var Config $config */
$config->setTarget(static function (string $input): void {
    static $mutatorWarnings = MutatorWarnings::ignore();

    $names = CertificateValidator::subjectAltNames($input);
    $certificate = openssl_x509_read("-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($input), 64, "\n") . "-----END CERTIFICATE-----\n");
    [$parsed] = Quietly::run(static fn(): array|false => $certificate === false ? false : openssl_x509_parse($certificate));

    OpenSslErrors::drain();

    if (!is_array($parsed)) {
        throw new LogicException('The validator read subjectAltName entries from a certificate that openssl_x509_parse() cannot read.');
    }

    $listed = (string) ($parsed['extensions']['subjectAltName'] ?? '');
    $offset = 0;

    foreach ($names as [$tag, $value]) {
        $entry = $tag === 0x82 ? 'DNS:' . $value : 'IP Address:' . match (strlen($value)) {
            4 => (string) inet_ntop($value),
            16 => implode(':', array_map(static fn(int $group): string => sprintf('%X', $group), array_values((array) unpack('n8', $value)))),
            default => sprintf('<invalid length=%d>', strlen($value)),
        };
        $found = false;

        for ($at = strpos($listed, $entry, $offset); $at !== false; $at = strpos($listed, $entry, $at + 1)) {
            $end = $at + strlen($entry);

            if (($at === 0 || substr($listed, $at - 2, 2) === ', ') && ($end === strlen($listed) || substr($listed, $end, 2) === ', ')) {
                $found = true;
                $offset = $end;

                break;
            }
        }

        if (!$found) {
            throw new LogicException(sprintf('The validator read %s, which openssl_x509_parse() does not report in that place: %s', bin2hex($entry), bin2hex($listed)));
        }
    }
});
$config->setAllowedExceptions([HandshakeFailure::class]);
$config->setMaxLen(4096);
