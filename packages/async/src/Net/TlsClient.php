<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Quote;

final readonly class TlsClient
{
    /** @var list<string> */
    public array $alpn;

    /** @internal */
    public bool $verify;

    /** @param array<mixed> $alpn */
    public function __construct(public ?string $name = null, array $alpn = [], public ?string $caFile = null, public ?string $caPath = null)
    {
        if ($name !== null) {
            if (inet_pton($name) !== false) {
                throw new InvalidOption('name', sprintf('takes a host name, not the IP address %s; leave it out, and the certificate must then name the address connected to', $name));
            }

            if (preg_match('/\A[A-Za-z0-9._-]{1,253}\z/', $name) !== 1) {
                throw new InvalidOption('name', sprintf('takes a host name of 1 to 253 bytes of letters, digits, hyphens, dots and underscores, not %s', var_export($name, true)));
            }
        }

        $protocols = [];

        foreach ($alpn as $protocol) {
            if (!is_string($protocol) || preg_match('/\A[^,\x00]{1,255}\z/', $protocol) !== 1) {
                throw new InvalidOption('alpn', sprintf('takes protocol names of 1 to 255 bytes with no comma or NUL byte, such as h2 or http/1.1, not %s', is_string($protocol) ? sprintf("'%s'", Quote::bytes($protocol)) : var_export($protocol, true)));
            }

            $protocols[] = $protocol;
        }

        if ($caFile !== null && !is_file($caFile)) {
            throw new InvalidOption('caFile', sprintf('must name a PEM file that exists, not %s', var_export($caFile, true)));
        }

        if ($caPath !== null && !is_dir($caPath)) {
            throw new InvalidOption('caPath', sprintf('must name a directory that exists, not %s', var_export($caPath, true)));
        }

        $this->alpn = $protocols;
        $this->verify = true;
    }

    /** @param array<mixed> $alpn */
    public static function insecure(?string $name = null, array $alpn = []): self
    {
        return clone(new self($name, $alpn), ['verify' => false]);
    }
}
