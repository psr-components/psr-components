<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheException;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Dns\Record\Svcb;
use PsrComponents\Dns\Record\Txt;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use Throwable;

/** @internal */
final class Cache
{
    private const int VERSION = 1;

    private const int DAY = 86_400;

    private const int BUDGET = 33_554_432;

    private const int ENTRY = 1_024;

    private const int RECORD = 1_024;

    private const int PIECE = 64;

    private const int FRAME = 1_024;

    private const int ANSWERS = 65_518;

    private const int NAME = 253;

    private const array NAMES = [2 => 1, 5 => 1, 6 => 2, 12 => 1, 15 => 1, 33 => 1, 35 => 1, 39 => 1, 64 => 1, 65 => 1];

    /** @var array<string, array{int, int, Outcome, int}> */
    private array $entries = [];

    private int $held = 0;

    private ?Config $seen = null;

    private string $scope = '';

    /** @param Closure(): Config $config */
    public function __construct(private readonly Closure $config, private readonly ClockInterface $clock, private readonly ?CacheInterface $shared = null, private readonly int $size = 4_096) {}

    public function get(string $name, int $type): ?Outcome
    {
        $scope = $this->scope();
        $key = self::key($name, $type);
        $now = $this->clock->now()->getTimestamp();
        $entry = $this->entries[$key] ?? null;

        if ($entry !== null) {
            unset($this->entries[$key]);

            if ($now < $entry[0]) {
                $this->entries[$key] = $entry;

                return self::served($name, $type, $entry[0], $entry[1], $entry[2], $now);
            }

            $this->held -= $entry[3];
        }

        $entry = $this->remembered($scope, $key, $name, $type, $now);

        if ($entry === null) {
            return null;
        }

        $this->keep($key, ...$entry);

        return self::served($name, $type, ...$entry, now: $now);
    }

    public function put(Outcome $outcome): void
    {
        $ttl = self::life($outcome->ttl, $outcome->records);

        if ($ttl <= 0) {
            return;
        }

        $scope = $this->scope();
        $key = self::key($outcome->name, $outcome->type);
        $now = $this->clock->now()->getTimestamp();
        $this->keep($key, $now + $ttl, $now, $outcome);

        if (!$this->shared instanceof CacheInterface || $outcome->failure instanceof Throwable) {
            return;
        }

        try {
            $this->shared->set(self::shared($scope, $key), [
                'v' => self::VERSION,
                'servers' => $scope,
                'name' => strtolower($outcome->name),
                'type' => $outcome->type,
                'at' => $now,
                'expires' => $now + $ttl,
                'exists' => $outcome->exists,
                'records' => array_map(static fn(RecordInterface $record): array => [$record->name, $record->type, $record->ttl, base64_encode($record->data)], $outcome->records),
            ], $ttl);
        } catch (CacheException) {
        }
    }

    private function scope(): string
    {
        $config = ($this->config)();

        if ($config === $this->seen) {
            return $this->scope;
        }

        $servers = array_map(static fn(array $server): string => $server[0] . ' ' . $server[1], $config->servers);
        sort($servers);
        $scope = hash('sha256', implode("\n", $servers));

        if ($scope !== $this->scope) {
            $this->entries = [];
            $this->held = 0;
        }

        $this->seen = $config;
        $this->scope = $scope;

        return $scope;
    }

    private function keep(string $key, int $expires, int $made, Outcome $outcome): void
    {
        $this->drop($key);
        $cost = self::cost($outcome);

        if ($cost > self::BUDGET >> 3) {
            return;
        }

        $this->entries[$key] = [$expires, $made, $outcome, $cost];
        $this->held += $cost;

        while (\count($this->entries) > $this->size || $this->held > self::BUDGET) {
            $this->drop((string) array_key_first($this->entries));
        }
    }

    private function drop(string $key): void
    {
        $entry = $this->entries[$key] ?? null;

        if ($entry !== null) {
            $this->held -= $entry[3];
            unset($this->entries[$key]);
        }
    }

