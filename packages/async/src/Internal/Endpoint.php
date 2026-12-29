<?php

declare(strict_types=1);

namespace PsrComponents\Async\Internal;

use PsrComponents\Async\Exceptions\InvalidOption;

/** @internal */
final readonly class Endpoint
{
    private const int PATH = 104;

    private const string OCTET = '(?:25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])';

    private const string IPV4 = '(?:' . self::OCTET . '\.){3}' . self::OCTET;

    public string $label;

    private function __construct(public Kind $kind, public string $address, public ?int $port)
    {
        if ($kind === Kind::Unix) {
            $this->label = $address;
        } else {
            $this->label = str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}";
        }
    }

    public static function tcp(string $address, int $port, string $option, bool $any = false): self
    {
        return self::ip(Kind::Tcp, $address, $port, $option, $any);
    }

    public static function udp(string $address, int $port, string $option, bool $any = false): self
    {
        return self::ip(Kind::Udp, $address, $port, $option, $any);
    }

    public static function peer(string $to): self
    {
        $bracketed = str_starts_with($to, '[');

        if (preg_match('/\A(?:\[([^\[\]]+)\]|([^\[\]:]+)):([0-9]{1,5})\z/', $to, $match) !== 1 || str_contains($match[1] . $match[2], ':') !== $bracketed || (int) $match[3] < 1 || (int) $match[3] > 65_535) {
            throw new InvalidOption('to', sprintf('takes an address and a port as receiveFrom() reports them (127.0.0.1:53 or [::1]:53), and for a link-local address with the zone added, which receiveFrom() never reports ([fe80::1%%en0]:53), not %s', var_export($to, true)));
        }

        return self::ip(Kind::Udp, $match[1] . $match[2], (int) $match[3], 'to', false);
    }

    public static function unix(string $path): self
    {
        if ($path === '' || str_contains($path, "\0") || strlen($path) >= self::PATH) {
            throw new InvalidOption('path', sprintf('must be a path of 1 to %d bytes with no NUL byte, so that it means the same on every system, not %s', self::PATH - 1, var_export($path, true)));
        }

        return new self(Kind::Unix, $path, null);
    }

    private static function ip(Kind $kind, string $address, int $port, string $option, bool $any): self
    {
        $cut = strpos($address, '%');

        if ($cut === false
            ? preg_match('/\A' . self::IPV4 . '\z/', $address) !== 1 && !self::ipv6($address)
            : !self::ipv6(substr($address, 0, $cut)) || preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', substr($address, $cut + 1)) !== 1) {
            throw new InvalidOption($option, sprintf('takes an IP address, optionally with a zone on IPv6 (fe80::1%%en0), not %s; resolve a host name to its addresses with psr-components/dns first', var_export($address, true)));
        }

        $lowest = $any ? 0 : 1;

        if ($port < $lowest || $port > 65_535) {
            throw new InvalidOption('port', sprintf('must be from %d to 65535, not %d', $lowest, $port));
        }

        return new self($kind, $address, $port);
    }

    private static function ipv6(string $address): bool
    {
        return preg_match('/\A(?:[0-9A-Fa-f:]*:[0-9A-Fa-f:]*|[0-9A-Fa-f:]*:' . self::IPV4 . ')\z/', $address) === 1 && strlen((string) inet_pton($address)) === 16;
    }

    public function uri(): string
    {
        return $this->kind === Kind::Unix ? 'unix://' . $this->address : strtolower($this->kind->name) . '://' . $this->label;
    }
}
