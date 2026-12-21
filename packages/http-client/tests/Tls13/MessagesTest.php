<?php

declare(strict_types=1);

use PsrComponents\Http\Client\Internal\Tls13\Alert;
use PsrComponents\Http\Client\Internal\Tls13\Certificate;
use PsrComponents\Http\Client\Internal\Tls13\CertificateVerify;
use PsrComponents\Http\Client\Internal\Tls13\CipherSuite;
use PsrComponents\Http\Client\Internal\Tls13\ClientHello;
use PsrComponents\Http\Client\Internal\Tls13\Encoder;
use PsrComponents\Http\Client\Internal\Tls13\EncryptedExtensions;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeFailure;
use PsrComponents\Http\Client\Internal\Tls13\HandshakeType;
use PsrComponents\Http\Client\Internal\Tls13\Messages;
use PsrComponents\Http\Client\Internal\Tls13\NamedGroup;
use PsrComponents\Http\Client\Internal\Tls13\Reader;
use PsrComponents\Http\Client\Internal\Tls13\ServerHello;
use PsrComponents\Http\Client\Internal\Tls13\SignatureScheme;
use PsrComponents\Http\Client\Tests\Tls13\Rfc8448;

function tlsVector(int $width, string $bytes): string
{
    return substr(pack('N', strlen($bytes)), 4 - $width) . $bytes;
}

function tlsExtension(int $type, string $data): string
{
    return pack('n', $type) . tlsVector(2, $data);
}

function tlsServerHello(?string $extensions = null, string $random = '', string $session = '', int $suite = 0x1301, int $compression = 0): string
{
    $extensions ??= tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, str_repeat("\x01", 32)));

    return pack('n', 0x0303) . ($random === '' ? str_repeat("\x2a", 32) : $random) . tlsVector(1, $session) . pack('n', $suite) . chr($compression) . tlsVector(2, $extensions);
}

function tlsRetry(string $extensions): string
{
    return tlsServerHello($extensions, (string) hex2bin('cf21ad74e59a6111be1d8c021e65b891c2a211167abb8c5e079e09e2c8a8339c'));
}

function tlsEncryptedExtensions(?string $alpn = 'h3', ?string $parameters = "\x01\x02", string $extra = ''): string
{
    $extensions = $extra;

    if ($alpn !== null) {
        $extensions .= tlsExtension(0x10, tlsVector(2, tlsVector(1, $alpn)));
    }

    if ($parameters !== null) {
        $extensions .= tlsExtension(0x39, $parameters);
    }

    return tlsVector(2, $extensions);
}

function tlsCertificate(string $context = '', ?string $entries = null): string
{
    return tlsVector(1, $context) . tlsVector(3, $entries ?? tlsVector(3, 'der') . tlsVector(2, ''));
}

it('reads big-endian integers and vectors', function (): void {
    $reader = new Reader("\x01\x02\x03\x04\x05\x06\x02ab\x00\x01c\x00\x00\x02de\xff");

    expect($reader->u8())->toBe(0x01)
        ->and($reader->u16())->toBe(0x0203)
        ->and($reader->u24())->toBe(0x040506)
        ->and($reader->vector8())->toBe('ab')
        ->and($reader->vector16())->toBe('c')
        ->and($reader->vector24())->toBe('de')
        ->and($reader->done())->toBeFalse()
        ->and($reader->bytes(1))->toBe("\xff")
        ->and($reader->done())->toBeTrue();

    $reader->end();
});

it('refuses to read a negative number of bytes', function (): void {
    new Reader('ab')->bytes(-1);
})->throws(LogicException::class);

it('encodes a vector up to the largest length its prefix holds', function (int $width, int $length): void {
    expect(Encoder::vector($width, str_repeat('a', $length)))->toBe(substr(pack('N', $length), 4 - $width) . str_repeat('a', $length));
})->with([
    'u8' => [1, 255],
    'u16' => [2, 65_535],
    'u24' => [3, 16_777_215],
]);

it('refuses a vector longer than its length prefix holds', function (int $width, int $length): void {
    expect(fn(): string => Encoder::vector($width, str_repeat('a', $length)))->toThrow(LogicException::class, sprintf('%d bytes', $length));
})->with([
    'u8' => [1, 256],
    'u16' => [2, 65_536],
    'u24' => [3, 16_777_216],
]);

