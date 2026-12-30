<?php

declare(strict_types=1);

namespace PsrComponents\Dns\Record;

use Override;
use PsrComponents\Dns\Exceptions\InvalidOption;
use PsrComponents\Dns\Internal\Fields;
use PsrComponents\Dns\RecordInterface;

final readonly class Txt implements RecordInterface
{
    /**
     * @internal
     *
     * @param list<string> $strings
     */
    public function __construct(
        #[Override]
        public string $name,
        #[Override]
        public int $type,
        #[Override]
        public int $ttl,
        #[Override]
        public string $data,
        public array $strings,
        public string $text,
    ) {}

    /** @param string|list<string> $strings */
    public static function of(string $name, string|array $strings, int $ttl = 300): self
    {
        if (\is_string($strings)) {
            $strings = $strings === '' ? [''] : str_split($strings, 255);
        }

        if ($strings === []) {
            throw new InvalidOption('strings', 'is an empty list, and a TXT record has at least one string');
        }

        $strings = self::strings($strings);
        $data = implode('', array_map(static fn(string $string): string => Fields::string('strings', $string, 'has a string longer than 255 bytes'), $strings));

        return new self(Fields::name('name', $name), 16, Fields::ttl($ttl), Fields::data('strings', $data), $strings, implode('', $strings));
    }

    /**
     * @param array<mixed> $strings
     * @return list<string>
     */
    private static function strings(array $strings): array
    {
        $checked = [];

        foreach ($strings as $string) {
            if (!\is_string($string)) {
                throw new InvalidOption('strings', 'has a member that is not a string');
            }

            $checked[] = $string;
        }

        return $checked;
    }
}
