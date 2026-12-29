<?php

declare(strict_types=1);

namespace PsrComponents\Async\Net;

use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Internal\Quote;

final readonly class TlsServer
{
    /** @var array<string, Certificate> */
    public array $names;

    /** @var list<string> */
    public array $alpn;

    /**
     * @param array<mixed> $names
     * @param array<mixed> $alpn
     */
    public function __construct(public Certificate $certificate, array $names = [], array $alpn = [])
    {
        $chosen = [];

        foreach ($names as $name => $served) {
            $host = is_string($name) && str_starts_with($name, '*.') ? substr($name, 2) : $name;

            if (!is_string($host) || inet_pton($host) !== false || preg_match('/\A[A-Za-z0-9._-]{1,253}\z/', $host) !== 1) {
                throw new InvalidOption('names', sprintf('takes host names, or *. followed by one, of 1 to 253 bytes of letters, digits, hyphens, dots and underscores, not %s', var_export($name, true)));
            }

            if (!$served instanceof Certificate) {
                throw new InvalidOption('names', sprintf('maps each name to a Certificate, not %s for %s', get_debug_type($served), $name));
            }

            $chosen[strtolower((string) $name)] = $served;
        }

        $protocols = [];

        foreach ($alpn as $protocol) {
            if (!is_string($protocol) || preg_match('/\A[^,\x00]{1,255}\z/', $protocol) !== 1) {
                throw new InvalidOption('alpn', sprintf('takes protocol names of 1 to 255 bytes with no comma or NUL byte, such as h2 or http/1.1, not %s', is_string($protocol) ? sprintf("'%s'", Quote::bytes($protocol)) : var_export($protocol, true)));
            }

            $protocols[] = $protocol;
        }

        $this->names = $chosen;
        $this->alpn = $protocols;
    }

    /** @internal */
    public function choose(?string $name): Certificate
    {
        if ($name === null) {
            return $this->certificate;
        }

        $name = strtolower($name);
        $dot = strpos($name, '.');

        return $this->names[$name] ?? ($dot === false ? null : $this->names['*' . substr($name, $dot)] ?? null) ?? $this->certificate;
    }
}
