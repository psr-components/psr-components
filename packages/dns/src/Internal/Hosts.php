<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Internal;

/** @internal */
final readonly class Hosts
{
    /**
     * @param array<string, list<string>> $byName
     * @param array<string, list<string>> $byAddress
     */
    private function __construct(private array $byName, private array $byAddress) {}

    public static function parse(string $text): self
    {
        $byName = [];
        $byAddress = [];

        foreach (\explode("\n", $text) as $line) {
            $words = self::words(\explode('#', $line, 2)[0]);
            $address = \array_shift($words);
            $key = $address === null ? null : self::key($address);

            if ($address === null || $key === null) {
                continue;
            }

            foreach ($words as $name) {
                $byName[self::normal($name)][] = $address;
                $byAddress[$key][] = $name;
            }
        }

        return new self($byName, $byAddress);
    }

    /** @return list<string> */
    public function addresses(string $name): array
    {
        return $this->byName[self::normal($name)] ?? [];
    }

    /** @return list<string> */
    public function names(string $address): array
    {
        $key = self::key($address);

        return $key === null ? [] : $this->byAddress[$key] ?? [];
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        $words = \preg_split('/\s+/', \trim($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : $words;
    }

    private static function normal(string $name): string
    {
        return \strtolower($name !== '.' && \str_ends_with($name, '.') ? \substr($name, 0, -1) : $name);
    }

    private static function key(string $address): ?string
    {
        return Config::packed($address);
    }
}
