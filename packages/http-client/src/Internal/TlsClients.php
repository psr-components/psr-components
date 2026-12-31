<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Net\TlsClient;
use PsrComponents\Http\Client\Internal\Io\Failure;
use PsrComponents\Http\Client\NetworkFailure;
use PsrComponents\Http\Client\Tls;

/**
 * @internal
 */
final class TlsClients
{
    /**
     * @param list<string> $alpn
     */
    public static function of(Tls $tls, string $host, array $alpn): TlsClient
    {
        $bare = Host::bare($host);
        $name = inet_pton(self::unzoned($bare)) === false ? $bare : null;

        try {
            return $tls->verify
                ? new TlsClient($name, $alpn, $tls->caFile, $tls->caPath, $tls->legacy)
                : TlsClient::insecure($name, $alpn, $tls->legacy);
        } catch (InvalidOption $error) {
            throw new Failure(NetworkFailure::Resolve, sprintf('%s is not a host name a certificate can be checked against: use letters, digits, hyphens, dots and underscores, up to 253 bytes', Quote::text($host)), previous: $error);
        }
    }

    public static function certificateHost(string $host): string
    {
        return self::unzoned(Host::bare($host));
    }

    private static function unzoned(string $bare): string
    {
        return str_contains($bare, ':') ? explode('%', $bare, 2)[0] : $bare;
    }
}
