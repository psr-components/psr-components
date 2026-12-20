<?php

declare(strict_types=1);

namespace PsrComponents\SimpleCache\Testing;

use Closure;
use DateInterval;
use DateTimeImmutable;
use Generator;
use Override;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;
use PsrComponents\Cache\Testing\FakeCache;
use PsrComponents\Clock\SystemClock;
use PsrComponents\SimpleCache\Exceptions\InvalidKey;
use PsrComponents\SimpleCache\Exceptions\ValueNotSerializable;
use PsrComponents\SimpleCache\Internal\Keys;
use PsrComponents\SimpleCache\Internal\Ttl;
use PsrComponents\SimpleCache\SimpleCache;
use PsrComponents\SimpleCache\Testing\Internal\Assertions;

final class FakeSimpleCache implements CacheInterface
{
    private readonly SimpleCache $cache;

    /** @var list<Written> */
    private array $written = [];

    /** @var list<string> */
    private array $deleted = [];

    private int $cleared = 0;

    public function __construct(private readonly ClockInterface $clock = new SystemClock())
    {
        $this->cache = new SimpleCache(new FakeCache($clock));
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($key, $default);
    }

    /**
     * @throws InvalidKey
     * @throws ValueNotSerializable
     */
    #[Override]
    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        $result = $this->cache->set($key, $value, $ttl);
        $this->record($key, $value, $ttl);

        return $result;
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function delete(string $key): bool
    {
        $result = $this->cache->delete($key);
        $this->deleted[] = $key;

        return $result;
    }

    #[Override]
    public function clear(): bool
    {
        $result = $this->cache->clear();
        ++$this->cleared;

        return $result;
    }

    /**
     * @param iterable<mixed> $keys
     * @return Generator<string, mixed>
     * @throws InvalidKey
     */
    #[Override]
    public function getMultiple(iterable $keys, mixed $default = null): Generator
    {
        return $this->cache->getMultiple($keys, $default);
    }

    /**
     * @param iterable<mixed, mixed> $values
     * @throws InvalidKey
     * @throws ValueNotSerializable
     */
    #[Override]
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        $entries = Keys::entries($values);
        $result = $this->cache->setMultiple((static function () use ($entries): Generator {
            foreach ($entries as [$key, $value]) {
                yield $key => $value;
            }
        })(), $ttl);

        foreach ($entries as [$key, $value]) {
            $this->record($key, $value, $ttl);
        }

