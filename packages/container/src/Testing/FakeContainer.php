<?php

declare(strict_types=1);

namespace PsrComponents\Container\Testing;

use Override;
use Psr\Container\ContainerInterface;
use PsrComponents\Container\Exceptions\NotFound;
use PsrComponents\Container\Testing\Internal\Assertions;

final class FakeContainer implements ContainerInterface
{
    /** @var list<string> */
    private array $resolved = [];

    /**
     * @param array<string, mixed> $entries
     */
    public function __construct(private readonly array $entries = []) {}

    /**
     * @throws NotFound
     */
    #[Override]
    public function get(string $id): mixed
    {
        $this->resolved[] = $id;

        if (!\array_key_exists($id, $this->entries)) {
            throw new NotFound($id, "is not one of the fake's entries", \sprintf('Pass it to new FakeContainer([%s => ...]).', self::literal($id)));
        }

        return $this->entries[$id];
    }

    #[Override]
    public function has(string $id): bool
    {
        return \array_key_exists($id, $this->entries);
    }

    /**
     * @return list<string>
     */
    public function resolved(): array
    {
        return $this->resolved;
    }

    public function reset(): void
    {
        $this->resolved = [];
    }

    /**
     * @throws InvalidExpectation
     */
    public function assertResolved(string $id, ?int $times = null): void
    {
        if ($times !== null && $times < 0) {
            throw new InvalidExpectation('times', "The expected number of times must be zero or greater; got {$times}.");
        }

        $found = \count(array_keys($this->resolved, $id, true));
        $described = '"' . self::line($id) . '" to be resolved';

        if ($times === null && $found === 0) {
            Assertions::fail("Expected {$described}. " . $this->recorded());
        }

        if ($times !== null && $found !== $times) {
            Assertions::fail("Expected {$described} " . self::times($times) . ', but it was resolved ' . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNotResolved(string $id): void
    {
        $found = \count(array_keys($this->resolved, $id, true));

        if ($found !== 0) {
            Assertions::fail('Expected "' . self::line($id) . '" not to be resolved, but it was resolved ' . self::times($found) . '. ' . $this->recorded());
        }

        Assertions::pass();
    }

    public function assertNothingResolved(): void
    {
        if ($this->resolved !== []) {
            Assertions::fail('Expected nothing to be resolved. ' . $this->recorded());
        }

        Assertions::pass();
    }

    private function recorded(): string
    {
        return $this->resolved === [] ? 'Nothing was resolved.' : 'Resolved: ' . self::line(implode(', ', $this->resolved)) . '.';
    }

    private static function times(int $count): string
    {
        return $count === 1 ? '1 time' : "{$count} times";
    }

    private static function literal(string $id): string
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $id) !== 1) {
            return var_export($id, true);
        }

        $escapes = ['"' => '\\"', '\\' => '\\\\', '$' => '\\$', "\x7F" => '\\x7F'];

        foreach (range(0, 0x1F) as $code) {
            $escapes[\chr($code)] = \sprintf('\\x%02X', $code);
        }

        return '"' . strtr($id, $escapes) . '"';
    }

    private static function line(string $text): string
    {
        return addcslashes($text, "\0..\37\177");
    }
}
