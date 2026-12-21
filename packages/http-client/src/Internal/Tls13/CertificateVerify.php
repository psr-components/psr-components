<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final class CertificateVerify
{
    /**
     * @param list<SignatureScheme> $offered
     *
     * @return array{SignatureScheme, string}
     */
    public static function parse(string $body, array $offered): array
    {
        $reader = new Reader($body);
        $code = $reader->u16();
        $signature = $reader->vector16();
        $reader->end();

        $scheme = SignatureScheme::tryFrom($code);

        if ($scheme === null || !in_array($scheme, $offered, true)) {
            throw new HandshakeFailure(Alert::IllegalParameter, sprintf('the server signed with scheme 0x%04x, which the client did not offer', $code));
        }

        return [$scheme, $signature];
    }
}
