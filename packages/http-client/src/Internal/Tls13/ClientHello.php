<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

use LogicException;

/**
 * @internal
 */
final class ClientHello
{
    public const int TLS13 = 0x0304;

    private const int LEGACY_VERSION = 0x0303;

    public static function namesServer(string $serverName): bool
    {
        return inet_pton(trim($serverName, '[]')) === false;
    }

    /**
     * @param list<NamedGroup> $groups
     * @param list<array{NamedGroup, string}> $shares
     * @param list<SignatureScheme> $schemes
     * @param list<string> $alpn
     */
    public static function extensions(string $serverName, array $groups, array $shares, array $schemes, array $alpn, string $transportParameters, ?string $cookie): string
    {
        $extensions = '';

        if (self::namesServer($serverName)) {
            $extensions .= Encoder::extension(ExtensionType::SERVER_NAME, Encoder::vector(2, "\0" . Encoder::vector(2, $serverName)));
        }

        $extensions .= Encoder::extension(ExtensionType::SUPPORTED_GROUPS, Encoder::vector(2, implode('', array_map(static fn(NamedGroup $group): string => pack('n', $group->value), $groups))))
            . Encoder::extension(ExtensionType::SIGNATURE_ALGORITHMS, Encoder::vector(2, implode('', array_map(static fn(SignatureScheme $scheme): string => pack('n', $scheme->value), $schemes))))
            . Encoder::extension(ExtensionType::SUPPORTED_VERSIONS, Encoder::vector(1, pack('n', self::TLS13)))
            . Encoder::extension(ExtensionType::KEY_SHARE, Encoder::vector(2, implode('', array_map(static fn(array $share): string => pack('n', $share[0]->value) . Encoder::vector(2, $share[1]), $shares))))
            . Encoder::extension(ExtensionType::ALPN, Encoder::vector(2, implode('', array_map(static fn(string $protocol): string => Encoder::vector(1, $protocol), $alpn))));

        if ($cookie !== null) {
            $extensions .= Encoder::extension(ExtensionType::COOKIE, Encoder::vector(2, $cookie));
        }

        return $extensions . Encoder::extension(ExtensionType::TRANSPORT_PARAMETERS, $transportParameters);
    }

    /**
     * @param list<CipherSuite> $suites
     * @param list<NamedGroup> $groups
     * @param list<array{NamedGroup, string}> $shares
     * @param list<SignatureScheme> $schemes
     * @param list<string> $alpn
     */
    public static function encode(string $random, string $serverName, array $suites, array $groups, array $shares, array $schemes, array $alpn, string $transportParameters, ?string $cookie): string
    {
        if (\strlen($random) !== 32) {
            throw new LogicException(\sprintf('A ClientHello random is 32 bytes, not %d.', \strlen($random)));
        }

        if ($alpn === []) {
            throw new LogicException('Offer at least one application protocol.');
        }

        $extensions = self::extensions($serverName, $groups, $shares, $schemes, $alpn, $transportParameters, $cookie);
        $body = pack('n', self::LEGACY_VERSION)
            . $random
            . Encoder::vector(1, '')
            . Encoder::vector(2, implode('', array_map(static fn(CipherSuite $suite): string => pack('n', $suite->value), $suites)))
            . Encoder::vector(1, "\0")
            . Encoder::vector(2, $extensions);

        return Encoder::message(HandshakeType::ClientHello, $body);
    }
}