        return $result;
    }

    /**
     * @param iterable<mixed> $keys
     * @throws InvalidKey
     */
    #[Override]
    public function deleteMultiple(iterable $keys): bool
    {
        $keys = Keys::list($keys);
        $result = $this->cache->deleteMultiple($keys);
        array_push($this->deleted, ...$keys);

        return $result;
    }

    /**
     * @throws InvalidKey
     */
    #[Override]
    public function has(string $key): bool
    {
        return $this->cache->has($key);
    }

    /**
     * @return list<Written>
     */
    public function written(): array
    {
        return $this->written;
    }

    /**
     * @return list<string>
     */
    public function deleted(): array
    {
        return $this->deleted;
    }

    public function cleared(): int
    {
        return $this->cleared;
    }

    public function reset(): void
    {
        $this->written = [];
        $this->deleted = [];
        $this->cleared = 0;
    }

    /**
     * @param (Closure(Written): bool)|null $match
     * @throws InvalidExpectation
     */
    public function assertWritten(string $key, ?Closure $match = null, ?int $times = null): void
    {
        self::expect($times);
        $found = $this->count($key, $match);
        $described = '"' . self::line($key) . '" to be written';
        $matching = self::matching($match);

        if ($times === null && $found === 0) {
            Assertions::fail("Expected {$described}{$matching}. " . $this->recorded());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$described} " . self::times($times) . "{$matching}, but it was written " . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    /**
     * @param (Closure(Written): bool)|null $match
     * @throws InvalidExpectation
     */
    public function assertNotWritten(string $key, ?Closure $match = null): void
    {
        $found = $this->count($key, $match);

        if ($found !== 0) {
            Assertions::fail('Expected "' . self::line($key) . '" not to be written' . self::matching($match) . ', but it was written ' . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNothingWritten(): void
    {
        if ($this->written !== []) {
            Assertions::fail('Expected nothing to be written. ' . $this->recorded());
        }

        Assertions::pass();
    }

    /**
     * @throws InvalidExpectation
     */
    public function assertDeleted(string $key, ?int $times = null): void
    {
        self::expect($times);
        $found = count(array_keys($this->deleted, $key, true));
        $described = '"' . self::line($key) . '" to be deleted';
        $recorded = $this->deleted === [] ? 'Nothing was deleted.' : 'Deleted: ' . self::line(implode(', ', $this->deleted)) . '.';

        if ($times === null && $found === 0) {
            Assertions::fail("Expected {$described}. {$recorded}");
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$described} " . self::times($times) . ', but it was deleted ' . self::times($found) . ". {$recorded}");
        }

        Assertions::pass();
    }

    /**
     * @throws InvalidExpectation
     */
    public function assertCleared(?int $times = null): void
    {
        self::expect($times);

        if ($times === null && $this->cleared === 0) {
            Assertions::fail('Expected the cache to be cleared, but it was not cleared.');
        }

        if ($times !== null && $this->cleared !== $times) {
            Assertions::fail('Expected the cache to be cleared ' . self::times($times) . ', but it was cleared ' . self::times($this->cleared) . '.');
        }

        Assertions::pass();
    }

    private function record(string $key, mixed $value, int|DateInterval|null $ttl): void
    {
        if (Ttl::past($ttl)) {
            $this->deleted[] = $key;

            return;
        }

        $now = DateTimeImmutable::createFromInterface($this->clock->now());
        $expiresAt = match (true) {
            $ttl === null => null,
            $ttl instanceof DateInterval => $now->add($ttl),
            default => $now->modify("+{$ttl} seconds"),
        };

        $this->written[] = new Written($key, is_object($value) || is_array($value) ? unserialize(serialize($value)) : $value, $expiresAt);
    }

    /**
     * @param (Closure(Written): bool)|null $match
     */
    private function count(string $key, ?Closure $match): int
    {
        $found = 0;

        foreach ($this->written as $written) {
            if ($written->key === $key && (!$match instanceof Closure || self::matches($match, $written))) {
                ++$found;
            }
        }

        return $found;
    }

    /**
     * @param Closure(Written): mixed $match
     */
    private static function matches(Closure $match, Written $written): bool
    {
        $result = $match($written);

        if (!is_bool($result)) {
            throw new InvalidExpectation('match', 'The match callback must return true or false; it returned ' . get_debug_type($result) . '.');
        }

        return $result;
    }

    private static function matching(?Closure $match): string
    {
        return $match instanceof Closure ? ' matching the given callback' : '';
    }

    private static function expect(?int $times): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation('times', "The expected number of times must be zero or greater; got {$times}.");
        }
    }

    private function recorded(): string
    {
        if ($this->written === []) {
            return 'Nothing was written.';
        }

        $lines = array_map(static fn(Written $written): string => self::line('- ' . $written->key . ' => ' . self::describe($written->value) . ($written->expiresAt instanceof DateTimeImmutable ? ' (expires ' . $written->expiresAt->format(DATE_ATOM) . ')' : '')), $this->written);

        return "Written:\n" . implode("\n", $lines);
    }

    private static function describe(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];

            foreach ($value as $key => $item) {
                $parts[] = var_export($key, true) . ' => ' . self::describe($item);
            }

            return '[' . implode(', ', $parts) . ']';
        }

        return is_object($value) ? 'object(' . $value::class . ')' : var_export($value, true);
    }

    private static function times(int $count): string
    {
        return $count === 1 ? '1 time' : "{$count} times";
    }

    private static function line(string $text): string
    {
        return addcslashes($text, "\0..\37\177");
    }
}