it('refuses a client hello it cannot encode', function (string $random, array $alpn, string $message): void {
    expect(fn(): string => ClientHello::encode($random, 'example.com', [CipherSuite::Aes128GcmSha256], [NamedGroup::X25519], [[NamedGroup::X25519, str_repeat("\x01", 32)]], [SignatureScheme::Ed25519], $alpn, 'tp', null))
        ->toThrow(LogicException::class, $message);
})->with([
    'a random of 31 bytes' => [str_repeat("\x00", 31), ['h3'], '32 bytes'],
    'a random of 33 bytes' => [str_repeat("\x00", 33), ['h3'], '32 bytes'],
    'no application protocol' => [str_repeat("\x00", 32), [], 'application protocol'],
    'a protocol name over 255 bytes' => [str_repeat("\x00", 32), [str_repeat('h', 256)], '256 bytes'],
]);

it('encodes the client hello the RFC 9001 example carries', function (): void {
    $random = (string) hex2bin('ebf8fa56f12939b9584a3896472ec40bb863cfd3e86804fe3a47f06a2b69484c');
    $share = (string) hex2bin('9370b2c9caa47fbabaf4559fedba753de171fa71f50f1ce15d43e994ec74d748');
    $parameters = (string) hex2bin('0408ffffffffffffffff05048000ffff07048000ffff0801100104800075300901100f088394c8f03e51570806048000ffff');

    $hello = ClientHello::encode(
        $random,
        'example.com',
        [CipherSuite::Aes128GcmSha256, CipherSuite::Aes256GcmSha384],
        [NamedGroup::X25519, NamedGroup::Secp256r1],
        [[NamedGroup::X25519, $share]],
        SignatureScheme::cases(),
        ['alpn'],
        $parameters,
        null,
    );

    $reader = new Reader($hello);

    expect($reader->u8())->toBe(0x01)
        ->and($reader->u24())->toBe(strlen($hello) - 4)
        ->and($reader->u16())->toBe(0x0303)
        ->and($reader->bytes(32))->toBe($random)
        ->and($reader->vector8())->toBe('')
        ->and(bin2hex($reader->vector16()))->toBe('13011302')
        ->and(bin2hex($reader->vector8()))->toBe('00');

    $extensions = $reader->extensions();
    $reader->end();

    expect(array_map(bin2hex(...), $extensions))->toBe([
        0x0000 => '000e00000b6578616d706c652e636f6d',
        0x000a => '0004001d0017',
        0x000d => '000c040305030804080508060807',
        0x002b => '020304',
        0x0033 => '0024001d00209370b2c9caa47fbabaf4559fedba753de171fa71f50f1ce15d43e994ec74d748',
        0x0010 => '000504616c706e',
        0x0039 => '0408ffffffffffffffff05048000ffff07048000ffff0801100104800075300901100f088394c8f03e51570806048000ffff',
    ]);
});

it('leaves out server_name for an IP literal and carries a cookie', function (string $host): void {
    $hello = ClientHello::encode(str_repeat("\0", 32), $host, [CipherSuite::Aes128GcmSha256], [NamedGroup::Secp256r1], [[NamedGroup::Secp256r1, 'key']], [SignatureScheme::Ed25519], ['h3'], 'tp', 'cookie');

    $reader = new Reader(substr($hello, 4));
    $reader->bytes(2 + 32);
    $reader->vector8();
    $reader->vector16();
    $reader->vector8();
    $extensions = $reader->extensions();

    expect(array_keys($extensions))->toBe([0x000a, 0x000d, 0x002b, 0x0033, 0x0010, 0x002c, 0x0039])
        ->and($extensions[0x002c])->toBe(tlsVector(2, 'cookie'))
        ->and($extensions[0x0033])->toBe(tlsVector(2, pack('n', 0x0017) . tlsVector(2, 'key')));
})->with(['IPv4' => '192.0.2.1', 'IPv6' => '2001:db8::1', 'bracketed IPv6' => '[2001:db8::1]']);

