<?php

declare(strict_types=1);

namespace PsrComponents\Cache\Testing;

use Closure;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use PsrComponents\Cache\Cache;
use PsrComponents\Cache\Internal\Core;
use PsrComponents\Cache\Internal\Delegates;
use PsrComponents\Cache\Internal\MemoryStore;
use PsrComponents\Cache\Testing\Internal\Assertions;
use PsrComponents\Clock\SystemClock;
use Random\Randomizer;

final class FakeCache implements Cache
{
    use Delegates;

    /** @var list<Cached> */
    private array $cached = [];

    /** @var list<string> */
    private array $invalidated = [];

    public function __construct(ClockInterface $clock = new SystemClock(), Randomizer $randomizer = new Randomizer())
    {
        $this->core = new Core(
            new MemoryStore(),
            '',
            null,
            10.0,
            $clock,
            null,
            $randomizer,
            function (string $key, mixed $value, ?DateTimeImmutable $expiresAt, array $tags): void {
                $this->cached[] = new Cached($key, is_object($value) || is_array($value) ? unserialize(serialize($value)) : $value, $expiresAt, $tags);
            },
            function (array $tags): void {
                array_push($this->invalidated, ...$tags);
            },
        );
    }

    /**
     * @return list<Cached>
     */
    public function cached(): array
    {
        return $this->cached;
    }

    /**
     * @return list<string>
     */
    public function invalidated(): array
    {
        return $this->invalidated;
    }

    public function reset(): void
    {
        $this->cached = [];
        $this->invalidated = [];
    }

    /**
     * @param (Closure(Cached): bool)|null $match
     * @throws InvalidExpectation
     */
    public function assertCached(string $key, ?Closure $match = null, ?int $times = null): void
    {
        self::expect($times);
        $found = $this->count($key, $match);
        $described = '"' . self::line($key) . '" to be cached';
        $matching = self::matching($match);

        if ($times === null && $found === 0) {
            Assertions::fail("Expected {$described}{$matching}. " . $this->recorded());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$described} " . self::times($times) . "{$matching}, but it was cached " . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    /**
     * @param (Closure(Cached): bool)|null $match
     * @throws InvalidExpectation
     */
    public function assertNotCached(string $key, ?Closure $match = null): void
    {
        $found = $this->count($key, $match);

        if ($found !== 0) {
            Assertions::fail('Expected "' . self::line($key) . '" not to be cached' . self::matching($match) . ', but it was cached ' . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNothingCached(): void
    {
        if ($this->cached !== []) {
            Assertions::fail('Expected nothing to be cached. ' . $this->recorded());
        }

        Assertions::pass();
    }

    /**
     * @throws InvalidExpectation
     */
    public function assertInvalidated(string $tag, ?int $times = null): void
    {
        self::expect($times);
        $found = count(array_keys($this->invalidated, $tag, true));
        $described = 'the tag "' . self::line($tag) . '" to be invalidated';
        $recorded = $this->invalidated === [] ? 'No tags were invalidated.' : 'Invalidated: ' . self::line(implode(', ', $this->invalidated)) . '.';

        if ($times === null && $found === 0) {
            Assertions::fail("Expected {$described}. {$recorded}");
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$described} " . self::times($times) . ', but it was invalidated ' . self::times($found) . ". {$recorded}");
        }

        Assertions::pass();
    }

    /**
     * @param (Closure(Cached): bool)|null $match
     */
    private function count(string $key, ?Closure $match): int
    {
        $found = 0;

        foreach ($this->cached as $cached) {
            if ($cached->key === $key && (!$match instanceof Closure || self::matches($match, $cached))) {
                ++$found;
            }
        }

        return $found;
    }

    /**
     * @param Closure(Cached): mixed $match
     */
    private static function matches(Closure $match, Cached $cached): bool
    {
        $result = $match($cached);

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
        if ($this->cached === []) {
            return 'Nothing was cached.';
        }

        $lines = array_map(static function (Cached $cached): string {
            $notes = [];

            if ($cached->tags !== []) {
                $notes[] = 'tags: ' . implode(', ', $cached->tags);
            }

            if ($cached->expiresAt instanceof DateTimeImmutable) {
                $notes[] = 'expires ' . $cached->expiresAt->format(DATE_ATOM);
            }

            return self::line('- ' . $cached->key . ' => ' . self::describe($cached->value) . ($notes === [] ? '' : ' (' . implode('; ', $notes) . ')'));
        }, $this->cached);

        return "Cached:\n" . implode("\n", $lines);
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
