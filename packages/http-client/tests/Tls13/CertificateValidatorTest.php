<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\CertificateValidator;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\OpenSslErrors;
use PsrComponents\Http\Client\Internal\Tls13\TrustStore;
use PsrComponents\Http\Client\Tests\Support\Certificates;
use PsrComponents\Http\Client\Tls;

/** @return list<string> */
function certificateChildPhp(): array
{
    return [PHP_BINARY, '-d', 'openssl.cafile=' . ini_get('openssl.cafile'), '-d', 'openssl.capath=' . ini_get('openssl.capath')];
}

/**
 * @param list<string> $command
 * @param array<string, string> $env
 */
function certificateChildOutput(array $command, array $env): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);

    if (!is_resource($process)) {
        return '';
    }

    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return $output;
}

/** @param list<string> $chain */
function certificateRejection(Tls $tls, array $chain, string $host): ?HandshakeFailure
{
    $leftovers = glob(sys_get_temp_dir() . '/psr-tls13-*') ?: [];

    OpenSslErrors::drain();

    try {
        new CertificateValidator($tls)->validate($chain, $host);
        $failure = null;
    } catch (HandshakeFailure $caught) {
        $failure = $caught;
    }

    expect(openssl_error_string())->toBeFalse()
        ->and(glob(sys_get_temp_dir() . '/psr-tls13-*') ?: [])->toBe($leftovers);

    return $failure;
}

function certificateCaseRejection(string $name): ?HandshakeFailure
{
    $case = Certificates::validation()[$name];

    return Certificates::withEnvironment($case['env'], static fn(): ?HandshakeFailure => certificateRejection($case['tls'], $case['chain'], $case['host']));
}

/**
 * @param list<string> $chain
 * @param array<string, string> $env
 */
