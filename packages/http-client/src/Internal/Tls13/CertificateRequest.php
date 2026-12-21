<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final class CertificateRequest
{
    public static function parse(string $body): void
    {
        $reader = new Reader($body);
        $context = $reader->vector8();
        $extensions = $reader->extensions();
        $reader->end();

        if ($context !== '') {
            throw new HandshakeFailure(Alert::IllegalParameter, 'the server sent a CertificateRequest with a certificate_request_context during the handshake, where TLS 1.3 requires it to be empty');
        }

        $schemes = new Reader($extensions[ExtensionType::SIGNATURE_ALGORITHMS] ?? throw new HandshakeFailure(Alert::MissingExtension, 'the server sent a CertificateRequest without the signature_algorithms extension, which TLS 1.3 requires'));
        $list = $schemes->vector16();
        $schemes->end();

        if ($list === '' || \strlen($list) % 2 !== 0) {
            throw new HandshakeFailure(Alert::DecodeError, 'the server sent a CertificateRequest whose signature_algorithms extension is not a list of signature schemes');
        }
    }
}