it('parses the RFC 8448 server messages', function (): void {
    $hello = ServerHello::parse(substr((string) hex2bin(Rfc8448::SERVER_HELLO), 4), [CipherSuite::Aes256GcmSha384, CipherSuite::Aes128GcmSha256]);

    expect($hello->random)->toBe(hex2bin(Rfc8448::SERVER_RANDOM))
        ->and($hello->suite)->toBe(CipherSuite::Aes128GcmSha256)
        ->and($hello->retry)->toBeFalse()
        ->and($hello->selectedGroup)->toBeNull()
        ->and($hello->share)->toBe([NamedGroup::X25519, hex2bin(Rfc8448::SERVER_SHARE)])
        ->and($hello->cookie)->toBeNull();

    $trace = substr((string) hex2bin(Rfc8448::ENCRYPTED_EXTENSIONS), 6);
    $supportedGroups = substr($trace, 0, 24);
    $serverName = substr($trace, -4);
    $extensions = EncryptedExtensions::parse(
        tlsVector(2, $supportedGroups . $serverName . tlsExtension(0x10, tlsVector(2, tlsVector(1, 'h3'))) . tlsExtension(0x39, 'parameters')),
        ['h2', 'h3'],
        true,
    );

    expect(bin2hex($supportedGroups))->toStartWith('000a0014')
        ->and(bin2hex($serverName))->toBe('00000000')
        ->and($extensions->alpn)->toBe('h3')
        ->and($extensions->transportParameters)->toBe('parameters');

    $message = (string) hex2bin(Rfc8448::CERTIFICATE);
    $chain = Certificate::parse(substr($message, 4));
    $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($chain[0]), 64, "\n") . "-----END CERTIFICATE-----\n";

    expect($chain)->toBe([substr($message, 11, 0x1b0)])
        ->and(openssl_x509_parse($pem)['subject'] ?? null)->toBe(['CN' => 'rsa']);

    $verify = (string) hex2bin(Rfc8448::CERTIFICATE_VERIFY);

    expect(CertificateVerify::parse(substr($verify, 4), [SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::RsaPssRsaeSha256]))
        ->toBe([SignatureScheme::RsaPssRsaeSha256, substr($verify, 8)])
        ->and(strlen(substr($verify, 8)))->toBe(128);
});

it('detects a hello retry request', function (string $extensions, ?NamedGroup $group, ?string $cookie): void {
    $hello = ServerHello::parse(tlsRetry(tlsExtension(0x2b, "\x03\x04") . $extensions), [CipherSuite::ChaCha20Poly1305Sha256, CipherSuite::Aes128GcmSha256]);

    expect($hello->retry)->toBeTrue()
        ->and($hello->suite)->toBe(CipherSuite::Aes128GcmSha256)
        ->and($hello->selectedGroup)->toBe($group)
        ->and($hello->share)->toBeNull()
        ->and($hello->cookie)->toBe($cookie);
})->with([
    'a group and a cookie' => [tlsExtension(0x33, pack('n', 0x0017)) . tlsExtension(0x2c, tlsVector(2, 'cookie')), NamedGroup::Secp256r1, 'cookie'],
    'a group only' => [tlsExtension(0x33, pack('n', 0x001d)), NamedGroup::X25519, null],
    'a cookie only' => [tlsExtension(0x2c, tlsVector(2, 'cookie')), null, 'cookie'],
]);

