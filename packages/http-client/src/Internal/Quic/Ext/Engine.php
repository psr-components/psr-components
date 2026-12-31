<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\Quic\Ext;

use Closure;
use PsrComponents\Http\Client\Internal\Quic\Php\PhpQuicConnection;
use PsrComponents\Http\Client\Internal\Quic\QuicConnection;
use PsrComponents\Http\Client\Tls;
use Throwable;

/**
 * @internal
 */
final class Engine
{
    public const int API_VERSION = 2;

    private static bool $warned = false;

    public static function loaded(): ?int
    {
        return extension_loaded('psr_http') ? \PsrComponents\Http\Ext\Quic\API_VERSION : null;
    }

    /**
     * @param list<string> $alpn
     * @param (Closure(int): string)|null $applicationError
     */
    public static function connect(?int $loaded, string $address, string $host, int $port, Tls $tls, array $alpn, ?Closure $applicationError = null): QuicConnection
    {
        if ($loaded === self::API_VERSION) {
            return ExtQuicConnection::connect($address, $host, $port, $tls, $alpn, $applicationError);
        }

        if ($loaded !== null && !self::$warned) {
            self::$warned = true;
            $warning = sprintf('The psr_http extension speaks QUIC API version %d and this psr-components/http-client needs version %d, so HTTP/3 runs on the PHP transport. Update whichever is older so they match: "pie install psr-components/ext-http" or "composer update psr-components/http-client".', $loaded, self::API_VERSION);

            try {
                trigger_error($warning, E_USER_WARNING);
            } catch (Throwable) {
                error_log($warning);
            }
        }

        return PhpQuicConnection::connect($address, $host, $port, $tls, $alpn, applicationError: $applicationError);
    }
}
