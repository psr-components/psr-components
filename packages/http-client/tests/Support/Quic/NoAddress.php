<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Tests\Support\Quic;

final class NoAddress
{
    public static function handed(string $shown): string
    {
        return \sprintf('a QUIC transport connects to an IP address, written without brackets and with an optional zone after %% on IPv6, and was handed "%s": resolve a host name before handing it over', $shown);
    }
}
