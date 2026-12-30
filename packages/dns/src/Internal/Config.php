<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\InvalidOption;

/** @internal */
final readonly class Config
{
    /**
     * @param non-empty-list<array{string, int}> $servers
     * @param list<string> $search
     */
    public function __construct(
        public array $servers,
        public array $search,
        public int $ndots,
        public float $timeout,
        public int $attempts,
        public bool $rotate,
    ) {}

    /**
     * @param array<mixed> $servers
     * @param array<mixed> $search
     */
    public static function of(array $servers, array $search, int $ndots, float|int $serverTimeout, int $attempts, bool $rotate): self
    {
        $parsed = [];

        foreach ($servers as $server) {
            if (! \is_string($server)) {
                throw new InvalidOption('servers', 'has a member that is not a string; give each server as an address with an optional port');
            }

            $parsed[] = self::server($server);
        }

        if ($parsed === []) {
            throw new InvalidOption('servers', "is empty; give at least one server, or use Resolver::system() for the machine's own");
        }

        $names = [];

        foreach ($search as $entry) {
            if (! \is_string($entry)) {
                throw new InvalidOption('search', 'has a member that is not a string');
            }

            try {
                $names[] = Names::ascii($entry);
            } catch (InvalidName $e) {
                throw new InvalidOption('search', \sprintf('has an entry that is no domain name (%s)', $e->getMessage()));
            }
        }

        if ($ndots < 0 || $ndots > 15) {
            throw new InvalidOption('ndots', 'is not between 0 and 15');
        }

        self::bounded($serverTimeout, $attempts);

        return new self($parsed, $names, $ndots, (float) $serverTimeout, $attempts, $rotate);
    }

    public static function bounded(float|int|null $serverTimeout, ?int $attempts): void
    {
        if ($serverTimeout !== null && (! \is_finite($serverTimeout) || $serverTimeout <= 0 || $serverTimeout > 86_400)) {
            throw new InvalidOption('serverTimeout', 'is not a finite number of seconds above 0 and at most 86400');
        }

        if ($attempts !== null && $attempts < 1) {
            throw new InvalidOption('attempts', 'is below 1');
        }
    }

    public static function ip(string $address): bool
    {
        return self::packed($address) !== null;
    }

    public static function packed(string $address): ?string
    {
        $cut = \strpos($address, '%');
        $text = $cut === false ? $address : \substr($address, 0, $cut);

        if (\preg_match('/\A[0-9A-Fa-f:.]+\z/', $text) !== 1 || self::leadingZero($text)) {
            return null;
        }

        $binary = @\inet_pton($text);

        if ($binary === false) {
            return null;
        }

        if ($cut === false) {
            return $binary;
        }

        $zone = \substr($address, $cut + 1);

        return \strlen($binary) === 16 && self::zone($zone) ? $binary . '%' . $zone : null;
    }

    public static function canonical(string $address): ?string
    {
        $packed = self::packed($address);

        if ($packed === null) {
            return null;
        }

        $length = \strlen($packed) === 4 ? 4 : 16;
        $text = (string) \inet_ntop(\substr($packed, 0, $length));

        return $text . \substr($packed, $length);
    }

    public static function zoned(string $packed, int $index): string
    {
        $text = (string) \inet_ntop($packed);

        return $index > 0 && \ord($packed[0]) === 0xFE && (\ord($packed[1]) & 0xC0) === 0x80 ? $text . '%' . $index : $text;
    }

    /** @return array{string, int} */
    private static function server(string $text): array
    {
        if (\str_contains($text, '://')) {
            throw new InvalidOption('servers', \sprintf('has "%s", which carries a scheme; schemes are kept for a later release, so give an address with an optional port', Text::shown($text)));
        }

        $port = '53';

        if (\str_starts_with($text, '[')) {
            $close = \strpos($text, ']');

            if ($close === false) {
                throw new InvalidOption('servers', \sprintf('has "%s", which has an unclosed bracket', Text::shown($text)));
            }

            $address = \substr($text, 1, $close - 1);
            $rest = \substr($text, $close + 1);

            $port = $rest === '' ? '53' : ($rest[0] === ':' ? \substr($rest, 1) : $rest);
        } elseif (\substr_count($text, ':') === 1) {
            [$address, $port] = \explode(':', $text);
        } else {
            $address = $text;
        }

        $cut = \strpos($address, '%');

        if (self::leadingZero($cut === false ? $address : \substr($address, 0, $cut))) {
            throw new InvalidOption('servers', \sprintf('has "%s", which has a leading zero in an IPv4 octet; write each octet without one, as in 192.0.2.1', Text::shown($text)));
        }

        if ($cut !== false && $cut < \strlen($address) - 1 && ! self::zone(\substr($address, $cut + 1))) {
            throw new InvalidOption('servers', \sprintf('has "%s", whose zone is not 1 to 32 letters, digits, dots, underscores or hyphens; give the name of the interface, as in fe80::1%%eth0', Text::shown($text)));
        }

        if (! self::ip($address)) {
            throw new InvalidOption('servers', \sprintf('has "%s", which is not an IP address with an optional port', Text::shown($text)));
        }

        if (\preg_match('/^\d+$/', $port) !== 1 || (int) $port < 1 || (int) $port > 65_535) {
            throw new InvalidOption('servers', \sprintf('has "%s", whose port is not between 1 and 65535', Text::shown($text)));
        }

        return [$address, (int) $port];
    }

    private static function leadingZero(string $text): bool
    {
        return \preg_match('/(?:\A|:)((?:[0-9]+\.){3}[0-9]+)\z/', $text, $dotted) === 1 && \preg_match('/(?:\A|\.)0[0-9]/', $dotted[1]) === 1;
    }

    private static function zone(string $zone): bool
    {
        return \preg_match('/\A[A-Za-z0-9._-]{1,32}\z/', $zone) === 1;
    }
}
