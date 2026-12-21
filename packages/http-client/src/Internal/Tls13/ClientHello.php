<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final class ClientHello
{
    public const int SERVER_NAME = 0x0000;
    public const int SUPPORTED_GROUPS = 0x000a;
    public const int SIGNATURE_ALGORITHMS = 0x000d;
    public const int ALPN = 0x0010;
    public const int SUPPORTED_VERSIONS = 0x002b;
    public const int COOKIE = 0x002c;
    public const int KEY_SHARE = 0x0033;
    public const int TRANSPORT_PARAMETERS = 0x0039;
    public const int TLS13 = 0x0304;

    private const int LEGACY_VERSION = 0x0303;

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

    /**
     * @param list<CipherSuite> $suites
     * @param list<NamedGroup> $groups
     * @param list<array{NamedGroup, string}> $shares
     * @param list<SignatureScheme> $schemes
     * @param list<string> $alpn
     */
    public static function encode(string $random, string $serverName, array $suites, array $groups, array $shares, array $schemes, array $alpn, string $transportParameters, ?string $cookie): string
    {
        $extensions = '';

        if (inet_pton(trim($serverName, '[]')) === false) {
            $extensions .= Encoder::extension(self::SERVER_NAME, Encoder::vector(2, "\0" . Encoder::vector(2, $serverName)));
        }

        $extensions .= Encoder::extension(self::SUPPORTED_GROUPS, Encoder::vector(2, implode('', array_map(static fn(NamedGroup $group): string => pack('n', $group->value), $groups))))
            . Encoder::extension(self::SIGNATURE_ALGORITHMS, Encoder::vector(2, implode('', array_map(static fn(SignatureScheme $scheme): string => pack('n', $scheme->value), $schemes))))
            . Encoder::extension(self::SUPPORTED_VERSIONS, Encoder::vector(1, pack('n', self::TLS13)))
            . Encoder::extension(self::KEY_SHARE, Encoder::vector(2, implode('', array_map(static fn(array $share): string => pack('n', $share[0]->value) . Encoder::vector(2, $share[1]), $shares))))
            . Encoder::extension(self::ALPN, Encoder::vector(2, implode('', array_map(static fn(string $protocol): string => Encoder::vector(1, $protocol), $alpn))));

        if ($cookie !== null) {
            $extensions .= Encoder::extension(self::COOKIE, Encoder::vector(2, $cookie));
        }

        $extensions .= Encoder::extension(self::TRANSPORT_PARAMETERS, $transportParameters);

        $body = pack('n', self::LEGACY_VERSION)
            . $random
            . Encoder::vector(1, '')
            . Encoder::vector(2, implode('', array_map(static fn(CipherSuite $suite): string => pack('n', $suite->value), $suites)))
            . Encoder::vector(1, "\0")
            . Encoder::vector(2, $extensions);

        return Encoder::message(HandshakeType::ClientHello, $body);
    }

    public static function refuseExtension(int $type, string $message): HandshakeFailure
    {
        if (in_array($type, self::OFFERED, true)) {
            return new HandshakeFailure(Alert::IllegalParameter, sprintf('the server sent extension 0x%04x in %s, where TLS 1.3 does not allow it', $type, $message));
        }

        return new HandshakeFailure(Alert::UnsupportedExtension, sprintf('the server sent extension 0x%04x in %s, which the client never offered', $type, $message));
    }
}
