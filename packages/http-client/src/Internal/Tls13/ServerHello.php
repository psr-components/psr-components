<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final readonly class ServerHello
{
    private const string RETRY_RANDOM = "\xcf\x21\xad\x74\xe5\x9a\x61\x11\xbe\x1d\x8c\x02\x1e\x65\xb8\x91\xc2\xa2\x11\x16\x7a\xbb\x8c\x5e\x07\x9e\x09\xe2\xc8\xa8\x33\x9c";

    /** @param ?array{NamedGroup, string} $share */
    private function __construct(
        public string $random,
        public CipherSuite $suite,
        public bool $retry,
        public ?NamedGroup $selectedGroup,
        public ?array $share,
        public ?string $cookie,
    ) {}

    /** @param list<CipherSuite> $offered */
    public static function parse(string $body, array $offered): self
    {
        $reader = new Reader($body);
        $reader->u16();
        $random = $reader->bytes(32);
        $session = $reader->vector8();
        $code = $reader->u16();
        $compression = $reader->u8();
        $extensions = $reader->extensions();
        $reader->end();

        self::version($extensions[ExtensionType::SUPPORTED_VERSIONS] ?? null);

        if ($session !== '') {
            throw new HandshakeFailure(Alert::IllegalParameter, 'the server echoed a legacy session id, which the client never sends over QUIC');
        }

        $suite = CipherSuite::tryFrom($code);

        if ($suite === null || !in_array($suite, $offered, true)) {
            throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server chose cipher suite 0x%04x, which the client did not offer', $code));
        }

        if ($compression !== 0) {
            throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server chose compression method %d; TLS 1.3 allows only 0', $compression));
        }

        $retry = $random === self::RETRY_RANDOM;
        $allowed = $retry ? [ExtensionType::SUPPORTED_VERSIONS, ExtensionType::KEY_SHARE, ExtensionType::COOKIE] : [ExtensionType::SUPPORTED_VERSIONS, ExtensionType::KEY_SHARE];

        foreach (array_keys($extensions) as $type) {
            if (!in_array($type, $allowed, true)) {
                throw ExtensionType::refuse($type, $retry ? 'a HelloRetryRequest' : 'a ServerHello');
            }
        }

        $keyShare = $extensions[ExtensionType::KEY_SHARE] ?? null;

        if (!$retry) {
            if ($keyShare === null) {
                throw new HandshakeFailure(Alert::MissingExtension, 'the server sent a ServerHello without a key share, which the client needs because it offers no pre-shared key');
            }

            return new self($random, $suite, false, null, self::share($keyShare), null);
        }

        $group = $keyShare === null ? null : self::selectedGroup($keyShare);
        $cookie = array_key_exists(ExtensionType::COOKIE, $extensions) ? self::cookie($extensions[ExtensionType::COOKIE]) : null;

        if (!$group instanceof NamedGroup && $cookie === null) {
            throw new HandshakeFailure(Alert::IllegalParameter, 'the server sent a HelloRetryRequest that asks for neither a key share nor a cookie');
        }

        return new self($random, $suite, true, $group, null, $cookie);
    }

    private static function version(?string $data): void
    {
        if ($data === null) {
            throw new HandshakeFailure(Alert::ProtocolVersion, 'the server did not negotiate TLS 1.3, which QUIC requires');
        }

        $reader = new Reader($data);
        $version = $reader->u16();
        $reader->end();

        if ($version !== ClientHello::TLS13) {
            throw new HandshakeFailure(Alert::ProtocolVersion, sprintf('the server chose TLS version 0x%04x, but QUIC requires TLS 1.3', $version));
        }
    }

    /** @return array{NamedGroup, string} */
    private static function share(string $data): array
    {
        $reader = new Reader($data);
        $group = self::group($reader->u16());
        $key = $reader->vector16();
        $reader->end();

        if ($key === '') {
            throw new HandshakeFailure(Alert::DecodeError, 'the server sent an empty key share');
        }

        return [$group, $key];
    }

    private static function selectedGroup(string $data): NamedGroup
    {
        $reader = new Reader($data);
        $group = self::group($reader->u16());
        $reader->end();

        return $group;
    }

    private static function cookie(string $data): string
    {
        $reader = new Reader($data);
        $cookie = $reader->vector16();
        $reader->end();

        if ($cookie === '') {
            throw new HandshakeFailure(Alert::DecodeError, 'the server sent an empty cookie');
        }

        return $cookie;
    }

    private static function group(int $code): NamedGroup
    {
        return NamedGroup::tryFrom($code) ?? throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server chose group 0x%04x, which the client does not support', $code));
    }
}