it('rejects each malformed field with its alert', function (string $kind, string $bytes, Alert $alert): void {
    expect(fn(): mixed => match ($kind) {
        'split' => Messages::split($bytes),
        'server hello' => ServerHello::parse($bytes, [CipherSuite::Aes128GcmSha256]),
        'encrypted extensions' => EncryptedExtensions::parse($bytes, ['h3'], true),
        'encrypted extensions without SNI' => EncryptedExtensions::parse($bytes, ['h3'], false),
        'certificate' => Certificate::parse($bytes),
        'certificate verify' => CertificateVerify::parse($bytes, [SignatureScheme::EcdsaSecp256r1Sha256, SignatureScheme::RsaPssRsaeSha256]),
        default => null,
    })->toThrow(function (HandshakeFailure $failure) use ($alert): void {
        expect($failure->alert)->toBe($alert);
    });
})->with([
    'a body over 65,536 bytes' => ['split', "\x0b\x01\x00\x01", Alert::DecodeError],
    'an unknown handshake type' => ['split', "\x03\x00\x00\x00", Alert::DecodeError],
    'a ChangeCipherSpec record' => ['split', "\x14\x03\x03\x00\x01\x01", Alert::UnexpectedMessage],
    'a MessageHash, which is never on the wire' => ['split', "\xfe\x00\x00\x20" . str_repeat("\x00", 32), Alert::DecodeError],
    'a truncated server hello' => ['server hello', substr(tlsServerHello(), 0, 20), Alert::DecodeError],
    'bytes after the server hello' => ['server hello', tlsServerHello() . "\0", Alert::DecodeError],
    'an extension that overruns its block' => ['server hello', tlsServerHello(pack('n', 0x2b) . "\x00\x05\x03\x04"), Alert::DecodeError],
    'a duplicated extension' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k'))), Alert::IllegalParameter],
    'no supported_versions' => ['server hello', tlsServerHello(tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k'))), Alert::ProtocolVersion],
    'TLS 1.2 in supported_versions' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x03") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k'))), Alert::ProtocolVersion],
    'a supported_versions with extra bytes' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04\x00") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k'))), Alert::DecodeError],
    'a session id echo' => ['server hello', tlsServerHello(session: 'session'), Alert::IllegalParameter],
    'an unoffered suite' => ['server hello', tlsServerHello(suite: 0x1302), Alert::IllegalParameter],
    'an unknown suite' => ['server hello', tlsServerHello(suite: 0x00ff), Alert::IllegalParameter],
    'a non-zero compression' => ['server hello', tlsServerHello(compression: 1), Alert::IllegalParameter],
    'an unsolicited pre_shared_key' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k')) . tlsExtension(0x29, "\0\0")), Alert::UnsupportedExtension],
    'ALPN in the server hello' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k')) . tlsExtension(0x10, tlsVector(2, tlsVector(1, 'h3')))), Alert::IllegalParameter],
    'a cookie outside a retry' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k')) . tlsExtension(0x2c, tlsVector(2, 'cookie'))), Alert::IllegalParameter],
    'no key_share' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04")), Alert::MissingExtension],
    'a key share for an unknown group' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x18) . tlsVector(2, 'k'))), Alert::IllegalParameter],
    'an empty key share' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, ''))), Alert::DecodeError],
    'a key share with extra bytes' => ['server hello', tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k') . "\0")), Alert::DecodeError],
    'a retry that changes nothing' => ['server hello', tlsRetry(tlsExtension(0x2b, "\x03\x04")), Alert::IllegalParameter],
    'a retry selecting an unknown group' => ['server hello', tlsRetry(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x18))), Alert::IllegalParameter],
    'a retry with an empty cookie' => ['server hello', tlsRetry(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x2c, tlsVector(2, ''))), Alert::DecodeError],
    'no ALPN' => ['encrypted extensions', tlsEncryptedExtensions(alpn: null), Alert::NoApplicationProtocol],
    'an ALPN value never offered' => ['encrypted extensions', tlsEncryptedExtensions(alpn: 'h2'), Alert::NoApplicationProtocol],
    'an empty ALPN value' => ['encrypted extensions', tlsEncryptedExtensions(alpn: ''), Alert::DecodeError],
    'two ALPN values' => ['encrypted extensions', tlsEncryptedExtensions(alpn: null, extra: tlsExtension(0x10, tlsVector(2, tlsVector(1, 'h3') . tlsVector(1, 'h2')))), Alert::DecodeError],
    'no transport parameters' => ['encrypted extensions', tlsEncryptedExtensions(parameters: null), Alert::MissingExtension],
    'the trace record_size_limit, never offered' => ['encrypted extensions', substr((string) hex2bin(Rfc8448::ENCRYPTED_EXTENSIONS), 4), Alert::UnsupportedExtension],
    'a key_share in encrypted extensions' => ['encrypted extensions', tlsEncryptedExtensions(extra: tlsExtension(0x33, pack('n', 0x1d) . tlsVector(2, 'k'))), Alert::IllegalParameter],
    'a non-empty server_name' => ['encrypted extensions', tlsEncryptedExtensions(extra: tlsExtension(0x00, "\0")), Alert::DecodeError],
    'a server_name echo for an IP address' => ['encrypted extensions without SNI', tlsEncryptedExtensions(extra: tlsExtension(0x00, '')), Alert::UnsupportedExtension],
    'bytes after the extensions' => ['encrypted extensions', tlsEncryptedExtensions() . "\0", Alert::DecodeError],
    'a certificate request context' => ['certificate', tlsCertificate(context: 'context'), Alert::DecodeError],
    'no certificate' => ['certificate', tlsCertificate(entries: ''), Alert::DecodeError],
    'an empty certificate' => ['certificate', tlsCertificate(entries: tlsVector(3, '') . tlsVector(2, '')), Alert::DecodeError],
    'an unsolicited certificate extension' => ['certificate', tlsCertificate(entries: tlsVector(3, 'der') . tlsVector(2, tlsExtension(0x05, ''))), Alert::UnsupportedExtension],
    'a certificate list that overruns' => ['certificate', "\x00\x00\x00\x09", Alert::DecodeError],
    'a truncated certificate list length' => ['certificate', "\x00\x00\x01", Alert::DecodeError],
    'an unoffered signature scheme' => ['certificate verify', pack('n', 0x0807) . tlsVector(2, 'signature'), Alert::IllegalParameter],
    'an unknown signature scheme' => ['certificate verify', pack('n', 0x0401) . tlsVector(2, 'signature'), Alert::IllegalParameter],
    'bytes after the signature' => ['certificate verify', pack('n', 0x0804) . tlsVector(2, 'signature') . "\0", Alert::DecodeError],
]);