    private static function cost(Outcome $outcome): int
    {
        $cost = self::ENTRY + ($outcome->failure instanceof Throwable ? self::FRAME * \count($outcome->failure->getTrace()) : 0);

        foreach ($outcome->records as $record) {
            $pieces = match (true) {
                $record instanceof Txt => \count($record->strings),
                $record instanceof Svcb => \count($record->params) + \count($record->alpn) + \count($record->ipv4Hints) + \count($record->ipv6Hints),
                default => 0,
            };
            $cost += self::RECORD + \strlen($record->name) + 6 * \strlen($record->data) + self::PIECE * $pieces;
        }

        return $cost;
    }

    /** @return array{int, int, Outcome}|null */
    private function remembered(string $scope, string $key, string $name, int $type, int $now): ?array
    {
        if (!$this->shared instanceof CacheInterface) {
            return null;
        }

        try {
            $value = $this->shared->get(self::shared($scope, $key));
        } catch (CacheException) {
            return null;
        }

        if (!\is_array($value) || ($value['v'] ?? null) !== self::VERSION || ($value['servers'] ?? null) !== $scope || ($value['name'] ?? null) !== strtolower($name) || ($value['type'] ?? null) !== $type || !\array_key_exists('exists', $value) || !\is_int($at = $value['at'] ?? null) || !\is_int($expires = $value['expires'] ?? null) || $expires <= $now || $expires - $now > self::DAY || $at - $now > self::DAY || $expires - $at > self::DAY) {
            return null;
        }

        $exists = $value['exists'];
        $records = self::records($value['records'] ?? null, $type, max(0, $now - $at), $expires - $now);

        if (($exists !== null && !\is_bool($exists)) || $records === null) {
            return null;
        }

        return [$now + self::life($expires - $now, $records), $now, new Outcome($name, $type, Source::Cache, records: $records, exists: $exists)];
    }

    /** @return list<RecordInterface>|null */
    private static function records(mixed $values, int $type, int $gone, int $most): ?array
    {
        if (!\is_array($values) || !array_is_list($values)) {
            return null;
        }

        $records = [];
        $room = self::ANSWERS;

        foreach ($values as $value) {
            if (!\is_array($value) || !array_is_list($value) || \count($value) !== 4 || !\is_string($value[0]) || !\is_string($value[3])) {
                return null;
            }

            $bytes = base64_decode($value[3], true);
            $ttl = \is_int($value[2]) ? min($value[2] - $gone, $most) : 0;

            if (!\is_int($value[1]) || $value[1] < 0 || $value[1] > 0xffff || ($type !== 255 && $value[1] !== $type) || $ttl < 1 || $bytes === false || Names::canonical($value[0]) !== $value[0]) {
                return null;
            }

            $room -= 12 + max(0, \strlen($bytes) - self::NAME * (self::NAMES[$value[1]] ?? 0));

            if ($room < 0) {
                return null;
            }

            try {
                $records[] = Records::from($value[0], $value[1], $ttl, $bytes);
            } catch (Malformed) {
                return null;
            }
        }

        return $records;
    }

    /** @param list<RecordInterface> $records */
    private static function life(int $ttl, array $records): int
    {
        foreach ($records as $record) {
            $ttl = min($ttl, $record->ttl);
        }

        return $ttl;
    }

    private static function served(string $name, int $type, int $expires, int $made, Outcome $outcome, int $now): Outcome
    {
        $gone = max(0, $now - $made);

        return new Outcome(
            $name,
            $type,
            Source::Cache,
            records: array_map(static fn(RecordInterface $record): RecordInterface => Records::from($record->name, $record->type, min($record->ttl - $gone, $expires - $now), $record->data), $outcome->records),
            exists: $outcome->exists,
            failure: $outcome->failure,
            ttl: $expires - $now,
        );
    }

    private static function key(string $name, int $type): string
    {
        return strtolower($name) . "\0" . $type;
    }

    private static function shared(string $scope, string $key): string
    {
        return 'dns.' . substr(hash('sha256', $scope . "\0" . $key), 0, 40);
    }
}
