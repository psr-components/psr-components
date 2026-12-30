<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Records;
use PsrComponents\Dns\RecordInterface;

final readonly class Svcb implements RecordInterface
{
    private const array ARGUMENTS = [1 => 'alpn', 2 => 'defaultAlpn', 3 => 'port', 4 => 'ipv4Hints', 5 => 'ech', 6 => 'ipv6Hints'];

    /**
     * @internal
     *
     * @param list<string> $alpn
     * @param list<string> $ipv4Hints
     * @param list<string> $ipv6Hints
     * @param array<int, string> $params
     */
    public function __construct(
        #[Override]
        public string $name,
        #[Override]
        public int $type,
        #[Override]
        public int $ttl,
        #[Override]
        public string $data,
        public int $priority,
        public string $target,
        public array $alpn,
        public bool $defaultAlpn,
        public ?int $port,
        public array $ipv4Hints,
        public array $ipv6Hints,
        public ?string $ech,
        public array $params,
    ) {}

    /**
     * @param array<mixed> $alpn
     * @param list<string> $ipv4Hints
     * @param list<string> $ipv6Hints
     * @param array<mixed> $params
     */
    public static function of(
        string $name,
        int $priority,
        string $target = '.',
        array $alpn = [],
        bool $defaultAlpn = true,
        ?int $port = null,
        array $ipv4Hints = [],
        array $ipv6Hints = [],
        ?string $ech = null,
        array $params = [],
        int $ttl = 300,
    ): self {
        return self::build($name, 64, $priority, $target, $alpn, $defaultAlpn, $port, $ipv4Hints, $ipv6Hints, $ech, $params, $ttl);
    }

    /**
     * @param array<mixed> $alpn
     * @param list<string> $ipv4Hints
     * @param list<string> $ipv6Hints
     * @param array<mixed> $params
     */
    public static function https(
        string $name,
        int $priority,
        string $target = '.',
        array $alpn = [],
        bool $defaultAlpn = true,
        ?int $port = null,
        array $ipv4Hints = [],
        array $ipv6Hints = [],
        ?string $ech = null,
        array $params = [],
        int $ttl = 300,
    ): self {
        return self::build($name, 65, $priority, $target, $alpn, $defaultAlpn, $port, $ipv4Hints, $ipv6Hints, $ech, $params, $ttl);
    }

    /**
     * @param array<mixed> $alpn
     * @param list<string> $ipv4Hints
     * @param list<string> $ipv6Hints
     * @param array<mixed> $params
     */
    private static function build(string $name, int $type, int $priority, string $target, array $alpn, bool $defaultAlpn, ?int $port, array $ipv4Hints, array $ipv6Hints, ?string $ech, array $params, int $ttl): self
    {
        $target = Fields::name('target', $target);
        $data = pack('n', Fields::number('priority', $priority, 16)) . Names::wire($target);
        $ipv4 = array_map(static fn(string $hint): string => Fields::address('ipv4Hints', $hint, false, 'has'), $ipv4Hints);
        $ipv6 = array_map(static fn(string $hint): string => Fields::address('ipv6Hints', $hint, true, 'has'), $ipv6Hints);

        $protocols = self::protocols($alpn);

        $given = self::parameters($params);

        $all = $given + array_filter(
            [
                1 => $protocols === [] ? null : implode('', array_map(self::protocol(...), $protocols)),
                2 => $defaultAlpn ? null : '',
                3 => $port === null ? null : pack('n', Fields::number('port', $port, 16)),
                4 => $ipv4 === [] ? null : implode('', $ipv4),
                5 => $ech,
                6 => $ipv6 === [] ? null : implode('', $ipv6),
            ],
            static fn(?string $value): bool => $value !== null,
        );
        ksort($all);

        if (isset($all[0]) && ($all[0] === '' || \strlen($all[0]) % 2 !== 0)) {
            throw new InvalidOption('params', 'has a mandatory list, key 0, that is not whole keys');
        }

        if ($priority !== 0 && isset($all[0]) && !Records::listed($all[0], $all)) {
            throw new InvalidOption('params', 'has a mandatory list, key 0, that does not name keys the record has, each once and in increasing order');
        }

        if ($priority !== 0 && !$defaultAlpn && $alpn === []) {
            throw new InvalidOption('defaultAlpn', 'is false with no alpn beside it, which a record in service form needs');
        }

        foreach ($all as $key => $value) {
            $data .= pack('n2', $key, \strlen($value)) . $value;
        }

        if (\strlen($data) > 0xffff) {
            $sizes = array_map(strlen(...), $all);
            arsort($sizes);

            throw new InvalidOption(self::ARGUMENTS[(int) array_key_first($sizes)] ?? 'params', 'makes the data longer than 65,535 bytes');
        }

        $text = static fn(string $address): string => (string) inet_ntop($address);

        return new self(Fields::name('name', $name), $type, Fields::ttl($ttl), $data, $priority, $target, $protocols, $defaultAlpn, $port, array_map($text, $ipv4), array_map($text, $ipv6), $ech, $all);
    }

    /**
     * @param array<mixed> $params
     * @return array<int, string>
     */
    private static function parameters(array $params): array
    {
        $given = [];

        foreach ($params as $key => $value) {
            if (!\is_int($key)) {
                throw new InvalidOption('params', 'has a key that is not an integer');
            }

            if (!\is_string($value)) {
                throw new InvalidOption('params', \sprintf('has a value for key %d that is not a string', $key));
            }

            if (isset(self::ARGUMENTS[$key])) {
                throw new InvalidOption('params', \sprintf('has key %d, which the %s argument sets', $key, self::ARGUMENTS[$key]));
            }

            if ($key < 0 || $key > 0xffff) {
                throw new InvalidOption('params', \sprintf('has key %d, outside 0 to 65,535', $key));
            }

            $given[$key] = $value;
        }

        return $given;
    }

    /**
     * @param array<mixed> $alpn
     * @return list<string>
     */
    private static function protocols(array $alpn): array
    {
        $protocols = [];

        foreach ($alpn as $protocol) {
            if (!\is_string($protocol)) {
                throw new InvalidOption('alpn', 'has a protocol that is not a string');
            }

            $protocols[] = $protocol;
        }

        return $protocols;
    }

    private static function protocol(string $protocol): string
    {
        if ($protocol === '' || \strlen($protocol) > 255) {
            throw new InvalidOption('alpn', 'has a protocol that is empty or longer than 255 bytes');
        }

        return \chr(\strlen($protocol)) . $protocol;
    }
}