it('names a group it has no support for', function (string $hello): void {
    expect(fn(): ServerHello => ServerHello::parse($hello, [CipherSuite::Aes128GcmSha256]))->toThrow(HandshakeFailure::class, 'the server chose group 0x0018, which the client does not support');
})->with([
    'in a ServerHello' => [tlsServerHello(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x18) . tlsVector(2, 'k')))],
    'in a HelloRetryRequest' => [tlsRetry(tlsExtension(0x2b, "\x03\x04") . tlsExtension(0x33, pack('n', 0x18)))],
]);

it('keeps a partial message in the buffer', function (int $length): void {
    $hello = (string) hex2bin(Rfc8448::SERVER_HELLO);
    $stream = $hello . hex2bin(Rfc8448::ENCRYPTED_EXTENSIONS);
    $buffer = substr($stream, 0, $length);

    $messages = Messages::split($buffer);

    $whole = $length >= strlen($hello);

    expect($messages)->toBe($whole ? [[HandshakeType::ServerHello, substr($hello, 4)]] : [])
        ->and($buffer)->toBe(substr($stream, $whole ? strlen($hello) : 0, $whole ? $length - strlen($hello) : $length));
})->with([0, 1, 3, 4, 89, 90, 91, 93, 94, 129]);

it('splits several messages from one buffer', function (): void {
    $messages = [
        Rfc8448::SERVER_HELLO => HandshakeType::ServerHello,
        Rfc8448::ENCRYPTED_EXTENSIONS => HandshakeType::EncryptedExtensions,
        Rfc8448::CERTIFICATE => HandshakeType::Certificate,
        Rfc8448::CERTIFICATE_VERIFY => HandshakeType::CertificateVerify,
    ];
    $buffer = (string) hex2bin(implode('', array_keys($messages)));
    $expected = [];

    foreach ($messages as $hex => $type) {
        $expected[] = [$type, substr((string) hex2bin($hex), 4)];
    }

    expect(Messages::split($buffer))->toBe($expected)
        ->and($buffer)->toBe('');

    $largest = "\x14\x01\x00\x00" . str_repeat('f', 65_536) . "\x18\x00\x00";

    expect(Messages::split($largest))->toBe([[HandshakeType::Finished, str_repeat('f', 65_536)]])
        ->and($largest)->toBe("\x18\x00\x00");
});