function certificateValidationInChild(array $chain, ?string $caFile, ?string $caPath, array $env, ?int $fileSizeLimit = null): string
{
    $directory = sys_get_temp_dir() . '/psr-components-http-client';

    if (!is_dir($directory)) {
        mkdir($directory, 0o700, true);
    }

    $input = (string) tempnam($directory, 'chain');
    file_put_contents($input, json_encode(['chain' => array_map(base64_encode(...), $chain), 'caFile' => $caFile, 'caPath' => $caPath, 'limit' => $fileSizeLimit], JSON_THROW_ON_ERROR));
    $script = <<<'PHP'
        $input = json_decode((string) file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
        if ($input['limit'] !== null) {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            posix_setrlimit(POSIX_RLIMIT_FSIZE, $input['limit'], $input['limit']);
        }
        try {
            new PsrComponents\Http\Client\Internal\Tls13\CertificateValidator(new PsrComponents\Http\Client\Tls(caFile: $input['caFile'], caPath: $input['caPath']))
                ->validate(array_map(static fn(string $der): string => (string) base64_decode($der, true), $input['chain']), 'localhost');
            echo 'accepted';
        } catch (PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure $failure) {
            echo $failure->alert->name, ': ', $failure->getMessage();
        }
        echo openssl_error_string() === false ? ' (queue clean)' : ' (queue dirty)';
        PHP;
    $command = [...certificateChildPhp(), '-d', 'display_errors=stdout', '-r', 'require ' . var_export(dirname(__DIR__, 4) . '/vendor/autoload.php', true) . ';' . $script, $input];
    $output = certificateChildOutput($command, $env);
    unlink($input);

    return $output;
}

/** @return array<string, array{?Alert, list<string>}> */
function certificateExpectations(): array
{
    $verify = 'did not verify';
    $malformed = 'subjectAltName extension that is not valid DER';
    $leaf = '/CN=psr-components validation leaf';

    return [
        'leaf from the root' => [null, []],
        'leaf from an intermediate' => [null, []],
        'intermediates out of order' => [null, []],
        'an extra unrelated certificate' => [null, []],
        'the root included' => [null, []],
        'expired' => [Alert::CertificateExpired, [$leaf . ' expired on ', ' UTC']],
        'not yet valid' => [Alert::BadCertificate, [$leaf . ' is not valid until ', ' UTC']],
        'clientAuth only' => [Alert::BadCertificate, [$verify]],
        'unknown root' => [Alert::BadCertificate, [$verify]],
        'common name only' => [Alert::BadCertificate, ['not valid for localhost', 'no subjectAltName entries']],
        'wildcard leftmost' => [null, []],
        'wildcard over two labels' => [Alert::BadCertificate, ['not valid for a.b.example.test', 'DNS:*.example.test']],
        'wildcard on a two-label name' => [Alert::BadCertificate, ['not valid for www.test', 'DNS:*.test']],
        'partial wildcard' => [Alert::BadCertificate, ['not valid for foo.example.test', 'DNS:f*.example.test']],
        'uppercase host' => [null, []],
        'trailing-dot host' => [Alert::BadCertificate, ['not valid for localhost.', 'DNS:localhost']],
        'trailing-dot name' => [null, []],
        'IPv4 host' => [null, []],
        'bracketed IPv6 host' => [null, []],
        'IP host against a DNS name' => [Alert::BadCertificate, ['not valid for 127.0.0.1', 'DNS:127.0.0.1']],
        '1024-bit RSA leaf' => [Alert::BadCertificate, ['1024-bit RSA key', '2048']],
        'insecure' => [null, []],
        'no trust store' => [Alert::UnknownCa, ['new Tls(caFile:']],
        'system trust from SSL_CERT_FILE' => [null, []],
        'system trust from SSL_CERT_DIR' => [null, []],
        'caPath' => [null, []],
        'caFile ignores the default directory' => [Alert::BadCertificate, [$verify]],
        'SHA-1 intermediate' => [Alert::BadCertificate, ['/CN=psr-components SHA-1 intermediate is signed with ecdsa-with-SHA1']],
        '1024-bit intermediate' => [Alert::BadCertificate, ['/CN=psr-components 1024-bit intermediate has a 1024-bit RSA key', '2048']],
        'SHA-1 root included' => [null, []],
        'self-issued SHA-1 intermediate' => [Alert::BadCertificate, ['/CN=psr-components self-issued intermediate is signed with ecdsa-with-SHA1']],
        'caPath ignores the default file' => [Alert::BadCertificate, [$verify]],
        'RSA-PSS SHA-256 leaf' => [null, []],
        'RSA-PSS SHA-1 leaf' => [Alert::BadCertificate, [$leaf . ' is signed with RSASSA-PSS with SHA-1']],
        'RSA-PSS SHA-1 leaf with explicit parameters' => [Alert::BadCertificate, [$leaf . ' is signed with RSASSA-PSS with SHA-1']],
        'RSA-PSS MD5 leaf' => [Alert::BadCertificate, [$leaf . ' is signed with RSASSA-PSS with MD5']],
        'expired intermediate' => [Alert::BadCertificate, [$verify]],
        'an expired unrelated extra certificate' => [null, []],
        'name-constrained leaf' => [null, []],
        'name constraint violated' => [Alert::BadCertificate, [$verify]],
        'indefinite-length subjectAltName' => [Alert::BadCertificate, [$malformed]],
        'indefinite-length subjectAltName for its permitted name' => [Alert::BadCertificate, [$malformed]],
        'subjectAltName with trailing bytes' => [Alert::BadCertificate, [$malformed]],
        'subjectAltName with a truncated length' => [Alert::BadCertificate, [$malformed]],
        'subjectAltName longer than its extension' => [Alert::BadCertificate, [$malformed]],
        'subjectAltName in a constructed OCTET STRING under a name-constrained CA' => [Alert::BadCertificate, [$malformed]],
        'a name with a NUL after the host' => [Alert::BadCertificate, ['not valid for localhost']],
        'a UTF-8 name for a host of the same bytes' => [Alert::BadCertificate, ['not valid for b\xc3\xbccher.test; it lists DNS:b\xc3\xbccher.test', 'xn--']],
        'a Latin-1 name for a host of the same bytes' => [Alert::BadCertificate, ['not valid for b\xfccher.test', 'xn--']],
        'a UTF-8 wildcard name' => [Alert::BadCertificate, ['not valid for a.b\xc3\xbccher.test; it lists DNS:*.b\xc3\xbccher.test', 'xn--']],
        'a UTF-8 name for a host that differs in case' => [Alert::BadCertificate, ['not valid for B\xc3\xbccher.test', 'xn--']],
        '1024-bit RSA-PSS intermediate' => [Alert::BadCertificate, ['/CN=psr-components 1024-bit RSA-PSS intermediate has a 1024-bit RSA-PSS key', '2048']],
        '512-bit RSA-PSS intermediate' => [Alert::BadCertificate, ['/CN=psr-components 512-bit RSA-PSS intermediate has a 512-bit RSA-PSS key', '2048']],
        '2048-bit RSA-PSS intermediate' => [null, []],
        'RSA-RIPEMD160 leaf' => [Alert::BadCertificate, [$leaf . ' is signed with RSA-RIPEMD160, which this client does not accept']],
        'RSA-PSS leaf with SHA-1 named by sha1WithRSAEncryption' => [Alert::BadCertificate, [$leaf . ' is signed with RSASSA-PSS with the hash 1.2.840.113549.1.1.5, which this client does not accept']],
        'RSA-PSS leaf with SHA-1 named by sha1WithRSA' => [Alert::BadCertificate, [$leaf . ' is signed with RSASSA-PSS with the hash 1.3.14.3.2.29, which']],
        'RSA-PSS leaf with MD5 named by md5WithRSAEncryption' => [Alert::BadCertificate, [$leaf . ' is signed with RSASSA-PSS with the hash 1.2.840.113549.1.1.4, which']],
        'RSA-PSS RIPEMD-160 leaf' => [Alert::BadCertificate, [$leaf . ' is signed with RSASSA-PSS with RIPEMD-160, which']],
        'RSA-PSS SHA-224 leaf' => [null, []],
        'Ed25519 leaf' => [null, []],
    ];
}

it('has an expectation for every certificate case', function (): void {
    expect(array_keys(certificateExpectations()))->toBe(array_keys(Certificates::validation()));
});

it('validates server certificates', function (string $name, ?Alert $alert, array $fragments): void {
    $failure = certificateCaseRejection($name);

    expect($failure?->alert)->toBe($alert, $failure?->getMessage() ?? 'accepted');

    foreach ($fragments as $fragment) {
        expect($failure?->getMessage())->toContain($fragment);
    }
})->with(static function (): array {
    $rows = [];

    foreach (certificateExpectations() as $name => $expectation) {
        $rows[$name] = [$name, ...$expectation];
    }

    return $rows;
});

it('names the date a certificate stops or starts being valid', function (string $name, string $field): void {
    $case = Certificates::validation()[$name];
    $parsed = openssl_x509_parse(Certificates::pem($case['chain'][0]));
    $date = gmdate('Y-m-d H:i:s', is_array($parsed) && is_int($parsed[$field]) ? $parsed[$field] : 0) . ' UTC';

    expect(certificateCaseRejection($name)?->getMessage())->toContain($date);
})->with([
    'expired' => ['expired', 'validTo_time_t'],
    'not yet valid' => ['not yet valid', 'validFrom_time_t'],
]);

it('says a certificate outside its subjectAltName is not DER-encoded', function (): void {
    $leaf = Certificates::withLongFormExtensionsLength(Certificates::withSubjectAltName("\x30\x11" . Certificates::dnsName('allowed.example')));

    expect(fn(): array => CertificateValidator::subjectAltNames($leaf))->toThrow(function (HandshakeFailure $failure): void {
        expect($failure->alert)->toBe(Alert::BadCertificate)
            ->and($failure->getMessage())->toContain('is not DER-encoded')
            ->not->toContain('subjectAltName');
    });
});

it('reads the DNS names and IP addresses a certificate lists', function (): void {
    expect(CertificateValidator::subjectAltNames(Certificates::validation()['IPv4 host']['chain'][0]))->toBe([[0x87, "\x7f\x00\x00\x01"], [0x87, (string) inet_pton('::1')]])
        ->and(CertificateValidator::subjectAltNames(Certificates::validation()['wildcard leftmost']['chain'][0]))->toBe([[0x82, '*.example.test']])
        ->and(CertificateValidator::subjectAltNames(Certificates::validation()['common name only']['chain'][0]))->toBe([])
        ->and(CertificateValidator::subjectAltNames(Certificates::withSubjectAltName("\x30\x13" . Certificates::dnsName('allowed.example') . "\x81\x00")))->toBe([[0x82, 'allowed.example']])
        ->and(CertificateValidator::subjectAltNames(Certificates::withSubjectAltName("\x30\x05\x87\x03\x01\x02\x03")))->toBe([[0x87, "\x01\x02\x03"]]);
});

it('refuses a subjectAltName whose value is not a primitive OCTET STRING holding one SEQUENCE', function (string $extnValue): void {
    $leaf = Certificates::withExtensionValue(Certificates::withSubjectAltName("\x30\x11" . Certificates::dnsName('allowed.example')), null, $extnValue);

    expect(fn(): array => CertificateValidator::subjectAltNames($leaf))->toThrow(function (HandshakeFailure $failure): void {
        expect($failure->alert)->toBe(Alert::BadCertificate)
            ->and($failure->getMessage())->toContain('subjectAltName extension that is not valid DER');
    });

    expect(openssl_error_string())->toBeFalse();
})->with(static function (): array {
    $allowed = Certificates::dnsName('allowed.example');

    return [
        'a constructed OCTET STRING' => [Certificates::wrap(0x24, Certificates::wrap(0x04, Certificates::wrap(0x30, $allowed) . Certificates::dnsName('bank.example')))],
        'a SET in place of the SEQUENCE' => [Certificates::wrap(0x04, Certificates::wrap(0x31, $allowed))],
        'a context tag in place of the SEQUENCE' => [Certificates::wrap(0x04, Certificates::wrap(0xa0, $allowed))],
    ];
});

it('reads subjectAltName entries only from strict DER that OpenSSL reads the same way', function (string $value, string $fragment): void {
    $failure = null;

    try {
        CertificateValidator::subjectAltNames(Certificates::withSubjectAltName($value));
    } catch (HandshakeFailure $caught) {
        $failure = $caught;
    }

    expect($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain($fragment)
        ->and(openssl_error_string())->toBeFalse();
})->with(static function (): array {
    $name = Certificates::dnsName('allowed.example');
    $malformed = 'subjectAltName extension that is not valid DER';

    return [
        'an indefinite length' => ["\x30\x80" . $name . "\x00\x00" . Certificates::dnsName('bank.example'), $malformed],
        'a length byte of 0xff' => ["\x30\xff" . $name, $malformed],
        'a length in five bytes' => ["\x30\x85\x00\x00\x00\x00\x11" . $name, $malformed],
        'a length with a leading zero byte' => ["\x30\x82\x00\x11" . $name, $malformed],
        'a long-form length under 128' => ["\x30\x81\x11" . $name, $malformed],
        'a length past the end' => ["\x30\x20" . $name, $malformed],
        'a long-form length cut short' => ["\x30\x82\x00", $malformed],
        'a name without its length' => ["\x30\x12" . $name . "\x82", $malformed],
        'a name cut short' => ["\x30\x11\x82\x10allowed.example", $malformed],
        'bytes after the names' => ["\x30\x11" . $name . "\x00", $malformed],
        'a high tag number' => ["\x30\x04\x9f\x1f\x01\x61", $malformed],
        'a name hiding a second name' => ["\x30\x0c" . Certificates::dnsName('a, DNS:b.c'), 'entries read as "DNS:a, DNS:b.c" here but as "DNS:a", "DNS:b.c" by OpenSSL'],
        'a name with a comma and a space' => ["\x30\x06" . Certificates::dnsName('a, b'), 'entries read as "DNS:a, b" here but as "DNS:a" by OpenSSL'],
        'a constructed name' => ["\x30\x21" . Certificates::dnsName('allowed.example') . Certificates::wrap(0xa2, Certificates::wrap(0x04, 'bank.example')), 'entries read as "DNS:allowed.example" here but as "DNS:allowed.example", "DNS:bank.example" by OpenSSL'],
        'an entry OpenSSL cannot decode' => ["\x30\x02\x89\x00", 'entries read as nothing here but as something it cannot decode by OpenSSL'],
    ];
});

it('reads a certificate with a malformed validity time without a PHP warning', function (): void {
    $leaf = Certificates::validation()['leaf from the root']['chain'][0];
    $start = (int) strpos($leaf, "\x17\x0d");
    $malformed = substr_replace($leaf, "\x00", $start + 10, 1);
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        $names = CertificateValidator::subjectAltNames($malformed);
        $failure = certificateRejection(new Tls(caFile: Certificates::authority()['caFile']), [$malformed], 'localhost');
    } finally {
        restore_error_handler();
    }

    expect($start)->toBeGreaterThan(0)
        ->and($names)->toBe([[0x82, 'localhost']])
        ->and($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($warnings)->toBe([]);
});

it('names the IP addresses a certificate lists', function (): void {
    $case = Certificates::validation()['IPv4 host'];

    expect(certificateRejection($case['tls'], $case['chain'], '127.0.0.2')?->getMessage())
        ->toContain('not valid for 127.0.0.2')
        ->toContain('IP:127.0.0.1, IP:::1');
});

it('matches an IP host only against IP entries', function (string $host): void {
    $case = Certificates::validation()['IPv4 host'];

    expect(certificateRejection($case['tls'], $case['chain'], $host)?->alert)->toBe(Alert::BadCertificate);
})->with(['another IPv4 address' => ['10.0.0.1'], 'another IPv6 address' => ['[::2]'], 'a name' => ['localhost']]);

it('matches an unbracketed IPv6 host', function (): void {
    $case = Certificates::validation()['IPv4 host'];

    expect(certificateRejection($case['tls'], $case['chain'], '::1'))->toBeNull();
});

it('rejects a wildcard host label that is empty', function (): void {
    $case = Certificates::validation()['wildcard leftmost'];

    expect(certificateRejection($case['tls'], $case['chain'], '.example.test')?->alert)->toBe(Alert::BadCertificate);
});

it('rejects certificates it cannot read', function (Closure $chain, string $fragment): void {
    $failure = certificateRejection(new Tls(caFile: Certificates::authority()['caFile']), $chain(), 'localhost');

    expect($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain($fragment);
})->with([
    'no certificate' => [fn(): array => [], 'no certificate'],
    'a leaf that is not DER' => [fn(): array => ['not a certificate'], 'not a DER-encoded X.509 certificate'],
    'a leaf with trailing bytes' => [fn(): array => [Certificates::validation()['leaf from the root']['chain'][0] . "\x00"], 'not a DER-encoded X.509 certificate'],
    'a truncated leaf' => [fn(): array => [substr(Certificates::validation()['leaf from the root']['chain'][0], 0, -1)], 'not a DER-encoded X.509 certificate'],
    'an intermediate that is not DER' => [fn(): array => [Certificates::validation()['leaf from an intermediate']['chain'][0], 'garbage'], 'not a DER-encoded X.509 certificate'],
]);

it('rejects an EC key under 256 bits', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp224r1']);
    $request = $key === false ? false : openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
    $certificate = is_object($request) ? openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']) : false;

    if ($certificate === false) {
        throw new RuntimeException('OpenSSL could not create a P-224 certificate: ' . openssl_error_string());
    }

    $failure = certificateRejection(new Tls(caFile: Certificates::authority()['caFile']), [Certificates::der($certificate)], 'localhost');

    expect($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain('has a 224-bit EC key')->toContain('256');
});

it('never trusts its placeholder anchor, even for a leaf its key signed', function (): void {
    $directory = Certificates::directory('placeholder');

    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

    if ($key === false) {
        throw new RuntimeException('OpenSSL could not create a key: ' . openssl_error_string());
    }

    $options = new ReflectionMethod(CertificateValidator::class, 'configuration')->invoke(null, $directory . '/placeholder.cnf');
    $placeholder = new ReflectionMethod(CertificateValidator::class, 'issue')->invoke(null, $key, $options);
    $issuer = $placeholder instanceof OpenSSLCertificate ? $placeholder : false;
    $config = $directory . '/leaf.cnf';
    file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[leaf]\nbasicConstraints = CA:FALSE\nsubjectAltName = DNS:localhost\nextendedKeyUsage = serverAuth\n");
    $options = ['config' => $config, 'digest_alg' => 'sha256', 'x509_extensions' => 'leaf'];
    $leafKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]);
    $request = $leafKey === false ? false : openssl_csr_new(['commonName' => 'localhost'], $leafKey, $options);
    $leaf = is_object($request) && $issuer !== false ? openssl_csr_sign($request, $issuer, $key, 1, $options, 2) : false;

    if ($leaf === false) {
        throw new RuntimeException('OpenSSL could not sign a leaf with the placeholder key: ' . openssl_error_string());
    }

    $parsed = $issuer === false ? false : openssl_x509_parse($issuer);
    $cache = new ReflectionProperty(CertificateValidator::class, 'placeholder');
    $cache->setValue(null, $placeholder);

    try {
        $failure = certificateRejection(new Tls(caFile: Certificates::authority()['caFile']), [Certificates::der($leaf)], 'localhost');
    } finally {
        $cache->setValue(null, null);
    }

    expect($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain('did not verify')
        ->and($parsed === false ? null : $parsed['extensions']['basicConstraints'] ?? null)->toBe('CA:FALSE')
        ->and($parsed === false ? null : $parsed['extensions']['keyUsage'] ?? null)->toBe('Digital Signature');
});

it('refuses a caFile or caPath that has gone missing', function (string $option): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'psr-components-missing-');
    $tls = $option === 'caFile' ? new Tls(caFile: $path) : null;

    if ($option === 'caPath') {
        unlink($path);
        mkdir($path, 0o700);
        $tls = new Tls(caPath: $path);
        rmdir($path);
    } else {
        unlink($path);
    }

    $case = Certificates::validation()['leaf from the root'];
    $failure = Certificates::withEnvironment(['SSL_CERT_FILE' => Certificates::authority()['caFile']], static fn(): ?HandshakeFailure => certificateRejection($tls ?? new Tls(), $case['chain'], 'localhost'));

    expect($failure?->alert)->toBe(Alert::UnknownCa)
        ->and($failure?->getMessage())->toContain('the ' . $option . ' option points to ' . $path . ', which no longer exists');
})->with(['caFile', 'caPath']);

