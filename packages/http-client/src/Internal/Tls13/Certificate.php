<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Tls13;

/**
 * @internal
 */
final class Certificate
{
    /** @return list<string> */
    public static function parse(string $body): array
    {
        $reader = new Reader($body);

        if ($reader->vector8() !== '') {
            throw new HandshakeFailure(Alert::DecodeError, 'the server sent a certificate request context, which must be empty in a server Certificate');
        }

        $entries = new Reader($reader->vector24());
        $reader->end();
        $chain = [];

        while (!$entries->done()) {
            $certificate = $entries->vector24();

            if ($certificate === '') {
                throw new HandshakeFailure(Alert::DecodeError, 'the server sent an empty certificate');
            }

            $extensions = $entries->extensions();

            if ($extensions !== []) {
                throw ClientHello::refuseExtension(array_key_first($extensions), 'a certificate entry');
            }

            $chain[] = $certificate;
        }

        if ($chain === []) {
            throw new HandshakeFailure(Alert::DecodeError, 'the server sent no certificate');
        }

        return $chain;
    }
}
