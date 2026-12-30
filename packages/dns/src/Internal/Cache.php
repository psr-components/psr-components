<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

use Closure;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheException;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\Source;
use Throwable;

/** @internal */
final class Cache
{
    private const int VERSION = 1;

    private const int DAY = 86_400;

    /** @var array<string, array{int, int, Outcome}> */
    private array $entries = [];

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

                return self::served($name, $type, $entry, $now);
            }
        }

        $entry = $this->remembered($scope, $key, $name, $type, $now);

        if ($entry === null) {
            return null;
        }

        $this->keep($key, $entry);

        return self::served($name, $type, $entry, $now);
    }

    public function put(Outcome $outcome): void
    {
        if ($outcome->ttl <= 0) {
            return;
        }

        $scope = $this->scope();
        $key = self::key($outcome->name, $outcome->type);
        $now = $this->clock->now()->getTimestamp();
        $this->keep($key, [$now + $outcome->ttl, $now, $outcome]);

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
                'expires' => $now + $outcome->ttl,
                'exists' => $outcome->exists,
                'records' => array_map(static fn(RecordInterface $record): array => [$record->name, $record->type, $record->ttl, base64_encode($record->data)], $outcome->records),
            ], $outcome->ttl);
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
        }

        $this->seen = $config;
        $this->scope = $scope;

        return $scope;
    }

    /** @param array{int, int, Outcome} $entry */
    private function keep(string $key, array $entry): void
    {
        unset($this->entries[$key]);
        $this->entries[$key] = $entry;

        if (\count($this->entries) > $this->size) {
            unset($this->entries[array_key_first($this->entries)]);
        }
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
        $records = self::records($value['records'] ?? null, max(0, $now - $at), $at > $now ? $expires - $now : PHP_INT_MAX);

        if (($exists !== null && !\is_bool($exists)) || $records === null) {
            return null;
        }

        return [$expires, $now, new Outcome($name, $type, Source::Cache, records: $records, exists: $exists)];
    }

    /** @return list<RecordInterface>|null */
    private static function records(mixed $values, int $gone, int $most): ?array
    {
        if (!\is_array($values) || !array_is_list($values)) {
            return null;
        }

        $records = [];

        foreach ($values as $value) {
            if (!\is_array($value) || !array_is_list($value) || \count($value) !== 4 || !\is_string($value[0]) || !\is_string($value[3])) {
                return null;
            }

            $bytes = base64_decode($value[3], true);
            $ttl = \is_int($value[2]) ? min($value[2] - $gone, $most) : 0;

            if (!\is_int($value[1]) || $value[1] < 0 || $value[1] > 0xffff || $ttl < 1 || $bytes === false) {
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

    /** @param array{int, int, Outcome} $entry */
    private static function served(string $name, int $type, array $entry, int $now): Outcome
    {
        [$expires, $made, $outcome] = $entry;
        $gone = max(0, $now - $made);

        return new Outcome(
            $name,
            $type,
            Source::Cache,
            records: array_map(static fn(RecordInterface $record): RecordInterface => Records::from($record->name, $record->type, $record->ttl - $gone, $record->data), $outcome->records),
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