it('says when a caFile or caPath has become the wrong kind of path', function (string $option, string $now): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'psr-components-retyped-');

    if ($option === 'caFile') {
        $tls = new Tls(caFile: $path);
        unlink($path);
        mkdir($path, 0o700);
    } else {
        unlink($path);
        mkdir($path, 0o700);
        $tls = new Tls(caPath: $path);
        rmdir($path);
        touch($path);
    }

    try {
        $failure = certificateRejection($tls, Certificates::validation()['leaf from the root']['chain'], 'localhost');
    } finally {
        is_dir($path) ? rmdir($path) : unlink($path);
    }

    expect($failure?->alert)->toBe(Alert::UnknownCa)
        ->and($failure?->getMessage())->toContain('the ' . $option . ' option points to ' . $path . ', which ' . $now);
})->with([
    'a caFile that is now a directory' => ['caFile', 'is now a directory, not a file'],
    'a caPath that is now a file' => ['caPath', 'is now a file, not a directory'],
]);

it('validates a chain on a system without an OpenSSL configuration file', function (): void {
    $case = Certificates::validation()['leaf from the root'];

    expect(certificateValidationInChild($case['chain'], $case['tls']->caFile, null, ['OPENSSL_CONF' => '/missing/openssl.cnf']))->toBe('accepted (queue clean)');
});

