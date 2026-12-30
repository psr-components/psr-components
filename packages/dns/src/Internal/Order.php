<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Psr\Clock\ClockInterface;
use PsrComponents\Async\Exceptions\ConnectFailed;
use PsrComponents\Async\Exceptions\DescriptorLimit;
use PsrComponents\Async\Exceptions\InvalidOption;
use PsrComponents\Async\Net\Udp;

/** @internal */
final class Order
{
    /** @var (Closure(string): ?string)|null */
    public static ?Closure $source = null;

    private const float KEPT = 5.0;

    private const int LIMIT = 256;

    private const string MAPPED = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    private const string LOOPBACK = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\x01";

    private const array POLICY = [
        [self::LOOPBACK, 128, 50, 0],
        [self::MAPPED, 96, 35, 4],
        ["\0\0\0\0\0\0\0\0\0\0\0\0", 96, 1, 3],
        ["\x20\x01\0\0", 32, 5, 5],
        ["\x20\x02", 16, 30, 2],
        ["\x3f\xfe", 16, 1, 12],
        ["\xfe\xc0", 10, 1, 11],
        ["\xfc", 7, 3, 13],
    ];

    /** @var array<string, array{float, array{bool, bool, bool, int, int, int}}> */
    private array $known = [];

    public function __construct(private readonly ClockInterface $clock) {}

    /**
     * @param list<string> $addresses
     * @return list<string>
     */
    public function sort(array $addresses): array
    {
        if (\count($addresses) < 2) {
            return $addresses;
        }

        $now = (float) $this->clock->now()->format('U.u');
        $ranked = [];

        foreach ($addresses as $address) {
            $ranked[] = [$address, $this->rank($address, $now)];
        }

        usort($ranked, static fn(array $a, array $b): int => self::compare($a[1], $b[1]));
        $reached = [];
        $unreached = [];

        foreach ($ranked as [$address, $rank]) {
            if ($rank[0]) {
                $reached[] = $address;
            } else {
                $unreached[] = $address;
            }
        }

        return [...self::interleave($reached), ...$unreached];
    }

    /** @return array{bool, bool, bool, int, int, int} */
    private function rank(string $destination, float $now): array
    {
        $known = $this->known[$destination] ?? null;

        if ($known !== null && $now - $known[0] < self::KEPT) {
            return $known[1];
        }

        $packed = Config::packed($destination);

        if ($packed === null) {
            $rank = [false, false, false, 0, 0, 0];
        } else {
            $found = self::$source instanceof Closure ? (self::$source)($destination) : self::probe($destination);
            $source = $found === null ? null : Config::packed($found);
            $rank = self::classify(self::mapped($packed), $source === null ? null : self::mapped($source));
        }

        if ($known === null && \count($this->known) >= self::LIMIT) {
            $this->known = [];
        }

        $this->known[$destination] = [$now, $rank];

        return $rank;
    }

    private static function probe(string $destination): ?string
    {
        try {
            $udp = Udp::connect($destination, 9);
        } catch (ConnectFailed|DescriptorLimit|InvalidOption) {
            return null;
        }

        $local = $udp->local;
        $udp->close();

        return str_starts_with($local, '[') ? substr($local, 1, (int) strrpos($local, ']') - 1) : substr($local, 0, (int) strrpos($local, ':'));
    }

    /** @return array{bool, bool, bool, int, int, int} */
    private static function classify(string $destination, ?string $source): array
    {
        [$precedence, $label] = self::policy($destination);
        $scope = self::scope($destination);

        if ($source === null) {
            return [false, false, false, $precedence, $scope, 0];
        }

        return [true, self::scope($source) === $scope, self::policy($source)[1] === $label, $precedence, $scope, self::common(substr($destination, 0, 8), substr($source, 0, 8))];
    }

    /**
     * @param array{bool, bool, bool, int, int, int} $a
     * @param array{bool, bool, bool, int, int, int} $b
     */
    private static function compare(array $a, array $b): int
    {
        return [$b[0], $b[1], $b[2], $b[3], $a[4], $b[5]] <=> [$a[0], $a[1], $a[2], $a[3], $b[4], $a[5]];
    }

    /**
     * @param list<string> $sorted
     * @return list<string>
     */
    private static function interleave(array $sorted): array
    {
        $six = str_contains($sorted[0] ?? '', ':');
        $first = [];
        $other = [];

        foreach ($sorted as $address) {
            if (str_contains($address, ':') === $six) {
                $first[] = $address;
            } else {
                $other[] = $address;
            }
        }

        $interleaved = [];

        foreach ($first as $at => $address) {
            $interleaved[] = $address;

            if (isset($other[$at])) {
                $interleaved[] = $other[$at];
            }
        }

        return [...$interleaved, ...\array_slice($other, \count($first))];
    }

    private static function mapped(string $packed): string
    {
        return \strlen($packed) === 4 ? self::MAPPED . $packed : substr($packed, 0, 16);
    }

    /** @return array{int, int} */
    private static function policy(string $address): array
    {
        foreach (self::POLICY as [$prefix, $bits, $precedence, $label]) {
            if (self::common($address, $prefix) >= $bits) {
                return [$precedence, $label];
            }
        }

        return [40, 1];
    }

    private static function scope(string $address): int
    {
        $first = \ord($address[0]);
        $second = \ord($address[1]);

        if (str_starts_with($address, self::MAPPED)) {
            return $address[12] === "\x7f" || substr($address, 12, 2) === "\xa9\xfe" ? 2 : 14;
        }

        return match (true) {
            $address === self::LOOPBACK, $first === 0xfe && ($second & 0xc0) === 0x80 => 2,
            $first === 0xff => $second & 0x0f,
            $first === 0xfe && ($second & 0xc0) === 0xc0 => 5,
            default => 14,
        };
    }

    private static function common(string $a, string $b): int
    {
        $length = min(\strlen($a), \strlen($b));

        for ($at = 0; $at < $length; ++$at) {
            $differ = \ord($a[$at]) ^ \ord($b[$at]);

            if ($differ !== 0) {
                return $at * 8 + 8 - \strlen(decbin($differ));
            }
        }

        return $length * 8;
    }
}
