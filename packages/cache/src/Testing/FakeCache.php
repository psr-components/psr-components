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

    /** @var list<Saved> */
    private array $saved = [];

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
                $this->saved[] = new Saved($key, is_object($value) || is_array($value) ? unserialize(serialize($value)) : $value, $expiresAt, $tags);
            },
            function (array $tags): void {
                array_push($this->invalidated, ...$tags);
            },
        );
    }

    /**
     * @return list<Saved>
     */
    public function saved(): array
    {
        return $this->saved;
    }

    public function reset(): void
    {
        $this->saved = [];
        $this->invalidated = [];
    }

    /**
     * @param (Closure(mixed): bool)|null $match
     * @throws InvalidExpectation
     */
    public function assertCached(string $key, ?Closure $match = null, ?int $times = null): void
    {
        self::expect($times);
        $found = $this->count($key, $match);
        $described = '"' . self::line($key) . '" to be cached';
        $matching = $match instanceof Closure ? ' with a value matching the given callback' : '';

        if ($times === null && $found === 0) {
            Assertions::fail("Expected {$described}{$matching}. " . $this->recorded());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$described} " . self::times($times) . "{$matching}, but it was cached " . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNotCached(string $key): void
    {
        $found = $this->count($key, null);

        if ($found !== 0) {
            Assertions::fail('Expected "' . self::line($key) . '" not to be cached, but it was cached ' . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNothingCached(): void
    {
        if ($this->saved !== []) {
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
     * @param (Closure(mixed): bool)|null $match
     */
    private function count(string $key, ?Closure $match): int
    {
        $found = 0;

        foreach ($this->saved as $saved) {
            if ($saved->key === $key && (!$match instanceof Closure || self::matches($match, $saved->value))) {
                ++$found;
            }
        }

        return $found;
    }

    /**
     * @param Closure(mixed): mixed $match
     */
    private static function matches(Closure $match, mixed $value): bool
    {
        $result = $match($value);

        if (!is_bool($result)) {
            throw new InvalidExpectation(returned: get_debug_type($result));
        }

        return $result;
    }

    private static function expect(?int $times): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation($times);
        }
    }

    private function recorded(): string
    {
        if ($this->saved === []) {
            return 'Nothing was cached.';
        }

        $lines = array_map(static function (Saved $saved): string {
            $notes = [];

            if ($saved->tags !== []) {
                $notes[] = 'tags: ' . implode(', ', $saved->tags);
            }

            if ($saved->expiresAt instanceof DateTimeImmutable) {
                $notes[] = 'expires ' . $saved->expiresAt->format(DATE_ATOM);
            }

            return self::line('- ' . $saved->key . ' => ' . self::describe($saved->value) . ($notes === [] ? '' : ' (' . implode('; ', $notes) . ')'));
        }, $this->saved);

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