it('fails closed when it cannot write its temporary files', function (): void {
    $case = Certificates::validation()['leaf from the root'];
    $output = certificateValidationInChild($case['chain'], null, __DIR__, ['SSL_CERT_FILE' => (string) $case['tls']->caFile], 0);

    expect($output)->toStartWith('InternalError: could not write')
        ->toEndWith(' (queue clean)')
        ->not->toContain('Warning');
})->skip(!function_exists('pcntl_signal') || !function_exists('posix_setrlimit'), 'needs pcntl and posix');

it('fails closed when it can write the chain but not its placeholder anchor', function (): void {
    $directory = Certificates::directory('anchor');

    $config = $directory . '/leaf.cnf';
    file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[leaf]\nsubjectAltName = DNS:localhost\n");
    $options = ['config' => $config, 'digest_alg' => 'null', 'x509_extensions' => 'leaf'];
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_ED25519, 'config' => $config]);
    $request = $key === false ? false : openssl_csr_new(['commonName' => 'x'], $key, $options);
    $leaf = is_object($request) ? openssl_csr_sign($request, null, $key, 1, $options, 1) : false;
    $placeholderKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $config]);

    if ($leaf === false || $placeholderKey === false) {
        throw new RuntimeException('OpenSSL could not create the test certificates: ' . openssl_error_string());
    }

    $placeholderOptions = new ReflectionMethod(CertificateValidator::class, 'configuration')->invoke(null, $directory . '/placeholder.cnf');
    $placeholder = new ReflectionMethod(CertificateValidator::class, 'issue')->invoke(null, $placeholderKey, $placeholderOptions);
    $anchorPem = $placeholder instanceof OpenSSLCertificate && openssl_x509_export($placeholder, $exported) ? (string) $exported : '';
    $der = Certificates::der($leaf);
    $self = $directory . '/self-signed.pem';
    file_put_contents($self, Certificates::pem($der));

    OpenSslErrors::drain();

    $limit = strlen(Certificates::pem($der)) + 16;
    $output = certificateValidationInChild([$der], null, __DIR__, ['SSL_CERT_FILE' => $self], $limit);

    expect($limit)->toBeLessThan(strlen($anchorPem))
        ->and(certificateValidationInChild([$der], null, null, ['SSL_CERT_FILE' => $self, 'SSL_CERT_DIR' => '/missing']))->toBe('accepted (queue clean)')
        ->and($output)->toStartWith('InternalError: could not write')
        ->toContain('placeholder.pem')
        ->toEndWith(' (queue clean)')
        ->not->toContain('Warning');
})->skip(!function_exists('pcntl_signal') || !function_exists('posix_setrlimit'), 'needs pcntl and posix');

