<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Testing;

use Override;
use PsrComponents\Dns\Exceptions\InvalidName;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Exceptions\NameNotFound;
use PsrComponents\Dns\Internal\Config;
use PsrComponents\Dns\Internal\Names;
use PsrComponents\Dns\Internal\Text;
use PsrComponents\Dns\RecordInterface;
use PsrComponents\Dns\ResolverInterface;
use PsrComponents\Dns\Testing\Internal\Assertions;
use PsrComponents\Dns\Type;
use Throwable;

final class FakeResolver implements ResolverInterface
{
    /** @var array<string, non-empty-list<string>> */
    private array $addresses = [];

    /** @var array<string, list<RecordInterface>> */
    private array $records = [];

    /** @var array<string, Throwable> */
    private array $failures = [];

    /** @var list<string> */
    private array $resolved = [];

    /** @var list<array{string, int}> */
    private array $queried = [];

    /**
     * @param array<mixed> $addresses
     * @throws InvalidExpectation
     */
    public function returns(string $name, array $addresses): void
    {
        $key = self::expected($name);
        $canonical = [];

        foreach ($addresses as $address) {
            if (! is_string($address)) {
                throw new InvalidExpectation('addresses', 'Every address must be an IP address in text; got ' . get_debug_type($address) . '.');
            }

            $checked = Config::canonical($address);

            if ($checked === null) {
                throw new InvalidExpectation('addresses', 'Every address must be an IP address in text; got "' . self::line($address) . '".');
            }

            $canonical[] = $checked;
        }

        if ($canonical === []) {
            throw new InvalidExpectation('addresses', 'Give at least one address; to make the name fail, use fails().');
        }

        unset($this->failures[$key]);
        $this->addresses[$key] = $canonical;
    }

    /**
     * @param array<mixed> $records
     * @throws InvalidExpectation
     */
    public function records(string $name, Type|int $type, array $records): void
    {
        $key = self::expected($name);
        $number = self::number($type);

        $listed = [];

        foreach ($records as $record) {
            if (!$record instanceof RecordInterface) {
                throw new InvalidExpectation('records', 'Every record must implement RecordInterface; got ' . get_debug_type($record) . '.');
            }

            if ($record->type !== $number) {
                throw new InvalidExpectation('records', "Every record must have type {$number}; got a record of type {$record->type}.");
            }

            $listed[] = $record;
        }

        unset($this->failures[$key]);
        $this->records[$key . "\0" . $number] = $listed;
    }

    /**
     * @throws InvalidExpectation
     */
    public function fails(string $name, Throwable $with): void
    {
        $key = self::expected($name);

        $this->failures[$key] = $with;
        unset($this->addresses[$key]);

        foreach (array_keys($this->records) as $stored) {
            if (str_starts_with($stored, $key . "\0")) {
                unset($this->records[$stored]);
            }
        }
    }

    /** @return non-empty-list<string> */
    #[Override]
    public function resolve(string $name): array
    {
        $literal = Config::canonical($name);
        $key = $literal === null ? self::key($name) : '';
        $this->resolved[] = $name;

        if ($literal !== null) {
            return [$literal];
        }

        if (isset($this->failures[$key])) {
            throw $this->failures[$key];
        }

        return $this->addresses[$key] ?? throw new NameNotFound(Names::ascii($name));
    }

    /** @return list<RecordInterface> */
    #[Override]
    public function query(string $name, Type|int $type): array
    {
        $number = $type instanceof Type ? $type->value : $type;

        if ($number < 0 || $number > 65_535) {
            throw new InvalidOption('type', \sprintf('is %d, outside 0 to 65,535', $number));
        }

        $key = self::key($name);
        $this->queried[] = [$name, $number];

        if (isset($this->failures[$key])) {
            throw $this->failures[$key];
        }

        return $this->records[$key . "\0" . $number] ?? [];
    }

    /** @return list<string> */
    public function resolved(): array
    {
        return $this->resolved;
    }

    /** @return list<array{string, int}> */
    public function queried(): array
    {
        return $this->queried;
    }

    public function reset(): void
    {
        $this->resolved = [];
        $this->queried = [];
    }

    /**
     * @throws InvalidExpectation
     */
    public function assertResolved(string $name): void
    {
        $key = self::expected($name);

        foreach ($this->resolved as $asked) {
            if (self::same($asked, $key)) {
                Assertions::pass();

                return;
            }
        }

        Assertions::fail('Expected resolve() to be called for "' . self::line($name) . '". ' . $this->recorded());
    }

    /**
     * @throws InvalidExpectation
     */
    public function assertQueried(string $name, Type|int $type): void
    {
        $key = self::expected($name);
        $number = self::number($type);

        foreach ($this->queried as [$asked, $kind]) {
            if ($kind === $number && self::same($asked, $key)) {
                Assertions::pass();

                return;
            }
        }

        Assertions::fail('Expected query() to be called for "' . self::line($name) . '" with ' . self::describe($number) . '. ' . $this->recorded());
    }

    public function assertNothingAsked(): void
    {
        if ($this->resolved !== [] || $this->queried !== []) {
            Assertions::fail('Expected nothing to be asked of the resolver. ' . $this->recorded());
        }

        Assertions::pass();
    }

    private function recorded(): string
    {
        if ($this->resolved === [] && $this->queried === []) {
            return 'Nothing was asked.';
        }

        $asked = array_map(static fn(string $name): string => 'resolve "' . self::line($name) . '"', $this->resolved);

        foreach ($this->queried as [$name, $type]) {
            $asked[] = 'query "' . self::line($name) . '" ' . self::describe($type);
        }

        return 'Asked: ' . implode('; ', $asked) . '.';
    }

    private static function same(string $asked, string $key): bool
    {
        return self::key($asked) === $key;
    }

    private static function key(string $name): string
    {
        return strtolower(Names::ascii($name));
    }

    private static function expected(string $name): string
    {
        try {
            return self::key($name);
        } catch (InvalidName $invalid) {
            throw new InvalidExpectation('name', $invalid->getMessage());
        }
    }

    private static function number(Type|int $type): int
    {
        $number = $type instanceof Type ? $type->value : $type;

        if ($number < 0 || $number > 65_535) {
            throw new InvalidExpectation('type', "A record type is from 0 to 65535; got {$number}.");
        }

        return $number;
    }

    private static function describe(int $type): string
    {
        $named = Type::tryFrom($type);

        return $named === null ? "type {$type}" : "type {$type} ({$named->name})";
    }

    private static function line(string $text): string
    {
        return Text::shown($text);
    }
}
