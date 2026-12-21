<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Http3;

use Closure;
use PsrComponents\Http\Client\Internal\Tls13\Capabilities;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final readonly class Requirements
{
    /** @param Closure(string): (string|false) $ini */
    public static function problem(Tls $tls, Capabilities $capabilities, string $osFamily, Closure $ini): ?string
    {
        $missing = $capabilities->missing();

        if ($missing !== []) {
            return sprintf('needs %s from ext-openssl, which this PHP build lacks. Use a PHP built against OpenSSL 3 or later, or pass Http3::Off', implode(', ', $missing));
        }

        if ($osFamily === 'Windows' && $tls->verify && array_all([$tls->caFile, $tls->caPath, $ini('openssl.cafile'), $ini('openssl.capath')], static fn(string|false|null $value): bool => in_array($value, [null, '', false], true))) {
            return "needs a CA bundle on Windows, because the QUIC handshake cannot read the Windows certificate store. Pass new Tls(caFile: '/path/to/cacert.pem') or set openssl.cafile, or pass Http3::Off";
        }

        return null;
    }
}