it('refuses a key of a type it does not know and names the types it accepts', function (): void {
    $leaf = Certificates::validation()['leaf from the root']['chain'][0];
    $unknown = str_replace("\x06\x07\x2a\x86\x48\xce\x3d\x02\x01", "\x06\x07\x2a\x86\x48\xce\x3d\x02\x7f", $leaf);
    $failure = certificateRejection(new Tls(caFile: Certificates::authority()['caFile']), [$unknown], 'localhost');

    expect($unknown)->not->toBe($leaf)
        ->and($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain('has a key of a type this client does not accept (1.2.840.10045.2.127)')
        ->toContain('RSA and RSA-PSS keys of 2048 bits or more, EC keys of 256 bits or more, and Ed25519 and Ed448 keys');
});

it('refuses a DSA key, which OpenSSL can read', function (): void {
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_DSA, 'private_key_bits' => 2048]);
    $request = $key === false ? false : openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
    $certificate = is_object($request) ? openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']) : false;

    if ($certificate === false) {
        throw new RuntimeException('OpenSSL could not create a DSA certificate: ' . openssl_error_string());
    }

    $failure = certificateRejection(new Tls(caFile: Certificates::authority()['caFile']), [Certificates::der($certificate)], 'localhost');

    expect($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain('has a key of a type this client does not accept (1.2.840.10040.4.1)');
});

