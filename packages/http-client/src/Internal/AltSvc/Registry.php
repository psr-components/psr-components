<?php

declare(strict_types=1);

namespace PsrComponents\Http\Client\Internal\AltSvc;

use Exception;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Clock\SystemClock;
use PsrComponents\Http\Client\Internal\Host;

/**
 * @internal
 */
final class Registry
{
    public const int BROKEN = 300;
    public const int CAPACITY = 256;
    public const string KEY_PREFIX = 'psr_components.alt_svc.';

    /** @var array<string, array{h3: int, broken: int}> */
    private array $entries = [];

    public function __construct(
        private readonly ?CacheInterface $cache = null,
        private readonly ClockInterface $clock = new SystemClock(),
    ) {}

    public function learn(string $origin, string $field): void
    {
        if (!str_starts_with($origin, 'https://')) {
            return;
        }

        $advertisement = Header::parse($field);

        if (!$advertisement instanceof Advertisement) {
            return;
        }

        $now = $this->now();
        $maxAge = 0;

        foreach ($advertisement->alternatives as $alternative) {
            if ($alternative->maxAge > 0 && self::ours($alternative, $origin)) {
                $maxAge = $alternative->maxAge;

                break;
            }
        }

        $known = $this->entries[$origin] ?? null;
        $left = ($known['h3'] ?? 0) - $now;

        if ($maxAge > 0 ? $left * 2 >= $maxAge && $maxAge >= $left : $known !== null && $left <= 0) {
            if ($known !== null) {
                $this->remember($origin, $known, true);
            }

            return;
        }

        $this->store($origin, $maxAge > 0 ? $now + $maxAge : 0, $this->load($origin)['broken'], $now);
    }

    public function usable(string $origin): bool
    {
        $now = $this->now();
        $entry = $this->load($origin);

        return $entry['h3'] > $now && $entry['broken'] <= $now;
    }

    public function broken(string $origin): void
    {
        $now = $this->now();

        $this->store($origin, $this->load($origin)['h3'], $now + self::BROKEN, $now);
    }

    private static function ours(Alternative $alternative, string $origin): bool
    {
        if ($alternative->protocol !== 'h3') {
            return false;
        }

        $separator = strrpos($origin, ':');

        if ($separator === false || $alternative->port !== (int) substr($origin, $separator + 1)) {
            return false;
        }

        $host = Host::of(substr($origin, 8, $separator - 8));

        return $host !== null && ($alternative->host === '' || strtolower($alternative->host) === strtolower($host));
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private static function key(string $origin): string
    {
        return self::KEY_PREFIX . sha1($origin);
    }

    /** @return array{h3: int, broken: int} */
    private static function read(mixed $value, int $now): array
    {
        if (\is_array($value) && isset($value['h3'], $value['broken']) && \is_int($value['h3']) && \is_int($value['broken'])) {
            return ['h3' => min($value['h3'], $now + Header::MAX_AGE), 'broken' => min($value['broken'], $now + self::BROKEN)];
        }

        return ['h3' => 0, 'broken' => 0];
    }

    /** @return array{h3: int, broken: int} */
    private function load(string $origin): array
    {
        if (!$this->cache instanceof CacheInterface) {
            return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
        }

        try {
            $read = self::read($this->cache->get(self::key($origin)), $this->now());
        } catch (Exception) {
            return $this->entries[$origin] ?? ['h3' => 0, 'broken' => 0];
        }

        $entry = ['h3' => $read['h3'], 'broken' => max($read['broken'], $this->entries[$origin]['broken'] ?? 0)];

        if ($entry['h3'] > 0 || $entry['broken'] > 0) {
            $this->remember($origin, $entry, false);
        } else {
            unset($this->entries[$origin]);
        }

        return $entry;
    }

    /** @param array{h3: int, broken: int} $entry */
    private function remember(string $origin, array $entry, bool $written): void
    {
        if ($written) {
            unset($this->entries[$origin]);
        }

        $this->entries[$origin] = $entry;

        while (\count($this->entries) > self::CAPACITY) {
            unset($this->entries[array_key_first($this->entries)]);
        }
    }

    private function store(string $origin, int $h3, int $broken, int $now): void
    {
        $lifetime = max($h3, $broken) - $now;

        $this->remember($origin, ['h3' => $h3, 'broken' => $broken], true);

        if (!$this->cache instanceof CacheInterface) {
            return;
        }

        try {
            if ($lifetime > 0) {
                $this->cache->set(self::key($origin), ['h3' => $h3, 'broken' => $broken], $lifetime);
            } else {
                $this->cache->delete(self::key($origin));
            }
        } catch (Exception) {
        }
    }
}
