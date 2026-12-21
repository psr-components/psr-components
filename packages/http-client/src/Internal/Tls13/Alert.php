<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
enum Alert: int
{
    case UnexpectedMessage = 10;
    case HandshakeFailure = 40;
    case BadCertificate = 42;
    case UnsupportedCertificate = 43;
    case CertificateExpired = 45;
    case CertificateUnknown = 46;
    case IllegalParameter = 47;
    case UnknownCa = 48;
    case DecodeError = 50;
    case DecryptError = 51;
    case ProtocolVersion = 70;
    case InternalError = 80;
    case MissingExtension = 109;
    case UnsupportedExtension = 110;
    case NoApplicationProtocol = 120;
}