it('rejects a certificate whose key it cannot read', function (): void {
    $leaf = Certificates::validation()['leaf from the root']['chain'][0];
    $unreadable = str_replace("\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07", "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x7f", $leaf);
    $failure = certificateRejection(new Tls(caFile: Certificates::authority()['caFile']), [$unreadable], 'localhost');

    expect($unreadable)->not->toBe($leaf)
        ->and($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain('could not read the key');
});

it('accepts anything when verification is off', function (): void {
    expect(certificateRejection(Tls::insecure(), ['not a certificate'], 'anything'))->toBeNull();
});

it('gives OpenSSL\'s reason when it has one', function (): void {
    $case = Certificates::validation()['leaf from the root'];
    $failure = certificateRejection(new Tls(caFile: __FILE__), $case['chain'], 'localhost');

    expect($failure?->alert)->toBe(Alert::BadCertificate)
        ->and($failure?->getMessage())->toContain('did not verify')
        ->toContain(__FILE__);
});

it('ignores errors other OpenSSL calls left behind', function (): void {
    $case = Certificates::validation()['unknown root'];
    openssl_pkey_get_public('not a key');

    expect(fn() => new CertificateValidator($case['tls'])->validate($case['chain'], 'localhost'))->toThrow(HandshakeFailure::class, 'OpenSSL gave no reason')
        ->and(openssl_error_string())->toBeFalse();
});

it('reads a trailing dot on a certificate name as the TCP path does', function (string $host, bool $accepted): void {
    $case = Certificates::validation()['trailing-dot name'];

    expect(certificateRejection($case['tls'], $case['chain'], $host) === null)->toBe($accepted);
})->with(['the bare name' => ['localhost', true], 'the name with its dot' => ['localhost.', false]]);

it('takes trust from the Tls options before anything else', function (): void {
    expect(Certificates::withEnvironment(['SSL_CERT_FILE' => __FILE__], static fn(): ?array => TrustStore::for(new Tls(caFile: __FILE__, caPath: __DIR__))))
        ->toBe(['files' => [__FILE__], 'dirs' => [__DIR__]])
        ->and(TrustStore::for(new Tls(caFile: __FILE__)))->toBe(['files' => [__FILE__], 'dirs' => []])
        ->and(TrustStore::for(new Tls(caPath: __DIR__)))->toBe(['files' => [], 'dirs' => [__DIR__]]);
});

it('falls back to the locations OpenSSL is told about in the environment', function (): void {
    $missing = __DIR__ . '/missing';
    $env = ['SSL_CERT_FILE' => __FILE__, 'SSL_CERT_DIR' => implode(PATH_SEPARATOR, [__DIR__, $missing, dirname(__DIR__)])];

    expect(Certificates::withEnvironment($env, static fn(): ?array => TrustStore::for(new Tls())))->toBe(['files' => [__FILE__], 'dirs' => [__DIR__, dirname(__DIR__)]])
        ->and(Certificates::withEnvironment(['SSL_CERT_FILE' => $missing, 'SSL_CERT_DIR' => $missing], static fn(): ?array => TrustStore::for(new Tls())))->toBeNull()
        ->and(Certificates::withEnvironment(['SSL_CERT_FILE' => '', 'SSL_CERT_DIR' => ''], static fn(): ?array => TrustStore::for(new Tls())))->toBeNull();
});

it('falls back to the locations OpenSSL was built with', function (): void {
    $locations = openssl_get_cert_locations();
    $files = array_values(array_filter([$locations['default_cert_file']], is_file(...)));
    $dirs = array_values(array_filter([$locations['default_cert_dir']], is_dir(...)));

    $store = Certificates::withEnvironment(['SSL_CERT_FILE' => '', 'SSL_CERT_DIR' => ''], static function (): ?array {
        putenv('SSL_CERT_FILE');
        putenv('SSL_CERT_DIR');

        return TrustStore::for(new Tls());
    });

    expect($store)->toBe($files === [] && $dirs === [] ? null : ['files' => $files, 'dirs' => $dirs]);
});

it('reads openssl.cafile and openssl.capath when the Tls options leave them out', function (array $ini, string $tls, string $expected): void {
    $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
    $script = sprintf('require %s; echo json_encode(%s::for(%s));', var_export($autoload, true), TrustStore::class, $tls);
    $command = certificateChildPhp();

    foreach ($ini as $name => $value) {
        $command = [...$command, '-d', $name . '=' . $value];
    }

    $output = certificateChildOutput([...$command, '-r', $script], ['SSL_CERT_FILE' => '/missing', 'SSL_CERT_DIR' => '/missing']);

    expect($output)->toBe(str_replace(['__FILE__', '__DIR__'], [json_encode(__FILE__), json_encode(__DIR__)], $expected));
})->with([
    'both' => [['openssl.cafile' => __FILE__, 'openssl.capath' => __DIR__], 'new PsrComponents\\Http\\Client\\Tls()', '{"files":[__FILE__],"dirs":[__DIR__]}'],
    'capath beside a caFile option' => [['openssl.capath' => __DIR__], 'new PsrComponents\\Http\\Client\\Tls(caFile: ' . var_export(__FILE__, true) . ')', '{"files":[__FILE__],"dirs":[__DIR__]}'],
    'neither' => [[], 'new PsrComponents\\Http\\Client\\Tls()', 'null'],
]);

it('quotes at most eight of the names a certificate for another host lists, each escaped, and counts the rest', function (): void {
    $names = Certificates::dnsName("good.example\n\e[2J\e[31mFAKE LOG LINE") . implode('', array_map(static fn(int $i): string => Certificates::dnsName("n{$i}.example"), range(1, 20)));
    $leaf = Certificates::withSubjectAltName(Certificates::wrap(0x30, $names));
    $caFile = (string) tempnam(sys_get_temp_dir(), 'psr-components-leaf');
    file_put_contents($caFile, Certificates::pem($leaf));

    try {
        $failure = certificateRejection(new Tls(caFile: $caFile), [$leaf], 'other.example');
    } finally {
        unlink($caFile);
    }

    expect($failure?->alert)->toBe(Alert::BadCertificate)
        ->and(preg_match('/[^\x20-\x7e]/', (string) $failure?->getMessage()))->toBe(0)
        ->and($failure?->getMessage())->toContain('not valid for other.example; it lists DNS:good.example\x0a\x1b[2J\x1b[31mFAKE LOG LINE, DNS:n1.example')->toContain('DNS:n7.example and 13 more')->not->toContain('n8.example');
});
