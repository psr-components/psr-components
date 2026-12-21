<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final readonly class EncryptedExtensions
{
    private const array ALLOWED = [
        ClientHello::SERVER_NAME,
        ClientHello::SUPPORTED_GROUPS,
        ClientHello::ALPN,
        ClientHello::TRANSPORT_PARAMETERS,
    ];

    private function __construct(
        public string $alpn,
        public string $transportParameters,
    ) {}

    /** @param list<string> $offeredAlpn */
    public static function parse(string $body, array $offeredAlpn): self
    {
        $reader = new Reader($body);
        $extensions = $reader->extensions();
        $reader->end();

        foreach ($extensions as $type => $data) {
            if (!in_array($type, self::ALLOWED, true)) {
                throw ClientHello::refuseExtension($type, 'EncryptedExtensions');
            }

            if ($type === ClientHello::SERVER_NAME && $data !== '') {
                throw new HandshakeFailure(Alert::DecodeError, 'the server sent a server_name extension with content, which must be empty in EncryptedExtensions');
            }
        }

        if (!array_key_exists(ClientHello::ALPN, $extensions)) {
            throw new HandshakeFailure(Alert::NoApplicationProtocol, sprintf('the server selected no application protocol; the client offered %s', implode(', ', $offeredAlpn)));
        }

        $alpn = self::alpn($extensions[ClientHello::ALPN]);

        if (!in_array($alpn, $offeredAlpn, true)) {
            throw new HandshakeFailure(Alert::NoApplicationProtocol, sprintf('the server selected an application protocol the client did not offer; the client offered %s', implode(', ', $offeredAlpn)));
        }

        $parameters = $extensions[ClientHello::TRANSPORT_PARAMETERS] ?? throw new HandshakeFailure(Alert::MissingExtension, 'the server sent no QUIC transport parameters, which RFC 9001 requires');

        return new self($alpn, $parameters);
    }

    private static function alpn(string $data): string
    {
        $reader = new Reader($data);
        $list = new Reader($reader->vector16());
        $reader->end();
        $protocol = $list->vector8();
        $list->end();

        if ($protocol === '') {
            throw new HandshakeFailure(Alert::DecodeError, 'the server selected an empty application protocol name');
        }

        return $protocol;
    }
}
