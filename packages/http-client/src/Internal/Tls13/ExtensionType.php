<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final class ExtensionType
{
    public const int SERVER_NAME = 0x0000;
    public const int SUPPORTED_GROUPS = 0x000a;
    public const int SIGNATURE_ALGORITHMS = 0x000d;
    public const int ALPN = 0x0010;
    public const int SUPPORTED_VERSIONS = 0x002b;
    public const int COOKIE = 0x002c;
    public const int KEY_SHARE = 0x0033;
    public const int TRANSPORT_PARAMETERS = 0x0039;

    private const array OFFERED = [
        self::SERVER_NAME,
        self::SUPPORTED_GROUPS,
        self::SIGNATURE_ALGORITHMS,
        self::ALPN,
        self::SUPPORTED_VERSIONS,
        self::COOKIE,
        self::KEY_SHARE,
        self::TRANSPORT_PARAMETERS,
    ];

    public static function refuse(int $type, string $message): HandshakeFailure
    {
        if (\in_array($type, self::OFFERED, true)) {
            return new HandshakeFailure(Alert::IllegalParameter, \sprintf('the server sent extension 0x%04x in %s, where TLS 1.3 does not allow it', $type, $message));
        }

        return new HandshakeFailure(Alert::UnsupportedExtension, \sprintf('the server sent extension 0x%04x in %s, which the client never offered', $type, $message));
    }
}
