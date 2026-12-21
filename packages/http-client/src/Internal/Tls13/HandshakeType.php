<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
enum HandshakeType: int
{
    case ClientHello = 1;
    case ServerHello = 2;
    case NewSessionTicket = 4;
    case EndOfEarlyData = 5;
    case EncryptedExtensions = 8;
    case Certificate = 11;
    case CertificateRequest = 13;
    case CertificateVerify = 15;
    case Finished = 20;
    case KeyUpdate = 24;
    case MessageHash = 254;
}
